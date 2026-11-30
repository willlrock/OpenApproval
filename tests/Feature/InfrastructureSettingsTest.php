<?php

use App\Services\InfrastructureSettings;
use App\Services\RuntimeLoggingSettings;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

beforeEach(function () {
    seedRoles();
    $this->withoutVite();
    $this->directory = sys_get_temp_dir().'/teg-infrastructure-'.bin2hex(random_bytes(8));
    config(['operations.settings_path' => $this->directory.'/settings.enc',
        'operations.remote_status_path' => $this->directory.'/remote-status.json']);
    $this->remote = ['enabled' => false, 'url' => 'https://cloud.example.org/dav/backups/',
        'username' => 'backup-user', 'password' => 'FAKE-WEBDAV-SECRET', 'repository' => 'test-backups',
        'repository_password' => 'FAKE-RESTIC-SECRET'];
    $this->logging = ['channel' => 'daily', 'level' => 'warning', 'days' => 21,
        'slow_request_ms' => 3000, 'sentry_enabled' => false, 'backend_dsn' => null, 'frontend_dsn' => null];
});

afterEach(function () {
    File::deleteDirectory($this->directory);
});

test('infrastructure pages and actions are superadmin only', function (string $role) {
    $this->actingAs(makeUserWithRole($role));
    foreach (['remote', 'logging'] as $section) {
        $this->get('/dashboard/infrastructure/'.$section)->assertStatus($role === 'superadmin' ? 200 : 403);
        $this->put('/dashboard/infrastructure/'.$section, $section === 'remote' ? $this->remote : $this->logging)
            ->assertStatus($role === 'superadmin' ? 302 : 403);
    }
    $this->post('/dashboard/infrastructure/remote/check', ['action' => 'check'])->assertStatus($role === 'superadmin' ? 302 : 403);
})->with(['superadmin', 'admin', 'supplier', 'requester', 'approver', 'treasurer', 'accountant']);

test('guests cannot read or change infrastructure', function () {
    $this->get('/dashboard/infrastructure/remote')->assertRedirect('/login');
    $this->put('/dashboard/infrastructure/logging', $this->logging)->assertRedirect('/login');
    $this->post('/dashboard/infrastructure/remote/check', ['action' => 'initialize'])->assertRedirect('/login');
});

test('remote secrets are encrypted private preserved on blank and never sent to the browser', function () {
    $this->actingAs(makeUserWithRole('superadmin'));
    Log::spy();
    $this->put('/dashboard/infrastructure/remote', $this->remote)->assertSessionHasNoErrors();
    $service = app(InfrastructureSettings::class);
    $revision = $service->remote()['revision'];
    $contents = File::get(config('operations.settings_path'));
    expect($contents)->not->toContain('FAKE-WEBDAV-SECRET')->not->toContain('FAKE-RESTIC-SECRET');
    expect(fileperms(config('operations.settings_path')) & 0777)->toBe(0600);
    $response = $this->get('/dashboard/infrastructure/remote');
    $response->assertInertia(fn ($page) => $page->where('settings.password_configured', true)
        ->where('settings.repository_password_configured', true)->missing('settings.password')->missing('settings.repository_password'));
    expect($response->headers->get('Cache-Control'))->toContain('no-store');
    $this->put('/dashboard/infrastructure/remote', array_replace($this->remote, ['password' => '', 'repository_password' => '']))->assertSessionHasNoErrors();
    expect($service->remote()['revision'])->toBe($revision);
    expect($service->remote()['password'])->toBe('FAKE-WEBDAV-SECRET');
    Log::shouldHaveReceived('notice')->with('Infrastructure settings updated', Mockery::on(fn ($context) => array_keys($context) === ['user_id', 'section']))->twice();
});

test('separate settings and secret changes preserve other sections and invalidate destination checks', function () {
    $service = app(InfrastructureSettings::class);
    $service->save('remote', $this->remote);
    $before = $service->remote()['revision'];
    $service->save('logging', $this->logging);
    expect($service->remote()['revision'])->toBe($before);
    $service->save('remote', array_replace($this->remote, ['password' => 'DIFFERENT-SECRET']));
    expect($service->remote()['revision'])->not->toBe($before);
    expect($service->read()['logging'])->toBe($this->logging);
});

test('invalid destinations and traversal cannot replace saved remote settings', function (string $field, string $value) {
    app(InfrastructureSettings::class)->save('remote', $this->remote);
    $before = File::get(config('operations.settings_path'));
    $this->actingAs(makeUserWithRole('superadmin'))->putJson('/dashboard/infrastructure/remote', array_replace($this->remote, [$field => $value]))
        ->assertUnprocessable()->assertJsonValidationErrors($field);
    expect(File::get(config('operations.settings_path')))->toBe($before);
})->with([
    ['url', 'http://cloud.example.org/dav/'], ['url', 'https://127.0.0.1/dav/'],
    ['url', 'https://user:pass@cloud.example.org/dav/'], ['url', 'https://cloud.example.org/dav/?password=x'],
    ['repository', '../other'], ['password', "secret\nvalue"],
]);

test('validation never flashes infrastructure secrets into session old input', function () {
    $this->actingAs(makeUserWithRole('superadmin'))->from('/dashboard/infrastructure/remote')
        ->put('/dashboard/infrastructure/remote', array_replace($this->remote, ['repository' => '../invalid', 'backend_dsn' => 'SECRET-DSN']))
        ->assertSessionHasErrors('repository')->assertSessionMissing('_old_input.password')
        ->assertSessionMissing('_old_input.repository_password')->assertSessionMissing('_old_input.backend_dsn');
});

test('connection checks bind to current configuration without changing its identity', function () {
    $service = app(InfrastructureSettings::class);
    $service->save('remote', $this->remote);
    $revision = $service->remote()['revision'];
    $this->actingAs(makeUserWithRole('superadmin'))->post('/dashboard/infrastructure/remote/check', ['action' => 'check'])->assertSessionHasNoErrors();
    $remote = $service->remote();
    expect($remote['revision'])->toBe($revision);
    expect($remote['action'])->toBe('check');
    expect($remote['request_id'])->toBeString();
    File::put(config('operations.remote_status_path'), json_encode(['revision' => $revision, 'phase' => 'ready', 'request_id' => $remote['request_id'], 'checked_at' => now()->toIso8601String()]));
    expect($service->remoteStatus()['phase'])->toBe('ready');
    $service->save('remote', array_replace($this->remote, ['repository_password' => 'new-password']));
    expect($service->remoteStatus())->toBeNull();
});

test('logging changes refresh cached loggers and Sentry in a long lived worker', function () {
    $service = app(InfrastructureSettings::class);
    $runtime = app(RuntimeLoggingSettings::class);
    app('log')->channel('daily');
    $service->save('logging', $this->logging);
    $runtime->apply();
    expect(config('logging.default'))->toBe('daily');
    expect(config('logging.channels.daily.days'))->toBe(21);
    expect(config('observability.slow_request_ms'))->toBe(3000);
    expect(app('log')->channel('daily')->getLogger()->getHandlers()[0]->getLevel()->getName())->toBe('WARNING');
    $service->save('logging', array_replace($this->logging, ['channel' => 'stderr', 'level' => 'error']));
    $runtime->apply();
    expect(config('logging.default'))->toBe('stderr');
    expect(app('log')->channel('stderr')->getLogger()->getHandlers()[0]->getLevel()->getName())->toBe('ERROR');
    expect(app(\Sentry\State\HubInterface::class)->getClient()->getOptions()->getDsn())->toBeNull();
    expect(config('sentry.send_default_pii'))->toBeFalse();
    expect(config('sentry.traces_sample_rate'))->toBe(0.0);
});

test('corruption keeps local warning logs but disables outgoing Sentry and cannot overwrite secrets', function () {
    File::ensureDirectoryExists($this->directory);
    File::put(config('operations.settings_path'), 'invalid');
    app(RuntimeLoggingSettings::class)->apply();
    expect(config('logging.default'))->toBe('daily');
    expect(config('sentry.dsn'))->toBeNull();
    $this->actingAs(makeUserWithRole('superadmin'))->get('/dashboard/infrastructure/remote')
        ->assertInertia(fn ($page) => $page->where('unavailable', true));
    $this->put('/dashboard/infrastructure/remote', $this->remote)->assertSessionHasErrors('settings');
    expect(File::get(config('operations.settings_path')))->toBe('invalid');
});

test('Sentry can be enabled changed and disabled without restarting a worker', function () {
    $service = app(InfrastructureSettings::class);
    $runtime = app(RuntimeLoggingSettings::class);
    $settings = array_replace($this->logging, ['sentry_enabled' => true,
        'backend_dsn' => 'https://fixture@o1.ingest.sentry.io/1',
        'frontend_dsn' => 'https://fixture@o2.ingest.sentry.io/2']);
    $service->save('logging', $settings);
    $runtime->apply();
    $hub = app(\Sentry\State\HubInterface::class);
    expect($hub->getClient()->getOptions()->getDsn()->getProjectId())->toBe('1');
    expect(config('observability.frontend_dsn'))->toBe($settings['frontend_dsn']);
    $settings['backend_dsn'] = 'https://newfixture@o3.ingest.sentry.io/3';
    $service->save('logging', $settings);
    $runtime->apply();
    expect($hub->getClient()->getOptions()->getDsn()->getProjectId())->toBe('3');
    $settings['sentry_enabled'] = false;
    $service->save('logging', $settings);
    $runtime->apply();
    expect($hub->getClient()->getOptions()->getDsn())->toBeNull();
    expect(config('observability.frontend_dsn'))->toBeNull();
});

test('logging input is constrained and the browser never receives saved server DSNs', function () {
    $this->actingAs(makeUserWithRole('superadmin'));
    $this->putJson('/dashboard/infrastructure/logging', array_replace($this->logging, ['channel' => 'slack',
        'backend_dsn' => 'https://key@internal.example.org/1']))->assertUnprocessable()
        ->assertJsonValidationErrors(['channel', 'backend_dsn']);
    $this->put('/dashboard/infrastructure/logging', array_replace($this->logging,
        ['backend_dsn' => 'https://fixture@o1.ingest.sentry.io/1']))->assertRedirect()->assertSessionHasNoErrors();
    $this->get('/dashboard/infrastructure/logging')->assertInertia(fn ($page) => $page
        ->where('settings.backend_dsn_configured', true)->missing('settings.backend_dsn'));
});

test('test events require a configured server DSN and superadmin role', function () {
    $this->actingAs(makeUserWithRole('admin'))->post('/dashboard/infrastructure/logging/test')->assertForbidden();
    $this->actingAs(makeUserWithRole('superadmin'))->from('/dashboard/infrastructure/logging')
        ->post('/dashboard/infrastructure/logging/test')->assertRedirect('/dashboard/infrastructure/logging')->assertSessionHasErrors('settings');
});

test('an omitted saved remote password is preserved and false strings normalize correctly', function () {
    $service = app(InfrastructureSettings::class);
    $service->save('remote', $this->remote);
    $data = $this->remote;
    unset($data['password'], $data['repository_password']);
    $data['enabled'] = '0';
    $this->actingAs(makeUserWithRole('superadmin'))->put('/dashboard/infrastructure/remote', $data)->assertRedirect()->assertSessionHasNoErrors();
    expect($service->remote()['enabled'])->toBeFalse();
    expect($service->remote()['password'])->toBe($this->remote['password']);
    expect($service->remote()['repository_password'])->toBe($this->remote['repository_password']);
});

test('Sentry connection test reports success only when capture and flush are confirmed', function (bool $delivered) {
    $this->actingAs(makeUserWithRole('superadmin'));
    config(['sentry.dsn' => 'https://public@example.test/1']);
    $client = Mockery::mock(\Sentry\ClientInterface::class);
    $client->shouldReceive('flush')->once()->with(3)->andReturn(new \Sentry\Transport\Result($delivered ? \Sentry\Transport\ResultStatus::success() : \Sentry\Transport\ResultStatus::unknown()));
    $client->shouldReceive('flush')->withNoArgs()->andReturn(new \Sentry\Transport\Result(\Sentry\Transport\ResultStatus::success()));
    $hub = Mockery::mock(\Sentry\State\HubInterface::class);
    $hub->shouldReceive('bindClient')->andReturnNull();
    $hub->shouldReceive('captureMessage')->once()->andReturn(new \Sentry\EventId('01234567890123456789012345678901'));
    $hub->shouldReceive('getClient')->andReturn($client);
    app()->instance(\Sentry\State\HubInterface::class, $hub);
    $response = $this->post(route('infrastructure.sentry-test'));
    if ($delivered) {
        $response->assertSessionHas('sentry_test_id', '01234567890123456789012345678901');
    } else {
        $response->assertSessionHasErrors('settings');
    }
})->with([true, false]);
test('remote connection test requires saved settings and diagnoses scheduling failure', function (bool $failure) {
    $this->actingAs(makeUserWithRole('superadmin'));
    $settings = Mockery::mock(\App\Services\InfrastructureSettings::class);
    $settings->shouldReceive('read')->andReturn($failure ? ['remote' => ['enabled' => true]] : []);
    if ($failure) {
        $settings->shouldReceive('requestRemoteCheck')->once()->andThrow(new RuntimeException('Scheduler unavailable'));
    }
    app()->instance(\App\Services\InfrastructureSettings::class, $settings);
    $this->post('/dashboard/infrastructure/remote/check', ['action' => 'check'])->assertSessionHasErrors('settings');
})->with([true, false]);

test('initial remote and Sentry settings require the secrets needed for their enabled integrations', function (string $section) {
    config(['sentry.dsn' => null, 'observability.frontend_dsn' => null]);
    $this->actingAs(makeUserWithRole('superadmin'));
    $data = $section === 'remote' ? array_replace($this->remote, ['password' => null, 'repository_password' => null]) : array_replace($this->logging, ['sentry_enabled' => true]);
    $this->put('/dashboard/infrastructure/'.$section, $data)->assertSessionHasErrors($section === 'remote' ? 'password' : 'backend_dsn');
})->with(['remote', 'logging']);
