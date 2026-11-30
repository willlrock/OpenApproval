<?php

namespace App\Support;

final class RequestAmount
{
    public const MAX_CENTS = 999999999999999;

    /**
     * Inputs must satisfy the workflow limits: quantity <= 1e8 (3 decimals),
     * price <= 1e9 (2 decimals), both nonnegative. Scaling these bounded inputs
     * is exact after rounding; their product is calculated with integers only.
     * Oversized lines return a sentinel rejected by the workflow total limit.
     */
    public static function lineTotalCents(int|float|string $quantity, int|float|string $price): int
    {
        // Telegram previews can run before the final workflow validation.
        if (! is_finite((float) $quantity) || ! is_finite((float) $price)
            || $quantity < 0 || $quantity > 100000000 || $price < 0 || $price > 1000000000) {
            return self::MAX_CENTS + 1;
        }
        $units = (int) round((float) $quantity * 1000);
        $cents = (int) round((float) $price * 100);
        if ($cents === 0) {
            return 0;
        }

        $whole = intdiv($units, 1000);
        if ($whole > intdiv(self::MAX_CENTS, $cents)) {
            return self::MAX_CENTS + 1;
        }

        $fraction = intdiv(($units % 1000) * $cents + 500, 1000);

        return min(self::MAX_CENTS + 1, $whole * $cents + $fraction);
    }
}
