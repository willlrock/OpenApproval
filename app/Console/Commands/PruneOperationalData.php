<?php

namespace App\Console\Commands;

use App\Services\OperationalDataRetention;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class PruneOperationalData extends Command
{
    protected $signature = 'operations:prune {--apply : Apply the approved retention policy; otherwise report only}';

    protected $description = 'Prune expired operational data and compact completed delivery payloads while keeping deduplication keys';

    public function handle(OperationalDataRetention $retention): int
    {
        $apply = (bool) $this->option('apply');
        $lock = Cache::lock('operations:retention', 900);
        if (! $lock->get()) {
            $this->info('Retention is already running; skipped.');

            return self::SUCCESS;
        }
        try {
            foreach ($retention->run($apply) as $name => $count) {
                $this->line($name.': '.$count);
            }
            $this->info($apply ? 'Approved retention applied. Business records and delivery keys preserved.' : 'Dry run. Nothing changed. Use --apply to apply the approved policy.');
        } finally {
            $lock->release();
        }

        return self::SUCCESS;
    }
}
