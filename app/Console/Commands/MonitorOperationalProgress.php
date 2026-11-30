<?php

namespace App\Console\Commands;

use App\Services\OperationalProgress;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class MonitorOperationalProgress extends Command
{
    protected $signature = 'operations:monitor {--json : Print structured metrics} {--notify : Emit deduplicated operational alerts and recovery logs} {--scheduled : Report degraded checks through alerts without failing the scheduler}';

    protected $description = 'Check ready work in each database queue and unfinished request notifications';

    public function handle(OperationalProgress $progress): int
    {
        $snapshot = $progress->inspect();
        if ($this->option('notify')) {
            try {
                $progress->notify($snapshot);
            } catch (Throwable $error) {
                Log::error('operations.progress_notification_failed', ['exception_class' => $error::class]);
                $snapshot['status'] = 'unavailable';
                $snapshot['notification_status'] = 'failed';
            }
        }
        if ($this->option('json')) {
            $this->line(json_encode($snapshot, JSON_THROW_ON_ERROR));
        } else {
            $this->line('Operational progress: '.$snapshot['status']);
            foreach ($snapshot['checks'] as $name => $check) {
                $this->line($name.': '.json_encode($check, JSON_THROW_ON_ERROR));
            }
        }

        return match ($snapshot['status']) {
            'ok' => self::SUCCESS,
            'degraded' => $this->option('scheduled') ? self::SUCCESS : self::FAILURE,
            default => self::INVALID,
        };
    }
}
