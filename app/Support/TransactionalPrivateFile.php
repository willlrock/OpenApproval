<?php

namespace App\Support;

use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

final class TransactionalPrivateFile
{
    public static function deleteOnRollback(string $path): void
    {
        $disk = Storage::disk('local');
        /** @var DatabaseTransactionsManager $transactions */
        $transactions = app('db.transactions');
        // An inner commit can still be followed by an outer rollback.
        foreach ($transactions->getPendingTransactions()->where('connection', DB::connection()->getName()) as $transaction) {
            $transaction->addCallbackForRollback(function () use ($disk, $path): void {
                try {
                    if ($disk->delete($path)) {
                        return;
                    }
                } catch (\League\Flysystem\FilesystemException) {
                    // Preserve the original transaction error.
                }
                Log::warning('Rolled-back private file cleanup failed', ['path' => $path]);
            });
        }
    }
}
