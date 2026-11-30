<?php

use App\Jobs\SendTelegramReply;
use App\Models\ApprovalRequest;
use App\Services\AccountActivation;
use App\Services\ApprovalRequestAccess;
use App\Services\DeadlineNotifier;
use App\Services\RequestHistory;
use App\Services\TrancheWorkflow;
use App\Services\UserAdministration;
use App\Telegram\Middleware\EnsurePrivateChat;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia;
use SergiX44\Nutgram\Nutgram;

beforeEach(function () {
    seedRoles();
    $this->withoutVite();
});

test('changing a password atomically revokes earlier recovery tokens and keeps the new credential', function () {
    $user = makeUserWithRole('requester', ['password' => 'Original-Personal-2026']);
    $token = str_repeat('a', 64);
    DB::table('web_password_recoveries')->insert(['user_id' => $user->id, 'token_hash' => hash('sha256', $token), 'expires_at' => now()->addMinutes(30)]);
    $this->actingAs($user)->put(route('user-password.update'), [
        'current_password' => 'Original-Personal-2026',
        'password' => 'Changed-Personal-2026', 'password_confirmation' => 'Changed-Personal-2026',
    ])->assertSessionHasNoErrors();
    expect(DB::table('web_password_recoveries')->where('user_id', $user->id)->exists())->toBeFalse();
    $this->post(route('logout'));
    $this->postJson(route('password.update'), ['token' => $token,
        'password' => 'Unwanted-Override-2026', 'password_confirmation' => 'Unwanted-Override-2026',
    ])->assertUnprocessable()->assertJsonValidationErrors('token');
    expect(Hash::check('Changed-Personal-2026', $user->fresh()->password))->toBeTrue();
});

test('administrative password change and deactivation revoke outstanding recovery tokens', function (string $operation) {
    $admin = makeUserWithRole('superadmin');
    $user = makeUserWithRole('requester', ['password' => 'Original-Personal-2026']);
    DB::table('web_password_recoveries')->insert(['user_id' => $user->id, 'token_hash' => str_repeat('b', 64), 'expires_at' => now()->addMinutes(30)]);
    if ($operation === 'password') {
        app(UserAdministration::class)->update($admin, $user->id, ['password' => 'Administrative-New-2026']);
        expect(Hash::check('Administrative-New-2026', $user->fresh()->password))->toBeTrue();
    } else {
        app(AccountActivation::class)->update($admin, $user->id, false);
        app(AccountActivation::class)->update($admin, $user->id, true);
    }
    expect(DB::table('web_password_recoveries')->where('user_id', $user->id)->exists())->toBeFalse();
})->with(['password', 'deactivate-reactivate']);

test('current and archived approval histories stop disclosing objects after supported project revocation', function (bool $archive) {
    $admin = makeUserWithRole('admin');
    $signer = makeUserWithRole('approver');
    $owner = makeUserWithRole('requester');
    $project = makeProject('Protected history');
    $signer->projects()->attach($project);
    $request = ApprovalRequest::create(['type' => 'approval', 'project_id' => $project->id,
        'applicant_id' => $owner->id, 'name' => 'Protected request after revocation',
        'total_price' => 100, 'currency' => 'USD', 'transaction_type' => 'bank', 'status' => 'approved']);
    $request->approvals()->create(['approver_id' => $signer->id, 'level' => 1, 'status' => 'approved', 'action_date' => now()]);
    if ($archive) {
        app(RequestHistory::class)->archive($request);
        $request->approvals()->delete();
        $request->update(['revision' => 2]);
    }
    $this->actingAs($signer)->get(route('my-approvals', ['tab' => 'history']))->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('history.total', 1));
    app(UserAdministration::class)->toggleProject($admin, $signer->id, $project->id);
    $tranche = $request->tranches()->create(['amount' => 100, 'status' => 'pending']);
    app(TrancheWorkflow::class)->update($admin, $request->id, $tranche->id, ['status' => 'paid']);
    expect(app(ApprovalRequestAccess::class)->canView($request, $signer))->toBeFalse();
    $this->actingAs($signer)->get(route('requests.detail', $request))->assertNotFound();
    foreach (['active', 'history'] as $tab) {
        $this->get(route('my-approvals', ['tab' => $tab, 'search' => 'Protected']))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('history.total', 0)->has('history.data', 0));
    }
})->with([false, true]);

test('non-private Telegram updates never execute business handlers', function (?int $chat, ?int $user, bool $callback) {
    $bot = Mockery::mock(Nutgram::class);
    $bot->shouldReceive('user')->andReturnNull();
    $bot->shouldReceive('chatId')->andReturn($chat);
    $bot->shouldReceive('userId')->andReturn($user);
    $bot->shouldReceive('isCallbackQuery')->andReturn($callback);
    if ($callback) {
        $bot->shouldReceive('answerCallbackQuery')->once()->andReturnNull();
    } elseif ($user !== null && $chat !== null) {
        $bot->shouldReceive('sendMessage')->once()->with('Откройте личный чат с ботом для продолжения.')->andReturnNull();
    }
    $called = false;
    (new EnsurePrivateChat)($bot, function () use (&$called) {
        $called = true;
    });
    expect($called)->toBeFalse();
    $this->assertDatabaseCount('approval_requests', 0);
})->with([[-100123, 123, false], [-100123, 123, true], [null, 123, true], [-100123, null, false], [124, 123, false]]);

test('private Telegram registrations and replies remain supported', function () {
    $bot = Mockery::mock(Nutgram::class);
    $bot->shouldReceive('userId', 'chatId')->andReturn(123);
    $called = false;
    (new EnsurePrivateChat)($bot, function () use (&$called) {
        $called = true;
    });
    expect($called)->toBeTrue();
    $bot->shouldReceive('sendMessage')->once()->andReturnUsing(function ($text = null, $chat_id = null) {
        expect($text)->toBe('Private reply')->and($chat_id)->toBe(123);
    });
    (new SendTelegramReply(['text' => 'Private reply', 'chat_id' => 123]))->handle($bot);
});

test('legacy deferred group and channel replies are discarded', function ($chat) {
    $bot = Mockery::mock(Nutgram::class);
    $bot->shouldNotReceive('sendMessage');
    (new SendTelegramReply(['text' => 'Confidential old payload', 'chat_id' => $chat]))->handle($bot);
})->with([-100123, '@channel', null]);

test('deadline batch rechecks project and role before each recipient', function (string $revocation) {
    $administrator = makeUserWithRole('superadmin');
    $project = makeProject('Reminder authorization');
    $first = makeUserWithRole('accountant');
    $second = makeUserWithRole('accountant');
    $first->projects()->attach($project);
    $second->projects()->attach($project);
    $recipients = [];
    $bot = Mockery::mock(Nutgram::class);
    $bot->shouldReceive('sendMessage')->andReturnUsing(function ($text = null, $chat_id = null, $parse_mode = null, $reply_markup = null) use (&$recipients, $first, $second, $administrator, $project, $revocation) {
        $recipients[] = $chat_id;
        if ($chat_id === $first->telegram_id) {
            if ($revocation === 'project') {
                app(UserAdministration::class)->toggleProject($administrator, $second->id, $project->id);
            } else {
                app(UserAdministration::class)->update($administrator, $second->id, ['role_id' => App\Models\Role::where('name', 'requester')->value('id')]);
            }
        }
    });
    $sent = (new DeadlineNotifier($bot))->sendToRoles(['accountant'], 'bot.dl_payment_soon', [
        'id' => 123, 'name' => 'Confidential reminder', 'amount' => '100.00', 'currency' => 'USD', 'deadline' => today()->toDateString(), 'days' => 1,
    ], $project->id);
    expect($sent)->toBe(1)->and($recipients)->toBe([$first->telegram_id]);
})->with(['project', 'role']);

test('multi-page reminders stop when the recipient role changes after the first page', function () {
    $admin = makeUserWithRole('superadmin');
    $recipient = makeUserWithRole('accountant');
    $this->mock(App\Services\TelegramNotificationMessage::class)->shouldReceive('translatedPages')
        ->once()->andReturn(['First page', 'Second private page']);
    $bot = Mockery::mock(Nutgram::class);
    $bot->shouldReceive('sendMessage')->once()->andReturnUsing(function () use ($admin, $recipient) {
        app(UserAdministration::class)->update($admin, $recipient->id, ['role_id' => App\Models\Role::where('name', 'requester')->value('id')]);
    });
    expect((new DeadlineNotifier($bot))->send($recipient, 'bot.dl_payment_soon', [],
        fn ($current) => $current->hasRole('accountant')))->toBeFalse();
});

test('stuck approval reminders recheck the pending route after message rendering', function () {
    $admin = makeUserWithRole('superadmin');
    $signer = makeUserWithRole('approver');
    $owner = makeUserWithRole('requester');
    $project = makeProject('Pending reminder');
    $signer->projects()->attach($project);
    $request = ApprovalRequest::create(['type' => 'approval', 'project_id' => $project->id,
        'applicant_id' => $owner->id, 'name' => 'Pending reminder request', 'status' => 'pending_approval', 'expected_approval_level' => 1]);
    $request->forceFill(['created_at' => now()->subDays(3)])->saveQuietly();
    $approval = $request->approvals()->create(['approver_id' => $signer->id, 'level' => 1, 'status' => 'pending']);
    $approval->forceFill(['created_at' => now()->subHours(30)])->saveQuietly();
    $this->mock(App\Services\TelegramNotificationMessage::class)->shouldReceive('translatedPages')
        ->once()->andReturnUsing(function () use ($admin, $signer) {
            app(UserAdministration::class)->update($admin, $signer->id, ['role_id' => App\Models\Role::where('name', 'requester')->value('id')]);

            return ['A reminder which must not be sent'];
        });
    $bot = Mockery::mock(Nutgram::class);
    $bot->shouldNotReceive('sendMessage');
    (new App\Jobs\Deadline\NotifyStuckApprovalsJob)->handle(new DeadlineNotifier($bot));
    expect($request->fresh()->status)->toBe('approval_paused')->and($approval->fresh()->notified_at)->toBeNull();
});
