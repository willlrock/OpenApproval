<?php

use App\Models\ApprovalRequest;
use App\Models\RequestApproval;
use App\Models\User;
use App\Services\DeadlineNotifier;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    seedRoles();
    $this->owner = makeUserWithRole('requester');
    $this->signer = makeUserWithRole('approver');
    $this->project = makeProject();
    $this->signer->projects()->attach($this->project);
});

it('skips a tranche when its parent changes after deadline selection', function (bool $overdue) {
    $request = ApprovalRequest::create(['name' => 'Concurrent parent update', 'type' => 'approval', 'status' => 'approved', 'applicant_id' => $this->owner->id, 'project_id' => $this->project->id]);
    $request->tranches()->create(['amount' => 10, 'status' => 'pending', 'due_date' => today()->addDays($overdue ? -1 : 1)]);
    ApprovalRequest::retrieved(fn ($model) => $model->status = 'cancelled');
    $notifier = Mockery::mock(DeadlineNotifier::class);
    $notifier->shouldNotReceive('sendToRoles', 'send');
    $job = $overdue ? new \App\Jobs\Deadline\NotifyOverdueRequestsJob : new \App\Jobs\Deadline\NotifyPaymentDeadlinesJob;
    $job->handle($notifier);
    expect($request->fresh()->tranches()->sole()->status)->toBe('pending');
})->with([true, false]);
it('skips a selected approval when its parent is deleted before eager loading', function () {
    $request = ApprovalRequest::create(['name' => 'Deleted approver', 'type' => 'approval', 'status' => 'pending_approval', 'expected_approval_level' => 1, 'applicant_id' => $this->owner->id, 'project_id' => $this->project->id]);
    $approval = $request->approvals()->create(['approver_id' => $this->signer->id, 'level' => 1, 'status' => 'pending', 'notified_at' => now()->subDays(5)]);
    $id = $this->signer->id;
    DB::table('request_approvals')->where('approval_request_id', $request->id)->update(['created_at' => now()->subDays(5)]);
    RequestApproval::retrieved(fn () => DB::table('approval_requests')->where('id', $request->id)->update(['deleted_at' => now()]));
    $notifier = Mockery::mock(DeadlineNotifier::class);
    $notifier->shouldNotReceive('sendToRoles', 'send');
    (new \App\Jobs\Deadline\NotifyStuckApprovalsJob)->handle($notifier);
    expect($request->fresh()->deleted_at)->not->toBeNull();
});
it('does not remind a selected approver after project access is revoked', function () {
    $request = ApprovalRequest::create(['name' => 'Revoked approver', 'type' => 'approval', 'status' => 'pending_approval', 'expected_approval_level' => 1, 'applicant_id' => $this->owner->id, 'project_id' => $this->project->id]);
    $request->approvals()->create(['approver_id' => $this->signer->id, 'level' => 1, 'status' => 'pending', 'notified_at' => now()->subDays(5)]);
    $id = $this->signer->id;
    DB::table('request_approvals')->where('approval_request_id', $request->id)->update(['created_at' => now()->subDays(5)]);
    User::retrieved(function ($user) use ($id) {
        if ($user->id === $id) {
            DB::table('project_user')->where('user_id', $id)->delete();
        }
    });
    $notifier = Mockery::mock(DeadlineNotifier::class);
    $notifier->shouldReceive('sendToRoles')->andReturn(0);
    $notifier->shouldNotReceive('send');
    (new \App\Jobs\Deadline\NotifyStuckApprovalsJob)->handle($notifier);
    expect(DB::table('project_user')->where('user_id', $id)->count())->toBe(0);
});
