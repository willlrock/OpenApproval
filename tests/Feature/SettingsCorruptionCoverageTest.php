<?php

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('local');
    $this->path = Storage::disk('local')->path('settings.json');
    config(['backup.settings_path' => $this->path, 'backup.status_path' => $this->path.'.status', 'operations.settings_path' => $this->path.'.enc', 'telegram.settings_path' => $this->path.'.telegram']);
});
test('backup configuration rejects oversized malformed and wrong type documents', function (string $kind) {
    $defaults = config('backup.defaults');
    $value = match ($kind) {
        'scalar' => 'false','invalid' => json_encode([]),'type' => json_encode(array_replace($defaults, ['keep_daily' => (string) $defaults['keep_daily']])),default => str_repeat('x', 17000)
    };
    file_put_contents($this->path, $value);
    expect(app(\App\Services\BackupSettings::class)->read()['unavailable'])->toBeTrue();
})->with(['scalar', 'invalid', 'type', 'large']);
test('scheduler status rejects unsupported phases', function () {
    file_put_contents($this->path.'.status', json_encode(['phase' => 'unrecognized', 'checked_at' => now()->toIso8601String()]));
    expect(app(\App\Services\BackupSettings::class)->schedulerStatus())->toBeNull();
});
test('infrastructure configuration rejects oversized and non object encrypted data', function (bool $large) {
    file_put_contents($this->path.'.enc', $large ? str_repeat('x', 66000) : Crypt::encryptString('false'));
    expect(fn () => app(\App\Services\InfrastructureSettings::class)->read())->toThrow(RuntimeException::class, 'Invalid infrastructure settings.');
})->with([true, false]);
test('remote check cannot be requested before the destination is configured', function () {
    expect(fn () => app(\App\Services\InfrastructureSettings::class)->requestRemoteCheck('check'))->toThrow(RuntimeException::class, 'Remote connection is not configured.');
});
test('infrastructure settings report lock acquisition failure before writing data', function () {
    mkdir(dirname($this->path).'/.infrastructure.lock');
    set_error_handler(fn () => true);
    try {
        expect(fn () => app(\App\Services\InfrastructureSettings::class)->save('remote', ['enabled' => false]))->toThrow(RuntimeException::class, 'Cannot lock infrastructure settings.');
    } finally {
        restore_error_handler();
    }
});

test('Telegram settings reject oversized and structurally invalid encrypted payloads', function (bool $large) {
    file_put_contents($this->path.'.telegram', $large ? str_repeat('x', 17000) : Crypt::encryptString('false'));
    expect(app(\App\Services\TelegramSettings::class)->read()['unavailable'])->toBeTrue();
})->with([true, false]);
test('remote status corruption is reported as unavailable', function () {
    config(['operations.remote_status_path' => $this->path.'.status']);
    file_put_contents($this->path.'.status', '{invalid');
    expect(app(\App\Services\InfrastructureSettings::class)->remoteStatus())->toBeNull();
});
