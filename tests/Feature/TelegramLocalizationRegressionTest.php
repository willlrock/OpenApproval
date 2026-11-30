<?php

use App\Models\ApprovalRequest;
use App\Services\TelegramStatistics;
use App\Telegram\Conversations\RecordSupplyDelivery;
use App\Telegram\Middleware\EnsurePrivateChat;
use Illuminate\Support\Facades\DB;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\User\User as TelegramUser;

require_once __DIR__.'/../Support/TelegramDialogHarness.php';

beforeEach(function () {
    seedRoles();
    $this->withoutVite();
});

test('private chat boundary localizes only its generic instruction without querying account data', function (?string $locale, string $expected, bool $callback) {
    $sender = new TelegramUser;
    $sender->language_code = $locale;
    $bot = Mockery::mock(Nutgram::class);
    $bot->shouldReceive('userId')->andReturn(887766);
    $bot->shouldReceive('chatId')->andReturn(-100887766);
    $bot->shouldReceive('user')->once()->andReturn($sender);
    $bot->shouldReceive('isCallbackQuery')->andReturn($callback);
    if ($callback) {
        $bot->shouldReceive('answerCallbackQuery')->once()->withArgs(function ($callback_query_id = null, $text = null, $show_alert = null) use ($expected) {
            expect($text)->toBe($expected)->and($show_alert)->toBeTrue();

            return true;
        });
        $bot->shouldNotReceive('sendMessage');
    } else {
        $bot->shouldReceive('sendMessage')->once()->with($expected);
        $bot->shouldNotReceive('answerCallbackQuery');
    }
    DB::enableQueryLog();
    DB::flushQueryLog();
    $called = false;
    (new EnsurePrivateChat)($bot, function () use (&$called) {
        $called = true;
    });
    expect($called)->toBeFalse()->and(DB::getQueryLog())->toBe([]);
})->with([
    'en message' => ['en', 'Open a private chat with the bot to continue.', false],
    'en callback' => ['en', 'Open a private chat with the bot to continue.', true],
    'regional English' => ['EN_us', 'Open a private chat with the bot to continue.', true],
    'Russian message' => ['ru', 'Откройте личный чат с ботом для продолжения.', false],
    'Russian callback' => ['ru-RU', 'Откройте личный чат с ботом для продолжения.', true],
    'unknown locale' => ['de', 'Откройте личный чат с ботом для продолжения.', false],
    'missing locale' => [null, 'Откройте личный чат с ботом для продолжения.', true],
]);

test('anonymous channel boundary keeps its generic Russian fallback without account lookup', function () {
    $bot = Mockery::mock(Nutgram::class);
    $bot->shouldReceive('userId', 'user')->andReturnNull();
    $bot->shouldReceive('chatId')->andReturn(-100123);
    $bot->shouldReceive('isCallbackQuery')->andReturnFalse();
    $bot->shouldNotReceive('sendMessage');
    $bot->shouldNotReceive('answerCallbackQuery');
    DB::enableQueryLog();
    DB::flushQueryLog();
    $called = false;
    (new EnsurePrivateChat)($bot, function () use (&$called) {
        $called = true;
    });
    expect($called)->toBeFalse()->and(DB::getQueryLog())->toBe([]);
});

function localizedDeliveryFixture(string $lang): array
{
    $supplier = makeUserWithRole('supplier', ['lang' => $lang]);
    $owner = makeUserWithRole('requester');
    $project = makeProject('Localized receipt');
    $supplier->projects()->attach($project);
    $request = ApprovalRequest::create([
        'type' => 'approval', 'status' => 'paid', 'project_id' => $project->id,
        'applicant_id' => $supplier->id, 'supply_applicant_id' => $owner->id,
        'name' => 'Localized receipt', 'currency' => 'USD', 'total_price' => 100,
    ]);
    $request->tranches()->create(['amount' => 100, 'percent' => 100, 'status' => 'paid']);
    [$bot, $state] = flowBot($supplier);
    $dialog = new class extends RecordSupplyDelivery
    {
        use RecordsDialogState;
    };

    return [$request, $bot, $state, $dialog];
}

test('delivery dialog translates prompts confirmations buttons and success using the stored language', function (string $lang) {
    [$request, $bot, $state, $dialog] = localizedDeliveryFixture($lang);
    $alerts = [];
    $bot->shouldReceive('answerCallbackQuery')->andReturnUsing(function ($callback_query_id = null, $text = null, $show_alert = null) use (&$alerts) {
        if ($text !== null) {
            $alerts[] = $text;
        }
    });
    $dialog->start($bot, $request->id);
    expect($state->messages[0]['text'])->toBe(__('bot.delivery_date_prompt', [], $lang));
    dialogInput($dialog, $bot, $state, 'handleDate', today()->addDay()->format('d.m.Y'));
    expect($state->messages[1]['text'])->toBe(__('bot.delivery_date_invalid', [], $lang));
    $date = today()->format('d.m.Y');
    dialogInput($dialog, $bot, $state, 'handleDate', $date);
    $confirmation = $state->messages[2];
    expect($confirmation['text'])->toBe(__('bot.delivery_date_confirm', ['date' => $date], $lang))
        ->and($confirmation['reply_markup']->inline_keyboard[0][0]->text)->toBe(__('bot.delivery_record_action', [], $lang))
        ->and($confirmation['reply_markup']->inline_keyboard[0][1]->text)->toBe(__('bot.delivery_cancel_action', [], $lang));
    dialogInput($dialog, $bot, $state, 'handleConfirm', callback: 'delivery_yes:obsolete');
    expect($alerts)->toBe([__('bot.delivery_button_expired', [], $lang)])
        ->and($request->fresh()->factual_delivery_date)->toBeNull();
    dialogInput($dialog, $bot, $state, 'handleConfirm', callback: 'delivery_yes:'.$dialog->confirmationToken);
    expect($state->messages[3]['text'])->toBe(__('bot.delivery_recorded', [], $lang))
        ->and($request->fresh()->factual_delivery_date->toDateString())->toBe(today()->toDateString())
        ->and($request->fresh()->status)->toBe('paid')
        ->and($request->tranches()->sole()->status)->toBe('paid');
    $already = new class extends RecordSupplyDelivery
    {
        use RecordsDialogState;
    };
    $already->start($bot, $request->id);
    expect($state->messages[4]['text'])->toBe(__('bot.delivery_already_recorded', ['date' => $date], $lang));
    foreach ($state->messages as $message) {
        expect($message['text'])->not->toContain('bot.delivery_');
        if ($lang === 'en') {
            expect($message['text'])->not->toMatch('/\p{Cyrillic}/u');
        }
    }
})->with(['ru', 'en']);

test('delivery cancellation is translated and cannot mutate payment or delivery', function (string $lang) {
    [$request, $bot, $state, $dialog] = localizedDeliveryFixture($lang);
    $dialog->start($bot, $request->id);
    dialogInput($dialog, $bot, $state, 'handleDate', today()->format('d.m.Y'));
    dialogInput($dialog, $bot, $state, 'handleConfirm', callback: 'delivery_no:'.$dialog->confirmationToken);
    expect($state->messages[2]['text'])->toBe(__('bot.delivery_cancelled', [], $lang))
        ->and($dialog->ended)->toBeTrue()
        ->and($request->fresh()->factual_delivery_date)->toBeNull()
        ->and($request->fresh()->status)->toBe('paid')
        ->and(DB::table('request_effects')->where('approval_request_id', $request->id)->where('event', 'delivered')->count())->toBe(0);
})->with(['ru', 'en']);

test('statistics report translates all financial labels while retaining actual scoped amounts', function (string $lang, array $labels) {
    $actor = makeUserWithRole('superadmin', ['lang' => $lang]);
    $owner = makeUserWithRole('requester');
    $project = makeProject('Localized metrics');
    $request = ApprovalRequest::create([
        'type' => 'approval', 'status' => 'approved', 'project_id' => $project->id,
        'applicant_id' => $owner->id, 'name' => 'Metrics', 'currency' => 'USD', 'total_price' => 100,
    ]);
    $request->tranches()->create(['amount' => 25, 'percent' => 25, 'status' => 'paid', 'paid_at' => now()]);
    $request->tranches()->create(['amount' => 75, 'percent' => 75, 'status' => 'pending', 'due_date' => today()->subDay()]);
    $text = null;
    $bot = Mockery::mock(Nutgram::class);
    $bot->shouldReceive('sendMessage')->once()->andReturnUsing(function ($message, ...$options) use (&$text) {
        $text = $message;
    });
    expect(app(TelegramStatistics::class)->trySend($bot, $actor, $actor->telegram_id, []))->toBeTrue();
    expect($text)->toContain($labels[0].'1', $labels[1].': 100.00', $labels[2].': 25.00', $labels[3].': 75.00', $labels[4].': 75.00', $labels[5]."\nUSD: 25.00")
        ->not->toContain('bot.stats_');
})->with([
    'Russian' => ['ru', ['Доступных заявок: ', 'Согласовано', 'Оплачено', 'Не оплачено по утверждённым заявкам', 'Просрочено к оплате', 'Платежи, отмеченные за период:']],
    'English' => ['en', ['Visible requests: ', 'Approved', 'Paid', 'Unpaid on approved requests', 'Overdue for payment', 'Payments recorded in period:']],
]);
