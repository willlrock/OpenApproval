<?php

namespace App\Services;

use Illuminate\Support\Facades\Validator;

class TelegramPaymentSchedule
{
    public function amount(string $text, float $total, array $previous, bool $last): array
    {
        $text = str_replace(',', '.', trim($text));
        $percent = str_ends_with($text, '%') ? trim(substr($text, 0, -1)) : null;
        $value = $percent ?? preg_replace('/[\s\p{Z}]+/u', '', $text);
        Validator::make(['value' => $value], ['value' => $percent !== null
            ? 'required|numeric|min:0.0001|max:100|decimal:0,4' : 'required|numeric|min:0.01|max:9999999999999|decimal:0,2'])->validate();
        $totalCents = (int) round($total * 100);
        $scaledPercent = $percent !== null ? (int) round((float) $percent * 10000) : null;
        $cents = $scaledPercent !== null
            ? intdiv($totalCents, 1000000) * $scaledPercent + intdiv(($totalCents % 1000000) * $scaledPercent + 500000, 1000000)
            : (int) round((float) $value * 100);
        $remaining = $totalCents - array_sum(array_map(fn ($row) => (int) round($row['amount'] * 100), $previous));
        // A final percentage takes the rounding remainder, at most one cent.
        if ($last && $percent !== null && abs($remaining - $cents) <= 1) {
            $cents = $remaining;
        }
        Validator::make(['value' => $cents], ['value' => 'required|integer|min:1'])->validate();

        return ['amount' => $cents / 100, 'percent' => $percent !== null ? (float) $percent : null];
    }

    public function matches(float $total, array $tranches): bool
    {
        return (int) round($total * 100) === array_sum(array_map(fn ($row) => (int) round($row['amount'] * 100), $tranches));
    }
}
