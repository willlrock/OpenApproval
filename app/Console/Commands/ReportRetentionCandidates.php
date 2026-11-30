<?php

namespace App\Console\Commands;

use App\Services\OperationalDataRetention;
use Illuminate\Console\Command;

class ReportRetentionCandidates extends Command
{
    protected $signature = 'operations:retention-report';

    protected $description = 'Read-only report of expired operational data; never deletes or schedules deletion';

    public function handle(OperationalDataRetention $retention): int
    {
        $counts = $retention->run();
        foreach ($counts as $name => $count) {
            $this->line($name.': '.$count);
        }
        $this->line('Telegram cache: '.$counts['telegram_cache_files'].' files, '.$counts['telegram_cache_bytes'].' bytes');
        $this->info('Read-only report. Nothing deleted. Cache retention age is refreshed on access.');

        return self::SUCCESS;
    }
}
