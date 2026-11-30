/** Fields every request list row has — mirrors App\Support\RequestListRow. */
export interface RequestListRow {
    id: number;
    type: string;
    name: string;
    status: string;
    currency: string | null;
    total_price: number | null;
    supplier_name: string | null;
    created_at: string;
    project: string | null;
    applicant: string | null;
}

/** «Все заявки», «Мои заявки»: AdminController::formatRequest. */
export interface ApprovalListRow extends RequestListRow {
    description: string;
    transaction_type: string | null;
    approvals_count: number;
    approved_count: number;
    can_delete: boolean;
}

/** Supply queue: SupplyController::formatRequest. */
export interface SupplyListRow extends RequestListRow {
    applicant_phone: string | null;
    items_count: number;
}

/** A project in filter selects and directory forms. */
export interface ProjectOption {
    id: number;
    name: string;
}
