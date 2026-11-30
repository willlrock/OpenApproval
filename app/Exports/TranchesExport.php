<?php

namespace App\Exports;

use App\Models\RequestTranche;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;

class TranchesExport extends \PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder implements \Maatwebsite\Excel\Concerns\WithCustomValueBinder, \Maatwebsite\Excel\Concerns\WithEvents, \Maatwebsite\Excel\Concerns\WithStrictNullComparison, FromQuery, WithHeadings, WithMapping
{
    use BindsTextSafely;

    protected $user;

    public function __construct($user)
    {
        $this->user = $user;
    }

    /** @return \Illuminate\Database\Eloquent\Builder<RequestTranche> */
    public function query(): \Illuminate\Database\Eloquent\Builder
    {
        return RequestTranche::query()
            ->with(['approvalRequest.project', 'approvalRequest.applicant'])
            ->whereIn('approval_request_id', app(\App\Services\ApprovalRequestAccess::class)
                ->financialQuery(\App\Models\ApprovalRequest::query(), $this->user)->select('approval_requests.id'));
    }

    public function headings(): array
    {
        return [
            'ID Заявки',
            'Проект',
            'Заявитель',
            'Поставщик',
            'Сумма',
            'Валюта',
            'Дата дедлайна',
            'Описание транша',
            'Статус оплаты',
            'Дата создания',
        ];
    }

    public function map($tranche): array
    {
        return [
            $tranche->approval_request_id,
            $tranche->approvalRequest->project->name ?? 'N/A',
            $tranche->approvalRequest->applicant->full_name ?? 'N/A',
            $tranche->approvalRequest->supplier_name,
            round((float) $tranche->amount, 2),
            $tranche->approvalRequest->currency,
            $tranche->due_date ? $tranche->due_date->format('d.m.Y') : '—',
            $tranche->comment,
            $tranche->cashStatusLabel('ru') ?? match ($tranche->status) {
                'paid' => 'Оплачен', 'failed' => 'Отклонён', default => 'Ожидает'
            },
            $tranche->created_at->format('d.m.Y H:i'),
        ];
    }
}
