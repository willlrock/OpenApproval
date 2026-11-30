<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class OperationalDataRetention
{
    /** @return array<string, int> */
    public function run(bool $apply = false): array
    {
        $results = [];
        $jobs = DB::table('failed_jobs')->where('failed_at', '<', now()->subDays(config('retention.failed_jobs_days')));
        $recoveries = DB::table('web_password_recoveries')->where('expires_at', '<', now());
        $broadcasts = DB::table('telegram_broadcasts')->where('status', 'completed')->whereNotNull('report_sent_at')
            ->where('report_sent_at', '<', now()->subDays(config('retention.completed_broadcast_days')));
        foreach (['failed_jobs' => [$jobs, 'id'], 'expired_recoveries' => [$recoveries, 'user_id'], 'completed_broadcasts' => [$broadcasts, 'id']] as $name => [$query, $key]) {
            $results[$name] = $apply ? $this->process($query, $key) : $query->count();
        }
        $effects = DB::table('request_effects')->where('event', '!=', 'delivered')
            ->where('completed_at', '<', now()->subDays(config('retention.completed_delivery_days')))
            ->where(fn (Builder $query) => $query->whereRaw('CAST(payload AS TEXT) <> ?', ['{}'])->orWhereRaw('CAST(completed_steps AS TEXT) <> ?', ['[]'])->orWhereNotNull('last_attempt_at'));
        $notices = DB::table('request_creation_notifications')->where('delivered_at', '<', now()->subDays(config('retention.completed_delivery_days')))
            ->where(fn (Builder $query) => $query->whereRaw('CAST(completed_steps AS TEXT) <> ?', ['[]'])->orWhereNotNull('last_attempt_at'));
        // Keep terminal rows, revision and unique keys: retries must never redeliver old events.
        $results['compacted_effects'] = $apply ? $this->process($effects, 'id', ['payload' => '{}', 'completed_steps' => '[]', 'last_attempt_at' => null]) : $effects->count();
        $results['compacted_notifications'] = $apply ? $this->process($notices, 'approval_request_id', ['completed_steps' => '[]', 'last_attempt_at' => null]) : $notices->count();
        $cache = app(TelegramFileCache::class)->pruneExpired(config('retention.telegram_cache_days'), $apply, config('retention.max_rows_per_run'));

        return $results + ['telegram_cache_files' => $cache['files'], 'telegram_cache_bytes' => $cache['bytes']];
    }

    private function process(Builder $query, string $key, ?array $changes = null): int
    {
        $count = 0;
        $processed = 0;
        $last = 0;
        $max = max(1, (int) config('retention.max_rows_per_run'));
        $batch = max(1, min(1000, (int) config('retention.batch_size')));
        while ($processed < $max) {
            $ids = (clone $query)->where($key, '>', $last)->orderBy($key)->limit(min($batch, $max - $processed))->pluck($key);
            if ($ids->isEmpty()) {
                break;
            }
            $last = $ids->last();
            $processed += $ids->count();
            // Repeat eligibility in the mutation: a token may have been renewed since selection.
            $eligible = (clone $query)->whereIn($key, $ids);
            $count += $changes === null ? $eligible->delete() : $eligible->update($changes);
        }

        return $count;
    }
}
