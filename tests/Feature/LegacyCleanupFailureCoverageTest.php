<?php

use App\Models\User;
use App\Services\LegacySignatureCleanup;
use App\Services\SignatureCleanerService;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

function cleanupCoverageImage(int $paper = 230, bool $transparent = false): string
{
    $image = imagecreatetruecolor(20, 20);
    imagealphablending($image, false);
    imagesavealpha($image, true);
    imagefill($image, 0, 0, imagecolorallocatealpha($image, $paper, $paper, $paper, $transparent ? 127 : 0));
    imageline($image, 2, 15, 17, 3, imagecolorallocate($image, 0, 0, 0));
    ob_start();
    imagepng($image);
    $bytes = ob_get_clean();
    imagedestroy($image);

    return $bytes;
}
beforeEach(function () {
    seedRoles();
    Storage::fake('local');
    $this->user = User::factory()->role('requester')->create(['signature_path' => 'signatures/original.png']);
    Storage::disk('local')->put($this->user->signature_path, cleanupCoverageImage());
    $this->mock(SignatureCleanerService::class)->shouldReceive('clean')->andReturnUsing(function ($input, $output) {
        file_put_contents($output, cleanupCoverageImage(255));

        return true;
    });
});
test('legacy cleanup diagnoses missing sources and skips cleaned or transparent images', function (string $kind) {
    if ($kind === 'missing') {
        Storage::disk('local')->delete($this->user->signature_path);
    }
    if ($kind === 'prefix') {
        $this->user->update(['signature_path' => 'signatures/cleaned-v1/existing.png']);
        Storage::disk('local')->put($this->user->signature_path, 'existing');
    }
    if ($kind === 'transparent') {
        Storage::disk('local')->put($this->user->signature_path, cleanupCoverageImage(255, true));
    }
    if ($kind === 'truncated') {
        $bytes = substr(cleanupCoverageImage(), 0, 33);
        expect(getimagesizefromstring($bytes))->not->toBeFalse();
        Storage::disk('local')->put($this->user->signature_path, $bytes);
    }
    $result = app(LegacySignatureCleanup::class)->migrate(false);
    expect($result[$kind === 'missing' ? 'failed' : ($kind === 'truncated' ? 'candidates' : 'skipped')])->toBe(1);
})->with(['missing', 'prefix', 'transparent', 'truncated']);
test('legacy cleanup retains originals when output directory creation fails', function () {
    $real = Storage::disk('local');
    $disk = Mockery::mock($real)->makePartial();
    $disk->shouldReceive('makeDirectory')->andReturnUsing(fn ($path) => str_starts_with($path, 'signatures/cleaned-v1/') ? false : $real->makeDirectory($path));
    Storage::set('local', $disk);
    $result = app(LegacySignatureCleanup::class)->migrate(true);
    expect($result['failed'])->toBe(1)->and($this->user->fresh()->signature_path)->toBe('signatures/original.png');
});
test('legacy cleanup retains an original file changed during conversion', function () {
    $this->mock(SignatureCleanerService::class)->shouldReceive('clean')->once()->andReturnUsing(function ($input, $output) {
        file_put_contents($output, cleanupCoverageImage(255));
        Storage::disk('local')->put('signatures/original.png', 'newer bytes');

        return true;
    });
    $result = app(LegacySignatureCleanup::class)->migrate(true);
    expect($result['failed'])->toBe(1)->and(Storage::disk('local')->get('signatures/original.png'))->toBe('newer bytes');
});
test('legacy restore validates batch identity and availability', function (bool $valid) {
    expect(fn () => app(LegacySignatureCleanup::class)->restore($valid ? (string) Str::uuid() : 'invalid', false))->toThrow(RuntimeException::class, $valid ? 'Backup batch not found' : 'Invalid backup batch ID');
})->with([true, false]);
test('legacy restore ignores unrelated files and backup records without a matching account', function (bool $entry) {
    $batch = (string) Str::uuid();
    $path = "signature-cleanup/$batch/entries/".($entry ? '999999.json' : 'readme.txt');
    Storage::disk('local')->put($path, $entry ? json_encode(['user_id' => 999999, 'cleaned_path' => 'missing.png']) : 'metadata');
    $result = app(LegacySignatureCleanup::class)->restore($batch, false);
    expect($result['restored'])->toBe(0)->and($result['skipped'])->toBe($entry ? 1 : 0);
})->with([true, false]);
test('legacy restore protects corrupted backups and newer original files', function (string $kind) {
    $service = app(LegacySignatureCleanup::class);
    $migration = $service->migrate(true);
    $entryPath = "signature-cleanup/{$migration['batch']}/entries/{$this->user->id}.json";
    $entry = json_decode(Storage::disk('local')->get($entryPath), true);
    if ($kind === 'backup') {
        Storage::disk('local')->put($entry['backup_path'], 'corrupt');
    }
    if ($kind === 'original') {
        Storage::disk('local')->put($entry['original_path'], 'newer original');
    }
    if ($kind === 'missing') {
        Storage::disk('local')->delete($entry['original_path']);
    }
    $result = $service->restore($migration['batch'], true);
    expect($result[$kind === 'missing' ? 'restored' : 'failed'])->toBe(1);
})->with(['backup', 'original', 'missing']);
test('legacy cleanup diagnoses lock open and contention failures without changing signatures', function (bool $held) {
    Storage::disk('local')->makeDirectory('signature-cleanup');
    $path = Storage::disk('local')->path('signature-cleanup/.lock');
    $handle = null;
    if ($held) {
        $handle = fopen($path, 'c');
        flock($handle, LOCK_EX | LOCK_NB);
    } else {
        mkdir($path);
    }
    set_error_handler(fn () => true);
    try {
        expect(fn () => app(LegacySignatureCleanup::class)->migrate(true))->toThrow(RuntimeException::class, $held ? 'Another signature cleanup' : 'Cannot open signature cleanup lock');
    } finally {
        restore_error_handler();
        if (is_resource($handle)) {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
    expect($this->user->fresh()->signature_path)->toBe('signatures/original.png');
})->with([true, false]);

test('legacy rollback preview and changed cleaned files never overwrite signatures', function (bool $preview) {
    $service = app(LegacySignatureCleanup::class);
    $migration = $service->migrate(true);
    $cleaned = $this->user->fresh()->signature_path;
    if (! $preview) {
        Storage::disk('local')->put($cleaned, 'newer cleaned');
    }
    $result = $service->restore($migration['batch'], ! $preview);
    expect($result[$preview ? 'candidates' : 'failed'])->toBe(1)->and($this->user->fresh()->signature_path)->toBe($cleaned);
})->with([true, false]);
test('legacy rollback preserves a newly uploaded signature and diagnoses failed restore writes', function (bool $writeFails) {
    $service = app(LegacySignatureCleanup::class);
    $migration = $service->migrate(true);
    $entry = json_decode(Storage::disk('local')->get("signature-cleanup/{$migration['batch']}/entries/{$this->user->id}.json"), true);
    $real = Storage::disk('local');
    $disk = Mockery::mock($real)->makePartial();
    if ($writeFails) {
        $real->delete($entry['original_path']);
        $disk->shouldReceive('put')->with($entry['original_path'], Mockery::any())->once()->andReturnFalse();
    } else {
        $id = $this->user->id;
        $disk->shouldReceive('get')->with($entry['backup_path'])->once()->andReturnUsing(function ($path) use ($id, $real) {
            \Illuminate\Support\Facades\DB::table('users')->where('id', $id)->update(['signature_path' => 'signatures/new-upload.png']);

            return $real->get($path);
        });
    }
    Storage::set('local', $disk);
    $result = $service->restore($migration['batch'], true);
    expect($result['failed'])->toBe(1);
    if (! $writeFails) {
        expect($this->user->fresh()->signature_path)->toBe('signatures/new-upload.png');
    }
})->with([true, false]);

test('legacy cleanup treats non image source data as requiring manual review or conversion', function () {
    Storage::disk('local')->put($this->user->signature_path,'invalid image bytes');
    $result = app(LegacySignatureCleanup::class)->migrate(false);
    expect($result['candidates'])->toBe(1)->and($result['skipped'])->toBe(0);
});
