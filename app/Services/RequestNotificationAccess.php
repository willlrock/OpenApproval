<?php

namespace App\Services;

use App\Exceptions\RequestNotificationAccessChanged;
use App\Models\ApprovalRequest;
use App\Models\User;
use App\Support\RequestStatus;

/** Recheck the immutable delivery generation and recipient before each send. */
class RequestNotificationAccess
{
    public function assertCanSend(ApprovalRequest $snapshot, User $recipient, string $purpose = 'view', ?int $expectedRevision = null, ?int $approvalId = null): void
    {
        $request = ApprovalRequest::find($snapshot->id);
        $user = User::find($recipient->id);
        // Never use a formerly linked Telegram destination. Retry selects the
        // current recipient again while keeping completed step keys intact.
        if (! $request || $request->revision !== ($expectedRevision ?? $snapshot->revision)
            || ! $user?->isApproved() || ! $user->telegram_id || $user->telegram_id <= 0
            || (string) $user->telegram_id !== (string) $recipient->telegram_id) {
            throw new RequestNotificationAccessChanged;
        }
        $allowed = match ($purpose) {
            'view' => app(ApprovalRequestAccess::class)->canView($request, $user),
            'recovery' => $request->status === RequestStatus::APPROVAL_PAUSED
                && app(ApprovalRequestAccess::class)->canView($request, $user)
                && app(ApprovalRecoveryAccess::class)->recipients($request)->contains('id', $user->id),
            'decision', 'added' => $request->status === RequestStatus::PENDING_APPROVAL
                && app(ApprovalParticipantPolicy::class)->canDecide($request, $user)
                && ($purpose === 'added' || $request->expected_approval_level === $snapshot->expected_approval_level)
                && $request->approvals()->where('approver_id', $user->id)->where('status', 'pending')
                    ->when($purpose === 'added', fn ($q) => $q->whereKey($approvalId),
                        fn ($q) => $q->where('level', $request->expected_approval_level))->exists(),
            default => false,
        };
        if (! $allowed) {
            throw new RequestNotificationAccessChanged;
        }
    }
}
