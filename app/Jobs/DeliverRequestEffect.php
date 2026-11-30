<?php

namespace App\Jobs;

use App\Exceptions\RequestEffectDeliveryDeferred;
use App\Services\RequestEffects;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class DeliverRequestEffect implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    public int $timeout = 60;

    public int $uniqueFor = 600;

    public function __construct(public int $effectId, bool $rendersManagementPdf = false)
    {
        if ($rendersManagementPdf) {
            $this->timeout = self::managementPdfTimeout((int) config('management_documents.conversion_timeout'));
            $this->uniqueFor = max($this->uniqueFor, $this->timeout + 30);
        }
    }

    public static function managementPdfTimeout(int $converterTimeout): int
    {
        return 2 * max(1, $converterTimeout) + 45;
    }

    public function uniqueId(): string
    {
        return (string) $this->effectId;
    }

    public function backoff(): array
    {
        return [15, 60, 180, 600];
    }

    public function handle(RequestEffects $effects): void
    {
        try {
            $effects->deliver($this->effectId);
        } catch (RequestEffectDeliveryDeferred) {
            // Completed recipients are checkpointed; resume without reporting
            // a normal time-slice as a failed delivery or repeating their PDFs.
            $this->release(15);
        }
    }
}
