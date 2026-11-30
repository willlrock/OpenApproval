<?php

use App\Models\ApprovalRequest;
use App\Services\OperationalProgress;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

beforeEach(function () {
    $this->travelTo(now()->startOfSecond());
    config(['queue.default' => 'database', 'operations.progress.queues' => ['default', 'deadlines'], 'sentry.dsn' => null]);
    Cache::flush();
});

function progressJob(string $queue, int $available, ?int $reserved = null, ?int $created = null): int
{
    return DB::table('jobs')->insertGetId([
        'queue' => $queue, 'payload' => '{"private":"secret job body"}', 'attempts' => 0,
        'available_at' => $available, 'reserved_at' => $reserved, 'created_at' => $created ?? now()->timestamp,
    ]);
}

function progressOutboxes(): ApprovalRequest
{
    seedRoles();
    $record = ApprovalRequest::create(['name' => 'Private request', 'type' => 'approval', 'status' => 'approved', 'project_id' => makeProject()->id, 'applicant_id' => makeUserWithRole('requester')->id]);
    DB::table('request_effects')->insert(['approval_request_id' => $record->id, 'revision' => 1, 'event' => 'paid', 'payload' => '{"private":"secret event body"}', 'created_at' => now()->subHour(), 'updated_at' => now(), 'last_attempt_at' => now()]);
    DB::table('request_creation_notifications')->insert(['approval_request_id' => $record->id, 'created_at' => now()->subHour(), 'last_attempt_at' => now()]);

    return $record;
}

test('monitor reports empty queues and outboxes without logging or changing data', function () {
    Log::spy();
    expect(Artisan::call('operations:monitor', ['--json' => true]))->toBe(0);
    $snapshot = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect($snapshot['status'])->toBe('ok')->and($snapshot['checks'])->toHaveCount(4);
    foreach ($snapshot['checks'] as $check) {
        expect($check['status'])->toBe('ok')->and($check['pending_count'])->toBe(0)->and($check['oldest_age_seconds'])->toBeNull();
    }
    expect(DB::table('jobs')->count())->toBe(0)->and(DB::table('request_effects')->count())->toBe(0);
    Log::shouldNotHaveReceived('warning');
});

test('queue age starts when work becomes ready and excludes scheduled future and live reservations', function () {
    $now = now()->timestamp;
    progressJob('default', $now + 3600, null, $now - 86400);
    progressJob('default', $now - 5, null, $now - 86400);
    progressJob('default', $now - 3600, $now - 89);
    progressJob('unmonitored', $now - 7200);
    $check = app(OperationalProgress::class)->inspect()['checks']['queue:default'];
    expect($check['status'])->toBe('ok')->and($check['pending_count'])->toBe(1)->and($check['oldest_age_seconds'])->toBe(5)
        ->and($check['delayed_count'])->toBe(1)->and($check['reserved_count'])->toBe(1);
});

test('abandoned reservations become ready after the configured retry lease including exact expiry', function () {
    config(['queue.connections.database.retry_after' => 120]);
    $now = now()->timestamp;
    progressJob('deadlines', $now + 500, $now - 120);
    progressJob('deadlines', $now - 3600, $now - 420);
    $check = app(OperationalProgress::class)->inspect()['checks']['queue:deadlines'];
    expect($check['status'])->toBe('degraded')->and($check['pending_count'])->toBe(2)
        ->and($check['oldest_age_seconds'])->toBe(300)->and($check['reserved_count'])->toBe(0);
});

test('age and count limits independently flag a specific queue while heartbeat readiness stays healthy', function (bool $byCount) {
    config(['operations.progress.ready_count' => 2, 'operations.progress.ready_age_seconds' => 300]);
    progressJob('deadlines', now()->timestamp - ($byCount ? 0 : 300));
    if ($byCount) {
        progressJob('deadlines', now()->timestamp);
    }
    foreach (['scheduler', 'queue'] as $component) {
        DB::table('operational_heartbeats')->insert(['component' => $component, 'last_seen_at' => now()]);
    }
    $snapshot = app(OperationalProgress::class)->inspect();
    expect($snapshot['status'])->toBe('degraded')->and($snapshot['checks']['queue:default']['status'])->toBe('ok')
        ->and($snapshot['checks']['queue:deadlines']['status'])->toBe('degraded');
    expect(app(\App\Http\Controllers\ReadinessController::class)()->getStatusCode())->toBe(200);
    $this->artisan('operations:monitor')->expectsOutputToContain('Operational progress: degraded')->assertExitCode(1);
})->with([true, false]);

test('outbox retries do not reset unfinished age and completed rows do not count', function () {
    $record = progressOutboxes();
    DB::table('request_effects')->insert(['approval_request_id' => $record->id, 'revision' => 1, 'event' => 'approved', 'payload' => '{}', 'completed_at' => now(), 'created_at' => now()->subYear(), 'updated_at' => now()]);
    $before = DB::table('request_effects')->get()->toJson();
    $snapshot = app(OperationalProgress::class)->inspect();
    foreach (['request_effects', 'request_creation_notifications'] as $table) {
        expect($snapshot['checks']['outbox:'.$table]['status'])->toBe('degraded')
            ->and($snapshot['checks']['outbox:'.$table]['pending_count'])->toBe(1)
            ->and($snapshot['checks']['outbox:'.$table]['oldest_age_seconds'])->toBe(3600);
    }
    expect(DB::table('request_effects')->get()->toJson())->toBe($before)
        ->and(json_encode($snapshot))->not->toContain('secret', 'Private request', 'approval_request_id', 'payload');
    DB::table('request_effects')->whereNull('completed_at')->update(['completed_at' => now()]);
    DB::table('request_creation_notifications')->update(['delivered_at' => now()]);
    expect(app(OperationalProgress::class)->inspect()['status'])->toBe('ok');
});

test('future outbox dates are bounded at zero and configured count can alert independently', function () {
    progressOutboxes();
    config(['operations.progress.outbox_count' => 1]);
    foreach (['request_effects', 'request_creation_notifications'] as $table) {
        DB::table($table)->update(['created_at' => now()->addHour()]);
    }
    $check = app(OperationalProgress::class)->inspect()['checks']['outbox:request_effects'];
    expect($check['status'])->toBe('degraded')->and($check['oldest_age_seconds'])->toBe(0);
});

test('unsupported queue backends remain explicit while outbox inspection still runs', function (string $connection) {
    config(['queue.default' => $connection]);
    progressOutboxes();
    expect(Artisan::call('operations:monitor', ['--json' => true]))->toBe(2);
    $snapshot = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect($snapshot['status'])->toBe('unavailable')->and($snapshot['checks']['queues']['status'])->toBe('unsupported')
        ->and($snapshot['checks']['outbox:request_effects']['status'])->toBe('degraded');
})->with(['sync', 'redis', 'null', 'missing']);

test('configured database queue connection and table are used instead of silently reading default jobs', function () {
    config(['queue.connections.monitor' => ['driver' => 'database', 'connection' => 'monitor_database', 'table' => 'progress_jobs', 'retry_after' => 30], 'queue.default' => 'monitor',
        'database.connections.monitor_database' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
    $db = DB::connection('monitor_database');
    $db->getSchemaBuilder()->create('progress_jobs', function ($table) {
        $table->string('queue');
        $table->integer('available_at');
        $table->integer('reserved_at')->nullable();
    });
    $db->table('progress_jobs')->insert(['queue' => 'deadlines', 'available_at' => now()->timestamp - 400]);
    expect(DB::table('jobs')->count())->toBe(0)->and(app(OperationalProgress::class)->inspect()['checks']['queue:deadlines']['oldest_age_seconds'])->toBe(400);
    DB::purge('monitor_database');
});

test('inspection failures are unavailable and expose no connection details or raw exception message', function () {
    config(['queue.connections.database.connection' => 'secret-password-unconfigured']);
    $snapshot = app(OperationalProgress::class)->inspect();
    expect($snapshot['status'])->toBe('unavailable')->and($snapshot['checks']['queue:default']['exception_class'])->toBe(InvalidArgumentException::class)
        ->and($snapshot['checks']['outbox:request_effects']['status'])->toBe('ok')
        ->and(json_encode($snapshot))->not->toContain('secret-password', 'SQL', 'payload');
});

test('alerts deduplicate per component repeat after cooldown and reset after observed recovery', function () {
    Log::spy();
    config(['operations.progress.alert_repeat_seconds' => 60]);
    progressJob('deadlines', now()->timestamp - 600);
    $monitor = app(OperationalProgress::class);
    $monitor->notify($monitor->inspect());
    $monitor->notify($monitor->inspect());
    Log::shouldHaveReceived('warning')->once()->with('operations.progress_degraded', Mockery::on(fn ($context) => $context['component'] === 'queue:deadlines' && $context['oldest_age_seconds'] === 600));
    $this->travel(61)->seconds();
    $monitor->notify($monitor->inspect());
    Log::shouldHaveReceived('warning')->twice();
    DB::table('jobs')->delete();
    $monitor->notify($monitor->inspect());
    $monitor->notify($monitor->inspect());
    Log::shouldHaveReceived('info')->once()->with('operations.progress_recovered', Mockery::on(fn ($context) => $context['component'] === 'queue:deadlines' && $context['pending_count'] === 0));
    progressJob('deadlines', now()->timestamp - 600);
    $monitor->notify($monitor->inspect());
    Log::shouldHaveReceived('warning')->times(3);
});

test('scheduled alerts use a stable Sentry message with only aggregate metrics and separate component tag', function () {
    config(['sentry.dsn' => 'https://public@example.test/1']);
    progressJob('deadlines', now()->timestamp - 600);
    $hub = Mockery::mock(\Sentry\State\HubInterface::class);
    $hub->shouldReceive('withScope')->once()->andReturnUsing(function (callable $callback) {
        $scope = new \Sentry\State\Scope;
        $callback($scope);
        $event = $scope->applyToEvent(\Sentry\Event::createEvent());
        expect($event->getTags()['operational_component'])->toBe('queue:deadlines')
            ->and($event->getContexts()['operational_progress']['oldest_age_seconds'])->toBe(600);
    });
    $hub->shouldReceive('captureMessage')->once()->with('operations.progress_degraded', Mockery::on(fn ($severity) => (string) $severity === 'warning'))->andReturnNull();
    $hub->shouldReceive('getClient')->andReturnNull();
    app()->instance(\Sentry\State\HubInterface::class, $hub);
    $this->artisan('operations:monitor --notify --json')->expectsOutputToContain('"status":"degraded"')->assertExitCode(1);
});

test('alert transport failure is reported unavailable and does not suppress the next attempt', function () {
    Log::spy();
    config(['sentry.dsn' => 'https://public@example.test/1']);
    progressJob('deadlines', now()->timestamp - 600);
    $hub = Mockery::mock(\Sentry\State\HubInterface::class);
    $hub->shouldReceive('withScope')->twice()->andThrow(new RuntimeException('Secret transport URL'));
    $hub->shouldReceive('getClient')->andReturnNull();
    app()->instance(\Sentry\State\HubInterface::class, $hub);
    for ($i = 0; $i < 2; $i++) {
        expect(Artisan::call('operations:monitor', ['--notify' => true, '--json' => true]))->toBe(2);
        expect(Artisan::output())->toContain('"notification_status":"failed"')->not->toContain('Secret');
    }
    Log::shouldHaveReceived('error')->twice()->with('operations.progress_notification_failed', ['exception_class' => RuntimeException::class]);
});

test('scheduled progress monitor is independent of queue workers with a bounded overlap lease', function () {
    Artisan::call('schedule:list');
    $events = collect(Schedule::events())->filter(fn ($event) => str_contains($event->command ?? '', 'operations:monitor --notify'));
    expect($events)->toHaveCount(1)->and($events->first()->expression)->toBe('* * * * *')
        ->and($events->first()->withoutOverlapping)->toBeTrue()->and($events->first()->expiresAt)->toBe(5);
});

test('scheduled checks report degradation without generating a failure every minute', function () {
    progressJob('deadlines', now()->timestamp - 600);
    $this->artisan('operations:monitor --notify --scheduled --json')
        ->expectsOutputToContain('"status":"degraded"')->assertExitCode(0);
    $this->artisan('operations:monitor --json')
        ->expectsOutputToContain('"status":"degraded"')->assertExitCode(1);
});
