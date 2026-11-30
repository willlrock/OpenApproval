<?php

use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

test('minute dispatchers retain overlap protection and recover an abandoned mutex within five minutes', function (string $driver) {
    config(['cache.default' => $driver]);
    if ($driver === 'database' && DB::getDriverName() === 'pgsql') {
        // Real scheduler locks use autocommit. PostgreSQL marks the surrounding
        // RefreshDatabase transaction aborted when DatabaseLock catches a
        // contended INSERT before its fallback UPDATE. Keep that framework
        // transaction artefact out of the actual persistent-lock assertion.
        config([
            'database.connections.scheduler_cache' => config('database.connections.pgsql'),
            'cache.stores.database.connection' => 'scheduler_cache',
            'cache.stores.database.lock_connection' => 'scheduler_cache',
        ]);
    }
    Carbon::setTestNow(now()->startOfMinute());
    Artisan::call('schedule:list');
    $events = collect(Schedule::events())->filter(fn ($event) => $event->description === 'operations:heartbeat'
        || str_contains($event->command ?? '', 'requests:notify-created')
        || str_contains($event->command ?? '', 'requests:deliver-effects'));
    expect($events)->toHaveCount(3);
    foreach ($events as $event) {
        expect($event->withoutOverlapping)->toBeTrue()->and($event->expiresAt)->toBe(5);
        $event->mutex->forget($event);
        expect($event->mutex->create($event))->toBeTrue()
            ->and($event->mutex->create($event))->toBeFalse();
        $this->travel(4)->minutes();
        expect($event->mutex->create($event))->toBeFalse();
        $this->travel(2)->minutes();
        expect($event->mutex->create($event))->toBeTrue()
            ->and($event->mutex->create($event))->toBeFalse();
        $event->mutex->forget($event);
    }
    Cache::flush();
    Carbon::setTestNow();
    DB::purge('scheduler_cache');
})->with(['database', 'file']);
