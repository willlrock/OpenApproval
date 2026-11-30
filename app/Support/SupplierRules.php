<?php

namespace App\Support;

class SupplierRules
{
    public const NAME_MAX = 255;

    public const INN_MAX = 20;

    public const DESCRIPTION_MAX = 500;

    public static function normalize(array $data): array
    {
        foreach (['name', 'inn'] as $field) {
            if (isset($data[$field]) && is_string($data[$field])) {
                $data[$field] = preg_replace('/[\s\p{Z}]+/u', $field === 'inn' ? '' : ' ', $data[$field]);
                $data[$field] = trim($data[$field]);
                if ($field === 'inn' && $data[$field] === '') {
                    $data[$field] = null;
                }
            }
        }

        return $data;
    }

    public static function nameKey(?string $value): string
    {
        return mb_strtolower(self::normalize(['name' => $value ?? ''])['name']);
    }

    public static function innKey(?string $value): string
    {
        return mb_strtolower(self::normalize(['inn' => $value ?? ''])['inn'] ?? '');
    }

    public static function text(): array
    {
        return [
            'name' => 'required|string|max:'.self::NAME_MAX,
            'inn' => 'nullable|string|max:'.self::INN_MAX,
            'description' => 'nullable|string|max:'.self::DESCRIPTION_MAX,
        ];
    }

    public static function messages(): array
    {
        return [
            'name.required' => 'Укажите название поставщика.',
            'name.string' => 'Название поставщика должно быть текстом.',
            'name.max' => 'Название поставщика должно содержать не больше '.self::NAME_MAX.' символов.',
            'name.unique' => 'Поставщик с таким названием уже существует.',
            'inn.string' => 'ИНН должен быть текстом.',
            'inn.max' => 'ИНН должен содержать не больше '.self::INN_MAX.' символов.',
            'inn.unique' => __('suppliers.inn_exists', [], 'ru'),
            'description.string' => 'Описание должно быть текстом.',
            'description.max' => 'Описание должно содержать не больше '.self::DESCRIPTION_MAX.' символов.',
            'is_active.boolean' => 'Выберите корректный статус поставщика.',
        ];
    }

    public static function error(array $data): ?string
    {
        $validation = \Illuminate\Support\Facades\Validator::make($data, self::text(), self::messages());

        return $validation->fails() ? $validation->errors()->first() : null;
    }
}
