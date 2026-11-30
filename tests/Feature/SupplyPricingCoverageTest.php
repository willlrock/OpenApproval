<?php

use App\Models\ApprovalRequest;
use App\Models\Supplier;

require_once __DIR__.'/../Support/TelegramDialogHarness.php';
beforeEach(function () {
    seedRoles();
    $this->project = makeProject();
    $this->owner = makeUserWithRole('requester');
    $this->director = makeUserWithRole('supplier');
    $this->signer = makeUserWithRole('approver');
    foreach ([$this->owner, $this->director, $this->signer] as $actor) {
        $actor->projects()->attach($this->project);
    }$this->request = ApprovalRequest::create(['name' => 'Unpriced supply', 'type' => 'supply', 'applicant_id' => $this->owner->id, 'project_id' => $this->project->id, 'status' => 'pending_supply']);
    $this->item = $this->request->items()->create(['name' => 'Material', 'description' => 'Specified materials', 'quantity' => 2]);
});
test('supply pricing creates a full prepayment schedule and handles inconsistent totals', function (bool $mismatch) {
    Supplier::create(['name' => 'Matched vendor']);
    [$bot,$state] = flowBot($this->director);
    $dialog = flowDialog('supply');
    $dialog->start($bot, $this->request->id);
    dialogInput($dialog, $bot, $state, 'handleEditChoice', callback: 'edit_qty:done');
    dialogInput($dialog, $bot, $state, 'handleItemPrice', '5');
    dialogInput($dialog, $bot, $state, 'handleCurrency', callback: 'cur:USD');
    dialogInput($dialog, $bot, $state, 'handleSupplier', 'Matched');
    dialogInput($dialog, $bot, $state, 'handleSupplier', callback: 'sup:'.Supplier::sole()->id);
    dialogInput($dialog, $bot, $state, 'handleDeadline', today()->addDay()->format('d.m.Y'));
    dialogInput($dialog, $bot, $state, 'handleSupplyDeadline', today()->addDays(3)->format('d.m.Y'));
    dialogInput($dialog, $bot, $state, 'handleFactualDelivery', today()->format('d.m.Y'));
    dialogInput($dialog, $bot, $state, 'handleTransactionType', callback: 'tx:cash');
    dialogInput($dialog, $bot, $state, 'handlePrepayment', callback: 'prepay:yes');
    dialogInput($dialog, $bot, $state, 'handleTranchesCount', '2');
    foreach (['50%', $mismatch ? '1' : '5'] as $amount) {
        dialogInput($dialog, $bot, $state, 'handleTrancheAmount', $amount);
        dialogInput($dialog, $bot, $state, 'handleTrancheDate', today()->addDay()->format('d.m.Y'));
        dialogInput($dialog, $bot, $state, 'handleTrancheComment', 'Agreed');
    }
    if ($mismatch) {
        expect($dialog->tranches)->toHaveCount(1)->and($this->request->fresh()->type)->toBe('supply');

        return;
    }
    dialogInput($dialog, $bot, $state, 'handleApprover', callback: 'apr:'.$this->signer->id);
    dialogInput($dialog, $bot, $state, 'handleApprover', callback: 'apr:done');
    expect($dialog->ended)->toBeTrue()->and($this->request->fresh()->type)->toBe('approval')->and($this->request->tranches()->count())->toBe(2);
})->with([true, false]);
test('pricing wizard cancellation retains all original amounts', function (string $method) {
    [$bot,$state] = flowBot($this->director);
    $dialog = flowDialog('supply');
    $dialog->start($bot, $this->request->id);
    dialogInput($dialog, $bot, $state, $method, '/cancel');
    expect($dialog->ended)->toBeTrue()->and($this->request->fresh()->type)->toBe('supply')->and($this->item->fresh()->price_per_unit)->toBeNull();
})->with(['handleEditChoice', 'handleNewQty', 'handleItemPrice', 'handleCurrency', 'handleSupplier', 'handleDeadline', 'handleSupplyDeadline', 'handleFactualDelivery', 'handleTransactionType', 'handlePrepayment', 'handleTranchesCount', 'handleTrancheAmount', 'handleTrancheDate', 'handleTrancheComment', 'handleApprover']);
test('pricing rejects malformed amounts percentages counts and dates', function (string $method, string $value) {
    [$bot,$state] = flowBot($this->director);
    $dialog = flowDialog('supply');
    $dialog->start($bot, $this->request->id);
    $dialog->recordedStep = null;
    dialogInput($dialog, $bot, $state, $method, $value);
    expect($dialog->recordedStep)->toBeNull()->and($dialog->tranches)->toBeEmpty()->and($this->request->fresh()->type)->toBe('supply');
})->with([['handleNewQty', 'bad'], ['handleItemPrice', 'bad'], ['handleTranchesCount', 'bad'], ['handleTranchesCount', '1'], ['handleTrancheAmount', 'bad'], ['handleTrancheAmount', '0%'], ['handleTrancheAmount', '101%'], ['handleTrancheDate', 'bad'], ['handleTrancheDate', '01.01.2000'], ['handleDeadline', '01.01.2000'], ['handleFactualDelivery', today()->addDay()->format('d.m.Y')], ['handleTrancheComment', '']]);

test('supply signer selection rejects foreign project participants and duplicate taps', function (bool $foreign) {
    [$bot,$state] = flowBot($this->director);
    $dialog = flowDialog('supply');
    $dialog->start($bot, $this->request->id);
    $signer = $foreign ? makeUserWithRole('approver') : $this->signer;
    dialogInput($dialog, $bot, $state, 'handleApprover', callback: 'apr:'.$signer->id);
    $dialog->handleApprover($bot);
    expect($dialog->approvers)->toBe($foreign ? [] : [$signer->id])->and($this->request->fresh()->type)->toBe('supply');
})->with([true, false]);

test('supply pricing handles stale requests missing positions and absent approvers', function (string $case) {
    [$bot,$state] = flowBot($this->director);
    $dialog = flowDialog('supply');
    if ($case === 'missing') {
        $dialog->start($bot, 999999);
        expect($dialog->ended)->toBeTrue();

        return;
    }
    $dialog->start($bot, $this->request->id);
    if ($case === 'item') {
        dialogInput($dialog, $bot, $state, 'handleEditChoice', callback: 'edit_qty:999999');
        expect($dialog->editingItemId)->toBeNull();

        return;
    }
    $this->signer->projects()->detach();
    dialogInput($dialog, $bot, $state, 'handleApprover', callback: 'apr:done');
    expect($dialog->ended)->toBeTrue()->and($dialog->approvers)->toBeEmpty();
})->with(['missing', 'item', 'approvers']);

test('pricing callbacks ignore cancellation and unrelated events without changing prices', function (string $method, string $callback) {
    [$bot,$state] = flowBot($this->director);
    $dialog = flowDialog('supply');
    $dialog->start($bot, $this->request->id);
    $dialog->recordedStep = null;
    dialogInput($dialog, $bot, $state, $method, callback: $callback);
    expect($dialog->recordedStep)->toBeNull()->and($this->item->fresh()->price_per_unit)->toBeNull();
})->with([['handleEditChoice', 'global:cancel'], ['handleCurrency', 'global:cancel'], ['handleCurrency', 'unrelated'], ['handleSupplier', 'unrelated'], ['handleTransactionType', 'global:cancel'], ['handleTransactionType', 'unrelated'], ['handlePrepayment', 'global:cancel'], ['handleApprover', 'global:cancel'], ['handleApprover', 'unrelated']]);
test('pricing button steps keep their place when receiving plain text', function (string $method) {
    [$bot,$state] = flowBot($this->director);
    $dialog = flowDialog('supply');
    $dialog->start($bot, $this->request->id);
    $dialog->recordedStep = null;
    dialogInput($dialog, $bot, $state, $method, 'Unexpected text');
    expect($dialog->recordedStep)->toBeNull()->and($state->messages)->not->toBeEmpty();
})->with(['handleEditChoice', 'handleCurrency', 'handleTransactionType', 'handlePrepayment', 'handleApprover']);
