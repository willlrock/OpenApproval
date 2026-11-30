<?php

namespace App\Exports;

use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;

trait BindsTextSafely
{
    public function registerEvents(): array
    {
        return [\Maatwebsite\Excel\Events\AfterSheet::class => static function (): void {
            // PhpSpreadsheet's readers also use the global binder. Restore it after export.
            Cell::setValueBinder(new \Maatwebsite\Excel\DefaultValueBinder);
        }];
    }

    public function bindValue(Cell $cell, $value): bool
    {
        if (is_string($value)) {
            $cell->setValueExplicit($value, DataType::TYPE_STRING);

            return true;
        }

        return parent::bindValue($cell, $value);
    }
}
