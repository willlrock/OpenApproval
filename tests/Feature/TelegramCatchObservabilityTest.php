<?php

use App\Jobs\SendTelegramBroadcastJob;
use App\Models\ApprovalRequest;
use App\Services\ApprovalRouteRecovery;
use App\Services\TelegramBroadcastService;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Message\Message;
use Symfony\Component\HttpKernel\Exception\HttpException;

require_once __DIR__.'/../Support/TelegramDialogHarness.php';

beforeEach(function () {
    require_once app_path('Helpers/telegram.php');
    seedRoles();
    Bus::fake();
    $this->owner = makeUserWithRole('requester');
    $this->project = makeProject('Catch observability');
    $this->owner->projects()->attach($this->project);
    Log::spy();
});

function caughtTelegramTransportFailure(): ConnectException
{
    return new ConnectException('credential-token and private message', new Request('POST', 'https://api.telegram.org/botcredential-token/editMessageReplyMarkup'), null, ['errno' => 28]);
}

test('comment cleanup failures produce safe diagnostics without replaying an approval', function () {
    $signer = makeUserWithRole('approver');
    $signer->projects()->attach($this->project);
    $request = ApprovalRequest::create([
        'applicant_id' => $this->owner->id, 'project_id' => $this->project->id,
        'type' => 'approval', 'status' => 'pending_approval', 'name' => 'Fixture',
        'currency' => 'USD', 'total_price' => 10, 'expected_approval_level' => 1,
    ]);
    $request->approvals()->create(['approver_id' => $signer->id, 'level' => 1, 'status' => 'pending']);
    [$bot, $state] = flowBot($signer);
    $bot->shouldReceive('answerCallbackQuery', 'editMessageReplyMarkup')->twice()->andThrow(caughtTelegramTransportFailure());
    $dialog = flowDialog('comment');
    $dialog->requestId = $request->id;
    for ($attempt = 0; $attempt < 2; $attempt++) {
        dialogInput($dialog, $bot, $state, 'handleComment', callback: 'approve_comment_skip:'.$request->id.':1');
    }

    expect($dialog->ended)->toBeTrue()
        ->and($request->fresh()->status)->toBe('approved')
        ->and(DB::table('request_effects')->where('approval_request_id', $request->id)->count())->toBe(1);
    // The spinner acknowledgement absorbs its own transport failure; only the
    // keyboard cleanup still goes through the best-effort reporter.
    Log::shouldHaveReceived('warning')->with('telegram.callback_ack_failed', [
        'operation' => 'answerCallbackQuery', 'curl_errno' => 28,
    ])->twice();
    Log::shouldHaveReceived('warning')->with('telegram.best_effort_failed', [
        'operation' => 'request.approve-comment.clear-keyboard', 'exception_type' => ConnectException::class,
    ])->twice();
});

test('an unexpected acknowledgement error is reported and the approval still completes once', function () {
    $signer = makeUserWithRole('approver');
    $signer->projects()->attach($this->project);
    $request = ApprovalRequest::create([
        'applicant_id' => $this->owner->id, 'project_id' => $this->project->id,
        'type' => 'approval', 'status' => 'pending_approval', 'name' => 'Fixture',
        'currency' => 'USD', 'total_price' => 10, 'expected_approval_level' => 1,
    ]);
    $request->approvals()->create(['approver_id' => $signer->id, 'level' => 1, 'status' => 'pending']);
    [$bot, $state] = flowBot($signer);
    $bot->shouldReceive('answerCallbackQuery')->once()->andThrow(new RuntimeException('credential-token'));
    $dialog = flowDialog('comment');
    $dialog->requestId = $request->id;

    dialogInput($dialog, $bot, $state, 'handleComment', callback: 'approve_comment_skip:'.$request->id.':1');

    expect($dialog->ended)->toBeTrue()->and($request->fresh()->status)->toBe('approved');
    Log::shouldHaveReceived('warning')->with('telegram.best_effort_failed', [
        'operation' => 'request.approve-comment.answer-callback', 'exception_type' => RuntimeException::class,
    ])->once();
});

test('broadcast keyboard failure is observable without queueing the committed broadcast again', function () {
    $admin = makeUserWithRole('admin');
    $broadcast = app(TelegramBroadcastService::class)->createDraft($admin, 'Private broadcast content');
    [$bot, $state] = flowBot($admin);
    $bot->shouldReceive('editMessageReplyMarkup')->twice()->andThrow(caughtTelegramTransportFailure());
    $dialog = flowDialog('broadcast');
    $dialog->broadcastId = $broadcast->id;
    for ($attempt = 0; $attempt < 2; $attempt++) {
        dialogInput($dialog, $bot, $state, 'handleConfirmation', callback: 'broadcast:send:'.$broadcast->id);
    }

    expect($dialog->ended)->toBeTrue()->and($broadcast->fresh()->status)->toBe('queued');
    Bus::assertDispatched(SendTelegramBroadcastJob::class, 1);
    Log::shouldHaveReceived('warning')->twice()->with('telegram.best_effort_failed', [
        'operation' => 'broadcast.clear-keyboard', 'exception_type' => ConnectException::class,
    ]);
});

test('supply confirmation keyboard failure is logged while the callback claim prevents duplicate creation', function () {
    foreach (['approver', 'supplier'] as $role) {
        makeUserWithRole($role)->projects()->attach($this->project);
    }
    [$bot, $state] = flowBot($this->owner);
    $bot->shouldReceive('editMessageReplyMarkup')->once()->andThrow(caughtTelegramTransportFailure());
    $dialog = flowDialog('create_supply');
    $dialog->projectId = $this->project->id;
    $dialog->deadlineDate = today()->addDay()->toDateString();
    $dialog->items = [['name' => 'Fixture item', 'quantity' => 1]];
    for ($attempt = 0; $attempt < 2; $attempt++) {
        dialogInput($dialog, $bot, $state, 'handleSummaryAction', callback: 'confirm:yes');
    }

    expect(ApprovalRequest::count())->toBe(1);
    Log::shouldHaveReceived('warning')->once()->with('telegram.best_effort_failed', [
        'operation' => 'supply.create.clear-keyboard', 'exception_type' => ConnectException::class,
    ]);
});

test('expense confirmation cleanup is observable without bypassing revoked access or duplicate claims', function (bool $allowed) {
    $signer = makeUserWithRole('approver');
    $signer->projects()->attach($this->project);
    if (! $allowed) {
        $this->owner->projects()->detach($this->project);
    }
    [$bot, $state] = flowBot($this->owner);
    $bot->shouldReceive('editMessageReplyMarkup')->once()->andThrow(caughtTelegramTransportFailure());
    $dialog = flowDialog('expense');
    $dialog->projectId = $this->project->id;
    $dialog->currency = 'USD';
    $dialog->transaction_type = 'cash';
    $dialog->supplier_name = 'Fixture vendor';
    $dialog->approvers = [$signer->id];
    $dialog->items = [['name' => 'Fixture item', 'quantity' => 1, 'price_per_unit' => 10, 'total_price' => 10]];
    $dialog->deadlineDate = today()->addDay()->toDateString();
    for ($attempt = 0; $attempt < ($allowed ? 2 : 1); $attempt++) {
        dialogInput($dialog, $bot, $state, 'handleConfirm', callback: 'confirm:yes');
    }

    expect(ApprovalRequest::count())->toBe($allowed ? 1 : 0)
        ->and(DB::table('request_creation_notifications')->count())->toBe($allowed ? 1 : 0);
    Log::shouldHaveReceived('warning')->with('telegram.best_effort_failed', [
        'operation' => 'request.create.clear-keyboard', 'exception_type' => ConnectException::class,
    ])->once();
})->with([true, false]);

test('conversion cleanup is observable while current project access and generation prevent unsafe replay', function (bool $allowed) {
    $director = makeUserWithRole('supplier');
    $signer = makeUserWithRole('approver');
    foreach ([$director, $signer] as $actor) {
        $actor->projects()->attach($this->project);
    }
    $request = ApprovalRequest::create([
        'name' => 'Fixture supply', 'type' => 'supply', 'status' => 'pending_supply',
        'applicant_id' => $this->owner->id, 'project_id' => $this->project->id,
    ])->refresh();
    $item = $request->items()->create(['name' => 'Fixture item', 'quantity' => 1]);
    if (! $allowed) {
        $director->projects()->detach($this->project);
    }
    [$bot, $state] = flowBot($director);
    $bot->shouldReceive('editMessageReplyMarkup')->once()->andThrow(caughtTelegramTransportFailure());
    $dialog = flowDialog('supply');
    $dialog->requestId = $request->id;
    $dialog->itemPrices = [$item->id => 10];
    $dialog->currency = 'USD';
    $dialog->transactionType = 'cash';
    $dialog->supplierName = 'Fixture vendor';
    $dialog->approvers = [$signer->id];
    $dialog->revision = 1;
    $dialog->deadlineDate = today()->addDay()->toDateString();
    for ($attempt = 0; $attempt < 2; $attempt++) {
        dialogInput($dialog, $bot, $state, 'handleApprover', callback: 'apr:done');
    }

    expect($request->fresh()->type)->toBe($allowed ? 'approval' : 'supply')
        ->and($request->fresh()->revision)->toBe($allowed ? 2 : 1)
        ->and(DB::table('request_revisions')->where('approval_request_id', $request->id)->count())->toBe($allowed ? 1 : 0)
        ->and(DB::table('request_effects')->where('approval_request_id', $request->id)->where('event', 'converted')->count())->toBe($allowed ? 1 : 0);
    Log::shouldHaveReceived('warning')->with('telegram.best_effort_failed', [
        'operation' => 'supply.convert.clear-keyboard', 'exception_type' => ConnectException::class,
    ])->once();
})->with([true, false]);

test('route recovery reports unexpected failures while expected validation and stale access remain quiet', function (Closure $failure, bool $unexpected) {
    $error = $failure();
    $this->mock(ApprovalRouteRecovery::class)->shouldReceive('editor')->once()->andThrow($error);
    [$bot, $state] = flowBot($this->owner);
    $dialog = flowDialog('recover');
    $dialog->start($bot, 999, 1);

    expect($dialog->ended)->toBeTrue()->and(ApprovalRequest::count())->toBe(0);
    if ($unexpected) {
        Log::shouldHaveReceived('error')->once()->with('telegram.operation_failed', Mockery::on(fn ($context) => $context['operation'] === 'request.route-recovery'
            && $context['exception_type'] === $error::class
            && ! isset($context['exception'], $context['message'])
            && ! str_contains(json_encode($context), 'credential-token')
        ));
    } else {
        Log::shouldNotHaveReceived('error');
    }
})->with([
    'validation' => [fn () => ValidationException::withMessages(['approvers' => 'Choose an eligible route']), false],
    'missing object' => [fn () => new ModelNotFoundException, false],
    'stale generation' => [fn () => new HttpException(409), false],
    'unexpected service failure' => [fn () => new RuntimeException('credential-token'), true],
    'upstream server failure' => [fn () => new HttpException(503, 'credential-token'), true],
]);

test('invalid date input remains a controlled response without operational error noise', function (string $dialogName, string $method, string $text) {
    [$bot, $state] = flowBot($this->owner);
    $dialog = flowDialog($dialogName);
    dialogInput($dialog, $bot, $state, $method, $text);

    expect($state->messages)->not->toBeEmpty();
    Log::shouldNotHaveReceived('error');
    Log::shouldNotHaveReceived('warning');
})->with([
    ['create_supply', 'handleDeadline', 'not a date'],
    ['create_supply', 'handleDeadline', '31.02.2026'],
    ['document', 'handleSpecificEffectiveDate', 'not a date'],
    ['document', 'handleSpecificEffectiveDate', '31.02.2026'],
    ['expense', 'handleDeadline', 'not a date'],
    ['expense', 'handleDeadline', '31.02.2026'],
    ['expense', 'handleTrancheDate', 'not a date'],
    ['expense', 'handleTrancheDate', '31.02.2026'],
    ['supply', 'handleDeadline', 'not a date'],
    ['supply', 'handleDeadline', '31.02.2026'],
    ['supply', 'handleTrancheDate', 'not a date'],
    ['supply', 'handleTrancheDate', '31.02.2026'],
]);

test('an unexpected send error while rejecting a past date is not swallowed as an invalid date', function (string $dialogName, string $method, string $field, Closure $failure) {
    $message = new Message;
    $message->text = '01.01.2000';
    $bot = Mockery::mock(Nutgram::class);
    $bot->shouldReceive('userId')->andReturn($this->owner->telegram_id);
    $bot->shouldReceive('isCallbackQuery')->andReturnFalse();
    $bot->shouldReceive('message')->andReturn($message);
    $error = $failure();
    $bot->shouldReceive('sendMessage')->once()->with(__('bot.date_past_error', [], 'ru'))->andThrow($error);
    $dialog = flowDialog($dialogName);

    expect(fn () => $dialog->$method($bot))
        ->toThrow($error::class, 'credential-token');
    expect($dialog->$field)->toBeNull()->and(ApprovalRequest::count())->toBe(0);
})->with([
    ['create_supply', 'handleDeadline', 'deadlineDate'],
    ['expense', 'handleDeadline', 'deadlineDate'],
    ['expense', 'handleTrancheDate', 'currentTrancheDate'],
    ['supply', 'handleDeadline', 'deadlineDate'],
    ['supply', 'handleTrancheDate', 'currentTrancheDate'],
])->with([
    'SDK runtime failure' => [fn () => new RuntimeException('credential-token')],
    'SDK argument failure' => [fn () => new InvalidArgumentException('credential-token')],
    'Telegram API error' => [fn () => new SergiX44\Nutgram\Telegram\Exceptions\TelegramException('credential-token', 401)],
]);
