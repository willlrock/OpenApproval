<?php

namespace App\Services;

use App\Models\ApprovalRequest;
use App\Models\User;
use App\Support\RequestStatus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use SergiX44\Nutgram\Nutgram;

class RequestDeletion
{
    public function restore(int $id, User $actor): void
    {
        DB::transaction(function () use ($id, $actor) {
            app(ApprovalParticipantPolicy::class)->lockWorkflow();
            $actor = $actor->fresh();
            abort_unless($actor?->isApproved() && $actor->isAdmin(), 403);
            $request = ApprovalRequest::onlyTrashed()->lockForUpdate()->findOrFail($id);
            $request->restore();
            if (! app(AuthorRequestCancellation::class)->cancelIfRestoredWithInactiveAuthor($request, $actor)) {
                // A new generation prevents old in-flight workers closing the restored notice.
                app(RequestHistory::class)->archive($request);
                $request->update(['revision' => $request->revision + 1]);
                app(ApprovalRouteRecovery::class)->reconcileRestored($request, $actor);
            }
            if ($request->status === RequestStatus::PENDING_APPROVAL) {
                app(RequestCreationNotifier::class)->schedule($request);
            }
            app(RequestAuditTrail::class)->record($request, $actor, 'request_restored', ['status' => $request->status]);
        });
    }

    /**
     * Soft-deletes the request (children and document files stay for restoration)
     * and tells the approver whose turn it was that no decision is needed any more.
     */
    public function delete(int $id, User $user): void
    {
        $waitingApprover = DB::transaction(function () use ($id, $user) {
            app(ApprovalParticipantPolicy::class)->lockParticipants([$user->id]);
            $user = User::findOrFail($user->id);
            $request = ApprovalRequest::query()->lockForUpdate()->findOrFail($id);
            if (! app(\App\Policies\ApprovalRequestPolicy::class)->delete($user, $request)) {
                throw ValidationException::withMessages(['error' => 'Эту заявку удалить нельзя: она уже обработана или содержит оплаченные транши.']);
            }
            $waitingApprover = $request->status === RequestStatus::PENDING_APPROVAL
                ? $request->approvals()->with('approver')->where('level', $request->expected_approval_level)
                    ->where('status', 'pending')->first()?->approver
                : null;
            $request->delete();
            app(RequestAuditTrail::class)->record($request, $user, 'request_deleted', ['status' => $request->status]);

            return $waitingApprover;
        });

        if ($waitingApprover?->telegram_id) {
            try {
                app(TelegramNotificationMessage::class)->sendTranslated(
                    app(Nutgram::class), 'bot.del_approver_notice', ['id' => $id, 'name' => $user->full_name ?? ''],
                    $waitingApprover->lang ?? 'ru', $waitingApprover->telegram_id
                );
            } catch (\Throwable $e) {
                Log::warning('Failed to notify approver about deleted request: '.$e->getMessage());
            }
        }
    }
}
