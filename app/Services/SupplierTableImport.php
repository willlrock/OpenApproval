<?php

namespace App\Services;

use App\Models\Supplier;
use App\Support\SupplierRules;
use Illuminate\Support\Facades\Validator;

class SupplierTableImport
{
    public function preview(string $path, string $name): array
    {
        $rows = app(TabularFileReader::class)->rows($path, $name, 1000);
        if (! $rows) {
            throw \Illuminate\Validation\ValidationException::withMessages(['file' => 'Файл пуст или не содержит строк данных.']);
        }

        return $this->plan($rows);
    }

    public function plan(array $rows): array
    {
        if (count($rows) > 1000) {
            throw \Illuminate\Validation\ValidationException::withMessages(['file' => 'Не больше 1000 строк данных.']);
        }
        $existing = app(SupplierDirectory::class)->identityIndex();
        $accepted = [];
        $skipped = [];
        foreach ($rows as $index => $row) {
            $number = $row['_row'] ?? $index + 2;
            $inn = trim((string) ($row['inn'] ?? $row['инн'] ?? ''));
            $description = trim((string) ($row['description'] ?? $row['описание'] ?? ''));
            $data = SupplierRules::normalize(['name' => trim((string) ($row['name'] ?? $row['название'] ?? $row['наименование'] ?? '')),
                'inn' => $inn === '' ? null : $inn,
                'description' => $description === '' ? null : $description]);
            $validation = Validator::make($data, SupplierRules::text(), SupplierRules::messages());
            $reason = $validation->fails() ? implode(' ', $validation->errors()->all()) : null;
            if ($row['_uncertain_inn'] ?? false) {
                $reason = 'Длинный числовой ИНН мог потерять точность в Excel. Сохраните ИНН как текст.';
            }
            $key = SupplierRules::nameKey($data['name']);
            $innKey = SupplierRules::innKey($data['inn']);
            if (! $reason && isset($existing['names'][$key])) {
                $reason = 'Поставщик с таким названием уже существует (без учёта регистра).';
            }
            if (! $reason && $innKey !== '' && isset($existing['inns'][$innKey])) {
                $reason = SupplierRules::messages()['inn.unique'];
            }
            if ($reason) {
                $skipped[] = ['row' => $number, 'reason' => $reason];

                continue;
            }
            $existing['names'][$key] = true;
            if ($innKey !== '') {
                $existing['inns'][$innKey] = true;
            }
            $accepted[] = $data + ['_row' => $number];
        }

        return ['accepted' => $accepted, 'skipped' => $skipped, 'total' => count($rows)];
    }

    public function apply(array $rows): array
    {
        return app(SupplierDirectory::class)->importBatch(function () use ($rows) {
            // Recheck duplicates at confirmation: the directory may have changed since preview.
            $plan = $this->plan($rows);
            foreach ($plan['accepted'] as $data) {
                Supplier::create(\Illuminate\Support\Arr::except($data, ['_row']) + ['is_active' => true]);
            }

            return $plan;
        });
    }
}
