<?php

use App\Models\Department;
use App\Services\TelegramChannelInvitation;
use App\Services\TelegramSettings;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Inertia\Testing\AssertableInertia as Assert;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Message\Message;

beforeEach(function () {
    seedRoles();
    $this->withoutVite();
    config(['nutgram.token' => 'test-token', 'telegram.channel_invite_url' => null]);
    $this->directory = sys_get_temp_dir().'/teg-telegram-deployment-'.bin2hex(random_bytes(8));
    config(['telegram.settings_path' => $this->directory.'/settings.enc']);
    $this->settingsData = [
        'channel_enabled' => true,
        'channel_invite_url' => 'https://t.me/+new-invitation',
        'deploy_notifications_enabled' => true,
        'deploy_chat_id' => '-1001234567890',
    ];
});

afterEach(function () {
    File::deleteDirectory($this->directory);
});

test('superadmin manages Telegram settings without exposing the bot token', function (string $role) {
    $admin = makeUserWithRole($role);
    $this->actingAs($admin)->get(route('telegram-settings.edit'))
        ->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Dashboard/TelegramSettings')->where('botConfigured', true)
        ->where('settings.deploy_notifications_enabled', false)->missing('token'));
    $this->put(route('telegram-settings.update'), $this->settingsData)
        ->assertRedirect(route('telegram-settings.edit'))->assertSessionHasNoErrors();

    $settings = app(TelegramSettings::class)->read()['settings'];
    expect($settings['channel_invite_url'])->toBe($this->settingsData['channel_invite_url'])
        ->and($settings['deploy_chat_id'])->toBe('-1001234567890')
        ->and($settings['deploy_notifications_enabled'])->toBeTrue()
        ->and(File::get(config('telegram.settings_path')))->not->toContain('t.me');
})->with(['superadmin']);

test('non admins cannot read change or test Telegram settings', function (string $role, string $status, bool $active) {
    $user = makeUserWithRole($role, ['account_status' => $status, 'is_active' => $active]);
    $this->actingAs($user)->get(route('telegram-settings.edit'))->assertForbidden();
    $this->actingAs($user)->put(route('telegram-settings.update'), $this->settingsData)->assertForbidden();
    $this->actingAs($user)->post(route('telegram-settings.test'))->assertForbidden();
    expect(file_exists(config('telegram.settings_path')))->toBeFalse();
})->with([
    ['admin', 'approved', true], ['requester', 'approved', true], ['approver', 'approved', true],
    ['supplier', 'approved', true], ['accountant', 'approved', true], ['treasurer', 'approved', true],
    ['admin', 'pending', true], ['superadmin', 'approved', false],
]);

test('guests cannot test deployment notifications', function () {
    $this->get(route('telegram-settings.edit'))->assertRedirect(route('login'));
    $this->put(route('telegram-settings.update'), $this->settingsData)->assertRedirect(route('login'));
    $this->post(route('telegram-settings.test'))->assertRedirect(route('login'));
});

test('invalid invitation or chat cannot replace saved settings', function (string $field, string $value) {
    app(TelegramSettings::class)->save($this->settingsData);
    $this->actingAs(makeUserWithRole('superadmin'))
        ->put(route('telegram-settings.update'), array_replace($this->settingsData, [$field => $value]))
        ->assertSessionHasErrors($field);
    expect(app(TelegramSettings::class)->read()['settings']['channel_invite_url'])->toBe($this->settingsData['channel_invite_url']);
})->with([
    ['channel_invite_url', 'javascript:alert(1)'],
    ['channel_invite_url', 'http://t.me/+invitation'],
    ['channel_invite_url', 'https://t.me.evil.test/+invitation'],
    ['channel_invite_url', 'https://evil.test/t.me/+invitation'],
    ['channel_invite_url', 'https://t.me/+invitation?redirect=evil'],
    ['channel_invite_url', 'https://user:password@t.me/+invitation'],
    ['deploy_chat_id', '0'], ['deploy_chat_id', '1; arbitrary command'],
    ['deploy_chat_id', 'https://example.com'],
]);

test('notifications require a chat and a configured bot when enabling', function (bool $botConfigured, ?string $chat, string $error) {
    config(['nutgram.token' => $botConfigured ? 'test-token' : null]);
    $this->actingAs(makeUserWithRole('superadmin'))->put(route('telegram-settings.update'), [
        ...$this->settingsData, 'deploy_chat_id' => $chat,
    ])->assertSessionHasErrors($error);
    expect(file_exists(config('telegram.settings_path')))->toBeFalse();
})->with([[true, null, 'deploy_chat_id'], [false, '-100123', 'deploy_notifications_enabled']]);

test('clearing invitation overrides environment fallback and workers read replacements immediately', function () {
    config(['telegram.channel_invite_url' => 'https://t.me/+legacy-invitation']);
    $invitations = app(TelegramChannelInvitation::class);
    expect($invitations->keyboard('ru')->inline_keyboard[0][0]->url)->toBe('https://t.me/+legacy-invitation');
    $this->actingAs(makeUserWithRole('superadmin'))->put(route('telegram-settings.update'), $this->settingsData)
        ->assertSessionHasNoErrors();
    expect($invitations->keyboard('en')->inline_keyboard[0][0]->url)->toBe('https://t.me/+new-invitation');
    $this->put(route('telegram-settings.update'), [
        'channel_enabled' => false, 'channel_invite_url' => '', 'deploy_notifications_enabled' => false, 'deploy_chat_id' => '',
    ])->assertSessionHasNoErrors();
    expect($invitations->keyboard('ru'))->toBeNull()
        ->and(file_exists(config('telegram.settings_path')))->toBeTrue();
});

test('approval uses invitation saved on the website', function () {
    $this->actingAs(makeUserWithRole('superadmin'))->put(route('telegram-settings.update'), $this->settingsData)
        ->assertSessionHasNoErrors();
    $user = makeUserWithRole('requester', ['account_status' => 'pending']);
    $project = makeProject();
    $department = Department::create(['name' => 'Department', 'project_id' => $project->id]);
    $bot = Mockery::mock(Nutgram::class);
    $bot->shouldReceive('sendMessage')->once()->andReturnUsing(function (...$arguments) {
        expect($arguments[12]->inline_keyboard[0][0]->url)->toBe('https://t.me/+new-invitation');

        return new Message;
    });
    app()->instance(Nutgram::class, $bot);
    $this->post(route('registrations.approve', $user), [
        'role_id' => $user->role_id, 'project_ids' => [$project->id], 'department_ids' => [$department->id],
    ])->assertSessionHasNoErrors();
    expect($user->fresh()->account_status)->toBe('approved');
});

test('test delivery uses saved chat even while notifications are disabled', function () {
    $this->actingAs(makeUserWithRole('superadmin'))->put(route('telegram-settings.update'), [
        ...$this->settingsData, 'deploy_notifications_enabled' => false,
    ])->assertSessionHasNoErrors();
    $bot = Mockery::mock(Nutgram::class);
    $bot->shouldReceive('sendMessage')->once()->withArgs(function ($text, $chat_id) {
        return str_contains($text, 'тестовое') && $chat_id === '-1001234567890';
    })->andReturn(new Message);
    app()->instance(Nutgram::class, $bot);
    $this->post(route('telegram-settings.test'), ['deploy_chat_id' => 'untrusted-chat'])
        ->assertRedirect(route('telegram-settings.edit'))->assertSessionHasNoErrors();
});

test('an old Telegram approval button directs the admin to web access settings', function () {
    $admin = makeUserWithRole('superadmin');
    $user = makeUserWithRole('requester', ['account_status' => 'pending']);
    $bot = Nutgram::fake([
        'update_id' => 1,
        'callback_query' => [
            'id' => 'test-callback',
            'from' => ['id' => $admin->telegram_id, 'is_bot' => false, 'first_name' => 'Admin'],
            'chat_instance' => 'test-chat',
            'data' => 'reg_approve:'.$user->id,
            'message' => [
                'message_id' => 1, 'date' => time(),
                'chat' => ['id' => $admin->telegram_id, 'type' => 'private'],
            ],
        ],
    ]);
    app()->instance(Nutgram::class, $bot);
    require base_path('routes/telegram.php');
    $bot->reply()->assertCalled('sendMessage', 1)
        ->assertReplyText(__('bot.reg_configure_on_web', ['url' => route('registrations', ['search' => $user->full_name])], 'ru'), 1);
    expect($user->fresh()->account_status)->toBe('pending');
});

test('test delivery errors are actionable and do not disclose Telegram credentials', function () {
    $this->actingAs(makeUserWithRole('superadmin'))->put(route('telegram-settings.update'), $this->settingsData);
    $bot = Mockery::mock(Nutgram::class);
    $bot->shouldReceive('sendMessage')->once()->andThrow(new RuntimeException('private-token-and-chat'));
    app()->instance(Nutgram::class, $bot);
    Log::spy();
    $this->post(route('telegram-settings.test'))->assertSessionHasErrors('telegram_test');
    expect(session('errors')->first('telegram_test'))->not->toContain('private-token-and-chat');
    Log::shouldHaveReceived('warning')->once()->with('telegram.deployment_test_failed');
});

test('disabled deployment notifications do not contact Telegram', function () {
    $this->mock(Nutgram::class)->shouldNotReceive('sendMessage');
    $this->artisan('telegram:notify-deployment', ['result' => 'success', 'sha' => str_repeat('a', 40)])
        ->assertSuccessful();
});

test('deployment command sends success and failure to saved recipient', function (string $result) {
    $this->actingAs(makeUserWithRole('superadmin'))->put(route('telegram-settings.update'), $this->settingsData);
    $bot = Mockery::mock(Nutgram::class);
    $bot->shouldReceive('sendMessage')->once()->withArgs(function ($text, $chat_id) use ($result) {
        return $chat_id === '-1001234567890'
            && str_contains($text, $result === 'success' ? 'завершён' : 'ошибка')
            && str_contains($text, '/commit/'.str_repeat('a', 40))
            && str_contains($text, '/actions/runs/12345');
    })->andReturn(new Message);
    app()->instance(Nutgram::class, $bot);
    $this->artisan('telegram:notify-deployment', ['result' => $result, 'sha' => str_repeat('a', 40), '--run' => '12345'])
        ->assertSuccessful();
})->with(['success', 'failure']);

test('deployment command reports Telegram rejection without leaking credentials', function () {
    $this->actingAs(makeUserWithRole('superadmin'))->put(route('telegram-settings.update'), $this->settingsData);
    $bot = Mockery::mock(Nutgram::class);
    $bot->shouldReceive('sendMessage')->once()->andReturnNull();
    app()->instance(Nutgram::class, $bot);
    $this->artisan('telegram:notify-deployment', ['result' => 'failure', 'sha' => str_repeat('a', 40)])
        ->expectsOutputToContain('Telegram notification failed')->assertFailed();
});

test('deployment command rejects malformed invocation before sending', function (string $result, string $sha, string $run) {
    $this->mock(Nutgram::class)->shouldNotReceive('sendMessage');
    $this->artisan('telegram:notify-deployment', ['result' => $result, 'sha' => $sha, '--run' => $run])->assertExitCode(2);
})->with([['unknown', str_repeat('a', 40), '123'], ['success', 'short', '123'], ['failure', str_repeat('a', 40), '123;id']]);

test('invitation-only encrypted files remain compatible and deployment stays disabled', function () {
    File::ensureDirectoryExists($this->directory);
    File::put(config('telegram.settings_path'), Illuminate\Support\Facades\Crypt::encryptString(json_encode([
        'channel_enabled' => true, 'channel_invite_url' => 'https://t.me/+existing-invitation',
    ], JSON_THROW_ON_ERROR)));
    $state = app(TelegramSettings::class)->read();
    expect($state['unavailable'])->toBeFalse()
        ->and($state['settings']['channel_invite_url'])->toBe('https://t.me/+existing-invitation')
        ->and($state['settings']['deploy_notifications_enabled'])->toBeFalse()
        ->and($state['settings']['deploy_chat_id'])->toBeNull();
});

test('invitation-only updates preserve the saved deployment recipient and switch', function () {
    app(TelegramSettings::class)->save($this->settingsData);
    $this->actingAs(makeUserWithRole('superadmin'))->put(route('telegram-settings.update'), [
        'channel_enabled' => false, 'channel_invite_url' => 'https://t.me/+replacement-invitation',
    ])->assertSessionHasNoErrors();
    $settings = app(TelegramSettings::class)->read()['settings'];
    expect($settings['deploy_notifications_enabled'])->toBeTrue()
        ->and($settings['deploy_chat_id'])->toBe('-1001234567890')
        ->and($settings['channel_enabled'])->toBeFalse();
});

test('malformed deployment settings fail closed and delivery does not use stale recipients', function () {
    $data = [...$this->settingsData, 'deploy_notifications_enabled' => 'true'];
    File::ensureDirectoryExists($this->directory);
    File::put(config('telegram.settings_path'), Illuminate\Support\Facades\Crypt::encryptString(json_encode($data, JSON_THROW_ON_ERROR)));
    expect(app(TelegramSettings::class)->read()['unavailable'])->toBeTrue();
    $this->mock(Nutgram::class)->shouldNotReceive('sendMessage');
    $this->artisan('telegram:notify-deployment', ['result' => 'failure', 'sha' => str_repeat('a', 40)])->assertFailed();
    $this->actingAs(makeUserWithRole('superadmin'))->post(route('telegram-settings.test'))
        ->assertSessionHasErrors('telegram_test');
});

test('a failed save keeps the previous encrypted settings and returns an actionable error', function () {
    app(TelegramSettings::class)->save($this->settingsData);
    $before = File::get(config('telegram.settings_path'));
    $state = app(TelegramSettings::class)->read();
    $this->mock(TelegramSettings::class, function ($mock) use ($state) {
        $mock->shouldReceive('read')->once()->andReturn($state);
        $mock->shouldReceive('save')->once()->andThrow(new RuntimeException('private filesystem detail'));
    });
    $this->actingAs(makeUserWithRole('superadmin'))->put(route('telegram-settings.update'), [
        ...$this->settingsData, 'deploy_chat_id' => '-1009876543210',
    ])->assertSessionHasErrors('settings');
    expect(File::get(config('telegram.settings_path')))->toBe($before)
        ->and(session('errors')->first('settings'))->not->toContain('private filesystem detail');
});
