<?php

namespace App\Jobs;

use App\Services\OperationalHeartbeat;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class RecordQueueHeartbeat implements ShouldQueue
{
    use Queueable;

    public function handle(): void
    {
        app(OperationalHeartbeat::class)->record('queue');
    }
}
