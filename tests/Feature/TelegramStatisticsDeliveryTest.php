<?php

use App\Jobs\SendTelegramStatistics;
use App\Models\ApprovalRequest;
use App\Services\TelegramStatistics;
use App\Telegram\Conversations\ViewStats;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Bus;
use SergiX44\Nutgram\Cache\ConversationCache;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Inline\CallbackQuery;
use SergiX44\Nutgram\Telegram\Types\Keyboard\ReplyKeyboardMarkup;

beforeEach(function () {
    seedRoles();
    Bus::fake();
    $this->actor = makeUserWithRole('approver');
    $this->chat = (int) $this->actor->telegram_id;
    $this->worker = Nutgram::fake();
    $this->cache = $this->worker->getContainer()->get(ConversationCache::class);
    $this->dialog = new ViewStats;
    $this->bot = Mockery::mock(Nutgram::class);
    $this->bot->shouldReceive('userId', 'chatId')->andReturn($this->chat)->byDefault();
    $this->bot->shouldReceive('update')->andReturnNull();
    $this->bot->shouldReceive('stepConversation')->andReturnUsing(function ($dialog) {
        $this->cache->set($this->chat, $this->chat, null, $dialog);

        return $this->bot;
    });
    $this->bot->shouldReceive('endConversation')->andReturnUsing(function () {
        $this->cache->delete($this->chat, $this->chat, null);

        return $this->bot;
    });
});

function statsTransportFailure(string $kind): Throwable
{
    $request = new Request('POST', 'https://api.telegram.org/botPRIVATE/sendMessage');

    return match ($kind) {
        'unsent' => new ConnectException('private transport data', $request, null, ['errno' => 28, 'http_code' => 0, 'request_size' => 0, 'size_upload' => 0.0]),
        'ambiguous' => new ConnectException('private transport data', $request, null, ['errno' => 28, 'http_code' => 0, 'request_size' => 210, 'size_upload' => 120.0]),
        'dns' => new ConnectException('private transport data', $request, null, ['errno' => 6]),
        'http' => new RequestException('private transport data', $request, new Response(400)),
    };
}

function chooseStatistics(Nutgram $bot, string $data): void
{
    $callback = new CallbackQuery;
    $callback->id = 'test-query';
    $callback->data = $data;
    $bot->shouldReceive('isCallbackQuery')->andReturnTrue();
    $bot->shouldReceive('callbackQuery')->andReturn($callback);
    $bot->shouldReceive('sendRequest')->once()->with('answerCallbackQuery',
        ['callback_query_id' => 'test-query'], ['timeout' => 1.5, 'connect_timeout' => 1.5],
    )->andReturnTrue();
}

function runStatisticsChoice(ViewStats $dialog, Nutgram $bot): void
{
    (new ReflectionProperty(ViewStats::class, 'step'))->setValue($dialog, 'handleChoice');
    $dialog($bot);
}

test('statistics use a bounded acknowledgement and one message with the main keyboard', function () {
    chooseStatistics($this->bot, 'stats:general');
    $this->bot->shouldReceive('sendMessage')->once()->withArgs(function (...$parameters) {
        expect($parameters[0])->toContain('Доступных заявок:')
            ->and($parameters[1])->toBe($this->chat)
            ->and($parameters[3])->toBeNull()
            ->and(array_filter($parameters, fn ($parameter) => $parameter instanceof ReplyKeyboardMarkup))->toHaveCount(1);
        expect($this->cache->get($this->chat, $this->chat, null))->toBeNull();

        return true;
    });
    runStatisticsChoice($this->dialog, $this->bot);
    Bus::assertNothingDispatched();
});

test('opening statistics saves its current dialog and queues only a confirmed unsent prompt', function (string $failure) {
    $this->bot->shouldReceive('sendMessage')->once()->andReturnUsing(function () use ($failure) {
        expect($this->cache->get($this->chat, $this->chat, null))->toBeInstanceOf(ViewStats::class);
        throw statsTransportFailure($failure);
    });

    ($this->dialog)($this->bot);

    if ($failure === 'ambiguous') {
        Bus::assertNothingDispatched();

        return;
    }

    Bus::assertDispatched(SendTelegramStatistics::class, function ($job) {
        expect($job->chatId)->toBe($this->chat)->and($job->filters)->toBeNull()
            ->and($job->delay)->toBe(5)->and($job->connection)->toBe('database');
        unserialize(serialize($job))->handle($this->worker, app(TelegramStatistics::class));
        $this->worker->assertCalled('sendMessage', 1);
        $this->worker->assertReplyMessage(['chat_id' => $this->chat, 'text' => __('bot.stats_title', [], 'ru')]);

        return true;
    });
})->with(['unsent', 'ambiguous']);

test('a failed report keeps its original filter for a safe retry', function () {
    config(['queue.default' => 'database']);
    chooseStatistics($this->bot, 'stats:project:42');
    $this->bot->shouldReceive('sendMessage')->once()->andThrow(statsTransportFailure('dns'));

    runStatisticsChoice($this->dialog, $this->bot);

    Bus::assertDispatched(SendTelegramStatistics::class, fn ($job) => $job->filters === ['project_id' => 42]
        && $job->promptId === null && $job->userId === $this->actor->id && $job->connection === 'database');
});

test('a deferred report recomputes access after project membership is revoked', function () {
    $project = makeProject();
    $this->actor->projects()->attach($project);
    $request = ApprovalRequest::create([
        'applicant_id' => makeUserWithRole('requester')->id, 'project_id' => $project->id, 'name' => 'Private',
        'type' => 'approval', 'status' => 'approved', 'currency' => 'USD', 'total_price' => 4321,
    ]);
    $request->approvals()->create(['approver_id' => $this->actor->id, 'level' => 1, 'status' => 'approved']);
    $job = new SendTelegramStatistics($this->actor->id, $this->chat, ['project_id' => $project->id], null);

    $this->actor->projects()->detach($project);
    $job->handle($this->worker, app(TelegramStatistics::class));

    $this->worker->assertCalled('sendMessage', 1);
    $this->worker->assertReplyMessage(['chat_id' => $this->chat, 'text' => "Доступных заявок: 0\n\nПлатежи, отмеченные за период:"]);
});

test('a deferred reply is skipped after identity access or conversation changes', function (string $change) {
    $prompt = null;
    if ($change === 'disabled') {
        $this->actor->update(['is_active' => false]);
    } elseif ($change === 'relinked') {
        $this->actor->update(['telegram_id' => null]);
    } elseif ($change === 'other_dialog') {
        $this->cache->set($this->chat, $this->chat, null, new ViewStats);
    } elseif ($change === 'old_prompt') {
        $prompt = 'obsolete';
        $this->cache->set($this->chat, $this->chat, null, new ViewStats);
    } elseif ($change === 'ended_prompt') {
        $prompt = 'obsolete';
    }

    $job = new SendTelegramStatistics($this->actor->id, $this->chat, $prompt === null ? [] : null, $prompt);
    $job->handle($this->worker, app(TelegramStatistics::class));

    $this->worker->assertCalled('sendMessage', 0);
})->with(['disabled', 'relinked', 'other_dialog', 'old_prompt', 'ended_prompt']);

test('the worker reports a safe failure without including the SDK request', function () {
    $this->bot->shouldReceive('getContainer')->andReturn($this->worker->getContainer());
    $this->bot->shouldReceive('sendMessage')->once()->andThrow(statsTransportFailure('unsent'));
    $job = new SendTelegramStatistics($this->actor->id, $this->chat, [], null);
    expect($job->backoff())->toBe([15, 45])
        ->and(fn () => $job->handle($this->bot, app(TelegramStatistics::class)))
        ->toThrow(RuntimeException::class, 'Telegram statistics transport failed before sending.');
});

test('an HTTP error from Telegram is surfaced without queueing another send', function () {
    $error = statsTransportFailure('http');
    $this->bot->shouldReceive('sendMessage')->once()->andThrow($error);
    expect(fn () => ($this->dialog)($this->bot))->toThrow(RequestException::class);
    Bus::assertNothingDispatched();
});

test('statistics never send a report to a different chat', function () {
    chooseStatistics($this->bot, 'stats:general');
    $this->bot->shouldReceive('chatId')->andReturn(-1);
    $this->bot->shouldNotReceive('sendMessage');

    runStatisticsChoice($this->dialog, $this->bot);
    Bus::assertNothingDispatched();
});

test('an unknown statistics button returns to the existing menu', function () {
    chooseStatistics($this->bot, 'stats:obsolete');
    $this->bot->shouldReceive('sendMessage')->once();
    runStatisticsChoice($this->dialog, $this->bot);
    Bus::assertNothingDispatched();
});
