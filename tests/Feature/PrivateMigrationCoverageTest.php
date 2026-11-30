<?php

use App\Models\ApprovalRequest;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    seedRoles();
    Storage::fake('public');
    Storage::fake('local');
});
test('private file migration freezes legacy signatures for applicants and completed approvals', function () {
    $owner = makeUserWithRole('requester', ['signature_path' => 'signatures/owner.png']);
    $signer = makeUserWithRole('approver', ['signature_path' => 'signatures/signer.png']);
    $project = makeProject();
    foreach ([$owner, $signer] as $u) {
        Storage::disk('public')->put($u->signature_path, 'legacy-signature');
    }
    $request = ApprovalRequest::create(['name' => 'Legacy request', 'type' => 'approval', 'applicant_id' => $owner->id, 'project_id' => $project->id, 'status' => 'approved']);
    $approval = $request->approvals()->create(['approver_id' => $signer->id, 'level' => 1, 'status' => 'approved']);
    $this->artisan('requests:privatize-files')->assertSuccessful();
    expect($request->fresh()->applicant_signature_snapshot_path)->not->toBeNull()->and($approval->fresh()->signature_snapshot_path)->not->toBeNull()->and(Storage::disk('public')->allFiles())->toBeEmpty();
});
test('private migration fails without removing originals when storage cannot confirm a valid private copy', function (string $failure) {
    Storage::disk('public')->put('attachments/proof.pdf', 'original');
    $disk = Mockery::mock(Storage::disk('local'))->makePartial();
    if ($failure === 'write') {
        $disk->shouldReceive('put')->once()->andReturn(false);
    }
    if ($failure === 'corrupt') {
        $disk->shouldReceive('get')->once()->andReturn('corrupted copy');
    }
    if ($failure === 'delete') {
        $public = Mockery::mock(Storage::disk('public'))->makePartial();
        $public->shouldReceive('delete')->once()->andReturn(false);
        Storage::set('public', $public);
    }
    Storage::set('local', $disk);
    $this->artisan('requests:privatize-files')->assertFailed();
    expect(Storage::disk('public')->get('attachments/proof.pdf'))->toBe('original');
})->with(['write', 'corrupt', 'delete']);
