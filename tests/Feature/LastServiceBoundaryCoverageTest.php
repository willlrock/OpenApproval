<?php

use App\Models\ApprovalRequest;
use App\Services\RequestCreationNotifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use SergiX44\Nutgram\Nutgram;

beforeEach(function () {
    seedRoles();
    Storage::fake('local');
    $this->owner = makeUserWithRole('requester');
    $this->signer = makeUserWithRole('approver');
    $this->project = makeProject();
    foreach ([$this->owner, $this->signer] as $u) {
        $u->projects()->attach($this->project);
    }$this->request = ApprovalRequest::create(['name' => 'Delivery generation', 'type' => 'approval', 'status' => 'pending_approval', 'expected_approval_level' => 1, 'applicant_id' => $this->owner->id, 'project_id' => $this->project->id]);
    $this->request->approvals()->create(['approver_id' => $this->signer->id, 'level' => 1, 'status' => 'pending']);
});
it('closes obsolete creation notifications and keeps revoked recipients out of delivery', function (bool $stale) {
    $service = app(RequestCreationNotifier::class);
    $service->schedule($this->request);
    if ($stale) {
        $this->request->update(['revision' => 2]);
    } else {
        $this->signer->update(['is_active' => false]);
    }$this->mock(Nutgram::class)->shouldNotReceive('sendMessage');
    $service->deliver($this->request->id);
    expect(DB::table('request_creation_notifications')->value('delivered_at') !== null)->toBe($stale);
})->with([true, false]);

it('settles creation notification work for an approver who only uses the website', function () {
    $this->signer->update(['telegram_id' => null]);
    $service = app(RequestCreationNotifier::class);
    $service->schedule($this->request);
    $this->mock(Nutgram::class)->shouldNotReceive('sendMessage');

    $service->deliver($this->request->id);

    expect(DB::table('request_creation_notifications')->value('delivered_at'))->not->toBeNull()
        ->and($this->request->approvals()->sole()->notified_at)->toBeNull();
});
it('keeps best effort attachment forwarding isolated from transport failure', function () {
    $this->request->attachments()->create(['file_type' => 'pdf', 'telegram_file_id' => 'external-file']);
    $this->mock(Nutgram::class)->shouldReceive('sendDocument')->once()->andThrow(new RuntimeException('Transport unavailable'));
    \Illuminate\Support\Facades\Log::shouldReceive('warning')->once()->with('telegram.request_attachment_failed', Mockery::type('array'));
    app(RequestCreationNotifier::class)->forwardAttachments($this->request, $this->signer);
    expect($this->request->fresh()->status)->toBe('pending_approval');
});
it('captures the author signature when a new financial request is created', function () {
    $this->owner->update(['signature_path' => 'signatures/owner.png']);
    $this->mock(\App\Services\ManagementDocumentService::class)->shouldReceive('captureApplicantSignature')->once();
    $created = app(\App\Services\ApprovalRequestCreation::class)->create($this->owner, ['type' => 'approval', 'project_id' => $this->project->id, 'currency' => 'USD', 'transaction_type' => 'cash', 'supplier_name' => 'Vendor', 'items' => [['name' => 'Item', 'quantity' => 1, 'price_per_unit' => 10]], 'approvers' => [$this->signer->id]]);
    expect($created->total_price)->toBe('10.00');
});
it('normalizes nonbreaking whitespace money in saved drafts before validation', function () {
    expect(fn () => app(\App\Services\ApprovalRequestCreation::class)->create($this->owner, ['type' => 'approval', 'items' => [['price_per_unit' => "\u{00A0}"]]]))->toThrow(\Illuminate\Validation\ValidationException::class);
});
it('rejects supply conversions with missing positions and inconsistent tranche totals', function (bool $positions) {
    $director = makeUserWithRole('supplier');
    $director->projects()->attach($this->project);
    $this->request->update(['type' => 'supply', 'status' => 'pending_supply']);
    $item = $this->request->items()->create(['name' => 'Item', 'quantity' => 1]);
    $input = ['revision' => 1, 'currency' => 'USD', 'transaction_type' => 'cash', 'supplier_name' => 'Vendor', 'approvers' => [$this->signer->id], 'deadline_from_supplier' => today()->addDay()->toDateString(), 'items' => [['id' => $positions ? $item->id + 100 : $item->id, 'quantity' => 1, 'price_per_unit' => 10]], 'tranches' => [['amount' => 9, 'due_date' => today()->addDay()->toDateString()]]];
    expect(fn () => app(\App\Services\SupplyWorkflow::class)->convert($this->request->id, $director, $input))->toThrow(\Illuminate\Validation\ValidationException::class);
    expect($this->request->fresh()->type)->toBe('supply');
})->with([true, false]);
it('maps failed payment status explicitly in finance exports', function () {
    $tranche = $this->request->tranches()->create(['amount' => 10, 'status' => 'failed']);
    $export = new \App\Exports\TranchesExport(makeUserWithRole('superadmin'));
    expect($export->map($tranche)[8])->toBe('Отклонён');
});
it('rejects supply totals that round to zero despite positive quantities and prices', function () {
    $director = makeUserWithRole('supplier');
    $director->projects()->attach($this->project);
    $this->request->update(['type' => 'supply', 'status' => 'pending_supply']);
    $item = $this->request->items()->create(['name' => 'Tiny fraction', 'quantity' => 0.001]);
    try {
        app(\App\Services\SupplyWorkflow::class)->convert($this->request->id, $director, ['revision' => 1, 'currency' => 'USD', 'transaction_type' => 'cash', 'supplier_name' => 'Vendor', 'approvers' => [$this->signer->id], 'items' => [['id' => $item->id, 'quantity' => 0.001, 'price_per_unit' => 0.01]]]);
        $this->fail('Zero total must not be accepted.');
    } catch (\Illuminate\Validation\ValidationException $error) {
        expect($error->errors())->toHaveKey('items');
    }expect($this->request->fresh()->type)->toBe('supply');
});
it('exports paid tranches with the completed status label', function () {
    $tranche = $this->request->tranches()->create(['amount' => 10, 'status' => 'paid']);
    expect((new \App\Exports\TranchesExport(makeUserWithRole('superadmin')))->map($tranche)[8])->toBe('Оплачен');
});
