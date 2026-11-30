<?php

namespace App\Console\Commands;

use App\Services\SupplierIdentityConstraints;
use DomainException;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class CheckSupplierIdentity extends Command
{
    protected $signature = 'suppliers:identity-check {--install : Explicitly install PostgreSQL unique indexes after a locked clean check}';

    protected $description = 'Read-only supplier collision report; optional bounded, atomic PostgreSQL constraint installation';

    public function handle(SupplierIdentityConstraints $constraints): int
    {
        try {
            $report = $this->option('install') ? $constraints->install() : $constraints->report();
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

            return $report['collisions'] === [] && $report['normalization_mismatches'] === [] ? self::SUCCESS : self::FAILURE;
        } catch (DomainException $error) {
            $this->error($error->getMessage());
        } catch (\Throwable $error) {
            Log::error('Supplier identity check failed', ['exception_class' => $error::class, 'install' => (bool) $this->option('install')]);
            $this->error('Supplier identity check failed. Any installation was rolled back; check database access, lock contention and server logs.');
        }

        return self::FAILURE;
    }
}
