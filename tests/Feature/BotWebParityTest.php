<?php

use App\Jobs\SendTelegramBroadcastJob;
use App\Models\ApprovalRequest;
use App\Models\TelegramBroadcast;
use App\Telegram\DecisionKeyboard;
use Illuminate\Support\Facades\Bus;

require_once __DIR__.'/../Support/TelegramDialogHarness.php';
require_once __DIR__.'/../../app/Helpers/telegram.php';

/** Callback data of every inline button, row by row. */
function parityButtons(?\SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup $keyboard): array
{
    return collect($keyboard?->inline_keyboard ?? [])->flatten(1)
        ->map(fn ($button) => $button->callback_data ?? $button->url)->all();
}

beforeEach(function () {
    seedRoles();
    $this->withoutVite();
    $this->project = makeProject('Parity');
    $this->owner = makeUserWithRole('requester');
    $this->signer = makeUserWithRole('approver');
    $this->colleague = makeUserWithRole('approver');
    foreach ([$this->owner, $this->signer, $this->colleague] as $user) {
        $user->projects()->attach($this->project);
    }
    $this->request = ApprovalRequest::create([
        'name' => 'Parity request', 'type' => 'approval', 'status' => 'pending_approval',
        'applicant_id' => $this->owner->id, 'project_id' => $this->project->id,
        'expected_approval_level' => 1, 'currency' => 'UZS', 'total_price' => 100,
    ]);
    $this->request->approvals()->create(['approver_id' => $this->signer->id, 'level' => 1, 'status' => 'pending']);
});

// ── Shared decision buttons ─────────────────────────────────────────────────

test('decision keyboard offers the website actions the request allows', function () {
    $buttons = parityButtons(DecisionKeyboard::make($this->request, 'ru'));
    $token = $this->request->id.'_'.$this->request->revision;
    expect($buttons)->toContain("approve:{$token}", "reject:{$token}", "changes:{$token}", "add_apr:{$token}", route('requests.detail', $this->request->id));

    // Not the last level: the chain can only be extended by its last approver.
    $this->request->approvals()->create(['approver_id' => $this->colleague->id, 'level' => 2, 'status' => 'pending']);
    $buttons = parityButtons(DecisionKeyboard::make($this->request->fresh(), 'ru', withSiteLink: false));
    expect($buttons)->toContain("changes:{$token}")->not->toContain("add_apr:{$token}")
        ->not->toContain(route('requests.detail', $this->request->id));

    // Management documents and supply-converted requests keep only approve/reject.
    $this->request->update(['type' => 'management_document']);
    expect(parityButtons(DecisionKeyboard::make($this->request->fresh(), 'en', withSiteLink: false)))
        ->toBe(["approve:{$token}", "reject:{$token}"]);
});

test('my approvals card shows decision buttons only to the approver whose turn it is', function (string $who) {
    $actor = $who === 'signer' ? $this->signer : $this->colleague;
    if ($who === 'colleague') {
        $this->colleague->update(['role_id' => \App\Models\Role::where('name', 'admin')->value('id')]);
    }
    [$bot, $state] = flowBot($actor);
    dialogInput(flowDialog('approvals'), $bot, $state, 'handleDetail', callback: 'ma_detail:'.$this->request->id);
    $buttons = parityButtons(end($state->messages)['reply_markup']);

    expect($buttons)->toContain('ma:back', route('requests.detail', $this->request->id));
    if ($who === 'signer') {
        expect($buttons)->toContain('approve:'.$this->request->id.'_1', 'changes:'.$this->request->id.'_1');
    } else {
        expect($buttons)->not->toContain('approve:'.$this->request->id.'_1');
    }
})->with(['signer', 'colleague']);

test('my requests card links to the request page for history and copying', function () {
    [$bot, $state] = flowBot($this->owner);
    dialogInput(flowDialog('requests'), $bot, $state, 'handleDetail', callback: 'detail:'.$this->request->id);

    expect(parityButtons(end($state->messages)['reply_markup']))->toContain(route('requests.detail', $this->request->id));
});

// ── «На доработку» in the bot ───────────────────────────────────────────────

test('the bot returns a request for changes through the same workflow as the website', function () {
    [$bot, $state] = flowBot($this->signer);
    $dialog = flowDialog('reject');
    $dialog->start($bot, $this->request->id, 1, true);
    expect($state->messages[0]['text'])->toContain('доработку');

    dialogInput($dialog, $bot, $state, 'handleComment', 'Уточните сумму');

    expect($this->request->fresh()->status)->toBe('revision_requested')
        ->and($this->request->approvals()->first()->comment)->toBe('На доработку: Уточните сумму')
        ->and(collect($state->messages)->pluck('text'))->toContain(__('bot.request_changes_requested', [], 'ru'));
});

test('the bot refuses changes where the website does not offer them', function () {
    $this->request->update(['supply_applicant_id' => $this->colleague->id]);
    [$bot, $state] = flowBot($this->signer);
    $dialog = flowDialog('reject');
    $dialog->start($bot, $this->request->id, 1, true);

    expect($dialog->ended)->toBeTrue()
        ->and($state->messages[0]['text'])->toBe(__('bot.rej_cant_reject', [], 'ru'))
        ->and($this->request->fresh()->status)->toBe('pending_approval');
});

// ── «Добавить согласующего» in the bot ──────────────────────────────────────

test('the last approver adds an approver from the bot even if the keyboard cannot be edited', function (bool $editFails) {
    [$bot, $state] = flowBot($this->signer);
    $edit = $bot->shouldReceive('editMessageReplyMarkup')->once();
    if ($editFails) {
        $edit->andThrow(new RuntimeException('Telegram keyboard edit failed'));
    } else {
        $edit->andReturnNull();
    }
    $dialog = flowDialog('add_approver');
    $dialog->start($bot, $this->request->id, 1);

    expect($dialog->recordedStep)->toBe('handlePick')
        ->and(parityButtons(end($state->messages)['reply_markup']))->toContain('add_apr_pick:'.$this->colleague->id)
        ->not->toContain('add_apr_pick:'.$this->owner->id, 'add_apr_pick:'.$this->signer->id);

    dialogInput($dialog, $bot, $state, 'handlePick', 'не кнопка');
    expect(end($state->messages)['text'])->toBe(__('bot.select_from_btns', [], 'ru'));
    dialogInput($dialog, $bot, $state, 'handlePick', callback: 'global:cancel');
    dialogInput($dialog, $bot, $state, 'handlePick', callback: 'unrelated');
    expect($dialog->ended)->toBeFalse();

    dialogInput($dialog, $bot, $state, 'handlePick', callback: 'add_apr_pick:'.$this->colleague->id);

    expect($dialog->ended)->toBeTrue()
        ->and($this->request->approvals()->where('level', 2)->value('approver_id'))->toBe($this->colleague->id)
        ->and(end($state->messages)['text'])->toContain('уровнем 2');
})->with(['keyboard edited' => [false], 'keyboard edit failed' => [true]]);

test('adding an approver from the bot reports a route that changed meanwhile', function () {
    [$bot, $state] = flowBot($this->signer);
    $dialog = flowDialog('add_approver');
    $dialog->start($bot, $this->request->id, 1);
    $this->request->approvals()->create(['approver_id' => $this->colleague->id, 'level' => 2, 'status' => 'pending']);

    dialogInput($dialog, $bot, $state, 'handlePick', callback: 'add_apr_pick:'.$this->colleague->id);

    expect($dialog->ended)->toBeTrue()
        ->and($this->request->approvals()->count())->toBe(2)
        ->and(end($state->messages)['text'])->not->toContain('уровнем');
});

test('the bot cancels adding an approver by text', function () {
    [$bot, $state] = flowBot($this->signer);
    $dialog = flowDialog('add_approver');
    $dialog->start($bot, $this->request->id, 1);
    dialogInput($dialog, $bot, $state, 'handlePick', '/cancel');

    expect($dialog->ended)->toBeTrue()->and($this->request->approvals()->count())->toBe(1);
});

test('the bot explains why an approver cannot be added', function (string $case) {
    $actor = $case === 'foreign' ? $this->colleague : $this->signer;
    if ($case === 'empty') {
        $this->colleague->projects()->detach($this->project);
    }
    [$bot, $state] = flowBot($actor);
    $dialog = flowDialog('add_approver');
    $dialog->start($bot, $case === 'missing' ? null : $this->request->id, $case === 'stale' ? 2 : 1);

    expect($dialog->ended)->toBeTrue()
        ->and($state->messages[0]['text'])->toBe(__($case === 'empty' ? 'bot.add_apr_none' : 'bot.add_apr_unavailable', [], 'ru'));
})->with(['foreign', 'stale', 'missing', 'empty']);

test('the website offers the same add-approver candidates as the bot', function () {
    $extra = makeUserWithRole('approver');
    $extra->projects()->attach($this->project);
    $this->request->approvals()->create(['approver_id' => $this->colleague->id, 'level' => 2, 'status' => 'pending']);

    $this->actingAs($this->signer);
    $ids = fn (array $query) => collect($this->getJson(route('supply.approvers', ['request_id' => $this->request->id] + $query))->assertOk()->json())->pluck('id');

    // Conversion keeps everyone eligible; adding excludes people already in the route.
    expect($ids([]))->toContain($this->colleague->id, $extra->id)
        ->and($ids(['purpose' => 'add']))->toContain($extra->id)->not->toContain($this->colleague->id, $this->signer->id, $this->owner->id);
});

test('bot amounts use one locale-independent format', function () {
    expect(\App\Support\TelegramFormat::amount('2345678.5'))->toBe('2 345 678.50')
        ->and(\App\Support\TelegramFormat::money(100, 'UZS'))->toBe('100.00 UZS')
        ->and(\App\Support\TelegramFormat::money(100, null))->toBe('100.00');
});

test('decision buttons parse legacy and current callback tokens', function () {
    expect(decisionToken('42'))->toBe([42, 1])
        ->and(decisionToken('42_3'))->toBe([42, 3]);
});

test('closing a tapped button tolerates a message that is already gone', function () {
    $bot = Mockery::mock(\SergiX44\Nutgram\Nutgram::class);
    $bot->shouldReceive('answerCallbackQuery')->once()->with('done')->andThrow(new RuntimeException('query too old'));
    $bot->shouldReceive('editMessageReplyMarkup')->once()->andThrow(new RuntimeException('message not modified'));

    dismissTappedButton($bot, 'done');
});

// ── Deletion: one rule, one notification ────────────────────────────────────

test('deletion buttons follow the policy, including paid tranches', function () {
    $this->request->update(['status' => 'rejected']);
    $this->request->tranches()->create(['amount' => 100, 'percent' => 100, 'status' => 'paid', 'due_date' => now()]);

    $this->actingAs($this->owner)->get(route('my-requests'))
        ->assertInertia(fn ($page) => $page->where('requests.data.0.can_delete', false));
    $this->get(route('requests.detail', $this->request->id))
        ->assertInertia(fn ($page) => $page->where('request.can_delete', false));
    $this->delete(route('requests.delete', $this->request->id))->assertSessionHasErrors('error');
    expect($this->request->fresh()->deleted_at)->toBeNull();
});

test('deleting from the bot notifies the waiting approver through the shared service', function () {
    $spy = fakeBot();
    app(\App\Services\RequestDeletion::class)->delete($this->request->id, $this->owner);

    expect($this->request->fresh()->deleted_at)->not->toBeNull()
        ->and($spy->messagesTo((int) $this->signer->telegram_id))->toHaveCount(1);
});

test('deleting a request nobody is deciding sends no notice', function () {
    $this->request->update(['status' => 'rejected']);
    $spy = fakeBot();
    app(\App\Services\RequestDeletion::class)->delete($this->request->id, $this->owner);

    expect($spy->messages)->toBe([]);
});

// ── Admin statistics use the website calculation ────────────────────────────

test('admin statistics in the bot list the same attention queues as the website', function () {
    $admin = makeUserWithRole('superadmin');
    $this->travel(3)->days();
    [$bot, $state] = flowBot($admin);
    dialogInput(flowDialog('admin'), $bot, $state, 'handleMainChoice', callback: 'adm:stats');
    $text = collect($state->messages)->pluck('text')->implode("\n");

    expect($text)->toContain(__('bot.adm_attention_stuck', ['count' => 1], 'ru'))
        ->toContain(e(route('requests', ['attention' => 'stuck-approval'])))
        ->not->toContain(__('bot.adm_attention_payment', ['count' => 0], 'ru'));
});

// ── Website: tranche export and broadcast ───────────────────────────────────

test('the finance cabinet downloads the same tranche export as the bot', function () {
    $accountant = makeUserWithRole('accountant');
    $this->actingAs($accountant)->get(route('finance.tranches.export'))->assertDownload('tranches_'.now()->format('Y-m-d').'.xlsx');
});

test('admins send a broadcast from the website through the bot pipeline', function () {
    Bus::fake();
    $admin = makeUserWithRole('admin');

    $this->actingAs($admin)->get(route('broadcasts.index'))->assertOk()
        ->assertInertia(fn ($page) => $page->component('Dashboard/Broadcasts')->where('hasTelegram', true)
            ->where('recipientsCount', 4)->has('broadcasts', 0));

    $this->post(route('broadcasts.store'), ['text' => 'Плановые работы в субботу'])
        ->assertRedirect(route('broadcasts.index'))->assertSessionHas('success');

    $broadcast = TelegramBroadcast::sole();
    expect($broadcast->status)->toBe('queued')->and($broadcast->created_by)->toBe($admin->id);
    Bus::assertDispatched(SendTelegramBroadcastJob::class);

    $this->get(route('broadcasts.index'))
        ->assertInertia(fn ($page) => $page->where('broadcasts.0.status', 'queued')->where('broadcasts.0.recipients', 4));
});

test('website broadcasts explain why they were not sent', function (string $case) {
    Bus::fake();
    $admin = makeUserWithRole('admin', $case === 'unlinked' ? ['telegram_id' => null] : []);
    if (in_array($case, ['replayed', 'nobody'], true)) {
        // The actor is always a recipient, so an empty list only happens if everyone
        // else unlinks Telegram between drafting and counting — simulate the draft.
        $draft = TelegramBroadcast::create([
            'created_by' => $admin->id, 'admin_chat_id' => 1, 'text' => 'x', 'recipients' => $case === 'nobody' ? [] : [1],
        ]);
        $this->mock(\App\Services\TelegramBroadcastService::class, function ($mock) use ($draft) {
            $mock->shouldReceive('createDraft')->andReturn($draft);
            $mock->shouldReceive('queue')->andReturnFalse();
        });
    }
    $text = match ($case) {
        'empty' => '',
        'utf16' => str_repeat('🙂', 3000),
        default => 'Сообщение',
    };

    $this->actingAs($admin)->post(route('broadcasts.store'), ['text' => $text])->assertSessionHasErrors('text');
    Bus::assertNotDispatched(SendTelegramBroadcastJob::class);
    if ($case === 'nobody') {
        expect(TelegramBroadcast::sole()->status)->toBe('cancelled');
    }
})->with(['empty', 'unlinked', 'utf16', 'replayed', 'nobody']);

test('web and Telegram reject past payment promises against the application day', function () {
    $finance = makeUserWithRole('accountant');
    $finance->projects()->attach($this->project);
    $this->request->update(['status' => 'approved', 'transaction_type' => 'bank']);
    $tranche = $this->request->tranches()->create(['amount' => 100, 'status' => 'pending']);
    $date = today()->subDay();

    $this->actingAs($finance)->putJson(route('finance.tranches.update', [$this->request, $tranche]), [
        'operation' => 'promise', 'state_token' => $tranche->stateToken(),
        'promised_date' => $date->toDateString(), 'reschedule_reason' => 'Past date',
    ])->assertUnprocessable()->assertJsonValidationErrors('promised_date');

    [$bot, $state] = flowBot($finance);
    $dialog = flowDialog('payment');
    $dialog->start($bot, $this->request->id);
    $commit = collect(parityButtons(end($state->messages)['reply_markup']))
        ->first(fn ($callback) => str_starts_with($callback, 'pay:commit:'));
    dialogInput($dialog, $bot, $state, 'handleChoice', callback: $commit);
    dialogInput($dialog, $bot, $state, 'handleCommitDate', $date->format('d.m.Y'));

    expect($dialog->recordedStep)->toBe('handleCommitDate')
        ->and($dialog->promisedDate)->toBeNull()
        ->and($tranche->fresh()->promised_date)->toBeNull();
});
