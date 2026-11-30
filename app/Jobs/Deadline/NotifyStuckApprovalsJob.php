<?php

namespace App\Jobs\Deadline;

use App\Models\RequestApproval;
use App\Models\User;
use App\Services\ApprovalParticipantPolicy;
use App\Services\DeadlineNotifier;
use App\Support\RequestStatus;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Этап 1: «Согласование зависло».
 * Напоминает текущему согласующему, если этап длится дольше stuck_after_hours.
 */
class NotifyStuckApprovalsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct()
    {
        $this->onQueue(config('deadlines.queue', 'deadlines'));
    }

    public function handle(DeadlineNotifier $notifier): void
    {
        $policy = app(ApprovalParticipantPolicy::class);
        $cooldownHours = (int) config('deadlines.cooldown_hours', 12);

        $cooldownThreshold = Carbon::now()->subHours($cooldownHours);

        $approvals = RequestApproval::query()
            ->with(['approver', 'approvalRequest'])
            ->stuck()
            ->select('request_approvals.*')
            ->selectRaw(RequestApproval::stageStartedSql().' as stage_started_at')
            ->where(function ($q) use ($cooldownThreshold) {
                $q->whereNull('notified_at')
                    ->orWhere('notified_at', '<=', $cooldownThreshold);
            })
            ->get();

        $remindCount = 0;

        foreach ($approvals as $approval) {
            $request = $approval->approvalRequest;
            $approver = $approval->approver;

            if (! $request || ! $approver || ! $policy->canDecide($request, $approver)) {
                continue;
            }

            $stageStartedAt = Carbon::parse($approval->stage_started_at);
            $hoursStuck = (int) $stageStartedAt->diffInHours(Carbon::now());

            $delivered = $notifier->send($approver, 'bot.dl_stuck_approver', [
                'id' => $request->id,
                'approval_id' => $approval->id,
                'name' => $request->name ?? '—',
                'hours' => $hoursStuck,
            ], function (User $recipient) use ($request, $approval, $policy) {
                $currentRequest = $request->fresh();
                $currentApproval = $approval->fresh();

                return $currentRequest?->status === RequestStatus::PENDING_APPROVAL
                    && $currentApproval?->status === 'pending'
                    && $currentApproval->level === $currentRequest->expected_approval_level
                    && $currentApproval->approver_id === $recipient->id
                    && $policy->canDecide($currentRequest, $recipient);
            });

            if (! $delivered) {
                continue;
            }

            $approval->notified_at = now();
            $approval->save();
            $remindCount++;
        }

        Log::info("NotifyStuckApprovalsJob done: reminded={$remindCount}");
    }
}
