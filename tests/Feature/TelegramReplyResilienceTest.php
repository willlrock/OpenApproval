<?php

use App\Jobs\SendTelegramReply;
use App\Models\ApprovalRequest;
use App\Services\RequestCreationNotifier;
use App\Services\TelegramReplies;
use App\Telegram\Conversations\ApproveComment;
use App\Telegram\Conversations\CreateApprovalRequest;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;
use SergiX44\Nutgram\Telegram\Types\Inline\CallbackQuery;
use SergiX44\Nutgram\Telegram\Types\Media\Document;
use SergiX44\Nutgram\Telegram\Types\Message\Message;
use SergiX44\Nutgram\Testing\FakeNutgram;

class ReplyResilienceConversation extends CreateApprovalRequest
{
    public function at(string $step): static
    {
        $this->step = $step;

        return $this;
    }

    public function savedStep(): string
    {
        return $this->step;
    }

    public function callbackForSavedPrompt(string $action): string
    {
        // These transport tests start from a saved step; routing/scope issuance
        // itself is exercised through real keyboards in CreationCallbackScopeTest.
        $this->creationCallbackToken ??= str_repeat('a', 24);

        return 'cr:'.$this->creationCallbackToken.':'.$action;
    }
}

class ReplyResilienceApprovalComment extends ApproveComment
{
    public function atComment(int $id): static
    {
        $this->step = 'handleComment';
        $this->requestId = $id;

        return $this;
    }
}

function replyTransportTimeout(): ConnectException
{
    return new ConnectException('private message and bot token', new Request('POST', 'https://api.telegram.org/botPRIVATE/sendMessage'), null, ['errno' => 28]);
}

beforeEach(function () {
    require_once base_path('app/Helpers/telegram.php');
    seedRoles();
    Bus::fake();
    $this->author = makeUserWithRole('requester');
    $this->approver = makeUserWithRole('approver');
    $this->project = makeProject();
    $this->author->projects()->attach($this->project);
    $this->approver->projects()->attach($this->project);
    $this->bot = Mockery::mock(Nutgram::class);
    app()->instance(Nutgram::class, $this->bot);
    $this->bot->shouldReceive('userId', 'chatId')->andReturn($this->author->telegram_id)->byDefault();
    $this->bot->shouldReceive('messageThreadId')->andReturn(42);
    $this->bot->shouldReceive('update')->andReturnNull();
    $this->bot->shouldReceive('isCallbackQuery')->andReturnFalse()->byDefault();
    $this->bot->shouldReceive('stepConversation')->andReturnUsing(function ($conversation) {
        $this->saved = unserialize(serialize($conversation));

        return $this->bot;
    });
    $this->message = new Message;
    $this->bot->shouldReceive('message')->andReturn($this->message);
    $this->dialog = new ReplyResilienceConversation;
});

test('quantity and the next step are saved before network delivery and only unfinished replies are queued in order', function (int $failAt) {
    $this->message->text = '2';
    $this->dialog->at('handleItemQty');
    $this->dialog->currency = 'UZS';
    $this->dialog->currentItemName = 'Cable';
    $this->dialog->currentItemPrice = 10;
    $sent = [];
    $this->bot->shouldReceive('sendMessage')->times($failAt + 1)->andReturnUsing(function (...$parameters) use (&$sent, $failAt) {
        expect($this->saved->savedStep())->toBe('handleItemName')
            ->and($this->saved->items)->toHaveCount(1)
            ->and($this->saved->currentItemQty)->toBeNull();
        if (count($sent) === $failAt) {
            throw replyTransportTimeout();
        }
        $sent[] = $parameters;
    });

    ($this->dialog)($this->bot);

    Bus::assertDispatched(SendTelegramReply::class, function ($job) use ($failAt) {
        expect($job->connection)->toBe('database')->and($job->delay)->toBe(15)
            ->and($job->chained)->toHaveCount(1 - $failAt)
            ->and($job->parameters['chat_id'])->toBe($this->author->telegram_id)
            ->and($job->parameters['message_thread_id'])->toBe(42);
        $jobs = [$job, ...array_map('unserialize', $job->chained)];
        $retryBot = FakeNutgram::instance();
        foreach ($jobs as $reply) {
            // Exercise the actual serialized keyboard and explicit recipient.
            unserialize(serialize($reply))->handle($retryBot);
        }
        $retryBot->assertCalled('sendMessage', 2 - $failAt);
        $retryBot->assertReplyMessage([
            'chat_id' => $this->author->telegram_id, 'message_thread_id' => 42,
            'parse_mode' => 'HTML', 'reply_markup' => $jobs[array_key_last($jobs)]->parameters['reply_markup'],
        ], 1 - $failAt);
        expect(json_encode($jobs[array_key_last($jobs)]->parameters['reply_markup']))->toContain('item:done');

        return true;
    });
    expect($this->saved->items)->toHaveCount(1)->and(ApprovalRequest::count())->toBe(0);
})->with([0, 1]);

test('attachment remains saved and its finish keyboard is retried after a timeout', function () {
    $this->dialog->at('handleAttachment');
    $document = new Document;
    $document->file_id = 'file-1';
    $document->file_name = 'Invoice.pdf';
    $document->file_size = 123;
    $document->mime_type = 'application/pdf';
    $this->message->document = $document;
    $this->bot->shouldReceive('sendMessage')->once()->andThrow(replyTransportTimeout());

    ($this->dialog)($this->bot);

    expect($this->saved->savedStep())->toBe('handleAttachment')
        ->and($this->saved->attachmentFileIds)->toHaveCount(1)
        ->and(Cache::get('attach:'.$this->author->telegram_id))->toHaveCount(1);
    Bus::assertDispatched(SendTelegramReply::class, fn ($job) => str_contains(json_encode($job->parameters['reply_markup']), 'attach:skip'));
});

test('a deferred keyboard keeps the binding saved before its delivery and remains usable', function () {
    $this->dialog->at('handleAttachment');
    $document = new Document;
    $document->file_id = 'file-1';
    $document->file_name = 'Invoice.pdf';
    $document->file_size = 123;
    $document->mime_type = 'application/pdf';
    $this->message->document = $document;
    $this->bot->shouldReceive('sendMessage')->once()->andThrow(replyTransportTimeout());
    ($this->dialog)($this->bot);

    Bus::assertDispatched(SendTelegramReply::class, function ($job) {
        $cancel = $job->parameters['reply_markup']->inline_keyboard[1][0]->callback_data;
        $callback = new CallbackQuery;
        $callback->data = $cancel;
        $this->bot->shouldReceive('isCallbackQuery')->andReturnTrue();
        $this->bot->shouldReceive('callbackQuery')->andReturn($callback);
        $this->bot->shouldReceive('answerCallbackQuery')->once()->andReturnNull();
        $this->bot->shouldReceive('endConversation')->once()->andReturn($this->bot);
        $this->bot->shouldReceive('sendMessage')->once()->andReturnNull();
        ($this->saved)($this->bot);

        return true;
    });
    expect(ApprovalRequest::count())->toBe(0);
});

test('expired callback acknowledgement still persists the chosen approver and replay does not add a duplicate', function () {
    $callback = new CallbackQuery;
    $callback->data = $this->dialog->callbackForSavedPrompt('apr:'.$this->approver->id);
    $this->bot->shouldReceive('isCallbackQuery')->andReturnTrue();
    $this->bot->shouldReceive('callbackQuery')->andReturn($callback);
    $this->bot->shouldReceive('answerCallbackQuery')->twice()->andThrow(new TelegramException(
        'Bad Request: query is too old and response timeout expired or query ID is invalid', 400,
    ));
    $this->bot->shouldReceive('sendMessage')->andReturnNull();
    $this->dialog->at('handleApprover');
    $this->dialog->projectId = $this->project->id;

    ($this->dialog)($this->bot);
    ($this->saved)($this->bot);

    expect($this->saved->savedStep())->toBe('handleApprover')
        ->and($this->saved->approvers)->toBe([$this->approver->id]);
    Bus::assertNothingDispatched();
});

test('creation ends before a timed out reply and repeated confirmation never creates another request', function () {
    $this->mock(RequestCreationNotifier::class)->shouldReceive('schedule')->once();
    $callback = new CallbackQuery;
    $callback->data = $this->dialog->callbackForSavedPrompt('confirm:yes');
    $this->bot->shouldReceive('isCallbackQuery')->andReturnTrue();
    $this->bot->shouldReceive('callbackQuery')->andReturn($callback);
    $this->bot->shouldReceive('answerCallbackQuery', 'editMessageReplyMarkup')->andReturnNull();
    $ended = false;
    $this->bot->shouldReceive('endConversation')->once()->andReturnUsing(function () use (&$ended) {
        $ended = true;

        return $this->bot;
    });
    $this->bot->shouldReceive('sendMessage')->once()->andReturnUsing(function () use (&$ended) {
        expect($ended)->toBeTrue()->and(ApprovalRequest::count())->toBe(1);
        throw replyTransportTimeout();
    });
    $this->dialog->at('handleConfirm');
    $this->dialog->projectId = $this->project->id;
    $this->dialog->currency = 'UZS';
    $this->dialog->transaction_type = 'bank';
    $this->dialog->supplier_name = 'Vendor';
    $this->dialog->approvers = [$this->approver->id];
    $this->dialog->items = [['name' => 'Cable', 'quantity' => 2, 'price_per_unit' => 10, 'total_price' => 20]];

    ($this->dialog)($this->bot);
    ($this->dialog)($this->bot);

    expect(ApprovalRequest::count())->toBe(1);
    Bus::assertDispatchedTimes(SendTelegramReply::class, 1);
});

test('comment approval commits and closes before any replies and retrying their delivery cannot approve again', function () {
    $request = ApprovalRequest::create(['applicant_id' => $this->author->id, 'project_id' => $this->project->id,
        'type' => 'approval', 'status' => 'pending_approval', 'name' => 'Cable', 'currency' => 'UZS', 'total_price' => 20, 'expected_approval_level' => 1]);
    $request->approvals()->create(['approver_id' => $this->approver->id, 'level' => 1, 'status' => 'pending']);
    $this->bot->shouldReceive('userId', 'chatId')->andReturn($this->approver->telegram_id);
    $this->message->text = 'Approved comment';
    $ended = false;
    $this->bot->shouldReceive('endConversation')->once()->andReturnUsing(function () use (&$ended) {
        $ended = true;

        return $this->bot;
    });
    $this->bot->shouldReceive('sendMessage')->once()->andReturnUsing(function () use (&$ended, $request) {
        expect($ended)->toBeTrue()->and($request->fresh()->status)->toBe('approved');
        throw replyTransportTimeout();
    });

    (new ReplyResilienceApprovalComment)->atComment($request->id)($this->bot);

    Bus::assertDispatched(SendTelegramReply::class, function ($job) {
        $spy = fakeBot();
        foreach ([$job, ...array_map('unserialize', $job->chained)] as $reply) {
            $reply->handle(app(Nutgram::class));
        }
        expect($spy->messages)->toHaveCount(2);
        expect(collect($spy->messages)->pluck('text')->implode("\n"))->toContain('Решение сохранено')
            ->not->toContain('Комментарий сохранён');

        return true;
    });
    expect($request->fresh()->approvals->first()->comment)->toBe('Approved comment')
        ->and(DB::table('request_effects')->where('approval_request_id', $request->id)->count())->toBe(1);
});

test('unexpected reply errors propagate and failed actions do not leak buffered replies into a later action', function () {
    $replies = app(TelegramReplies::class);
    expect(fn () => $replies->run($this->bot, function () use ($replies) {
        $replies->send($this->bot, 'not committed');
        throw new RuntimeException('Business failure');
    }))->toThrow(RuntimeException::class, 'Business failure');
    $this->bot->shouldReceive('sendMessage')->once()->with('next action')->andThrow(new LogicException('API error'));
    expect(fn () => $replies->run($this->bot, fn () => $replies->send($this->bot, 'next action')))
        ->toThrow(LogicException::class, 'API error');
    Bus::assertNothingDispatched();
});

test('deferred reply logs and exhausted retry exceptions contain no bot credential or message content', function () {
    Log::spy();
    $this->bot->shouldReceive('sendMessage')->andThrow(replyTransportTimeout());
    app(TelegramReplies::class)->send($this->bot, 'private business text');
    Log::shouldHaveReceived('warning')->once()->with('telegram.reply_deferred', ['operation' => 'sendMessage', 'curl_errno' => 28, 'reply_count' => 1]);
    $job = new SendTelegramReply(['text' => 'private business text', 'chat_id' => 123]);
    try {
        $job->handle($this->bot);
        test()->fail('Expected retryable delivery failure');
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toBe('Telegram reply transport failed (curl errno 28).')
            ->and($exception->getPrevious())->toBeNull();
    }
    expect($job)->toBeInstanceOf(Illuminate\Contracts\Queue\ShouldBeEncrypted::class);
});

test('database queue encrypts replies and a failed later job never replays the completed first reply', function () {
    Bus::fake()->except([SendTelegramReply::class]);
    config(['queue.default' => 'database']);
    $this->bot->shouldReceive('sendMessage')->once()->andThrow(replyTransportTimeout());
    $replies = app(TelegramReplies::class);
    $replies->run($this->bot, function () use ($replies) {
        $replies->send($this->bot, 'private-first-reply');
        $replies->send($this->bot, 'private-second-reply');
    });
    expect(DB::table('jobs')->count())->toBe(1)
        ->and(DB::table('jobs')->value('payload'))->not->toContain('private-first-reply', 'private-second-reply', 'PRIVATE');
    $this->travel(16)->seconds();
    $firstBot = FakeNutgram::instance();
    app()->instance(Nutgram::class, $firstBot);
    Queue::connection('database')->pop()->fire();
    $firstBot->assertReplyText('private-first-reply')->assertCalled('sendMessage', 1);
    expect(DB::table('jobs')->count())->toBe(1);

    app()->instance(Nutgram::class, $this->bot);
    $this->bot->shouldReceive('sendMessage')->once()->andThrow(replyTransportTimeout());
    $second = Queue::connection('database')->pop();
    expect(fn () => $second->fire())->toThrow(RuntimeException::class, 'Telegram reply transport failed');
    $second->release(15);
    $this->travel(16)->seconds();
    $retryBot = FakeNutgram::instance();
    app()->instance(Nutgram::class, $retryBot);
    Queue::connection('database')->pop()->fire();
    $retryBot->assertReplyText('private-second-reply')->assertCalled('sendMessage', 1);
    expect(DB::table('jobs')->count())->toBe(0);
});
