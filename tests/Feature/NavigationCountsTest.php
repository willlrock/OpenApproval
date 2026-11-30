<?php

use App\Models\ApprovalRequest;
use App\Models\Role;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    seedRoles();
    $this->withoutVite();
    $this->signer = makeUserWithRole('approver');
    $this->owner = makeUserWithRole('requester');
    $this->project = makeProject('Navigation project');
    $this->signer->projects()->attach($this->project);
});

function navigationRequest(array $attributes = [], int $level = 1): ApprovalRequest
{
    $request = ApprovalRequest::create($attributes + [
        'name' => 'Current decision', 'type' => 'approval', 'status' => 'pending_approval',
        'applicant_id' => test()->owner->id, 'project_id' => test()->project->id,
        'expected_approval_level' => 1,
    ]);
    $request->approvals()->create(['approver_id' => test()->signer->id, 'level' => $level, 'status' => 'pending']);

    return $request;
}

test('menu overview and inbox count only decisions the user can take now', function () {
    $first = navigationRequest(['name' => 'First decision']);
    navigationRequest(['name' => 'Second decision']);
    navigationRequest(level: 2);
    navigationRequest(['status' => 'approval_paused']);
    navigationRequest(['status' => 'approved']);
    navigationRequest()->delete();
    navigationRequest(['project_id' => makeProject('Unassigned')->id]);
    navigationRequest(['applicant_id' => $this->signer->id]);
    navigationRequest(['supply_applicant_id' => $this->signer->id]);
    navigationRequest()->approvals()->update(['status' => 'approved']);

    $this->actingAs($this->signer)->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
        ->where('navigationCounts.approvals', 2)->where('navigationCounts.registrations', 0)
        ->where('myQueueCount', 2));
    $this->get(route('my-approvals'))->assertInertia(fn (Assert $page) => $page
        ->where('navigationCounts.approvals', 2)->where('active.total', 2));
    $this->get(route('my-approvals', ['search' => 'First']))->assertInertia(fn (Assert $page) => $page
        ->where('navigationCounts.approvals', 2)->where('active.total', 1)
        ->where('active.data.0.id', $first->id));
});

test('menu counts refresh even when inertia requests only other props', function () {
    $request = navigationRequest();
    $this->actingAs($this->signer);
    $headers = ['X-Inertia' => 'true', 'X-Inertia-Version' => app(\App\Http\Middleware\HandleInertiaRequests::class)->version(\Illuminate\Http\Request::create(route('dashboard'))), 'X-Inertia-Partial-Component' => 'Dashboard/Dashboard', 'X-Inertia-Partial-Data' => 'stats'];
    $this->get(route('dashboard'), $headers)->assertJsonPath('props.navigationCounts.approvals', 1);
    $request->update(['status' => 'approved']);
    $this->get(route('dashboard'), $headers)->assertJsonPath('props.navigationCounts.approvals', 0);
});

test('registration count is visible only to approved administrators', function (string $role, int $expected) {
    User::factory()->count(2)->create(['account_status' => 'pending']);
    User::factory()->create(['account_status' => 'new']);
    User::factory()->create(['account_status' => 'rejected']);
    $this->actingAs(makeUserWithRole($role))->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
        ->where('navigationCounts.registrations', $expected));
})->with([['superadmin', 2], ['admin', 2], ['approver', 0], ['requester', 0], ['supplier', 0], ['accountant', 0], ['treasurer', 0]]);

test('inactive accounts projects and ineligible roles have no actionable inbox', function (string $change) {
    navigationRequest();
    if ($change === 'project') {
        $this->project->update(['is_active' => false]);
    } elseif ($change === 'membership') {
        $this->signer->projects()->detach();
    } elseif ($change === 'account') {
        $this->signer->update(['is_active' => false]);
    } elseif ($change === 'pending') {
        $this->signer->update(['account_status' => 'pending']);
    } else {
        $this->signer->update(['role_id' => Role::where('name', 'requester')->value('id')]);
    }
    expect(ApprovalRequest::awaitingDecisionBy($this->signer->fresh())->count())->toBe(0);
})->with(['project', 'membership', 'account', 'pending', 'role']);

test('management decisions require the participants signature', function () {
    navigationRequest(['type' => 'management_document']);
    expect(ApprovalRequest::awaitingDecisionBy($this->signer)->count())->toBe(0);
    $this->signer->update(['signature_path' => 'signatures/signer.png']);
    expect(ApprovalRequest::awaitingDecisionBy($this->signer->fresh())->count())->toBe(1);
});

test('guests receive no workflow counts', function () {
    navigationRequest();
    User::factory()->create(['account_status' => 'pending']);
    $this->get(route('login'))->assertInertia(fn (Assert $page) => $page
        ->where('navigationCounts', ['approvals' => 0, 'registrations' => 0]));
});
