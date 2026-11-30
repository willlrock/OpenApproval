<?php

namespace App\Exports;

use App\Models\ApprovalRequest;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;

class RequestItemsExport extends \PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder implements \Maatwebsite\Excel\Concerns\WithCustomValueBinder, \Maatwebsite\Excel\Concerns\WithEvents, \Maatwebsite\Excel\Concerns\WithStrictNullComparison, FromCollection, WithHeadings, WithMapping
{
    use BindsTextSafely;

    protected ApprovalRequest $request;

    private int $index = 0;

    public function __construct(ApprovalRequest $request)
    {
        $this->request = $request;
    }

    /**
     * Shared HTTP response for every "download items" button. Callers apply their
     * own access rules before calling this.
     */
    public static function download(ApprovalRequest $request)
    {
        if ($request->items->isEmpty()) {
            return back()->withErrors(['error' => 'У заявки нет позиций для экспорта.']);
        }

        return \Maatwebsite\Excel\Facades\Excel::download(new self($request), "request_{$request->id}_items.xlsx");
    }

    public function collection()
    {
        return $this->request->items;
    }

    public function headings(): array
    {
        return [
            '№',
            'Наименование',
            'Описание',
            'Количество',
            'Цена за ед.',
            'Сумма',
        ];
    }

    public function map($item): array
    {
        $this->index++;

        return [
            $this->index,
            $item->name,
            $item->description ?? '',
            (float) $item->quantity,
            $item->price_per_unit !== null ? round((float) $item->price_per_unit, 2) : null,
            $item->total_price !== null ? round((float) $item->total_price, 2) : null,
        ];
    }
}
