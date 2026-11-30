<?php

namespace App\Services;

use App\Models\ApprovalRequest;
use App\Models\Role;
use App\Models\User;
use App\Support\RequestStatus;

/** Read-only recovery eligibility; no route mutations or notification delivery. */
class ApprovalRecoveryAccess
{
    public function responsibleAvailable(ApprovalRequest $request): bool
    {
        $owner = $request->applicant?->fresh();
        if (! $owner?->isApproved() || ! \App\Models\Project::whereKey($request->project_id)->where('is_active', true)->exists()
            || (! $owner->isAdmin() && ! $owner->projects()->where('projects.id', $request->project_id)->exists())) {
            return false;
        }

        return ! $request->supply_applicant_id || $owner->isSupplyDirector();
    }

    public function canRecover(ApprovalRequest $request, User $actor): bool
    {
        $actor = $actor->fresh();
        if ($request->status !== RequestStatus::APPROVAL_PAUSED || ! $actor?->isApproved()) {
            return false;
        }
        if ($actor->isAdmin()) {
            // Preserve administrative hierarchy when an administrator takes over.
            return $actor->isSuperAdmin() || $request->applicant_id === $actor->id
                || ! $request->applicant?->isAdmin();
        }

        return $request->applicant_id === $actor->id && $this->responsibleAvailable($request);
    }

    public function recipients(ApprovalRequest $request)
    {
        if ($this->responsibleAvailable($request)) {
            return collect([$request->applicant->fresh()]);
        }

        return User::where('account_status', 'approved')->where('is_active', true)
            ->whereHas('roleRelation', fn ($q) => $q->whereIn('name', Role::ADMINISTRATIVE))->get()
            ->filter(fn ($u) => $this->canRecover($request, $u));
    }
}
