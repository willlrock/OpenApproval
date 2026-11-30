<?php

use SergiX44\Nutgram\Nutgram;

uses(Tests\TestCase::class);

test('Telegram routes can be registered for multiple bot instances in one process', function () {
    for ($instance = 0; $instance < 2; $instance++) {
        $bot = new Nutgram('123456789:fixture-test-token');
        require base_path('routes/telegram.php');
    }

    expect(function_exists('checkUserAccess'))->toBeTrue()
        ->and(function_exists('finalizeApproval'))->toBeTrue();
});
