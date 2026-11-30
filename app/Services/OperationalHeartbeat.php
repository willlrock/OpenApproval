<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class OperationalHeartbeat
{
    public function release(): ?string
    {
        $marker = base_path('.release-sha');

        return is_file($marker) ? trim(file_get_contents($marker)) : null;
    }

    public function component(string $name, ?string $release): string
    {
        if ($release === null) {
            return $name;
        }

        // Web, scheduler and workers run in the same application container.
        return $name.':'.hash('sha256', $release.'|'.gethostname());
    }

    public function record(string $name): void
    {
        DB::table('operational_heartbeats')->upsert(
            [['component' => $this->component($name, $this->release()), 'last_seen_at' => now()]],
            ['component'],
            ['last_seen_at'],
        );
    }
}
