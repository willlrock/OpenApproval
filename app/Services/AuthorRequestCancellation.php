<?php

namespace App\Services;

use App\Models\ApprovalRequest;
use App\Models\User;
use App\Support\RequestStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class AuthorRequestCancellation
{
    /** Caller holds the workflow lock and the author's lock in the access transaction. */
    public function accessChanged(User $author, User $actor, ?int $previousRoleId, bool $wasActive): void
    {
        $cause = match (true) {
            $wasActive && ! $author->is_active => 'deactivated',
            $previousRoleId !== $author->role_id => 'role_changed',
            default => null,
        };
        if ($cause === null) {
            return;
        }

        $this->eligibleRequests()->submittedBy($author)->lockForUpdate()
            ->eachById(fn (ApprovalRequest $request) => $this->cancel($request, $actor, $author, $cause));
    }

    /** @return Builder<ApprovalRequest> */
    public function inactiveAuthorRequests(?int $authorId): Builder
    {
        $inactive = fn ($users) => $users->where('users.is_active', false)
            ->when($authorId !== null, fn ($query) => $query->where('users.id', $authorId));

        return $this->eligibleRequests()
            ->where(fn ($requests) => $requests->whereHas('applicant', $inactive)->orWhereHas('supplyApplicant', $inactive))
            ->with(['applicant' => $inactive, 'supplyApplicant' => $inactive]);
    }

    public function cancelForInactiveAuthor(int $requestId, int $authorId, User $actor, bool $notify): bool
    {
        return DB::transaction(function () use ($requestId, $authorId, $actor, $notify): bool {
            app(ApprovalWorkflowLock::class)->acquire();
            $actor = $actor->fresh();
            abort_unless($actor?->isApproved() && $actor->isSuperAdmin(), 403);

            $author = User::where('is_active', false)->lockForUpdate()->find($authorId);
            if ($author === null) {
                return false;
            }

            $request = $this->eligibleRequests()->submittedBy($author)->lockForUpdate()->find($requestId);
            if ($request === null) {
                return false;
            }

            $this->cancel($request, $actor, $author, 'deactivated', $notify, backfill: true);

            return true;
        });
    }

    /** Caller holds the workflow lock and has restored the locked request. */
    public function cancelIfRestoredWithInactiveAuthor(ApprovalRequest $request, User $actor): bool
    {
        if (! $this->eligibleRequests()->whereKey($request->id)->exists()) {
            return false;
        }

        $author = User::whereKey(array_filter([$request->applicant_id, $request->supply_applicant_id]))
            ->where('is_active', false)->orderBy('id')->first();
        if (! $author) {
            return false;
        }

        $this->cancel($request, $actor, $author, 'deactivated');

        return true;
    }

    /** @return Builder<ApprovalRequest> */
    private function eligibleRequests(): Builder
    {
        return ApprovalRequest::whereIn('status', RequestStatus::OPEN)
            ->whereDoesntHave('tranches', fn ($tranches) => $tranches->where('status', 'paid'));
    }

    private function cancel(ApprovalRequest $request, User $actor, User $author, string $cause, bool $notify = true, bool $backfill = false): void
    {
        $details = ['previous_status' => $request->status, 'author_id' => $author->id, 'cause' => $cause];
        if ($backfill) {
            $details['source'] = 'inactive_author_backfill';
        }

        app(RequestHistory::class)->archive($request);
        $request->update([
            'status' => RequestStatus::CANCELLED,
            'revision' => $request->revision + 1,
            'cancellation_reason' => __('notifications.cancellation_author_'.$cause, [], 'ru'),
            'cancelled_by' => $actor->id,
            'cancelled_at' => now(),
            'route_draft' => null,
        ]);
        app(RequestAuditTrail::class)->record($request, $actor, 'request_auto_cancelled', $details);
        if ($notify) {
            app(RequestEffects::class)->record($request, 'cancelled', ['author_access_cause' => $cause]);
        }
    }
}
