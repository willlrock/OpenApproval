<?php

use App\Models\ApprovalRequest;
use App\Services\SignatureSnapshotRecovery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

beforeEach(function () {
    seedRoles();
    Storage::fake('local');
    $this->project = makeProject();
    $this->owner = makeUserWithRole('requester');
    $this->request = ApprovalRequest::create(['name' => 'Snapshot references', 'type' => 'approval', 'status' => 'pending_approval', 'project_id' => $this->project->id, 'applicant_id' => $this->owner->id]);
});

function recoverySnapshot(int $age = 90000, ?string $name = null): string
{
    $path = 'management_documents/signatures/request_'.test()->request->id.'/'.($name ?? 'level_1_'.Str::uuid().'.png');
    Storage::disk('local')->put($path, 'Synthetic signature');
    touch(Storage::disk('local')->path($path), now()->timestamp - $age);

    return $path;
}

test('preview is read only and explicit apply removes only mature generated orphans', function () {
    $old = recoverySnapshot();
    $fresh = recoverySnapshot(10);
    $future = recoverySnapshot(-86400);
    $unknown = recoverySnapshot(90000, 'manually-imported.png');
    $before = Storage::disk('local')->allFiles();
    $rows = DB::table('approval_requests')->get()->toJson();
    $service = app(SignatureSnapshotRecovery::class);
    expect($service->run())->toBe(['candidates' => [$old], 'deleted' => 0, 'preserved' => 0, 'skipped' => 3])
        ->and(Storage::disk('local')->allFiles())->toBe($before);
    expect($service->run(true)['deleted'])->toBe(1)
        ->and(Storage::disk('local')->exists($old))->toBeFalse()
        ->and(Storage::disk('local')->exists($fresh))->toBeTrue()
        ->and(Storage::disk('local')->exists($future))->toBeTrue()
        ->and(Storage::disk('local')->exists($unknown))->toBeTrue()
        ->and(DB::table('approval_requests')->get()->toJson())->toBe($rows)
        ->and($service->run(true)['deleted'])->toBe(0);
});

test('references in deleted parents decisions nested history users drafts files and restore manifests survive', function () {
    $paths = array_map(fn () => recoverySnapshot(), range(1, 9));
    $this->request->update(['applicant_signature_snapshot_path' => $paths[0], 'deleted_at' => now()]);
    $this->request->approvals()->create(['approver_id' => $this->owner->id, 'level' => 1, 'status' => 'approved', 'signature_snapshot_path' => $paths[1]]);
    DB::table('request_revisions')->insert(['approval_request_id' => $this->request->id, 'version' => 1, 'snapshot' => json_encode(['nested' => ['approvals' => [['signature_snapshot_path' => $paths[2], 'approver' => ['signature_path' => $paths[3]]]]]]), 'created_at' => now()]);
    $this->owner->update(['signature_path' => $paths[4]]);
    $draft = (string) Str::uuid();
    DB::table('request_drafts')->insert(['id' => $draft, 'user_id' => $this->owner->id, 'payload' => json_encode(['nested' => [$paths[5]]])]);
    DB::table('request_draft_files')->insert(['request_draft_id' => $draft, 'name' => 'Snapshot', 'path' => $paths[6], 'file_type' => 'png']);
    $this->request->attachments()->create(['file_path' => $paths[7], 'file_type' => 'png']);
    Storage::disk('local')->put('signature-cleanup/batch/entries/1.json', json_encode(['original_path' => $paths[8]]));
    expect(app(SignatureSnapshotRecovery::class)->run(true)['preserved'])->toBe(9);
    foreach ($paths as $path) {
        expect(Storage::disk('local')->exists($path))->toBeTrue();
    }
});

test('invalid reference documents stop apply before deleting any candidate', function (string $where, string $value) {
    $orphan = recoverySnapshot();
    if ($where === 'history') {
        DB::table('request_revisions')->insert(['approval_request_id' => $this->request->id, 'version' => 1, 'snapshot' => $value, 'created_at' => now()]);
    } else {
        Storage::disk('local')->put('signature-cleanup/entries/invalid.json', $value);
    }
    expect(fn () => app(SignatureSnapshotRecovery::class)->run(true))->toThrow(Exception::class);
    expect(Storage::disk('local')->exists($orphan))->toBeTrue();
})->with([['history', 'null'], ['manifest', '{invalid'], ['manifest', 'null']]);

test('short grace and remote disks are rejected without removing candidates', function (bool $remote) {
    $orphan = recoverySnapshot();
    if ($remote) {
        config(['filesystems.disks.local.driver' => 's3']);
    }
    expect(fn () => app(SignatureSnapshotRecovery::class)->run(true, $remote ? 86400 : 10))->toThrow(RuntimeException::class);
    if ($remote) {
        config(['filesystems.disks.local.driver' => 'local']);
    }
    expect(Storage::disk('local')->exists($orphan))->toBeTrue();
})->with([true, false]);

test('candidate symlinks and unknown nested paths never delete their targets', function () {
    $outside = tempnam(sys_get_temp_dir(), 'teg-snapshot-target-');
    file_put_contents($outside, 'Unrelated file');
    try {
        $path = recoverySnapshot();
        unlink(Storage::disk('local')->path($path));
        symlink($outside, Storage::disk('local')->path($path));
        // A cached listing can outlive a filesystem change; the final guard
        // must reject a symlink even if the listing still presents a candidate.
        $real = Storage::disk('local');
        $disk = Mockery::mock(\Illuminate\Filesystem\FilesystemAdapter::class, [$real->getDriver(), $real->getAdapter(), $real->getConfig()])->makePartial();
        $disk->shouldReceive('allFiles')->with('management_documents/signatures/')->andReturn([$path]);
        Storage::set('local', $disk);
        expect(app(SignatureSnapshotRecovery::class)->run(true)['deleted'])->toBe(0)
            ->and(file_get_contents($outside))->toBe('Unrelated file');
    } finally {
        unlink($outside);
    }
});

test('commands default to preview and expose safe failure diagnostics', function () {
    $orphan = recoverySnapshot();
    $this->artisan('signatures:recover-snapshots')->assertExitCode(0);
    expect(Storage::disk('local')->exists($orphan))->toBeTrue();
    $this->artisan('signatures:recover-snapshots --apply')->assertExitCode(0);
    expect(Storage::disk('local')->exists($orphan))->toBeFalse();
    $this->mock(SignatureSnapshotRecovery::class)->shouldReceive('run')->andThrow(new RuntimeException('sensitive-payload'));
    $this->artisan('signatures:recover-snapshots')->expectsOutputToContain('Snapshot recovery stopped')->assertExitCode(1);
});


test('maintenance refuses an existing lock and unsafe lock symlink without deleting files', function (bool $symlink) {
    $orphan = recoverySnapshot();
    $disk = Storage::disk('local');
    $disk->makeDirectory('signature-cleanup');
    $target = tempnam(sys_get_temp_dir(), 'teg-signature-lock-');
    $handle = null;
    try {
        if ($symlink) {
            symlink($target, $disk->path('signature-cleanup/.lock'));
        } else {
            $handle = fopen($disk->path('signature-cleanup/.lock'), 'c');
            flock($handle, LOCK_EX);
        }
        expect(fn () => app(SignatureSnapshotRecovery::class)->run(true))->toThrow(RuntimeException::class);
        expect($disk->exists($orphan))->toBeTrue();
    } finally {
        if ($handle) {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
        unlink($target);
    }
})->with([true, false]);

test('missing private root is unavailable without creating a new root during preview', function () {
    $root = Storage::disk('local')->path('');
    rmdir($root);
    expect(fn () => app(SignatureSnapshotRecovery::class)->run())->toThrow(RuntimeException::class);
    expect(is_dir($root))->toBeFalse();
});

test('failed filesystem deletes stop recovery and never claim success', function () {
    $orphan = recoverySnapshot();
    $real = Storage::disk('local');
    $disk = Mockery::mock(\Illuminate\Filesystem\FilesystemAdapter::class, [$real->getDriver(), $real->getAdapter(), $real->getConfig()])->makePartial();
    $disk->shouldReceive('delete')->with($orphan)->once()->andReturn(false);
    Storage::set('local', $disk);
    expect(fn () => app(SignatureSnapshotRecovery::class)->run(true))->toThrow(RuntimeException::class);
    expect($real->exists($orphan))->toBeTrue();
});

test('an invalid maintenance lock file fails before touching orphan files', function () {
    $orphan = recoverySnapshot();
    $disk = Storage::disk('local');
    $disk->makeDirectory('signature-cleanup/.lock');
    expect(fn () => app(SignatureSnapshotRecovery::class)->run(true))->toThrow(RuntimeException::class);
    expect($disk->exists($orphan))->toBeTrue();
});

test('a stale manifest listing cannot make recovery read a symlink target or remove snapshots', function () {
    $orphan = recoverySnapshot();
    $real = Storage::disk('local');
    $real->makeDirectory('signature-cleanup/entries');
    $outside = tempnam(sys_get_temp_dir(), 'teg-manifest-');
    file_put_contents($outside, '{}');
    $manifest = 'signature-cleanup/entries/unsafe.json';
    symlink($outside, $real->path($manifest));
    try {
        $disk = Mockery::mock(\Illuminate\Filesystem\FilesystemAdapter::class, [$real->getDriver(), $real->getAdapter(), $real->getConfig()])->makePartial();
        $disk->shouldReceive('allFiles')->with('signature-cleanup')->andReturn([$manifest]);
        Storage::set('local', $disk);
        expect(fn () => app(SignatureSnapshotRecovery::class)->run(true))->toThrow(RuntimeException::class);
        expect($real->exists($orphan))->toBeTrue()->and(file_get_contents($outside))->toBe('{}');
    } finally {
        unlink($outside);
    }
});

test('storage-equivalent legacy path aliases preserve a currently used snapshot', function (string $kind) {
    $path = recoverySnapshot();
    $alias = match ($kind) {
        'dot' => './'.$path,
        'leading-slash' => '/'.$path,
        'backslash' => str_replace('/', '\\', $path),
        'parent' => str_replace('management_documents/', 'management_documents/staging/../', $path),
    };
    expect(Storage::disk('local')->get($alias))->toBe('Synthetic signature');
    $this->owner->update(['signature_path' => $alias]);
    $result = app(SignatureSnapshotRecovery::class)->run(true);
    expect($result['deleted'])->toBe(0)->and($result['preserved'])->toBe(1)
        ->and(Storage::disk('local')->get($path))->toBe('Synthetic signature');
})->with(['dot', 'leading-slash', 'backslash', 'parent']);
