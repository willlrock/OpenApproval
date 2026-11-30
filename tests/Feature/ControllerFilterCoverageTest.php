<?php

use App\Models\ApprovalRequest;
use App\Models\User;

beforeEach(function () {
    seedRoles();
    $this->withoutVite();
    $this->admin = User::factory()->role('superadmin')->create();
    $this->owner = makeUserWithRole('requester');
    $this->signer = makeUserWithRole('approver');
    $this->project = makeProject('Filter project');
    $this->request = ApprovalRequest::create(['name' => 'Filtered expense', 'applicant_id' => $this->owner->id, 'project_id' => $this->project->id, 'type' => 'approval', 'status' => 'approved', 'currency' => 'USD', 'total_price' => 10, 'transaction_type' => 'bank']);
    $this->request->approvals()->create(['approver_id' => $this->signer->id, 'level' => 1, 'status' => 'approved', 'action_date' => now(), 'comment' => 'Verified']);
    $this->actingAs($this->admin);
});
test('administrative history respects date and decision filters', function () {
    $this->get(route('logs', ['status' => 'approved', 'date_from' => today()->toDateString(), 'date_to' => today()->toDateString()]))->assertOk()->assertInertia(fn ($page) => $page->has('logs.data', 1)->where('logs.data.0.comment', 'Verified'));
});
test('administrative request filters and deleted listing return only matching requests', function (bool $deleted) {
    if ($deleted) {
        $this->request->delete();
    }
    $this->get(route('requests', ['status' => 'approved', 'project_id' => $this->project->id, 'type' => 'approval', 'date_from' => today()->toDateString(), 'date_to' => today()->toDateString(), 'deleted' => $deleted]))->assertOk()->assertInertia(fn ($page) => $page->has('requests.data', 1));
})->with([true, false]);
test('financial queue combines project transaction and tranche filters', function () {
    $this->request->tranches()->create(['amount' => 10, 'status' => 'pending']);
    $this->get(route('finance.requests', ['transaction_type' => 'bank', 'project_id' => $this->project->id, 'tranche_status' => 'pending']))->assertOk();
});
test('supply queue applies each supply state and project boundary', function (string $status) {
    $this->request->update(['type' => 'supply', 'status' => $status === 'forwarded' ? 'pending_approval' : $status, 'supply_applicant_id' => $this->owner->id]);
    $this->get(route('supply.requests', ['status' => $status, 'project_id' => $this->project->id]))->assertOk();
})->with(['pending_supply', 'forwarded', 'approved', 'rejected', 'cancelled']);
test('supply supplier endpoints create reuse and find active supplier records', function () {
    $this->postJson(route('supply.suppliers.store'), ['name' => 'Supplier API', 'inn' => '123'])->assertOk();
    $this->postJson(route('supply.suppliers.store'), ['name' => 'Supplier API', 'inn' => '456'])->assertUnprocessable()->assertJsonValidationErrors('inn');
    expect(\App\Models\Supplier::sole()->inn)->toBe('123');
    $this->getJson(route('supply.suppliers.search', ['q' => 'Supplier']))->assertOk()->assertJsonCount(1, 'options');
});
test('empty item exports explain missing data rather than producing empty workbooks', function () {
    $this->get(route('requests.export-items', $this->request))->assertSessionHasErrors('error');
    $this->get(route('supply.requests.export-items', $this->request))->assertNotFound();
    $this->request->update(['type' => 'supply', 'status' => 'pending_supply']);
    $this->get(route('supply.requests.export-items', $this->request))->assertSessionHasErrors('error');
});

test('user administration filters records and preserves role hierarchy on create and update', function (bool $create) {
    $employee = User::factory()->role('requester')->create(['full_name' => 'Filtered Employee', 'is_active' => false]);
    $this->get(route('users', ['active' => '0', 'role' => 'requester', 'search' => 'Filtered Employee']))->assertOk()->assertInertia(fn ($page) => $page->has('users.data', 1));
    $this->actingAs(User::factory()->role('admin')->create());
    if ($create) {
        $this->post(route('users.store'), ['full_name' => 'Restricted admin', 'phone' => '+998900006611', 'role' => 'admin'])->assertSessionHasErrors('role');
    } else {
        $this->put(route('users.update', $employee), ['role' => 'admin'])->assertSessionHasErrors('role');
    }
    expect($employee->fresh()->role)->toBe('requester');
})->with([true, false]);
test('administrative user creation assigns selected projects and departments', function () {
    $department = \App\Models\Department::create(['name' => 'Operations', 'project_id' => $this->project->id]);
    $this->post(route('users.store'), ['full_name' => 'Assigned Employee', 'phone' => '+998900006612', 'role' => 'requester', 'project_ids' => [$this->project->id], 'department_ids' => [$department->id]])->assertSessionHasNoErrors();
    $user = User::where('phone_normalized', '998900006612')->sole();
    expect($user->projects()->sole()->id)->toBe($this->project->id)->and($user->departments()->sole()->id)->toBe($department->id);
});
test('registration approval and rejection remain saved when Telegram delivery fails', function (bool $approve) {
    $employee = User::factory()->role('requester')->create(['account_status' => 'pending', 'telegram_id' => 987654]);
    $department = \App\Models\Department::create(['name' => 'Operations', 'project_id' => $this->project->id]);
    $this->mock(\SergiX44\Nutgram\Nutgram::class)->shouldReceive('sendMessage')->andThrow(new RuntimeException('Transport unavailable'));
    if ($approve) {
        $this->post(route('registrations.approve', $employee), ['role_id' => $employee->role_id, 'project_ids' => [$this->project->id], 'department_ids' => [$department->id]])->assertSessionHasNoErrors();
    } else {
        $this->post(route('registrations.reject', $employee), ['reason' => 'phone'])->assertSessionHasNoErrors();
    }
    expect($employee->fresh()->account_status)->toBe($approve ? 'approved' : 'rejected');
})->with([true, false]);
test('registration search respects explicit status and ordinary admin cannot assign administrative roles', function () {
    $employee = User::factory()->role('requester')->create(['account_status' => 'pending', 'full_name' => 'Pending Filter']);
    $department = \App\Models\Department::create(['name' => 'Operations', 'project_id' => $this->project->id]);
    $this->get(route('registrations', ['status' => 'pending', 'search' => 'Pending Filter']))->assertOk()->assertInertia(fn ($page) => $page->has('users.data', 1));
    $this->actingAs(User::factory()->role('admin')->create());
    $this->post(route('registrations.approve', $employee), ['role_id' => \App\Models\Role::where('name', 'admin')->value('id'), 'project_ids' => [$this->project->id], 'department_ids' => [$department->id]])->assertSessionHasErrors('role_id');
});
test('request attachment downloads use participation permissions and private storage', function () {
    \Illuminate\Support\Facades\Storage::fake('local');
    \Illuminate\Support\Facades\Storage::disk('local')->put('attachments/owned.pdf', 'private attachment');
    $file = $this->request->attachments()->create(['file_type' => 'pdf', 'file_path' => 'attachments/owned.pdf', 'original_name' => 'owned.pdf']);
    $this->actingAs($this->owner)->get(route('requests.attachment', [$this->request->id, $file->id]))->assertOk()->assertStreamedContent('private attachment');
});
test('management draft creation and template downloads are available to approved actors', function () {
    $this->actingAs($this->owner)->get(route('management-drafts.create'))->assertOk();
    $this->post(route('management-drafts.store'))->assertRedirect();
    expect(\App\Models\RequestDraft::where('user_id', $this->owner->id)->sole()->payload['type'])->toBe('management_document');
    $this->get(route('management-drafts.template', 'order'))->assertOk();
    $this->get(route('management-drafts.template', 'unknown'))->assertNotFound();
});

test('request filters support stuck approvals and personal status type and text search', function () {
    $this->actingAs($this->owner)->get(route('my-requests', ['status' => 'approved', 'type' => 'approval', 'search' => 'Filtered']))->assertOk()->assertInertia(fn ($page) => $page->has('requests.data', 1));
    $this->actingAs($this->admin)->get(route('requests', ['attention' => 'stuck-approval']))->assertOk();
});
test('deleting an approved request explains why history must be retained', function () {
    $this->actingAs($this->owner)->delete(route('requests.delete', $this->request->id))->assertSessionHasErrors('error');
    expect($this->request->fresh()->deleted_at)->toBeNull();
});
test('web deletion informs the current approver and tolerates Telegram errors', function (bool $failure) {
    $this->request->update(['status' => 'pending_approval', 'expected_approval_level' => 1]);
    $this->request->approvals()->update(['status' => 'pending']);
    $mock = $this->mock(\SergiX44\Nutgram\Nutgram::class)->shouldReceive('sendMessage')->once();
    if ($failure) {
        $mock->andThrow(new RuntimeException('Transport unavailable'));
    } else {
        $mock->andReturn(new \SergiX44\Nutgram\Telegram\Types\Message\Message);
    }
    $this->actingAs($this->owner)->delete(route('requests.delete', $this->request->id))->assertRedirect(route('my-requests'));
    expect($this->request->fresh()->deleted_at)->not->toBeNull();
})->with([true, false]);
test('web rejection preserves forbidden status from workflow permission checks', function () {
    $this->mock(\App\Services\ApprovalWorkflow::class)->shouldReceive('reject')->once()->andThrow(new \Symfony\Component\HttpKernel\Exception\HttpException(403, 'Access revoked'));
    $this->post(route('requests.reject', $this->request->id), ['reason' => 'Denied'])->assertForbidden();
});
test('supply quantity editing and item exports use the same request scope', function () {
    $this->request->update(['type' => 'supply', 'status' => 'pending_supply']);
    $this->signer->projects()->attach($this->request->project_id);
    $item = $this->request->items()->create(['name' => 'Item', 'quantity' => 1]);
    $this->put(route('supply.items.update', [$this->request->id, $item->id]), ['quantity' => 2, 'revision' => 1])->assertSessionHasNoErrors();
    expect($item->fresh()->quantity)->toBe(2.0);
    $this->get(route('supply.requests.export-items', $this->request->id))->assertDownload();
});
test('a supplier linked to historical requests cannot be deleted', function () {
    $supplier = \App\Models\Supplier::create(['name' => 'Historical vendor']);
    $this->request->update(['supplier_id' => $supplier->id]);
    $this->delete(route('suppliers.destroy', $supplier))->assertSessionHasErrors('error');
    expect($supplier->fresh())->not->toBeNull();
});
test('request detail offers the protected payment proof link', function () {
    $tranche = $this->request->tranches()->create(['amount' => 10, 'status' => 'paid', 'payment_proof' => 'payment_proofs/receipt.pdf']);
    $this->get(route('requests.detail', $this->request->id))->assertOk()->assertInertia(fn ($page) => $page->where('request.tranches.0.payment_proof_url', route('requests.proof', [$this->request->id, $tranche->id])));
});
test('supply cancellation endpoint commits a reason and redirects to the queue', function () {
    $this->request->update(['type' => 'supply', 'status' => 'pending_supply']);
    $this->post(route('supply.requests.cancel', $this->request->id), ['revision' => 1, 'reason' => 'No longer required'])->assertRedirect(route('supply.requests'));
    expect($this->request->fresh()->status)->toBe('cancelled');
});
