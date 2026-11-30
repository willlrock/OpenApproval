<?php

use App\Models\ApprovalRequest;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;

require_once __DIR__.'/../Support/TelegramDialogHarness.php';

function browsingAcknowledgementFailure(string $kind): Throwable
{
    $request = new Request('POST', 'https://api.telegram.org/botPRIVATE/answerCallbackQuery');

    return match ($kind) {
        'timeout' => new ConnectException('private transport data', $request, null, ['errno' => 28]),
        'reset' => new RequestException('private transport data', $request, null, null, ['errno' => 56]),
        'expired' => new TelegramException('Bad Request: query is too old and response timeout expired or query ID is invalid', 400),
    };
}

beforeEach(function () {
    seedRoles();
    $this->owner = makeUserWithRole('requester');
    $this->project = makeProject();
    $this->owner->projects()->attach($this->project);
    $this->request = ApprovalRequest::create([
        'applicant_id' => $this->owner->id, 'project_id' => $this->project->id,
        'name' => 'Visible request', 'type' => 'approval', 'status' => 'approved',
        'currency' => 'USD', 'total_price' => 10,
    ]);
    $this->foreign = ApprovalRequest::create([
        'applicant_id' => makeUserWithRole('requester')->id, 'project_id' => $this->project->id,
        'name' => 'Foreign private request', 'supplier_name' => 'Foreign private supplier',
        'type' => 'approval', 'status' => 'approved', 'currency' => 'USD', 'total_price' => 98765,
    ]);
});

test('Sentry period callback failure no longer prevents request listing', function () {
    [$bot, $state] = flowBot($this->owner);
    $bot->shouldReceive('answerCallbackQuery')->once()->andThrow(browsingAcknowledgementFailure('expired'));
    $dialog = flowDialog('requests');
    dialogInput($dialog, $bot, $state, 'handlePeriod', callback: 'period:all');

    expect($dialog->recordedStep)->toBe('handleDetail')
        ->and(collect($state->messages)->pluck('text')->implode('\n'))->toContain('Visible request')->not->toContain('Foreign private');
});

test('browsing acknowledgements do not block filters back navigation details and statistics', function (string $kind, string $method, string $data, ?string $next, string $failure) {
    [$bot, $state] = flowBot($this->owner);
    $bot->shouldReceive($kind === 'stats' ? 'sendRequest' : 'answerCallbackQuery')->once()->andThrow(browsingAcknowledgementFailure($failure));
    $dialog = flowDialog($kind);
    dialogInput($dialog, $bot, $state, $method, callback: str_replace('{own}', (string) $this->request->id, $data));

    expect($state->messages)->not->toBeEmpty()
        ->and(collect($state->messages)->pluck('text')->implode('\n'))->not->toContain('Foreign private', '98,765.00')
        ->and($dialog->recordedStep)->toBe($next)
        ->and($dialog->ended)->toBe($next === null)
        ->and($this->request->fresh()->status)->toBe('approved')
        ->and(ApprovalRequest::count())->toBe(2);
})->with([
    ['requests', 'handleFilter', 'filter:all', 'handlePeriod'],
    ['requests', 'handleFilter', 'filter:back_to_menu', 'handleFilter'],
    ['requests', 'handleFilter', 'filter:stats', 'handleFilter'],
    ['requests', 'handlePeriod', 'period:all', 'handleDetail'],
    ['requests', 'handlePeriod', 'period:back', 'handleFilter'],
    ['requests', 'handleDetail', 'detail:{own}', null],
    ['approvals', 'handleFilter', 'ma:active', 'handleFilter'],
    ['approvals', 'handleFilter', 'ma:back', 'handleFilter'],
    ['approvals', 'handleDetail', 'ma:back', 'handleFilter'],
    ['approvals', 'handleDetail', 'ma_detail:{own}', null],
    ['stats', 'handleChoice', 'stats:general', null],
])->with(['expired', 'timeout', 'reset']);

test('failed acknowledgements never reveal foreign request details', function (string $kind, string $method, string $data, string $failure) {
    [$bot, $state] = flowBot($this->owner);
    $bot->shouldReceive('answerCallbackQuery')->once()->andThrow(browsingAcknowledgementFailure($failure));
    $dialog = flowDialog($kind);
    dialogInput($dialog, $bot, $state, $method, callback: $data.$this->foreign->id);

    expect($dialog->ended)->toBeTrue()
        ->and(collect($state->messages)->pluck('text')->implode('\n'))->not->toContain('Foreign private', '98,765.00')
        ->and($this->foreign->fresh()->status)->toBe('approved');
})->with([
    ['requests', 'handleDetail', 'detail:'], ['approvals', 'handleDetail', 'ma_detail:'],
])->with(['expired', 'timeout', 'reset']);

test('failed acknowledgements never bypass a revoked account', function (string $kind, string $method, string $data, string $failure) {
    [$bot, $state] = flowBot($this->owner);
    $this->owner->update(['is_active' => false]);
    $bot->shouldReceive($kind === 'stats' ? 'sendRequest' : 'answerCallbackQuery')->once()->andThrow(browsingAcknowledgementFailure($failure));
    $dialog = flowDialog($kind);
    dialogInput($dialog, $bot, $state, $method, callback: $data);

    expect($dialog->ended)->toBeTrue()
        ->and(collect($state->messages)->pluck('text')->implode('\n'))->not->toContain('Visible request', 'Foreign private')
        ->and(ApprovalRequest::count())->toBe(2);
})->with([
    ['requests', 'handleFilter', 'filter:all'], ['requests', 'handlePeriod', 'period:all'],
    ['requests', 'handleDetail', 'detail:1'], ['approvals', 'handleFilter', 'ma:active'],
    ['approvals', 'handleDetail', 'ma_detail:1'], ['stats', 'handleChoice', 'stats:general'],
])->with(['expired', 'timeout', 'reset']);
