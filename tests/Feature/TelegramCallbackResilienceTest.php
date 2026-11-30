<?php

use App\Models\ApprovalRequest;
use App\Services\RequestCreationNotifier;
use App\Telegram\Conversations\CreateApprovalRequest;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Log;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;
use SergiX44\Nutgram\Telegram\Types\Inline\CallbackQuery;
use SergiX44\Nutgram\Testing\FakeNutgram;

beforeEach(function () {
    seedRoles();
    $this->spy = fakeBot();
    $this->bot = app(Nutgram::class);
    $this->author = makeUserWithRole('requester');
    $this->approver = makeUserWithRole('approver');
    $this->project = makeProject();
    $this->author->projects()->attach($this->project);
    $this->approver->projects()->attach($this->project);
    $this->bot->shouldReceive('userId')->andReturn($this->author->telegram_id);
    $this->bot->shouldReceive('chatId')->andReturn($this->author->telegram_id);
    $this->bot->shouldReceive('isCallbackQuery')->andReturn(true);
    $this->callback = new CallbackQuery;
    $this->bot->shouldReceive('callbackQuery')->andReturn($this->callback);
    $this->conversation = new class extends CreateApprovalRequest
    {
        public ?string $nextStep = null;

        protected function end(): void {}

        protected function next(string $step, mixed $type = null): static
        {
            $this->nextStep = $step;

            return $this;
        }

        public function acknowledgeForTest(Nutgram $bot, mixed ...$options): void
        {
            $this->acknowledgeCallback($bot, ...$options);
        }
    };
});

function callbackTimeout(): ConnectException
{
    return new ConnectException('private bot URL', new Request('POST', 'https://api.telegram.org/botPRIVATE/answerCallbackQuery'), null, ['errno' => 28]);
}

function callbackReset(): RequestException
{
    return new RequestException('private bot URL and message', new Request('POST', 'https://api.telegram.org/botPRIVATE/answerCallbackQuery'), null, null, ['errno' => 56]);
}

test('failed callback acknowledgement does not prevent confirmation and repeated webhook does not duplicate the request', function (string $failure) {
    $this->mock(RequestCreationNotifier::class)->shouldReceive('schedule')->once();
    $this->callback->data = 'confirm:yes';
    $error = match ($failure) {
        'timeout' => callbackTimeout(), 'reset' => callbackReset(),
        'expired' => new TelegramException('Bad Request: query is too old and response timeout expired or query ID is invalid', 400),
    };
    $this->bot->shouldReceive('answerCallbackQuery')->twice()->andThrow($error);
    $this->bot->shouldReceive('editMessageReplyMarkup')->once()->andReturnNull();
    Log::spy();
    $this->conversation->projectId = $this->project->id;
    $this->conversation->currency = 'UZS';
    $this->conversation->transaction_type = 'bank';
    $this->conversation->supplier_name = 'Test supplier';
    $this->conversation->approvers = [$this->approver->id];
    $this->conversation->items = [['name' => 'Cable', 'quantity' => 2, 'price_per_unit' => 10, 'total_price' => 20]];

    $this->conversation->handleConfirm($this->bot);
    $this->conversation->handleConfirm($this->bot);

    expect(ApprovalRequest::count())->toBe(1)
        ->and((float) ApprovalRequest::first()->total_price)->toBe(20.0);
    if ($failure !== 'expired') {
        Log::shouldHaveReceived('warning')->with('telegram.callback_ack_failed', ['operation' => 'answerCallbackQuery', 'curl_errno' => $failure === 'reset' ? 56 : 28])->twice();
    } else {
        Log::shouldHaveReceived('info')->with('telegram.callback_ack_expired', ['operation' => 'answerCallbackQuery'])->twice();
    }
})->with(['timeout', 'expired', 'reset']);

test('callback timeout does not bypass project access checks', function () {
    $this->callback->data = 'confirm:yes';
    $this->bot->shouldReceive('answerCallbackQuery')->once()->andThrow(callbackTimeout());
    $this->bot->shouldReceive('editMessageReplyMarkup')->once()->andReturnNull();
    $this->conversation->projectId = makeProject('Forbidden')->id;
    $this->conversation->handleConfirm($this->bot);

    expect(ApprovalRequest::count())->toBe(0);
    expect($this->spy->messages[0]['text'])->toBe(__('bot.app_save_failed', [], 'ru'));
});

test('callback acknowledgement preserves alert parameters and propagates unrelated failures', function () {
    $this->bot->shouldReceive('answerCallbackQuery')->once()->andReturnUsing(function ($callback_query_id = null, $text = null, $show_alert = null) {
        expect($text)->toBe('Access denied')->and($show_alert)->toBeTrue();
        throw new RuntimeException('Unexpected failure');
    });
    expect(fn () => $this->conversation->acknowledgeForTest($this->bot, text: 'Access denied', show_alert: true))
        ->toThrow(RuntimeException::class, 'Unexpected failure');
});

test('selection continues after a failed callback acknowledgement', function (string $data, string $method, string $nextStep, string $failure) {
    $this->conversation->projectId = $this->project->id;
    $this->callback->data = str_replace('{approver}', (string) $this->approver->id, $data);
    $error = match ($failure) {
        'timeout' => callbackTimeout(), 'reset' => callbackReset(),
        'expired' => new TelegramException('Bad Request: query is too old and response timeout expired or query ID is invalid', 400),
    };
    $this->bot->shouldReceive('answerCallbackQuery')->once()->andThrow($error);
    $this->conversation->$method($this->bot);

    expect($this->conversation->nextStep)->toBe($nextStep);
    if ($method === 'handleApprover') {
        expect($this->conversation->approvers)->toBe([$this->approver->id]);
    } else {
        expect($this->conversation->transaction_type)->toBe('bank');
    }
})->with([
    ['tx:bank', 'handleTransactionType', 'handleSupplier', 'timeout'],
    ['apr:{approver}', 'handleApprover', 'handleApprover', 'timeout'],
    ['tx:bank', 'handleTransactionType', 'handleSupplier', 'expired'],
    ['apr:{approver}', 'handleApprover', 'handleApprover', 'expired'],
    ['tx:bank', 'handleTransactionType', 'handleSupplier', 'reset'],
    ['apr:{approver}', 'handleApprover', 'handleApprover', 'reset'],
]);

test('callback peer reset does not bypass revoked project access', function () {
    $this->callback->data = 'confirm:yes';
    $this->bot->shouldReceive('answerCallbackQuery')->once()->andThrow(callbackReset());
    $this->bot->shouldReceive('editMessageReplyMarkup')->once()->andReturnNull();
    $this->conversation->projectId = makeProject('Forbidden')->id;
    $this->conversation->handleConfirm($this->bot);

    expect(ApprovalRequest::count())->toBe(0);
});

test('request exceptions with responses or unknown transport causes still propagate', function (?int $status, ?int $errno) {
    $error = new RequestException('private request error', new Request('POST', 'https://api.telegram.org/botPRIVATE/answerCallbackQuery'),
        $status ? new Response($status) : null, null, $errno === null ? [] : ['errno' => $errno]);
    $this->bot->shouldReceive('answerCallbackQuery')->once()->andThrow($error);
    Log::spy();

    expect(fn () => $this->conversation->acknowledgeForTest($this->bot))->toThrow(RequestException::class);
    Log::shouldNotHaveReceived('warning');
})->with([[200, 56], [400, 56], [401, 56], [403, 56], [429, 56], [500, 56], [null, null], [null, 0], [null, 60]]);

test('the actual SDK peer reset is handled with safe metadata and no automatic replay', function () {
    $bot = FakeNutgram::instance(responses: [callbackReset()]);
    Log::spy();
    $this->conversation->acknowledgeForTest($bot, callback_query_id: 'private-query-id');
    $bot->assertCalled('answerCallbackQuery');
    Log::shouldHaveReceived('warning')->once()->with('telegram.callback_ack_failed', ['operation' => 'answerCallbackQuery', 'curl_errno' => 56]);
});

test('expired callback acknowledgement preserves project and approver access checks', function () {
    $this->bot->shouldReceive('answerCallbackQuery')->andThrow(new TelegramException('Bad Request: query is too old and response timeout expired or query ID is invalid', 400));
    $this->bot->shouldReceive('editMessageReplyMarkup')->andReturnNull();
    $this->callback->data = 'confirm:yes';
    $this->conversation->projectId = makeProject('Forbidden')->id;
    $this->conversation->handleConfirm($this->bot);
    expect(ApprovalRequest::count())->toBe(0);

    $this->conversation->projectId = $this->project->id;
    $unavailable = makeUserWithRole('approver');
    $this->callback->data = 'apr:'.$unavailable->id;
    $this->conversation->handleApprover($this->bot);
    expect($this->conversation->approvers)->toBe([]);
});

test('other Telegram API errors are not suppressed', function (string $description, int $code) {
    $error = new TelegramException($description, $code);
    $this->bot->shouldReceive('answerCallbackQuery')->once()->andThrow($error);
    expect(fn () => $this->conversation->acknowledgeForTest($this->bot))
        ->toThrow(TelegramException::class, $description);
})->with([
    ['Bad Request: chat not found', 400],
    ['Unauthorized', 401],
    ['Forbidden: bot was blocked by the user', 403],
    ['Too Many Requests: retry after 10', 429],
    ['Bad Request: query is too old and response timeout expired or query ID is invalid', 500],
]);

test('the actual SDK expired-query response is handled without logging credentials or the query id', function () {
    $bot = FakeNutgram::instance(responses: [new Response(400, [], json_encode([
        'ok' => false, 'error_code' => 400,
        'description' => 'Bad Request: query is too old and response timeout expired or query ID is invalid',
    ]))]);
    Log::spy();
    $this->conversation->acknowledgeForTest($bot, callback_query_id: 'private-query-id');
    $bot->assertCalled('answerCallbackQuery');
    Log::shouldHaveReceived('info')->once()->with('telegram.callback_ack_expired', ['operation' => 'answerCallbackQuery']);
});

test('Nutgram receives the configured timeout instead of its five second default', function () {
    expect(config('nutgram.config.timeout'))->toBeGreaterThan(0);
    // Rebuild the SDK configuration without re-registering global route helpers
    // that other tests may already have loaded in this PHP process.
    config(['nutgram.routes' => false, 'nutgram.config.timeout' => 13]);
    $this->app->forgetInstance(Nutgram::class);
    expect(app(Nutgram::class)->getConfig()->clientTimeout)->toBe(13);
});
