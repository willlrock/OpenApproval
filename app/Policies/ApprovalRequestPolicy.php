<?php

namespace App\Policies;

use App\Models\ApprovalRequest;
use App\Models\User;
use App\Services\ApprovalParticipantPolicy;
use App\Services\ApprovalRequestAccess;
use App\Support\RequestStatus;

class ApprovalRequestPolicy
{
    public function view(User $user, ApprovalRequest $request): bool
    {
        return app(ApprovalRequestAccess::class)->canView($request, $user);
    }

    public function manageSupply(User $user, ApprovalRequest $request): bool
    {
        $user = $user->fresh();

        return $user && $user->isApproved() && $user->isSupplyDirector()
            && ($user->isSuperAdmin() || $user->projects()->where('projects.id', $request->project_id)->where('is_active', true)->exists());
    }

    public function revise(User $user, ApprovalRequest $request): bool
    {
        return $user->fresh()->isApproved() && $request->applicant_id === $user->id
            && in_array($request->status, RequestStatus::RETURNED, true)
            && in_array($request->type, ['approval', 'supply'], true)
            && ! $request->supply_applicant_id && ! $request->tranches()->where('status', 'paid')->exists();
    }

    /** Statuses in which a request has not been approved yet and may still be withdrawn. */
    public const DELETABLE_STATUSES = [RequestStatus::PENDING_SUPPLY, RequestStatus::PENDING_APPROVAL, RequestStatus::REJECTED, RequestStatus::CANCELLED];

    public function delete(User $user, ApprovalRequest $request): bool
    {
        $user = $user->fresh();

        return (bool) $user && self::allowsDeletion($user, $request, $request->tranches()->where('status', 'paid')->exists());
    }

    /**
     * The single deletion rule. Lists pass a preloaded paid-tranche flag so
     * that showing the button does not cost a query per row.
     */
    public static function allowsDeletion(User $user, ApprovalRequest $request, bool $hasPaidTranche): bool
    {
        return $user->isApproved()
            && ($user->isAdmin() || $request->applicant_id === $user->id)
            && in_array($request->status, self::DELETABLE_STATUSES, true)
            && ! $hasPaidTranche;
    }

    /** «На доработку» — только для обычных заявок без участия снабжения. */
    public static function allowsRequestChanges(ApprovalRequest $request): bool
    {
        return ! $request->isManagementDocument() && ! $request->supply_applicant_id;
    }

    /** Добавить согласующего может только последний в цепочке (см. ApprovalWorkflow::addApprover). */
    public static function allowsAddingApprover(ApprovalRequest $request): bool
    {
        return ! $request->isManagementDocument()
            && $request->expected_approval_level !== null
            && $request->approvals->where('level', '>', $request->expected_approval_level)->isEmpty();
    }

    public static function allowsCopy(User $user, ApprovalRequest $request): bool
    {
        return $request->applicant_id === $user->id && in_array($request->type, ['approval', 'supply'], true);
    }

    public function recordDelivery(User $user, ApprovalRequest $request): bool
    {
        return $request->type === 'approval' && $request->supply_applicant_id !== null
            && in_array($request->status, RequestStatus::FINANCIAL, true)
            && $this->manageSupply($user, $request);
    }

    public function approve(User $user, ApprovalRequest $request): bool
    {
        return $request->status === RequestStatus::PENDING_APPROVAL
            && app(ApprovalParticipantPolicy::class)->canDecide($request, $user)
            && $request->approvals()->where('level', $request->expected_approval_level)
                ->where('approver_id', $user->id)->where('status', 'pending')->exists();
    }
}
