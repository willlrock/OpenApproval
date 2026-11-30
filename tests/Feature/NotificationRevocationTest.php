<?php

use App\Exceptions\RequestNotificationAccessChanged;
use App\Models\ApprovalRequest;
use App\Models\Role;
use App\Services\AccountActivation;
use App\Services\ApprovalNotificationMessage;
use App\Services\ApprovalRequestAccess;
use App\Services\PdfGeneratorService;
use App\Services\RequestCreationNotifier;
use App\Services\RequestEffects;
use App\Services\RequestNotificationAccess;
use App\Services\TelegramNotificationMessage;
use App\Services\UserAdministration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;
use SergiX44\Nutgram\Telegram\Types\Media\File;

beforeEach(function () {
    seedRoles();
    $this->withoutVite();
    Storage::fake('local');
    config(['google_sheets.spreadsheet_id' => null]);
    $this->admin = makeUserWithRole('superadmin');
    $this->owner = makeUserWithRole('requester');
    $this->signer = makeUserWithRole('approver');
    $this->project = makeProject('Notification confidentiality');
    foreach ([$this->owner, $this->signer] as $user) {
        $user->projects()->attach($this->project);
    }
    $this->request = ApprovalRequest::create([
        'applicant_id' => $this->owner->id, 'project_id' => $this->project->id,
        'name' => 'Private notification', 'type' => 'approval', 'status' => 'pending_approval',
        'expected_approval_level' => 1, 'currency' => 'USD', 'transaction_type' => 'bank', 'total_price' => 3,
    ]);
    $this->approval = $this->request->approvals()->create(['approver_id' => $this->signer->id, 'level' => 1, 'status' => 'pending']);
    $this->bot = Mockery::mock(Nutgram::class);
    app()->instance(Nutgram::class, $this->bot);
});

test('creation stops real rendered confidential pages after a supported project revoke', function () {
    foreach (range(1, 3) as $number) {
        $this->request->items()->create(['name' => 'Private item '.$number, 'description' => str_repeat('Sensitive ', 150),
            'quantity' => 1, 'price_per_unit' => 1, 'total_price' => 1]);
    }
    $pages = app(ApprovalNotificationMessage::class)->pages($this->request, 'ru', true);
    expect(count($pages))->toBeGreaterThan(1);
    $sent = [];
    $this->bot->shouldReceive('sendMessage')->andReturnUsing(function ($text, ...$options) use (&$sent) {
        $sent[] = $text;
        if (count($sent) === 1) {
            app(UserAdministration::class)->toggleProject($this->admin, $this->signer->id, $this->project->id);
        }
    });
    app(RequestCreationNotifier::class)->schedule($this->request);
    app(RequestCreationNotifier::class)->deliver($this->request->id);
    expect($this->request->fresh()->status)->toBe('approval_paused')
        ->and($sent)->toBe([$pages[0]])
        ->and($this->approval->fresh()->notified_at)->toBeNull()
        ->and(DB::table('request_creation_notifications')->value('delivered_at'))->toBeNull();
});

test('paid effect does not upload a protocol after its recipient loses the viewing role during the message', function () {
    $this->request->update(['status' => 'paid']);
    $this->approval->update(['status' => 'approved']);
    $this->mock(PdfGeneratorService::class)->shouldReceive('generateProtocol')->andReturnUsing(function ($request) {
        Storage::disk('local')->put('protocols/revoke-paid.pdf', '%PDF private paid data');
        $request->update(['pdf_url' => 'protocols/revoke-paid.pdf']);

        return 'protocols/revoke-paid.pdf';
    });
    $documents = [];
    $this->bot->shouldReceive('sendMessage')->andReturnUsing(function ($text, $chat_id = null, ...$options) {
        if ($chat_id === $this->signer->telegram_id) {
            app(UserAdministration::class)->update($this->admin, $this->signer->id, ['role_id' => Role::where('name', 'requester')->value('id')]);
        }
    });
    $this->bot->shouldReceive('sendDocument')->andReturnUsing(function ($document, $chat_id = null, ...$options) use (&$documents) {
        $documents[] = $chat_id;
    });
    $service = app(RequestEffects::class);
    $service->record($this->request, 'paid');
    $id = DB::table('request_effects')->where('event', 'paid')->value('id');
    $service->deliver($id);
    expect(app(ApprovalRequestAccess::class)->canView($this->request, $this->signer))->toBeFalse()
        ->and($documents)->not->toContain($this->signer->telegram_id);
    $steps = json_decode(DB::table('request_effects')->where('id', $id)->value('completed_steps'), true);
    expect($steps)->not->toContain('pdf:'.$this->signer->id);
});

test('creation rechecks lifecycle and routing before the next page without writing a false notification checkpoint', function (string $change) {
    $this->mock(ApprovalNotificationMessage::class)->shouldReceive('pages')->andReturn(['First page', 'Private remaining page']);
    $calls = 0;
    $this->bot->shouldReceive('sendMessage')->andReturnUsing(function () use (&$calls, $change) {
        $calls++;
        if ($calls !== 1) {
            return;
        }
        match ($change) {
            'role' => app(UserAdministration::class)->update($this->admin, $this->signer->id, ['role_id' => Role::where('name', 'requester')->value('id')]),
            'account' => app(AccountActivation::class)->update($this->admin, $this->signer->id, false),
            'chat' => $this->signer->fresh()->update(['telegram_id' => $this->signer->telegram_id + 900000]),
            'revision' => $this->request->fresh()->increment('revision'),
            'stage' => $this->request->fresh()->update(['expected_approval_level' => 2]),
            'decision' => $this->approval->fresh()->update(['status' => 'approved']),
            'removed' => $this->request->fresh()->delete(),
        };
    });
    $service = app(RequestCreationNotifier::class);
    $service->schedule($this->request);
    $service->deliver($this->request->id);
    expect($calls)->toBe(1)
        ->and($this->approval->fresh()->notified_at)->toBeNull()
        ->and(DB::table('request_creation_notifications')->value('delivered_at'))->toBeNull();
    expect(json_decode(DB::table('request_creation_notifications')->value('completed_steps'), true))
        ->toBe(['revision:1:page:0']);
})->with(['role', 'account', 'chat', 'revision', 'stage', 'decision', 'removed']);

test('regular multi page effects stop after account revocation without marking a skipped page successful', function () {
    $this->mock(TelegramNotificationMessage::class)->shouldReceive('pages')->andReturn(['First page', 'Private remaining page']);
    $calls = 0;
    $this->bot->shouldReceive('sendMessage')->andReturnUsing(function () use (&$calls) {
        if (++$calls === 1) {
            app(AccountActivation::class)->update($this->admin, $this->owner->id, false);
        }
    });
    $effects = app(RequestEffects::class);
    $effects->record($this->request, 'tranche:1', ['operation' => 'promise']);
    $id = DB::table('request_effects')->where('event', 'tranche:1')->value('id');
    $effects->deliver($id);
    $row = DB::table('request_effects')->find($id);
    expect($calls)->toBe(1)->and($row->completed_at)->toBeNull()
        ->and(json_decode($row->completed_steps, true))->not->toContain('message:'.$this->owner->id);
});

test('next approver card stops before its remaining pages and attachments after a project revoke', function () {
    $this->mock(ApprovalNotificationMessage::class)->shouldReceive('pages')->andReturn(['First decision page', 'Private decision remainder']);
    $this->request->attachments()->create(['file_type' => 'pdf', 'telegram_file_id' => 'private-next-file']);
    $toSigner = 0;
    $this->bot->shouldReceive('sendMessage')->andReturnUsing(function ($text, $chat_id = null, ...$options) use (&$toSigner) {
        if ($chat_id === $this->signer->telegram_id && ++$toSigner === 1) {
            app(UserAdministration::class)->toggleProject($this->admin, $this->signer->id, $this->project->id);
        }
    });
    $this->bot->shouldNotReceive('sendDocument');
    $effects = app(RequestEffects::class);
    $effects->record($this->request, 'approved:0');
    $id = DB::table('request_effects')->where('event', 'approved:0')->value('id');
    $effects->deliver($id);
    expect($toSigner)->toBe(1)->and($this->approval->fresh()->notified_at)->toBeNull();
    expect(json_decode(DB::table('request_effects')->where('id', $id)->value('completed_steps'), true))
        ->not->toContain('next:'.$this->signer->id, 'file:'.$this->signer->id.':'.$this->request->attachments()->sole()->id);
});

test('recovery cards stop when the original owner is no longer a responsible recovery recipient', function () {
    $this->request->update(['status' => 'approval_paused']);
    $this->mock(TelegramNotificationMessage::class)->shouldReceive('pages')->andReturn(['First recovery page', 'Remaining private recovery page']);
    $calls = 0;
    $this->bot->shouldReceive('sendMessage')->andReturnUsing(function () use (&$calls) {
        if (++$calls === 1) {
            app(UserAdministration::class)->toggleProject($this->admin, $this->owner->id, $this->project->id);
        }
    });
    $effects = app(RequestEffects::class);
    $effects->record($this->request, 'route-paused:'.$this->signer->id);
    $id = DB::table('request_effects')->where('event', 'route-paused:'.$this->signer->id)->value('id');
    $effects->deliver($id);
    expect($calls)->toBe(1)->and(app(ApprovalRequestAccess::class)->canView($this->request, $this->owner))->toBeTrue();
    expect(json_decode(DB::table('request_effects')->where('id', $id)->value('completed_steps'), true))
        ->not->toContain('route-message:'.$this->owner->id.':1');
});

test('future added approvers receive their notice but a revoked future approver gets no remaining page', function (bool $revoke) {
    $future = makeUserWithRole('approver');
    $future->projects()->attach($this->project);
    $approval = $this->request->approvals()->create(['approver_id' => $future->id, 'level' => 2, 'status' => 'pending']);
    $this->mock(TelegramNotificationMessage::class)->shouldReceive('pages')->andReturn(['First added page', 'Private added remainder']);
    $calls = 0;
    $this->bot->shouldReceive('sendMessage')->andReturnUsing(function () use (&$calls, $future, $revoke) {
        if (++$calls === 1 && $revoke) {
            app(UserAdministration::class)->update($this->admin, $future->id, ['role_id' => Role::where('name', 'requester')->value('id')]);
        }
    });
    $effects = app(RequestEffects::class);
    $effects->record($this->request, 'approver-added:'.$approval->id, ['approver_id' => $future->id, 'level' => 2, 'added_by_id' => $this->signer->id]);
    $id = DB::table('request_effects')->where('event', 'approver-added:'.$approval->id)->value('id');
    $effects->deliver($id);
    expect($calls)->toBe($revoke ? 1 : 2)->and($this->request->fresh()->expected_approval_level)->toBe(1);
    $steps = json_decode(DB::table('request_effects')->where('id', $id)->value('completed_steps'), true);
    if ($revoke) {
        expect($steps)->not->toContain('added:'.$future->id);
    } else {
        expect($steps)->toContain('added:'.$future->id);
    }
})->with([false, true]);

test('owner unavailable recovery notices still reach the eligible administrative fallback', function () {
    $this->owner->update(['is_active' => false]);
    $this->request->update(['status' => 'approval_paused']);
    $sent = [];
    $this->bot->shouldReceive('sendMessage')->andReturnUsing(function ($text, $chat_id = null, ...$options) use (&$sent) {
        $sent[] = $chat_id;
    });
    $effects = app(RequestEffects::class);
    $effects->record($this->request, 'route-owner-unavailable:'.$this->owner->id);
    $id = DB::table('request_effects')->value('id');
    $effects->deliver($id);
    expect($sent)->toBe([$this->admin->telegram_id])
        ->and(DB::table('request_effects')->where('id', $id)->value('completed_at'))->not->toBeNull();
});

test('direct attachment forwarding stops after its first document when the project is revoked', function (bool $strict) {
    foreach (['private-first', 'private-second'] as $file) {
        $this->request->attachments()->create(['file_type' => 'pdf', 'telegram_file_id' => $file]);
    }
    $files = [];
    $this->bot->shouldReceive('sendDocument')->andReturnUsing(function ($document, ...$options) use (&$files) {
        $files[] = $document;
        if (count($files) === 1) {
            app(UserAdministration::class)->toggleProject($this->admin, $this->signer->id, $this->project->id);
        }
    });
    $send = fn () => app(RequestCreationNotifier::class)->forwardAttachments($this->request, $this->signer, $strict);
    if ($strict) {
        expect($send)->toThrow(RequestNotificationAccessChanged::class);
    } else {
        $send();
    }
    expect($files)->toBe(['private-first']);
})->with([false, true]);

test('image document fallback rechecks access after the failed photo and after metadata lookup', function (string $revokeAt) {
    $this->request->attachments()->create(['file_type' => 'jpg', 'telegram_file_id' => 'image-document']);
    $this->bot->shouldReceive('sendPhoto')->once()->andReturnUsing(function () use ($revokeAt) {
        if ($revokeAt === 'photo') {
            app(UserAdministration::class)->toggleProject($this->admin, $this->signer->id, $this->project->id);
        }
        throw new TelegramException('Bad Request: document cannot be sent as photo', 400);
    });
    $this->bot->shouldReceive('getFile')->zeroOrMoreTimes()->andReturnUsing(function () use ($revokeAt) {
        if ($revokeAt === 'metadata') {
            app(UserAdministration::class)->toggleProject($this->admin, $this->signer->id, $this->project->id);
        }
        $metadata = new File;
        $metadata->file_path = 'documents/private.jpg';

        return $metadata;
    });
    $this->bot->shouldNotReceive('sendDocument');
    expect(fn () => app(RequestCreationNotifier::class)->forwardAttachments($this->request, $this->signer, true))
        ->toThrow(RequestNotificationAccessChanged::class);
    expect($this->request->fresh()->status)->toBe('approval_paused');
})->with(['photo', 'metadata']);

test('the shared send boundary rejects stale and invalid lifecycle inputs even with retained model instances', function (string $change) {
    $snapshot = clone $this->request;
    $actor = clone $this->signer;
    $purpose = 'decision';
    if ($change === 'user_removed') {
        $this->approval->delete();
    }
    match ($change) {
        'request_removed' => $this->request->delete(),
        'user_removed' => $this->signer->delete(),
        'missing_chat' => $this->signer->update(['telegram_id' => null]),
        'invalid_chat' => $this->signer->update(['telegram_id' => -123]),
        'chat_changed' => $this->signer->update(['telegram_id' => $this->signer->telegram_id + 900000]),
        'revision' => $this->request->increment('revision'),
        'inactive' => $this->signer->update(['is_active' => false]),
        'project_changed' => $this->request->update(['project_id' => makeProject()->id]),
        'stage_changed' => $this->request->update(['expected_approval_level' => 2]),
        'approval_removed' => $this->approval->delete(),
        'approval_decided' => $this->approval->update(['status' => 'approved']),
        'unknown_purpose' => $purpose = 'unknown',
    };
    expect(fn () => app(RequestNotificationAccess::class)->assertCanSend($snapshot, $actor, $purpose))
        ->toThrow(RequestNotificationAccessChanged::class);
})->with(['request_removed', 'user_removed', 'missing_chat', 'invalid_chat', 'chat_changed', 'revision', 'inactive', 'project_changed', 'stage_changed', 'approval_removed', 'approval_decided', 'unknown_purpose']);

test('readable historical transition notifications remain valid and future added approval membership is explicit', function () {
    $snapshot = clone $this->request;
    $this->request->update(['status' => 'paid']);
    app(RequestNotificationAccess::class)->assertCanSend($snapshot, $this->signer, 'view');
    $this->request->update(['status' => 'pending_approval']);
    $future = makeUserWithRole('approver');
    $future->projects()->attach($this->project);
    $row = $this->request->approvals()->create(['approver_id' => $future->id, 'level' => 2, 'status' => 'pending']);
    app(RequestNotificationAccess::class)->assertCanSend($snapshot, $future, 'added', approvalId: $row->id);
    expect(fn () => app(RequestNotificationAccess::class)->assertCanSend($snapshot, $future, 'decision'))
        ->toThrow(RequestNotificationAccessChanged::class);
    expect(fn () => app(RequestNotificationAccess::class)->assertCanSend($snapshot, $future, 'added', approvalId: $row->id + 1000))
        ->toThrow(RequestNotificationAccessChanged::class);
});

test('protocol generation cannot replace the immutable effect revision before recipient delivery', function () {
    $this->request->update(['status' => 'paid']);
    $this->approval->update(['status' => 'approved']);
    $this->mock(PdfGeneratorService::class)->shouldReceive('generateProtocol')->once()->andReturnUsing(function ($request) {
        Storage::disk('local')->put('protocols/new-generation.pdf', '%PDF new revision');
        $request->update(['revision' => 2, 'pdf_url' => 'protocols/new-generation.pdf']);

        return 'protocols/new-generation.pdf';
    });
    $this->bot->shouldNotReceive('sendMessage', 'sendDocument');
    config(['google_sheets.spreadsheet_id' => 'synthetic-sheet']);
    \Revolution\Google\Sheets\Facades\Sheets::shouldReceive('spreadsheet')->never();
    $effects = app(RequestEffects::class);
    $effects->record($this->request, 'paid');
    $id = DB::table('request_effects')->value('id');
    $effects->deliver($id);
    $effects->deliver($id);
    expect($this->request->fresh()->revision)->toBe(2)
        ->and(DB::table('request_effects')->where('id', $id)->value('completed_at'))->not->toBeNull();
    expect(json_decode(DB::table('request_effects')->where('id', $id)->value('completed_steps'), true))
        ->not->toContain('sheets', 'message:'.$this->owner->id, 'pdf:'.$this->owner->id);
});

test('route resubmitted notices retain their nonpaused owner delivery behavior', function () {
    $destinations = [];
    $this->bot->shouldReceive('sendMessage')->andReturnUsing(function ($text, $chat_id = null, ...$options) use (&$destinations) {
        $destinations[] = $chat_id;
    });
    $effects = app(RequestEffects::class);
    $effects->record($this->request, 'route-resubmitted');
    $id = DB::table('request_effects')->value('id');
    $effects->deliver($id);
    expect($destinations)->toBe([$this->owner->telegram_id])
        ->and(DB::table('request_effects')->where('id', $id)->value('completed_at'))->not->toBeNull();
});

test('next approver attachment fallback stops the effect without checkpointing a document after revoke', function () {
    $file = $this->request->attachments()->create(['file_type' => 'jpg', 'telegram_file_id' => 'legacy-image']);
    $this->bot->shouldReceive('sendMessage')->andReturnNull();
    $this->bot->shouldReceive('sendPhoto')->once()->andThrow(new TelegramException('Bad Request: document cannot be sent as photo', 400));
    $this->bot->shouldReceive('getFile')->once()->andReturnUsing(function () {
        app(UserAdministration::class)->toggleProject($this->admin, $this->signer->id, $this->project->id);
        $metadata = new File;
        $metadata->file_path = 'documents/private.jpg';

        return $metadata;
    });
    $this->bot->shouldNotReceive('sendDocument');
    $effects = app(RequestEffects::class);
    $effects->record($this->request, 'approved:0');
    $id = DB::table('request_effects')->value('id');
    $effects->deliver($id);
    $effect = DB::table('request_effects')->find($id);
    expect($effect->completed_at)->toBeNull()
        ->and(json_decode($effect->completed_steps, true))->not->toContain('file:'.$this->signer->id.':'.$file->id);
});
