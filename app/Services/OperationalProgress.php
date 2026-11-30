<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Sentry\Severity;
use Sentry\State\HubInterface;
use Throwable;

class OperationalProgress
{
    /** Metrics never include job payloads, request identifiers or exception messages. */
    public function inspect(): array
    {
        $checks = [];
        $connection = (string) config('queue.default');
        $settings = config('queue.connections.'.$connection, []);
        if (($settings['driver'] ?? null) !== 'database') {
            $checks['queues'] = ['status' => 'unsupported', 'reason' => 'database_queue_required'];
        } else {
            foreach (array_unique(config('operations.progress.queues')) as $queue) {
                $checks['queue:'.$queue] = $this->read(fn () => $this->queue($settings, $queue));
            }
        }
        foreach (['request_effects' => 'completed_at', 'request_creation_notifications' => 'delivered_at'] as $table => $completed) {
            $checks['outbox:'.$table] = $this->read(function () use ($table, $completed) {
                $summary = DB::table($table)->whereNull($completed)->selectRaw('COUNT(*) AS pending, MIN(created_at) AS oldest')->first();

                return $this->classify((int) $summary->pending, $summary->oldest === null ? null : max(0, now()->timestamp - CarbonImmutable::parse($summary->oldest)->timestamp), 'outbox');
            });
        }
        $states = array_column($checks, 'status');
        $status = count(array_intersect($states, ['unavailable', 'unsupported'])) > 0 ? 'unavailable'
            : (in_array('degraded', $states, true) ? 'degraded' : 'ok');

        return ['status' => $status, 'checked_at' => now()->toIso8601String(), 'checks' => $checks];
    }

    private function read(callable $read): array
    {
        try {
            return $read();
        } catch (Throwable $error) {
            return ['status' => 'unavailable', 'exception_class' => $error::class];
        }
    }

    private function queue(array $settings, string $queue): array
    {
        $now = now()->timestamp;
        $retry = max(1, (int) $settings['retry_after']);
        $jobs = DB::connection($settings['connection'] ?? null)->table($settings['table'])->where('queue', $queue);
        $ready = (clone $jobs)->where(function (Builder $query) use ($now, $retry) {
            $query->where(fn (Builder $waiting) => $waiting->whereNull('reserved_at')->where('available_at', '<=', $now))
                ->orWhere('reserved_at', '<=', $now - $retry);
        })->selectRaw('COUNT(*) AS pending, MIN(CASE WHEN reserved_at IS NULL THEN available_at ELSE reserved_at + ? END) AS oldest', [$retry])->first();
        $metrics = $this->classify((int) $ready->pending, $ready->oldest === null ? null : max(0, $now - (int) $ready->oldest), 'ready');
        $metrics['delayed_count'] = (clone $jobs)->whereNull('reserved_at')->where('available_at', '>', $now)->count();
        $metrics['reserved_count'] = (clone $jobs)->where('reserved_at', '>', $now - $retry)->count();

        return $metrics;
    }

    private function classify(int $count, ?int $age, string $kind): array
    {
        $ageLimit = max(1, (int) config('operations.progress.'.$kind.'_age_seconds'));
        $countLimit = max(1, (int) config('operations.progress.'.$kind.'_count'));

        return [
            'status' => $count >= $countLimit || ($age !== null && $age >= $ageLimit) ? 'degraded' : 'ok',
            'pending_count' => $count, 'oldest_age_seconds' => $age,
            'age_limit_seconds' => $ageLimit, 'count_limit' => $countLimit,
        ];
    }

    /** Call from the scheduler, never from the delivery queue being monitored. */
    public function notify(array $snapshot): void
    {
        foreach ($snapshot['checks'] as $name => $check) {
            $key = 'operations:progress:'.hash('sha256', config('queue.default').'|'.$name);
            if ($check['status'] === 'ok') {
                if (Cache::pull($key.':incident') !== null) {
                    Cache::forget($key.':alert');
                    Log::info('operations.progress_recovered', ['component' => $name] + $check);
                }

                continue;
            }
            Cache::forever($key.':incident', true);
            if (! Cache::add($key.':alert', true, max(1, (int) config('operations.progress.alert_repeat_seconds')))) {
                continue;
            }
            try {
                Log::warning('operations.progress_degraded', ['component' => $name] + $check);
                if (config('sentry.dsn')) {
                    $hub = app(HubInterface::class);
                    $hub->withScope(function (\Sentry\State\Scope $scope) use ($hub, $name, $check) {
                        $scope->setTag('operational_component', $name);
                        $scope->setContext('operational_progress', $check);
                        $hub->captureMessage('operations.progress_degraded', Severity::warning());
                    });
                }
            } catch (Throwable $error) {
                Cache::forget($key.':alert');
                throw $error;
            }
        }
    }
}
