<?php

namespace App\Jobs\Deadline;

use App\Models\ApprovalRequest;
use App\Models\RequestTranche;
use App\Models\Role;
use App\Services\DeadlineNotifier;
use App\Support\RequestStatus;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Этап 4: «Просрочка».
 * Помечает заявки is_overdue=true и пингует ответственных + админов.
 * Покрывает: оплату (deadline_date / tranche.due_date), поставку
 * (deadline_from_supplier).
 */
class NotifyOverdueRequestsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct()
    {
        $this->onQueue(config('deadlines.queue', 'deadlines'));
    }

    public function handle(DeadlineNotifier $notifier): void
    {
        $sent = 0;
        $overdue = ApprovalRequest::query()->select('approval_requests.id')
            ->where(fn ($query) => $query->overduePayment(includeRejected: true)->orWhere(fn ($supply) => $supply->overdueSupply()));
        $flagged = ApprovalRequest::query()->where('is_overdue', false)
            ->whereIn('id', clone $overdue)->toBase()->update(['is_overdue' => true]);
        $cleared = ApprovalRequest::query()->where('is_overdue', true)
            ->whereNotIn('id', $overdue)->toBase()->update(['is_overdue' => false]);

        // 1) Просрочка оплаты по заявке
        $payment = ApprovalRequest::query()
            ->unscheduledPayment()->overduePayment()
            ->lazyById();

        foreach ($payment as $req) {
            $params = [
                'id' => $req->id,
                'name' => $req->name ?? '—',
                'date' => $req->deadline_date->format('d.m.Y'),
            ];
            $role = $req->transaction_type === 'cash' ? 'treasurer' : 'accountant';

            $sent += $notifier->sendToRoles([$role], 'bot.dl_overdue_payment', $params, $req->project_id);
            $sent += $notifier->sendToRoles(Role::ADMINISTRATIVE, 'bot.dl_overdue_admin_summary', [
                ...$params,
                'deadline_kind' => 'payment',
            ]);

        }

        // 2) Просрочка поставки
        $supply = ApprovalRequest::query()
            ->with(['applicant', 'supplyApplicant'])
            ->overdueSupply()
            ->lazyById();

        foreach ($supply as $req) {
            $params = [
                'id' => $req->id,
                'name' => $req->name ?? '—',
                'date' => $req->deadline_from_supplier->format('d.m.Y'),
            ];

            $sent += $notifier->sendToSupplyParticipants($req, $params, overdue: true);

            $sent += $notifier->sendToRoles(Role::ADMINISTRATIVE, 'bot.dl_overdue_admin_summary', [
                ...$params,
                'deadline_kind' => 'supply',
            ]);

        }

        // 3) Просрочка отдельных траншей
        $tranches = RequestTranche::query()
            ->with('approvalRequest')
            ->overdue()
            ->lazyById();

        foreach ($tranches as $tranche) {
            $req = $tranche->approvalRequest;
            if (! $req || $req->status !== RequestStatus::APPROVED) {
                continue;
            }

            $role = $req->transaction_type === 'cash' ? 'treasurer' : 'accountant';
            $params = [
                'id' => $req->id,
                'tranche_id' => $tranche->id,
                'reason' => $tranche->failure_reason ?: '—',
                'amount' => number_format((float) $tranche->amount, 2, '.', ' '),
                'currency' => $req->currency ?? '',
                'date' => ($tranche->due_date ?? $req->deadline_date)->format('d.m.Y'),
            ];

            $sent += $notifier->sendToRoles([$role], $tranche->status === 'failed' ? 'bot.dl_overdue_rejected_tranche' : 'bot.dl_overdue_tranche', $params, $req->project_id);

        }

        Log::info("NotifyOverdueRequestsJob done: messages_sent={$sent}, flagged_overdue={$flagged}, cleared_overdue={$cleared}");
    }
}
