<?php

namespace App\Services;

use App\Support\RequestMoney;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class RequestItemsTable
{
    public function parse(string $path, string $name, bool $supply = false, int $remaining = 100, string $lang = 'ru'): array
    {
        $rows = app(TabularFileReader::class)->rows($path, $name, 100, $lang);
        if (! $rows || count($rows) > $remaining) {
            throw ValidationException::withMessages(['file' => __('bot.table_items_limit', [], $lang)]);
        }
        $items = [];
        $errors = [];
        foreach ($rows as $row) {
            $item = ['name' => trim((string) ($row['name'] ?? $row['наименование'] ?? $row['название'] ?? '')),
                'description' => (string) ($row['description'] ?? $row['описание'] ?? ''),
                'quantity' => $this->number($row['quantity'] ?? $row['количество'] ?? 1)];
            if (! $supply) {
                $item['price_per_unit'] = $this->number($row['price'] ?? $row['price_per_unit'] ?? $row['цена'] ?? '');
            }
            $rules = ['name' => 'required|string|max:255', 'description' => 'nullable|string|max:2000', 'quantity' => 'required|numeric|min:0.001|max:100000000|decimal:0,3'];
            if (! $supply) {
                $rules['price_per_unit'] = 'required|numeric|min:0|max:1000000000|decimal:0,2';
            }
            $validation = Validator::make($item, $rules, [
                'required' => __('bot.table_required', [], $lang), 'numeric' => __('bot.table_numeric', [], $lang),
                'string' => __('bot.table_text', [], $lang), 'min.numeric' => __('bot.table_min', [], $lang),
                'max.numeric' => __('bot.table_max_number', [], $lang), 'max.string' => __('bot.table_max_text', [], $lang),
                'decimal' => __('bot.table_decimal', [], $lang),
            ], ['name' => __('bot.table_name', [], $lang), 'quantity' => __('bot.table_quantity', [], $lang),
                'price_per_unit' => __('bot.table_price', [], $lang), 'description' => __('bot.table_description', [], $lang)]);
            if ($validation->fails()) {
                $errors[] = __('bot.table_row_error', ['row' => $row['_row'], 'errors' => implode(' ', $validation->errors()->all())], $lang);

                continue;
            }
            if (! $supply) {
                try {
                    $item['total_price'] = RequestMoney::lineCents($item['quantity'], $item['price_per_unit']) / 100;
                } catch (ValidationException) {
                    $errors[] = __('bot.table_row_error', ['row' => $row['_row'], 'errors' => __('bot.table_total_overflow', [], $lang)], $lang);

                    continue;
                }
                $item['price_per_unit'] = (float) $item['price_per_unit'];
            }
            $item['quantity'] = (float) $item['quantity'];
            $items[] = $item;
        }
        if ($errors) {
            throw ValidationException::withMessages(['file' => array_slice($errors, 0, 10)]);
        }

        return $items;
    }

    private function number(mixed $value): string
    {
        return str_replace(',', '.', preg_replace('/[\s\p{Z}]+/u', '', (string) $value));
    }
}
