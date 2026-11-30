<?php

use App\Models\ApprovalRequest;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/../Support/TelegramDialogHarness.php';
beforeEach(function () {
    seedRoles();
    Storage::fake('local');
    $this->owner = makeUserWithRole('requester');
    $this->signer = makeUserWithRole('approver', ['title' => 'Lead']);
    $this->director = makeUserWithRole('supplier');
    $this->project = makeProject();
    foreach ([$this->owner, $this->signer, $this->director] as $u) {
        $u->projects()->attach($this->project);
    }
});
it('saves expense and supply drafts even if Telegram cannot remove their confirmation keyboard', function (string $kind) {
    [$bot,$state] = flowBot($this->owner);
    $dialog = flowDialog($kind);
    $bot->shouldReceive('editMessageReplyMarkup')->once()->andThrow(new RuntimeException('Transport unavailable'));
    $dialog->projectId = $this->project->id;
    $dialog->items = [['name' => 'Item', 'quantity' => 1, 'price_per_unit' => 10, 'total_price' => 10, 'description' => '']];
    $dialog->deadlineDate = today()->addDay()->toDateString();
    if ($kind === 'expense') {
        $dialog->currency = 'USD';
        $dialog->transaction_type = 'cash';
        $dialog->supplier_name = 'Vendor';
        $dialog->approvers = [$this->signer->id];
        dialogInput($dialog, $bot, $state, 'handleAttachment', callback: 'attach:skip');
        dialogInput($dialog, $bot, $state, 'handleConfirm', callback: 'confirm:yes');
    } else {
        dialogInput($dialog, $bot, $state, 'handleSummaryAction', callback: 'confirm:yes');
    }
    expect(ApprovalRequest::count())->toBe(1)->and($dialog->ended)->toBeTrue();
})->with(['expense', 'create_supply']);
it('includes titled signers and cash payment labels in the expense wizard', function () {
    [$bot,$state] = flowBot($this->owner);
    $dialog = flowDialog('expense');
    $dialog->projectId = $this->project->id;
    $dialog->currency = 'USD';
    $dialog->transaction_type = 'cash';
    $dialog->supplier_name = 'Vendor';
    $dialog->items = [['name' => 'Item', 'quantity' => 1, 'price_per_unit' => 10, 'total_price' => 10]];
    dialogInput($dialog, $bot, $state, 'handleTransactionType', callback: 'tx:cash');
    dialogInput($dialog, $bot, $state, 'handlePrepayment', callback: 'prepay:no');
    expect($dialog->recordedStep)->toBe('handleApprover')->and(json_encode($state->messages))->toContain('Lead');
});
it('keeps converting a supply request after its confirmation keyboard becomes unavailable', function () {
    $request = ApprovalRequest::create(['name' => 'Supply', 'type' => 'supply', 'status' => 'pending_supply', 'applicant_id' => $this->owner->id, 'project_id' => $this->project->id]);
    $item = $request->items()->create(['name' => 'Item', 'quantity' => 1]);
    [$bot,$state] = flowBot($this->director);
    $bot->shouldReceive('editMessageReplyMarkup')->once()->andThrow(new RuntimeException('Transport unavailable'));
    $dialog = flowDialog('supply');
    $dialog->requestId = $request->id;
    $dialog->itemPrices = [$item->id => 10];
    $dialog->currency = 'USD';
    $dialog->transactionType = 'cash';
    $dialog->supplierName = 'Vendor';
    $dialog->approvers = [$this->signer->id];
    $dialog->revision = 1;
    $dialog->deadlineDate = today()->addDay()->toDateString();
    dialogInput($dialog, $bot, $state, 'handleApprover', callback: 'apr:done');
    expect($request->fresh()->type)->toBe('approval')->and($dialog->ended)->toBeTrue();
});
it('handles missing edited positions empty supplier text and titled conversion signers', function () {
    $request = ApprovalRequest::create(['name' => 'Supply', 'type' => 'supply', 'status' => 'pending_supply', 'applicant_id' => $this->owner->id, 'project_id' => $this->project->id]);
    $request->items()->create(['name' => 'Item', 'quantity' => 1]);
    [$bot,$state] = flowBot($this->director);
    $dialog = flowDialog('supply');
    $dialog->requestId = $request->id;
    $dialog->revision = 1;
    $dialog->editingItemId = 999;
    dialogInput($dialog, $bot, $state, 'handleNewQty', '2');
    dialogInput($dialog, $bot, $state, 'handleSupplier', '');
    dialogInput($dialog, $bot, $state, 'handleApprover', callback: 'apr:done');
    dialogInput($dialog, $bot, $state, 'handleApprover', callback: 'apr:'.$this->signer->id);
    expect($dialog->approvers)->toBe([$this->signer->id])->and(json_encode($state->messages))->toContain('Lead');
});
it('queues broadcasts even if their preview keyboard can no longer be removed', function () {
    \Illuminate\Support\Facades\Queue::fake();
    $admin = makeUserWithRole('admin');
    [$bot,$state] = flowBot($admin);
    $dialog = flowDialog('broadcast');
    dialogInput($dialog, $bot, $state, 'handleText', 'Notice');
    $bot->shouldReceive('editMessageReplyMarkup')->once()->andThrow(new RuntimeException('Transport unavailable'));
    dialogInput($dialog, $bot, $state, 'handleConfirmation', callback: 'broadcast:send:'.$dialog->broadcastId);
    expect(\App\Models\TelegramBroadcast::sole()->status)->toBe('queued')->and($dialog->ended)->toBeTrue();
});
it('displays the payable amount for PDF imports without an advance percentage', function () {
    $dialog = new class extends \App\Telegram\Conversations\CreateApprovalRequest
    {
        public function preview(array $data): string
        {
            return $this->pdfImportPreviewMessage($data, 'ru');
        }
    };
    $parsed = new \App\Services\PdfImport\ParsedPaymentRequest(null, null, null, 10.0, 10.0, 'USD', null, [], [], [], []);
    $message = $dialog->preview(['parsed' => $parsed, 'match' => ['project' => $this->project, 'supplier_party' => ['name' => 'Vendor']]]);
    expect($message)->toContain('К оплате:')->toContain('10');
});
