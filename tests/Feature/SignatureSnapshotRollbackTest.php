<?php

use App\Models\ApprovalRequest;
use App\Services\ApprovalRequestCreation;
use App\Services\ApprovalWorkflow;
use App\Services\ManagementDocumentCreation;
use App\Services\ManagementDocumentService;
use App\Services\RequestEffects;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

beforeEach(function () {
    seedRoles();
    fakeBot();
    Storage::fake('local');
    $this->owner = makeUserWithRole('requester');
    $this->first = makeUserWithRole('approver');
    $this->last = makeUserWithRole('approver');
    $this->project = makeProject('Snapshot rollback');
    foreach ([$this->owner, $this->first, $this->last] as $i => $user) {
        $user->projects()->attach($this->project);
        $path = "signatures/rollback-{$i}.png";
        Storage::disk('local')->put($path, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jWZkAAAAASUVORK5CYII='));
        $user->update(['signature_path' => $path]);
    }
});

function snapshotRollbackDocument(): ApprovalRequest
{
    Storage::disk('local')->put('snapshot-source.docx', 'Synthetic frozen source');
    Storage::disk('local')->put('snapshot-preview.pdf', '%PDF synthetic preview');

    return app(ManagementDocumentCreation::class)->createFrozen(test()->owner, [
        'title' => 'Snapshot rollback', 'project_id' => test()->project->id,
        'document_kind' => 'order', 'effective_date_mode' => 'approval_date',
        'approvers' => [test()->first->id, test()->last->id],
    ], 'snapshot-source.docx', 'snapshot-preview.pdf', (string) Str::uuid());
}

function snapshotRollbackFiles(): array
{
    $files = Storage::disk('local')->allFiles();
    sort($files);

    return $files;
}

test('failed final approval retries remove only new snapshots and preserve earlier signed decisions', function () {
    $request = snapshotRollbackDocument();
    app(ApprovalWorkflow::class)->approve($request->id, $this->first, 'Committed first decision');
    $before = snapshotRollbackFiles();
    $approvals = $request->approvals()->orderBy('level')->get()->toArray();
    $effects = DB::table('request_effects')->where('approval_request_id', $request->id)->get()->map(fn ($effect) => (array) $effect)->all();
    $this->partialMock(ManagementDocumentService::class)->shouldReceive('approve')->twice()
        ->andThrow(new RuntimeException('Approval persistence unavailable'));

    for ($attempt = 0; $attempt < 2; $attempt++) {
        expect(fn () => app(ApprovalWorkflow::class)->approve($request->id, $this->last, 'Retry'))
            ->toThrow(RuntimeException::class, 'Approval persistence unavailable');
        expect(snapshotRollbackFiles())->toBe($before)
            ->and($request->fresh()->status)->toBe('pending_approval')
            ->and($request->fresh()->expected_approval_level)->toBe(2)
            ->and($request->approvals()->orderBy('level')->get()->toArray())->toBe($approvals)
            ->and(DB::table('request_effects')->where('approval_request_id', $request->id)->get()->map(fn ($effect) => (array) $effect)->all())->toBe($effects);
    }
});

test('the last signer must explicitly justify a past effective date', function () {
    $request = snapshotRollbackDocument();
    $request->update(['effective_date_mode' => 'specific_date', 'effective_date' => today()->subDay()]);
    $workflow = app(ApprovalWorkflow::class);
    $workflow->approve($request->id, $this->first, null);
    expect(fn () => $workflow->approve($request->id, $this->last, 'An ordinary comment'))
        ->toThrow(\Illuminate\Validation\ValidationException::class);
    expect($request->fresh()->status)->toBe('pending_approval');
    $workflow->approve($request->id, $this->last, null, pastDateReason: 'Confirm prior effective date');
    expect($request->fresh()->status)->toBe('approved');
    $this->assertDatabaseHas('request_audit_events', ['approval_request_id' => $request->id,
        'actor_id' => $this->last->id, 'event' => 'past_effective_date_confirmed']);
});

test('ordinary approval effect failure cleans applicant and approver snapshots without touching profile files', function () {
    $this->owner->update(['signature_path' => null]);
    $request = app(ApprovalRequestCreation::class)->create($this->owner, [
        'type' => 'approval', 'project_id' => $this->project->id, 'currency' => 'USD',
        'transaction_type' => 'bank', 'supplier_name' => 'Synthetic vendor',
        'deadline_date' => today()->addDays(3)->toDateString(),
        'items' => [['name' => 'Item', 'quantity' => 1, 'price_per_unit' => 100]],
        'approvers' => [$this->first->id], 'tranches' => [],
    ], notify: false);
    $this->owner->update(['signature_path' => 'signatures/rollback-0.png']);
    $before = snapshotRollbackFiles();
    $this->mock(RequestEffects::class)->shouldReceive('record')->once()
        ->andThrow(new RuntimeException('Effect persistence unavailable'));

    expect(fn () => app(ApprovalWorkflow::class)->approve($request->id, $this->first, 'Decision'))
        ->toThrow(RuntimeException::class, 'Effect persistence unavailable');
    expect(snapshotRollbackFiles())->toBe($before)
        ->and($request->fresh()->applicant_signature_snapshot_path)->toBeNull()
        ->and($request->approvals()->sole()->signature_snapshot_path)->toBeNull()
        ->and($request->approvals()->sole()->status)->toBe('pending')
        ->and($request->fresh()->status)->toBe('pending_approval');
});

test('outer rollback removes a snapshot even after its inner transaction committed', function () {
    $request = snapshotRollbackDocument();
    $approval = $request->approvals()->orderBy('level')->first();
    $before = snapshotRollbackFiles();

    expect(fn () => DB::transaction(function () use ($approval) {
        DB::transaction(fn () => app(ManagementDocumentService::class)->captureSignature($approval));
        expect(Storage::disk('local')->exists($approval->fresh()->signature_snapshot_path))->toBeTrue();
        throw new RuntimeException('Outer rollback');
    }))->toThrow(RuntimeException::class, 'Outer rollback');

    expect(snapshotRollbackFiles())->toBe($before)
        ->and($approval->fresh()->signature_snapshot_path)->toBeNull();
});

test('failed file cleanup reports the private path and preserves the original rollback error', function () {
    $path = 'signatures/new-snapshot.png';
    $disk = Mockery::mock(\Illuminate\Filesystem\FilesystemAdapter::class);
    Storage::shouldReceive('disk')->with('local')->andReturn($disk);
    $disk->shouldReceive('delete')->with($path)->once()->andThrow(\League\Flysystem\UnableToDeleteFile::atLocation($path));
    \Illuminate\Support\Facades\Log::shouldReceive('warning')->once()->with('Rolled-back private file cleanup failed', ['path' => $path]);

    expect(fn () => DB::transaction(function () use ($path) {
        \App\Support\TransactionalPrivateFile::deleteOnRollback($path);
        throw new RuntimeException('Original database operation failed');
    }))->toThrow(RuntimeException::class, 'Original database operation failed');
});

test('savepoint rollback cleans its snapshot while a later successful snapshot survives commit', function () {
    $request = snapshotRollbackDocument();
    $approval = $request->approvals()->orderBy('level')->first();
    $before = snapshotRollbackFiles();

    DB::transaction(function () use ($approval, $before) {
        expect(fn () => DB::transaction(function () use ($approval) {
            app(ManagementDocumentService::class)->captureSignature($approval);
            throw new RuntimeException('Savepoint rollback');
        }))->toThrow(RuntimeException::class, 'Savepoint rollback');
        expect(snapshotRollbackFiles())->toBe($before);
        app(ManagementDocumentService::class)->captureSignature($approval->fresh());
    });

    $path = $approval->fresh()->signature_snapshot_path;
    expect(Storage::disk('local')->exists($path))->toBeTrue()
        ->and(Storage::disk('local')->get($path))->toBe(Storage::disk('local')->get($this->first->signature_path))
        ->and(count(snapshotRollbackFiles()))->toBe(count($before) + 1);
    // A later, unrelated rollback must not remove the committed snapshot.
    expect(fn () => DB::transaction(fn () => throw new RuntimeException('Unrelated rollback')))
        ->toThrow(RuntimeException::class, 'Unrelated rollback');
    expect(Storage::disk('local')->exists($path))->toBeTrue();
});
