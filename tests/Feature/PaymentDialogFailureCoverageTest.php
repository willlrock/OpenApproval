<?php

use App\Models\ApprovalRequest;

require_once __DIR__.'/../Support/TelegramDialogHarness.php';
beforeEach(function () {
    seedRoles();
    $this->project = makeProject();
    $this->owner = makeUserWithRole('requester');
    $this->finance = makeUserWithRole('treasurer');
    $this->finance->projects()->attach($this->project);
    $this->request = ApprovalRequest::create(['name' => 'Payment', 'type' => 'approval', 'status' => 'approved', 'applicant_id' => $this->owner->id, 'project_id' => $this->project->id, 'currency' => 'USD', 'total_price' => 10, 'transaction_type' => 'bank']);
    $this->tranche = $this->request->tranches()->create(['amount' => 10, 'status' => 'pending']);
});
test('payment proof accepts photos and retains pending status on invalid schedules', function (bool $invalid) {
    if ($invalid) {
        $this->tranche->update(['amount' => 11]);
    }[$bot,$state] = flowBot($this->finance);
    $dialog = flowDialog('payment');
    $dialog->start($bot, $this->request->id);
    dialogInput($dialog, $bot, $state, 'handleChoice', callback: 'pay_tranche:'.$this->tranche->id);
    $state->callback = null;
    $photo = new \SergiX44\Nutgram\Telegram\Types\Media\PhotoSize;
    $photo->file_id = 'proof_photo';
    $state->photo = [$photo];
    $dialog->handleProof($bot);
    expect($this->tranche->fresh()->status)->toBe($invalid ? 'pending' : 'paid');
})->with([true, false]);

test('the finance bot opens the web cash workflow even from a legacy payment button', function () {
    $this->request->update(['transaction_type' => 'cash']);
    [$bot, $state] = flowBot($this->finance);
    $dialog = flowDialog('payment');
    $dialog->start($bot, $this->request->id);
    $url = route('finance.requests.detail', ['id' => $this->request->id]);
    expect(collect(end($state->messages)['reply_markup']->inline_keyboard)->flatten(1)->pluck('url'))->toContain($url);

    dialogInput($dialog, $bot, $state, 'handleChoice', callback: 'pay_tranche:'.$this->tranche->id);
    expect($dialog->recordedStep)->toBe('handleChoice')
        ->and(collect(end($state->messages)['reply_markup']->inline_keyboard)->flatten(1)->pluck('url'))->toContain($url)
        ->and($this->tranche->fresh()->status)->toBe('pending');
});

test('payment wizard handles missing requests and foreign tranche IDs', function (bool $missing) {
    [$bot,$state] = flowBot($this->finance);
    $dialog = flowDialog('payment');
    $dialog->start($bot, $missing ? 999999 : $this->request->id);
    if ($missing) {
        expect($dialog->ended)->toBeTrue();

        return;
    }
    dialogInput($dialog, $bot, $state, 'handleChoice', callback: 'pay_tranche:999999');
    expect($dialog->recordedStep)->toBe('handleChoice')->and($this->tranche->fresh()->status)->toBe('pending');
})->with([true, false]);
test('payment comments and rejection report workflow failure without recording state changes', function (string $method) {
    [$bot,$state] = flowBot($this->finance);
    $dialog = flowDialog('payment');
    $dialog->requestId = $this->request->id;
    $dialog->promisedDate = today()->addDay()->toDateString();
    $this->mock(\App\Services\TrancheWorkflow::class)->shouldReceive($method === 'handleCommitComment' ? 'promise' : 'rejectUnpaid')->once()->andThrow(new RuntimeException('Database unavailable'));
    dialogInput($dialog, $bot, $state, $method, 'Business reason');
    expect($this->tranche->fresh()->status)->toBe('pending')->and($state->messages)->not->toBeEmpty();
})->with(['handleCommitComment', 'handleRejectPaymentReason']);
test('payment input cancellation and empty proof do not mutate a tranche', function (string $method, string $text) {
    [$bot,$state] = flowBot($this->finance);
    $dialog = flowDialog('payment');
    $dialog->requestId = $this->request->id;
    dialogInput($dialog, $bot, $state, $method, $text);
    expect($this->tranche->fresh()->status)->toBe('pending');
})->with([['handleChoice', 'text'], ['handleProof', ''], ['handleProof', '/cancel'], ['handleCommitDate', '/cancel'], ['handleCommitComment', '/cancel'], ['handleCommitComment', ''], ['handleRejectPaymentReason', '/cancel'], ['handleRejectPaymentReason', '']]);
test('revoked payment access is checked before callbacks proofs promise dates and rejections', function (string $method, string $callback) {
    [$bot,$state] = flowBot($this->finance);
    $dialog = flowDialog('payment');
    $dialog->requestId = $this->request->id;
    $this->finance->update(['is_active' => false]);
    $state->document = new \SergiX44\Nutgram\Telegram\Types\Media\Document;
    $state->document->file_id = 'proof';
    dialogInput($dialog, $bot, $state, $method, 'Reason', $callback ?: null);
    expect($dialog->ended)->toBeTrue()->and($this->tranche->fresh()->status)->toBe('pending');
})->with([['start', ''], ['handleChoice', 'pay:commit'], ['handleProof', ''], ['handleCommitDate', ''], ['handleRejectPaymentReason', '']]);

test('back from payment routes to the finance conversation with its previous filter', function () {
    [$bot,$state] = flowBot($this->finance);
    $dialog = flowDialog('payment');
    $dialog->fromFilter = 'paid';
    $target = dialogRouteTarget($bot, \App\Telegram\Conversations\FinancePanel::class);
    dialogInput($dialog, $bot, $state, 'handleChoice', callback: 'pay:back');
    expect($target->started)->toBeTrue()->and($target->received)->toBe(['paid'])->and($dialog->ended)->toBeTrue();
});
test('finance manage action routes to a payment conversation with the selected request ID', function () {
    [$bot,$state] = flowBot($this->finance);
    $dialog = flowDialog('finance');
    $target = dialogRouteTarget($bot, \App\Telegram\Conversations\ManagePayment::class);
    dialogInput($dialog, $bot, $state, 'handleRequestChoice', callback: 'pay_manage:'.$this->request->id);
    expect($target->received)->toBe([$this->request->id, 'pending'])->and($dialog->ended)->toBeTrue();
});
test('main menu reply buttons exit an active creation dialog and dispatch the selected conversation', function (string $key, string $class, string $role) {
    [$bot,$state] = flowBot(makeUserWithRole($role));
    $dialog = flowDialog('create_supply');
    $target = dialogRouteTarget($bot, $class);
    dialogInput($dialog, $bot, $state, 'handleItemName', __($key, [], 'ru'));
    expect($dialog->ended)->toBeTrue()->and($target->started)->toBeTrue();
})->with([['bot.menu_expense', \App\Telegram\Conversations\CreateApprovalRequest::class, 'requester'], ['bot.menu_admin', \App\Telegram\Conversations\AdminPanel::class, 'superadmin'], ['bot.menu_management_document', \App\Telegram\Conversations\CreateManagementDocument::class, 'requester']]);

test('a requester cannot dispatch the administrative conversation using a forged menu label', function () {
    [$bot,$state] = flowBot($this->owner);
    $bot->shouldNotReceive('getContainer');
    $dialog = flowDialog('create_supply');
    dialogInput($dialog, $bot, $state, 'handleItemName', __('bot.menu_admin', [], 'ru'));
    expect($dialog->ended)->toBeFalse()->and($dialog->recordedStep)->toBe('handleItemDesc');
});
