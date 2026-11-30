<?php

use App\Services\DeadlineNotifier;
use App\Services\TelegramBotAvailability;
use Illuminate\Database\Eloquent\Model;
use Inertia\Testing\AssertableInertia as Assert;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;

beforeEach(function () {
    seedRoles();
    $this->withoutVite();
});

test('send returns false when user has no telegram_id', function () {
    $bot = fakeBot();
    $notifier = app(DeadlineNotifier::class);

    $user = makeUserWithRole('approver', ['telegram_id' => null]);

    expect($notifier->send($user, 'bot.dl_stuck_approver', ['id' => 1, 'name' => 'X', 'hours' => 5]))
        ->toBeFalse();
    expect($bot->messages)->toBeEmpty();
});

test('send delivers a message and returns true', function () {
    $bot = fakeBot();
    $notifier = app(DeadlineNotifier::class);

    $user = makeUserWithRole('approver');

    $ok = $notifier->send($user, 'bot.dl_stuck_approver', [
        'id' => 42, 'name' => 'Заявка', 'hours' => 25,
    ]);

    expect($ok)->toBeTrue();
    expect($bot->messages)->toHaveCount(1);
    expect($bot->messages[0]['chat_id'])->toBe($user->telegram_id);
    expect($bot->messages[0]['text'])->toContain('#42');
    // parse_mode проверять смысла нет: Mockery нормализует named-args в порядок
    // реального Nutgram::sendMessage, и он в нашем спае ловится в иной позиции.
});

test('confirmed Telegram blocks invite review and deactivation requires an admin decision', function () {
    $admin = makeUserWithRole('admin');
    $approver = makeUserWithRole('approver');
    makeUserWithRole('approver');
    $bot = Mockery::mock(Nutgram::class);
    $bot->shouldReceive('sendMessage')->once()->andThrow(new TelegramException('Forbidden: bot was blocked by the user', 403));

    expect((new DeadlineNotifier($bot))->send($approver, 'bot.dl_stuck_approver'))->toBeFalse()
        ->and($approver->fresh()->is_active)->toBeTrue();

    $this->actingAs($admin)->get(route('users', ['active' => 'telegram_blocked']))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Dashboard/Users')
            ->where('telegramBlockedCount', 1)
            ->has('users.data', 1)
            ->where('users.data.0.id', $approver->id)
            ->where('users.data.0.can_manage_activation', true)
            ->where('users.data.0.telegram_bot_blocked_at', $approver->fresh()->telegram_bot_blocked_at->toIso8601String()));

    $this->patch(route('users.activation', $approver), [
        'is_active' => false,
        'telegram_blocked_only' => true,
    ])->assertSessionHasNoErrors();

    expect($approver->fresh()->is_active)->toBeFalse();
    $this->get(route('users', ['active' => 'telegram_blocked']))->assertInertia(fn (Assert $page) => $page
        ->where('telegramBlockedCount', 0)->has('users.data', 0));
});

test('a reachable Telegram recipient cannot be deactivated from a stale suggestion', function () {
    $admin = makeUserWithRole('admin');
    $approver = makeUserWithRole('approver');
    $bot = Mockery::mock(Nutgram::class);
    $bot->shouldReceive('sendMessage')->once()->andThrow(new TelegramException('Forbidden: bot was blocked by the user', 403));
    $bot->shouldReceive('sendMessage')->once()->andReturnNull();
    $notifier = new DeadlineNotifier($bot);

    expect($notifier->send($approver, 'bot.dl_stuck_approver', ['id' => 42]))->toBeFalse()
        ->and($approver->fresh()->hasBlockedTelegramBot())->toBeTrue()
        ->and($notifier->send($approver, 'bot.dl_stuck_approver', ['id' => 43]))->toBeTrue()
        ->and($approver->fresh()->hasBlockedTelegramBot())->toBeFalse();

    $this->actingAs($admin)->patch(route('users.activation', $approver), [
        'is_active' => false,
        'telegram_blocked_only' => true,
    ])->assertSessionHasErrors('is_active');
    expect($approver->fresh()->is_active)->toBeTrue();
});

test('Telegram availability diagnostics tolerate inactive accounts and unavailable storage', function () {
    $active = makeUserWithRole('approver');
    $inactive = makeUserWithRole('approver', ['is_active' => false]);
    $error = new TelegramException('Forbidden: bot was blocked by the user', 403);
    $availability = app(TelegramBotAvailability::class);

    $availability->recordFailure($inactive, $error);
    expect($inactive->fresh()->telegram_bot_blocked_at)->toBeNull();

    $resolver = Model::getConnectionResolver();
    Model::unsetConnectionResolver();
    try {
        expect($availability->recordFailure($active, $error))->toBeTrue();
    } finally {
        Model::setConnectionResolver($resolver);
    }
    expect($active->fresh()->telegram_bot_blocked_at)->toBeNull();
});

test('sendToRoles delivers to all approved users with matching role', function () {
    $bot = fakeBot();
    $notifier = app(DeadlineNotifier::class);

    $admin1 = makeUserWithRole('admin');
    $admin2 = makeUserWithRole('admin');
    $superadmin = makeUserWithRole('superadmin');
    $other = makeUserWithRole('approver');           // не должен получить
    $pending = makeUserWithRole('admin', ['account_status' => 'pending']); // не approved

    $sent = $notifier->sendToRoles(['admin', 'superadmin'], 'bot.dl_overdue_admin_summary', [
        'id' => 1, 'name' => 'X', 'date' => '01.01.2026', 'type' => 'Оплата',
    ]);

    expect($sent)->toBe(3);
    expect($bot->messagesTo($admin1->telegram_id))->toHaveCount(1);
    expect($bot->messagesTo($admin2->telegram_id))->toHaveCount(1);
    expect($bot->messagesTo($superadmin->telegram_id))->toHaveCount(1);
    expect($bot->messagesTo($other->telegram_id))->toBeEmpty();
    expect($bot->messagesTo($pending->telegram_id))->toBeEmpty();
});
