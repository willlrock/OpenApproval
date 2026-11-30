<?php

namespace App\Support;

use Carbon\CarbonInterface;

final class ManagementEffectiveDate
{
    public static function label(?string $mode, ?CarbonInterface $date = null, ?CarbonInterface $approvalDate = null): string
    {
        if ($mode === 'specific_date' && $date) {
            return 'С '.$date->format('d.m.Y');
        }

        return $approvalDate
            ? 'Со дня утверждения ('.$approvalDate->format('d.m.Y').')'
            : 'Со дня утверждения';
    }
}
