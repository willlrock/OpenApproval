<?php

namespace App\Support;

/**
 * Statuses of an approval request (`approval_requests.status`).
 *
 * The values are stored in the database and returned by the API as is;
 * the database check constraint lists the same set. Statuses of approvals,
 * tranches, accounts and broadcasts are separate and not listed here.
 * Frontend copy: resources/js/lib/requestLabels.ts.
 */
final class RequestStatus
{
    public const DRAFT = 'draft';

    public const PENDING_APPROVAL = 'pending_approval';

    public const APPROVAL_PAUSED = 'approval_paused';

    public const REVISION_REQUESTED = 'revision_requested';

    public const PENDING_SUPPLY = 'pending_supply';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    public const PAID = 'paid';

    public const CANCELLED = 'cancelled';

    public const ALL = [
        self::DRAFT, self::PENDING_APPROVAL, self::APPROVAL_PAUSED, self::REVISION_REQUESTED,
        self::PENDING_SUPPLY, self::APPROVED, self::REJECTED, self::PAID, self::CANCELLED,
    ];

    /** The approval route is running or waits for its recovery. */
    public const IN_APPROVAL = [self::PENDING_APPROVAL, self::APPROVAL_PAUSED];

    /** Not finished yet: the request is still moving through approval, revision or supply. */
    public const OPEN = [self::PENDING_APPROVAL, self::APPROVAL_PAUSED, self::REVISION_REQUESTED, self::PENDING_SUPPLY];

    /** Returned to the author, who may resubmit a revised version. */
    public const RETURNED = [self::REJECTED, self::REVISION_REQUESTED];

    /** Approved for payment: the finance cabinet works with these. */
    public const FINANCIAL = [self::APPROVED, self::PAID];

    /** Stopped without approval: the request will not be paid. */
    public const STOPPED = [self::REJECTED, self::CANCELLED];

    /** Supplier details may change: the request is with supply or was rejected. */
    public const SUPPLIER_EDITABLE = [self::PENDING_SUPPLY, self::REJECTED];
}
