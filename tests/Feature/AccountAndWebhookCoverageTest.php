<?php

use Illuminate\Support\Facades\Hash;
use SergiX44\Nutgram\Nutgram;

beforeEach(function () {
    seedRoles();
});
test('Fortify actions validate and persist password hashes', function () {
    $user = app(\App\Actions\Fortify\CreateNewUser::class)->create(['full_name' => 'New Account', 'phone' => '+998900008123', 'password' => 'Strongpassword123', 'password_confirmation' => 'Strongpassword123']);
    expect(Hash::check('Strongpassword123', $user->password))->toBeTrue();
    app(\App\Actions\Fortify\ResetUserPassword::class)->reset($user, ['password' => 'Anotherpassword456', 'password_confirmation' => 'Anotherpassword456']);
    expect(Hash::check('Anotherpassword456', $user->fresh()->password))->toBeTrue()->and(Hash::check('Strongpassword123', $user->fresh()->password))->toBeFalse();
});
test('webhook management set info delete and failures report correct exit status', function (string $action, bool $failure) {
    $bot = Mockery::mock(Nutgram::class);
    app()->instance(Nutgram::class, $bot);
    config(['nutgram.webhook_secret' => str_repeat('s', 40), 'nutgram.webhook_url' => 'https://example.test/telegram/webhook']);
    if ($action === 'delete') {
        $expect = $bot->shouldReceive('deleteWebhook')->once();
        if ($failure) {
            $expect->andThrow(new RuntimeException('Sensitive transport text'));
        } else {
            $expect->andReturn(true);
        }
    } else {
        $expect = $bot->shouldReceive('getWebhookInfo')->once();
        if ($failure) {
            $expect->andThrow(new RuntimeException('Sensitive transport text'));
        } else {
            $info = new \SergiX44\Nutgram\Telegram\Types\Common\WebhookInfo;
            $info->url = 'https://example.test/telegram/webhook';
            $info->has_custom_certificate = false;
            $info->pending_update_count = 0;
            $expect->andReturn($info);
        }
        if ($action === 'set') {
            $bot->shouldReceive('setWebhook')->once()->andReturn(true);
        }
    }
    $this->artisan('telegram:webhook', ['action' => $action])->assertExitCode($failure ? 1 : 0);
})->with(['set', 'info', 'delete'])->with([true, false]);
test('webhook management rejects unsupported actions', function () {
    app()->instance(Nutgram::class, Mockery::mock(Nutgram::class));
    $this->artisan('telegram:webhook', ['action' => 'unknown'])->assertExitCode(2);
});

test('webhook setup refuses unsafe configuration before calling Telegram', function () {
    config(['nutgram.webhook_secret' => 'short', 'nutgram.webhook_url' => 'http://example.test/hook']);
    $this->mock(Nutgram::class)->shouldNotReceive('setWebhook');
    $this->artisan('telegram:webhook', ['action' => 'set'])->assertFailed();
});
test('webhook setup requires Telegram confirmation and the exact endpoint', function (bool $accepted) {
    config(['nutgram.webhook_secret' => str_repeat('s', 40), 'nutgram.webhook_url' => 'https://example.test/hook']);
    $bot = $this->mock(Nutgram::class);
    $bot->shouldReceive('setWebhook')->once()->andReturn($accepted);
    if ($accepted) {
        $info = new \SergiX44\Nutgram\Telegram\Types\Common\WebhookInfo;
        $info->url = 'https://other.test/hook';
        $bot->shouldReceive('getWebhookInfo')->once()->andReturn($info);
    }
    $this->artisan('telegram:webhook', ['action' => 'set'])->assertFailed();
})->with([true, false]);
