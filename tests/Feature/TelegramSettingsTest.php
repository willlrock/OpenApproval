<?php

use App\Services\TelegramChannelInvitation;
use App\Services\TelegramSettings;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

beforeEach(function () {
    seedRoles();
    $this->withoutVite();
    $this->directory = sys_get_temp_dir().'/teg-telegram-settings-'.bin2hex(random_bytes(8));
    config(['telegram.settings_path' => $this->directory.'/settings.enc',
        'telegram.channel_invite_url' => null]);
});

afterEach(function () {
    File::deleteDirectory($this->directory);
});

test('only superadministrators can read and save channel settings', function (string $role) {
    $this->actingAs(makeUserWithRole($role));
    $allowed = $role === 'superadmin';
    $this->get(route('telegram-settings.edit'))->assertStatus($allowed ? 200 : 403);
    $this->put(route('telegram-settings.update'), ['channel_enabled' => true,
        'channel_invite_url' => 'https://t.me/example_channel'])->assertStatus($allowed ? 302 : 403);
    expect(file_exists(config('telegram.settings_path')))->toBe($allowed);
})->with(['superadmin', 'admin', 'supplier', 'requester', 'approver', 'treasurer', 'accountant']);

test('guests cannot access Telegram administration', function () {
    $this->get(route('telegram-settings.edit'))->assertRedirect(route('login'));
    $this->put(route('telegram-settings.update'), [])->assertRedirect(route('login'));
});

test('saved invitations are encrypted private and take effect without restarting the bot', function () {
    $this->actingAs(makeUserWithRole('superadmin'));
    $invitation = app(TelegramChannelInvitation::class);
    Log::spy();
    foreach (['https://t.me/example_channel', 'https://t.me/+FAKE_TEST_INVITATION'] as $url) {
        $this->put(route('telegram-settings.update'), ['channel_enabled' => true, 'channel_invite_url' => $url])
            ->assertSessionHasNoErrors()->assertRedirect(route('telegram-settings.edit'));
        expect($invitation->keyboard('ru')->inline_keyboard[0][0]->url)->toBe($url);
        expect(File::get(config('telegram.settings_path')))->not->toContain($url);
    }
    expect(fileperms(config('telegram.settings_path')) & 0777)->toBe(0600);
    Log::shouldHaveReceived('info')->with('Telegram settings updated', Mockery::on(fn ($context) => ! array_key_exists('channel_invite_url', $context)))->twice();
    $this->get(route('telegram-settings.edit'))->assertInertia(fn ($page) => $page
        ->where('settings.channel_invite_url', $url)->where('configured', true));
});

test('disabling the invitation overrides the environment fallback', function () {
    config(['telegram.channel_invite_url' => 'https://t.me/old_example_channel']);
    $this->actingAs(makeUserWithRole('superadmin'))->put(route('telegram-settings.update'),
        ['channel_enabled' => false, 'channel_invite_url' => 'https://t.me/example_channel'])->assertSessionHasNoErrors();
    expect(app(TelegramChannelInvitation::class)->keyboard('ru'))->toBeNull();
});

test('invalid invitations cannot replace the saved configuration', function ($url) {
    app(TelegramSettings::class)->save(['channel_enabled' => true, 'channel_invite_url' => 'https://t.me/example_channel']);
    $before = File::get(config('telegram.settings_path'));
    $this->actingAs(makeUserWithRole('superadmin'))->putJson(route('telegram-settings.update'),
        ['channel_enabled' => true, 'channel_invite_url' => $url])
        ->assertUnprocessable()->assertJsonValidationErrors('channel_invite_url');
    expect(File::get(config('telegram.settings_path')))->toBe($before);
})->with([null, '', 'javascript:alert(1)', 'https://t.me.evil.invalid/channel', 'http://t.me/example_channel', 'https://example.invalid/channel']);

test('corrupt settings fail closed and can be repaired from the website', function () {
    config(['telegram.channel_invite_url' => 'https://t.me/old_example_channel']);
    File::ensureDirectoryExists($this->directory);
    File::put(config('telegram.settings_path'), 'invalid ciphertext');
    expect(app(TelegramChannelInvitation::class)->keyboard('ru'))->toBeNull();
    $response = $this->actingAs(makeUserWithRole('superadmin'))->get(route('telegram-settings.edit'));
    $response->assertInertia(fn ($page) => $page->where('unavailable', true));
    expect($response->headers->get('Cache-Control'))->toContain('no-store');
    $this->put(route('telegram-settings.update'), ['channel_enabled' => true,
        'channel_invite_url' => 'https://t.me/example_channel'])->assertSessionHasNoErrors();
    expect(app(TelegramSettings::class)->read()['unavailable'])->toBeFalse();
});
