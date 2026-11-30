// Request statuses as stored and sent by the server (App\Support\RequestStatus).
// Approval, tranche and account statuses are separate and not listed here.
export const RequestStatus = {
    DRAFT: 'draft',
    PENDING_APPROVAL: 'pending_approval',
    APPROVAL_PAUSED: 'approval_paused',
    REVISION_REQUESTED: 'revision_requested',
    PENDING_SUPPLY: 'pending_supply',
    APPROVED: 'approved',
    REJECTED: 'rejected',
    PAID: 'paid',
    CANCELLED: 'cancelled',
} as const;

export type RequestStatusValue =
    (typeof RequestStatus)[keyof typeof RequestStatus];

// Approved for payment: the finance cabinet works with these (RequestStatus::FINANCIAL).
export const financialRequestStatuses: readonly string[] = [
    RequestStatus.APPROVED,
    RequestStatus.PAID,
];

export function isFinancialRequestStatus(status: string): boolean {
    return financialRequestStatuses.includes(status);
}

export const requestStatusLabels: Record<string, string> = {
    [RequestStatus.DRAFT]: 'Черновик',
    [RequestStatus.APPROVAL_PAUSED]: 'Согласование приостановлено',
    [RequestStatus.PENDING_APPROVAL]: 'На согласовании',
    [RequestStatus.APPROVED]: 'Утверждена',
    [RequestStatus.REVISION_REQUESTED]: 'На доработке',
    [RequestStatus.PENDING_SUPPLY]: 'В снабжении',
    [RequestStatus.REJECTED]: 'Отклонена',
    [RequestStatus.CANCELLED]: 'Отменена',
    [RequestStatus.PAID]: 'Оплачена',
};

// «Статус» filter options of a request list, labelled from the dictionary above.
export function requestStatusOptions(
    statuses: readonly RequestStatusValue[],
): { value: string; label: string }[] {
    return statuses.map((value) => ({
        value,
        label: requestStatusLabels[value],
    }));
}

export const requestTypeLabels: Record<string, string> = {
    approval: 'Расходная заявка',
    expense: 'Расходная заявка',
    supply: 'Заявка на снабжение',
    management_document: 'Приказ / постановление',
};

// Short names for table badges, filters and draft cards.
export const requestTypeShortLabels: Record<string, string> = {
    approval: 'Расход',
    expense: 'Расход',
    supply: 'Снабжение',
    management_document: 'Приказ / постановление',
};

// «Тип» filter of the request lists.
export const requestTypeFilterOptions = [
    { value: 'all', label: 'Все типы' },
    { value: 'approval', label: requestTypeShortLabels.approval },
    { value: 'supply', label: requestTypeShortLabels.supply },
    {
        value: 'management_document',
        label: requestTypeShortLabels.management_document,
    },
];

export function requestTypeShortLabel(type: string | null | undefined): string {
    return requestTypeShortLabels[type ?? ''] ?? 'Расход';
}
