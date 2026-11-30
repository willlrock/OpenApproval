<?php

use App\Services\BackupSettings;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;

beforeEach(function () {
    seedRoles();
    $this->withoutVite();
    $this->settingsDirectory = sys_get_temp_dir().'/teg-backup-settings-'.bin2hex(random_bytes(8));
    config(['backup.settings_path' => $this->settingsDirectory.'/backup-settings.json',
        'backup.status_path' => $this->settingsDirectory.'/status.json']);
    $this->backupSettings = config('backup.defaults');
});

afterEach(function () {
    File::deleteDirectory($this->settingsDirectory);
});

test('only superadministrators can read or change backup settings', function (string $role, int $status) {
    $this->actingAs(makeUserWithRole($role));
    $this->get(route('backups.edit'))->assertStatus($status);
    $this->put(route('backups.update'), $this->backupSettings)->assertStatus($status === 200 ? 302 : 403);
    expect(file_exists(config('backup.settings_path')))->toBe($status === 200);
})->with([
    ['admin', 403], ['superadmin', 200], ['requester', 403], ['approver', 403],
    ['supplier', 403], ['accountant', 403], ['treasurer', 403],
]);

test('guests cannot read or change backup settings', function () {
    $this->get(route('backups.edit'))->assertRedirect(route('login'));
    $this->put(route('backups.update'), $this->backupSettings)->assertRedirect(route('login'));
    expect(file_exists(config('backup.settings_path')))->toBeFalse();
});

test('external backup scheduling cannot be changed through the web form', function () {
    config(['backup.settings_driver' => 'external']);
    $this->actingAs(makeUserWithRole('superadmin'))->get(route('backups.edit'))
        ->assertOk()->assertInertia(fn ($page) => $page->where('editable', false));
    $this->putJson(route('backups.update'), $this->backupSettings)->assertStatus(409);
    expect(file_exists(config('backup.settings_path')))->toBeFalse();
});

test('backup settings page supplies defaults without caching', function () {
    $response = $this->actingAs(makeUserWithRole('superadmin'))->get(route('backups.edit'));
    $response->assertInertia(fn ($page) => $page->component('Dashboard/Backups')
        ->where('settings', $this->backupSettings)->where('configured', false)
        ->where('unavailable', false)->where('timezone', 'Asia/Tashkent'));
    expect($response->headers->get('Cache-Control'))->toContain('no-store');
});

test('Docker administrators can save real local and offsite retention settings', function () {
    config(['backup.settings_driver' => 'docker',
        'backup.defaults' => [...config('backup.defaults'), 'keep_local' => 1, 'keep_offsite' => 30]]);
    $data = [...config('backup.defaults'), 'daily_time' => '06:15', 'daily_enabled' => false,
        'keep_local' => 4, 'keep_offsite' => 60, 'online_attempts' => 7, 'min_free_mb' => 4096];
    $this->actingAs(makeUserWithRole('superadmin'))->put(route('backups.update'), $data)
        ->assertSessionHasNoErrors()->assertRedirect(route('backups.edit'));
    $this->get(route('backups.edit'))->assertInertia(fn ($page) => $page
        ->where('editable', true)->where('driver', 'docker')->where('settings', $data));
    expect(json_decode(File::get(config('backup.settings_path')), true))->toBe($data);
    foreach (['keep_local', 'keep_offsite'] as $key) {
        $this->putJson(route('backups.update'), [...$data, $key => 0])
            ->assertUnprocessable()->assertJsonValidationErrors($key);
    }
});

test('Docker upgrade preserves existing settings and adds retention defaults', function () {
    app(BackupSettings::class)->save($this->backupSettings);
    File::put(config('backup.settings_path'), json_encode([...$this->backupSettings, 'min_free_mb' => 0]));
    config(['backup.settings_driver' => 'docker',
        'backup.defaults' => [...config('backup.defaults'), 'keep_local' => 1, 'keep_offsite' => 30]]);
    expect(app(BackupSettings::class)->read())->toMatchArray([
        'configured' => true, 'unavailable' => false,
        'settings' => [...$this->backupSettings, 'keep_local' => 1, 'keep_offsite' => 30],
    ]);
});

test('scheduler confirmation distinguishes applied changed and stale settings', function () {
    config(['backup.status_path' => $this->settingsDirectory.'/status.json']);
    File::ensureDirectoryExists($this->settingsDirectory);
    $status = ['phase' => 'idle', 'checked_at' => now()->toIso8601String(), 'settings' => $this->backupSettings];
    File::put(config('backup.status_path'), json_encode($status));
    expect(app(BackupSettings::class)->schedulerStatus())->toMatchArray(['stale' => false, 'settings_applied' => true]);
    app(BackupSettings::class)->save([...$this->backupSettings, 'daily_time' => '06:15']);
    expect(app(BackupSettings::class)->schedulerStatus()['settings_applied'])->toBeFalse();
    File::put(config('backup.status_path'), json_encode([...$status, 'checked_at' => now()->subMinutes(10)->toIso8601String()]));
    expect(app(BackupSettings::class)->schedulerStatus()['stale'])->toBeTrue();
    File::put(config('backup.status_path'), '{broken');
    expect(app(BackupSettings::class)->schedulerStatus())->toBeNull();
});

test('saved settings are private and consumable by the native backup parser', function () {
    $data = [
        'daily_enabled' => false, 'daily_time' => '04:45', 'keep_daily' => '14',
        'keep_deploy' => '5', 'min_free_mb' => '512', 'online_attempts' => '7',
        'BACKUP_ROOT' => '/tmp/ignored', 'PGPASSWORD' => 'ignored',
    ];
    $this->actingAs(makeUserWithRole('superadmin'))->put(route('backups.update'), $data)
        ->assertSessionHasNoErrors()->assertRedirect(route('backups.edit'));
    $stored = json_decode(File::get(config('backup.settings_path')), true);
    expect($stored)->toBe([
        'daily_enabled' => false, 'daily_time' => '04:45', 'keep_daily' => 14,
        'keep_deploy' => 5, 'min_free_mb' => 512, 'online_attempts' => 7,
    ]);
    expect(fileperms(config('backup.settings_path')) & 0777)->toBe(0640);
    $process = new Process(['python3', '-B', base_path('scripts/backup-settings.py'), config('backup.settings_path'), $this->settingsDirectory.'/marker']);
    $process->mustRun();
    expect($process->getOutput())->toStartWith('14 5 512 7 0 ');
    $this->get(route('backups.edit'))->assertInertia(fn ($page) => $page
        ->where('settings', $stored)->where('configured', true)->where('unavailable', false));
});

test('invalid settings cannot replace the existing configuration', function (string $key, mixed $value) {
    app(BackupSettings::class)->save($this->backupSettings);
    $before = File::get(config('backup.settings_path'));
    $this->actingAs(makeUserWithRole('superadmin'))->putJson(route('backups.update'), [...$this->backupSettings, $key => $value])
        ->assertUnprocessable()->assertJsonValidationErrors($key);
    expect(File::get(config('backup.settings_path')))->toBe($before);
})->with([
    ['daily_enabled', 'yes'], ['daily_time', '25:00'], ['daily_time', '2:30'],
    ['keep_daily', 0], ['keep_daily', 3651], ['keep_deploy', -1], ['keep_deploy', 1001],
    ['min_free_mb', -1], ['min_free_mb', 0], ['min_free_mb', 1048577], ['online_attempts', 0],
    ['online_attempts', 11], ['keep_daily', '$(touch /tmp/injected)'], ['keep_daily', 1.5],
]);

test('corrupt settings are visible and can be repaired', function () {
    File::ensureDirectoryExists($this->settingsDirectory);
    File::put(config('backup.settings_path'), '{invalid json');
    $this->actingAs(makeUserWithRole('superadmin'))->get(route('backups.edit'))
        ->assertInertia(fn ($page) => $page->where('unavailable', true));
    $this->put(route('backups.update'), $this->backupSettings)->assertSessionHasNoErrors();
    expect(app(BackupSettings::class)->read()['unavailable'])->toBeFalse();
});

test('save failures return an actionable error', function () {
    File::ensureDirectoryExists($this->settingsDirectory.'/directory');
    config(['backup.settings_path' => $this->settingsDirectory.'/directory']);
    $this->actingAs(makeUserWithRole('superadmin'))->from(route('backups.edit'))
        ->put(route('backups.update'), $this->backupSettings)
        ->assertRedirect(route('backups.edit'))->assertSessionHasErrors('settings');
});
