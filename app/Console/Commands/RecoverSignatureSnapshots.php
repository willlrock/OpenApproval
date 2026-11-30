<?php

namespace App\Console\Commands;

use App\Services\SignatureSnapshotRecovery;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class RecoverSignatureSnapshots extends Command
{
    protected $signature = 'signatures:recover-snapshots {--apply : Delete mature unreferenced generated snapshots after a fresh locked check}';

    protected $description = 'Preview recovery of orphan signature snapshots after process crashes; preserve current and archived references';

    public function handle(SignatureSnapshotRecovery $recovery): int
    {
        try {
            $this->line(json_encode($recovery->run((bool) $this->option('apply')), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));

            return self::SUCCESS;
        } catch (\Throwable $error) {
            Log::error('signatures.snapshot_recovery_failed', ['exception_class' => $error::class]);
            $this->error('Snapshot recovery stopped. Inspect storage/history integrity and maintenance locks; earlier file deletions may have completed. Run preview before retrying.');

            return self::FAILURE;
        }
    }
}
