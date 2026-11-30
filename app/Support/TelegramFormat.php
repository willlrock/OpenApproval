<?php

namespace App\Support;

/**
 * Number formats used in Telegram messages: two decimals, a point and a space
 * between thousands (2 345 678.50). Text-only, so the bot never sends
 * locale-dependent output. The website formats on the client (requestPresentation.ts).
 */
class TelegramFormat
{
    public static function amount(mixed $value): string
    {
        return number_format((float) $value, 2, '.', ' ');
    }

    /** "2 345 678.50 UZS"; the currency is omitted when unknown. */
    public static function money(mixed $value, ?string $currency): string
    {
        return trim(self::amount($value).' '.($currency ?? ''));
    }
}
