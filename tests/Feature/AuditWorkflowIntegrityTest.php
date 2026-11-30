<?php

use App\Models\ApprovalRequest;
use App\Models\Role;
use App\Models\Supplier;
use App\Services\ApprovalRequestCreation;
use App\Services\ApprovalWorkflow;
use App\Services\SupplyWorkflow;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    seedRoles();
    $this->withoutVite();
    $this->project = makeProject();
    $this->author = makeUserWithRole('requester');
    $this->signer = makeUserWithRole('approver');
    $this->finalSigner = makeUserWithRole('approver');
    foreach ([$this->author, $this->signer, $this->finalSigner] as $user) {
        $user->projects()->attach($this->project);
    }
    $this->request = ApprovalRequest::create([
        'type' => 'approval', 'status' => 'pending_approval', 'project_id' => $this->project->id,
        'applicant_id' => $this->author->id, 'name' => 'Audit request',
        'currency' => 'UZS', 'total_price' => 10, 'transaction_type' => 'bank',
    ]);
    $this->request->approvals()->create(['approver_id' => $this->signer->id, 'level' => 1, 'status' => 'pending']);
});

test('creation handles sparse positions and routes and uses the selected supplier as a pair', function () {
    $supplier = Supplier::create(['name' => 'Catalog supplier']);
    $request = app(ApprovalRequestCreation::class)->create($this->author, [
        'type' => 'approval', 'project_id' => $this->project->id, 'currency' => 'UZS', 'transaction_type' => 'bank',
        'supplier_id' => $supplier->id, 'supplier_name' => 'Other supplier', 'supplier_inn' => '123456789',
        'items' => [3 => ['name' => 'First item', 'quantity' => 1, 'price_per_unit' => 10]],
        'approvers' => [2 => $this->signer->id, 5 => $this->finalSigner->id],
    ], notify: false);

    expect($request->name)->toBe('First item')
        ->and($request->supplier_name)->toBe($supplier->name)
        ->and($request->supplier_inn)->toBeNull()
        ->and($request->approvals()->orderBy('level')->pluck('level')->all())->toBe([1, 2]);
});

test('approval advances across a legacy gap and waits for the remaining decision', function () {
    $this->artisan('requests:audit-approval-routes')->expectsOutput('Open routes requiring review: 0')->assertSuccessful();
    $this->request->approvals()->create(['approver_id' => $this->finalSigner->id, 'level' => 3, 'status' => 'pending']);
    $this->artisan('requests:audit-approval-routes')
        ->expectsOutput('#'.$this->request->id.': pending_approval, current=1, levels=1,3')
        ->expectsOutput('Open routes requiring review: 1')->assertFailed();

    $workflow = app(ApprovalWorkflow::class);
    [$pending, $next] = $workflow->approve($this->request->id, $this->signer, null);
    expect($pending->status)->toBe('pending_approval')
        ->and($pending->expected_approval_level)->toBe(3)
        ->and($next->approver_id)->toBe($this->finalSigner->id)
        ->and($pending->tranches()->exists())->toBeFalse();

    [$approved, $next] = $workflow->approve($this->request->id, $this->finalSigner, null);
    expect($next)->toBeNull()->and($approved->status)->toBe('approved');
});

test('approval rolls back if a prior decision is still unfinished', function () {
    $this->request->update(['expected_approval_level' => 2]);
    $decision = $this->request->approvals()->create(['approver_id' => $this->finalSigner->id, 'level' => 2, 'status' => 'pending']);

    expect(fn () => app(ApprovalWorkflow::class)->approve($this->request->id, $this->finalSigner, null))
        ->toThrow(ValidationException::class);
    expect($decision->fresh()->status)->toBe('pending')
        ->and($this->request->fresh()->status)->toBe('pending_approval');
});

test('supply reapproval remains in the filtered queue and conversion compacts the route', function () {
    $director = makeUserWithRole('supplier');
    $director->projects()->attach($this->project);
    $this->request->update(['type' => 'supply', 'status' => 'pending_supply', 'total_price' => null]);
    $this->request->approvals()->update(['status' => 'approved', 'action_date' => now()]);
    $initial = $this->request->replicate(['status']);
    $initial->status = 'pending_approval';
    $initial->save();
    $item = $this->request->items()->create(['name' => 'Item', 'quantity' => 1]);
    $workflow = app(SupplyWorkflow::class);

    $workflow->updateQuantity($this->request->id, $item->id, $director, ['quantity' => 2, 'revision' => 1]);
    $this->actingAs($director)->get(route('supply.requests', ['status' => 'pending_approval']))
        ->assertInertia(fn ($page) => $page->where('requests.total', 1)->where('requests.data.0.id', $this->request->id));

    app(ApprovalWorkflow::class)->approve($this->request->id, $this->signer, null, revision: 2);
    $converted = $workflow->convert($this->request->id, $director, [
        'revision' => 2, 'currency' => 'UZS', 'transaction_type' => 'bank', 'supplier_name' => 'Supplier',
        'items' => [['id' => $item->id, 'quantity' => 2, 'price_per_unit' => 10]],
        'approvers' => [1 => $this->signer->id, 4 => $this->finalSigner->id],
    ]);
    expect($converted->approvals()->orderBy('level')->pluck('level')->all())->toBe([1, 2]);
});

test('restoring an open request with an inactive author cancels it without approval notifications', function (bool $converted) {
    $admin = makeUserWithRole('superadmin');
    if ($converted) {
        $this->request->update(['supply_applicant_id' => $this->author->id, 'applicant_id' => makeUserWithRole('supplier')->id]);
    }
    $this->request->delete();
    $this->author->update(['is_active' => false]);

    $this->actingAs($admin)->post(route('requests.restore', $this->request->id))->assertSessionHasNoErrors();

    expect($this->request->fresh()->status)->toBe('cancelled')
        ->and($this->request->fresh()->revision)->toBe(2)
        ->and(DB::table('request_creation_notifications')->where('approval_request_id', $this->request->id)->exists())->toBeFalse();
    $this->assertDatabaseHas('request_audit_events', ['approval_request_id' => $this->request->id, 'event' => 'request_auto_cancelled']);
})->with([false, true]);

test('registration approval rejects an inactive account before credentials or notifications', function () {
    $admin = makeUserWithRole('superadmin');
    $applicant = makeUserWithRole('requester', ['account_status' => 'pending', 'is_active' => false]);
    $bot = fakeBot();
    $department = \App\Models\Department::create(['project_id' => $this->project->id, 'name' => 'Operations']);

    $this->actingAs($admin)->postJson(route('registrations.approve', $applicant->id), [
        'role_id' => Role::where('name', 'requester')->value('id'),
        'project_ids' => [$this->project->id], 'department_ids' => [$department->id],
        'registration_token' => $applicant->registration_token,
    ])->assertUnprocessable()->assertJsonValidationErrors('error');

    expect($applicant->fresh()->account_status)->toBe('pending')
        ->and($bot->messagesTo($applicant->telegram_id))->toBeEmpty();
});
