<?php

use App\Models\ApprovalRequest;
use Illuminate\Support\Facades\DB;

it('shifts PostgreSQL timestamps without changing agreed calendar dates', function () {
    if (DB::connection()->getDriverName() !== 'pgsql') {
        $this->markTestSkipped('Real PostgreSQL timestamp/date semantics');
    }
    seedRoles();
    $user = makeUserWithRole('requester');
    $user->forceFill(['created_at' => '2026-10-10 12:00:00'])->save();
    $before = $user->fresh()->created_at->copy();
    $project = makeProject();
    $request = ApprovalRequest::create(['name' => 'Timestamp maintenance', 'type' => 'approval', 'status' => 'approved', 'project_id' => $project->id, 'applicant_id' => $user->id]);
    $tranche = $request->tranches()->create(['amount' => 10, 'status' => 'pending', 'due_date' => '2026-10-10']);
    $this->artisan('timezone:shift', ['--hours' => -5, '--force' => true])->assertSuccessful();
    expect($user->fresh()->created_at->format('Y-m-d H:i:s'))->toBe($before->subHours(5)->format('Y-m-d H:i:s'))->and($tranche->fresh()->due_date->format('Y-m-d'))->toBe('2026-10-10');
});
