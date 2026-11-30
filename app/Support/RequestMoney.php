<?php

namespace App\Support;

use Illuminate\Validation\ValidationException;

class RequestMoney
{
    public const MAX_CENTS = RequestAmount::MAX_CENTS;

    public static function lineCents(string|float|int $quantity, string|float|int $price): int
    {
        $cents = RequestAmount::lineTotalCents($quantity, $price);
        if ($cents > self::MAX_CENTS) {
            throw ValidationException::withMessages(['items' => 'Проверьте итоговую сумму заявки.']);
        }

        return $cents;
    }
}
