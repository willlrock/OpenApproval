<?php

use App\Models\ApprovalRequest;
use App\Services\RequestEffects;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    seedRoles();
    $this->project = makeProject();
    $this->owner = makeUserWithRole('requester');
    $this->signer = makeUserWithRole('approver');
    $this->finance = makeUserWithRole('treasurer');
    $this->director = makeUserWithRole('supplier');
    foreach ([$this->owner, $this->signer, $this->finance, $this->director] as $actor) {
        $actor->projects()->attach($this->project);
    }$this->request = ApprovalRequest::create(['name' => 'Edge workflow', 'type' => 'approval', 'status' => 'approved', 'applicant_id' => $this->owner->id, 'project_id' => $this->project->id, 'total_price' => 10, 'currency' => 'USD', 'transaction_type' => 'cash', 'expected_approval_level' => 1]);
});
test('outbox rechecks completion after acquiring the delivery lock', function () {
    app(RequestEffects::class)->record($this->request, 'paid');
    $id = DB::table('request_effects')->value('id');
    $lock = Mockery::mock();
    $lock->shouldReceive('block')->once()->andReturnUsing(function ($timeout, $callback) use ($id) {
        DB::table('request_effects')->where('id', $id)->update(['completed_at' => now()]);
        $callback();
    });
    Cache::shouldReceive('lock')->once()->andReturn($lock);
    $bot = $this->mock(\SergiX44\Nutgram\Nutgram::class);
    $bot->shouldNotReceive('sendMessage', 'sendDocument');
    app(RequestEffects::class)->deliver($id);
    expect(DB::table('request_effects')->value('completed_at'))->not->toBeNull();
});
test('outbox discards a superseded paused route event', function () {
    app(RequestEffects::class)->record($this->request, 'route-paused');
    $id = DB::table('request_effects')->value('id');
    app(RequestEffects::class)->deliver($id);
    expect(DB::table('request_effects')->value('completed_at'))->not->toBeNull();
});
test('next approver notification failure retains a retryable delivery step', function () {
    $this->request->update(['status' => 'pending_approval']);
    $approval = $this->request->approvals()->create(['level' => 1, 'approver_id' => $this->signer->id, 'status' => 'pending']);
    app(RequestEffects::class)->record($this->request, 'approved:previous');
    $id = DB::table('request_effects')->value('id');
    $this->mock(\SergiX44\Nutgram\Nutgram::class)->shouldReceive('sendMessage')->andThrow(new RuntimeException('Transport unavailable'));
    expect(fn () => app(RequestEffects::class)->deliver($id))->toThrow(RuntimeException::class);
    expect(DB::table('request_effects')->value('completed_at'))->toBeNull()->and($approval->fresh()->notified_at)->toBeNull();
});
test('payment proof paths cannot be assigned without uploading the file', function () {
    $this->request->update(['transaction_type' => 'bank']);
    $tranche = $this->request->tranches()->create(['amount' => 10, 'status' => 'pending']);

    $this->actingAs($this->finance)->putJson(route('finance.tranches.update', [$this->request->id, $tranche->id]), [
        'operation' => 'payment',
        'state_token' => $tranche->stateToken(),
        'payment_proof' => 'payment_proofs/another-user.pdf',
    ])->assertUnprocessable()->assertJsonValidationErrors('payment_proof');

    $tranche->refresh();
    expect($tranche->status)->toBe('pending')->and($tranche->payment_proof)->toBeNull();
});
test('request creation rejects a zero grand total and whitespace-only monetary inputs', function (string $price) {
    $input = ['type' => 'approval', 'project_id' => $this->project->id, 'currency' => 'USD', 'transaction_type' => 'bank', 'supplier_name' => 'Vendor', 'items' => [['name' => 'Item', 'quantity' => 1, 'price_per_unit' => $price]], 'approvers' => [$this->signer->id]];
    expect(fn () => app(\App\Services\ApprovalRequestCreation::class)->create($this->owner, $input))->toThrow(ValidationException::class);
    expect(ApprovalRequest::count())->toBe(1);
})->with(['0', '   ']);
test('supply conversion rejects duplicate positions and a zero grand total', function (bool $duplicate) {
    $this->request->update(['type' => 'supply', 'status' => 'pending_supply']);
    $item = $this->request->items()->create(['name' => 'Item', 'quantity' => 1]);
    $rows = [['id' => $item->id, 'quantity' => 1, 'price_per_unit' => $duplicate ? 10 : 0]];
    if ($duplicate) {
        $rows[] = $rows[0];
    }
    $input = ['revision' => 1, 'currency' => 'USD', 'transaction_type' => 'cash', 'supplier_name' => 'Vendor', 'approvers' => [$this->signer->id], 'deadline_from_supplier' => today()->addDay()->toDateString(), 'items' => $rows];
    expect(fn () => app(\App\Services\SupplyWorkflow::class)->convert($this->request->id, $this->director, $input))->toThrow(ValidationException::class);
    expect($this->request->fresh()->type)->toBe('supply');
})->with([true, false]);
