<?php

use App\Services\TelegramChannelInvitation;

uses(Tests\TestCase::class);

beforeEach(function () {
    config(['telegram.settings_path' => sys_get_temp_dir().'/teg-invitation-'.bin2hex(random_bytes(8)).'.enc']);
});

test('registration can notify users without a channel invitation', function ($url) {
    config(['telegram.channel_invite_url' => $url]);
    expect(app(TelegramChannelInvitation::class)->keyboard('ru'))->toBeNull();
})->with([null, '', 'https://example.invalid/channel', 'javascript:alert(1)']);

test('registration includes only the explicitly configured Telegram invitation', function () {
    config(['telegram.channel_invite_url' => 'https://t.me/example_channel']);
    $keyboard = app(TelegramChannelInvitation::class)->keyboard('ru');
    expect($keyboard->inline_keyboard[0][0]->url)->toBe('https://t.me/example_channel');
});
