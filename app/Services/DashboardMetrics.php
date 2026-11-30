<?php

namespace App\Services;

use App\Models\ApprovalRequest;
use App\Models\RequestApproval;
use App\Models\RequestTranche;
use App\Models\User;
use App\Support\RequestStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class DashboardMetrics
{
    public const MISSING_CURRENCY = 'Без валюты';

    public function forUser(User $user, array $filters = []): array
    {
        $visible = app(ApprovalRequestAccess::class)->scope(ApprovalRequest::query(), $user);
        $queue = $this->filter(clone $visible, array_intersect_key($filters, ['project_id' => true]));
        $this->filter($visible, $filters);
        $counts = (clone $visible)->selectRaw('status, COUNT(*) as aggregate')->groupBy('status')->pluck('aggregate', 'status')->map(fn ($n) => (int) $n)->all();
        $attention = [
            'overduePayment' => (clone $queue)->overduePayment()->count(),
            'paymentRejected' => (clone $queue)->paymentRejected()->count(),
            'overdueSupply' => (clone $queue)->overdueSupply()->count(),
            'stuckApproval' => (clone $queue)->stuckInApproval()->count(),
        ];
        [$totals, $anomalies] = $this->financialTotals((clone $visible)->financial());

        $paymentRequests = app(ApprovalRequestAccess::class)->scope(ApprovalRequest::query(), $user)->financial();
        $this->filter($paymentRequests, array_intersect_key($filters, ['project_id' => true]));
        $payments = RequestTranche::query()
            ->joinSub($paymentRequests->select('id', 'currency'), 'visible_requests', 'visible_requests.id', '=', 'request_tranches.approval_request_id')
            ->where('request_tranches.status', 'paid');
        $undated = (clone $payments)->whereNull('paid_at')->count();
        $flows = $payments->whereNotNull('paid_at')
            ->when($filters['date_from'] ?? null, fn ($q, $date) => $q->whereDate('paid_at', '>=', $date))
            ->when($filters['date_to'] ?? null, fn ($q, $date) => $q->whereDate('paid_at', '<=', $date))
            ->selectRaw("COALESCE(NULLIF(NULLIF(currency, ''), '0'), ?) AS currency_group, SUM(CAST(ROUND(amount * 100) AS bigint)) AS paid_cents", [self::MISSING_CURRENCY])
            ->groupBy('currency_group')->toBase()->pluck('paid_cents', 'currency_group')->all();
        ksort($flows);

        return ['counts' => $counts, 'paymentActivity' => array_map(fn ($cents) => $cents / 100, $flows), 'undatedPayments' => $undated, 'financialSummary' => $totals, 'attention' => $attention, 'paymentDataIssues' => $anomalies];
    }

    /** @param Builder<ApprovalRequest> $visible */
    private function financialTotals(Builder $visible): array
    {
        $cutoff = today()->toDateString();
        $requests = $visible->select('id', 'currency', 'status', 'deadline_date')
            ->selectRaw('CAST(ROUND(COALESCE(total_price, 0) * 100) AS bigint) AS approved_cents');
        $tranches = RequestTranche::query()->select('approval_request_id', 'status', 'due_date')
            ->selectRaw('CAST(ROUND(amount * 100) AS bigint) AS amount_cents');
        $balances = DB::query()->fromSub($requests, 'requests')
            ->leftJoinSub($tranches, 'tranches', 'tranches.approval_request_id', '=', 'requests.id')
            ->select('requests.id', 'requests.status', 'requests.deadline_date', 'requests.approved_cents')
            ->selectRaw("COALESCE(NULLIF(NULLIF(requests.currency, ''), '0'), ?) AS currency_group", [self::MISSING_CURRENCY])
            ->selectRaw('COUNT(tranches.approval_request_id) AS tranche_count, COALESCE(SUM(tranches.amount_cents), 0) AS scheduled_cents')
            ->selectRaw("SUM(CASE WHEN tranches.status = 'paid' THEN tranches.amount_cents ELSE 0 END) AS paid_cents")
            ->selectRaw("SUM(CASE WHEN requests.status = ? AND tranches.status = 'failed' THEN tranches.amount_cents ELSE 0 END) AS rejected_cents", [RequestStatus::APPROVED])
            ->selectRaw("SUM(CASE WHEN requests.status = ? AND tranches.status = 'pending'
                AND DATE(COALESCE(tranches.due_date, requests.deadline_date)) < ? THEN tranches.amount_cents ELSE 0 END) AS overdue_cents", [RequestStatus::APPROVED, $cutoff])
            ->groupBy('requests.id', 'requests.currency', 'requests.status', 'requests.deadline_date', 'requests.approved_cents');

        $unpaid = DB::query()->fromSub($balances, 'balances')->select('balances.*')
            ->selectRaw('CASE WHEN status = ? AND paid_cents < approved_cents THEN approved_cents - paid_cents ELSE 0 END AS remaining_cents', [RequestStatus::APPROVED]);
        $rows = DB::query()->fromSub($unpaid, 'balances')->select('currency_group')
            ->selectRaw('SUM(approved_cents) AS approved, SUM(paid_cents) AS paid')
            ->selectRaw('SUM(remaining_cents) AS remaining')
            ->selectRaw('SUM(rejected_cents) AS rejected')
            // A tranche schedule takes precedence over the general deadline.
            ->selectRaw('SUM(CASE WHEN tranche_count > 0 THEN overdue_cents
                WHEN DATE(deadline_date) < ? THEN remaining_cents ELSE 0 END) AS overdue', [$cutoff])
            ->selectRaw('SUM(CASE WHEN paid_cents > approved_cents OR (status = ? AND paid_cents < approved_cents)
                OR (tranche_count > 0 AND scheduled_cents <> approved_cents) THEN 1 ELSE 0 END) AS anomalies', [RequestStatus::PAID])
            ->groupBy('currency_group')->get();

        $totals = [];
        $anomalies = 0;
        foreach ($rows as $row) {
            $totals[$row->currency_group] = [
                'approved' => $row->approved / 100,
                'paid' => $row->paid / 100,
                'remaining' => $row->remaining / 100,
                'overdue' => $row->overdue / 100,
                'rejected' => $row->rejected / 100,
            ];
            $anomalies += (int) $row->anomalies;
        }
        ksort($totals);

        return [$totals, $anomalies];
    }

    /**
     * Series for the overview charts, scoped like the rest of the overview.
     * Months follow the period filter (at most 12, the last six by default);
     * the payment schedule looks ahead from today and follows only the project.
     */
    public function charts(User $user, array $filters = []): array
    {
        $months = $this->months($filters);
        $from = $months[0]['start'];
        $until = end($months)['start']->copy()->addMonth();
        $keys = array_column($months, 'key');
        $project = array_intersect_key($filters, ['project_id' => true]);
        $visible = fn () => $this->filter(app(ApprovalRequestAccess::class)->scope(ApprovalRequest::query(), $user), $project);
        $month = fn (string $column) => DB::getDriverName() === 'sqlite' ? "strftime('%Y-%m', {$column})" : "TO_CHAR({$column}, 'YYYY-MM')";
        $currency = "COALESCE(NULLIF(NULLIF(currency, ''), '0'), ?)";

        $money = [];
        $add = function (string $series, $rows) use (&$money, $keys) {
            foreach ($rows as $row) {
                $money[$row->currency_group] ??= ['approved' => array_fill(0, count($keys), 0), 'paid' => array_fill(0, count($keys), 0)];
                $money[$row->currency_group][$series][array_search($row->month_key, $keys, true)] = $row->cents / 100;
            }
        };
        // Within the months, the exact period bounds apply as in the totals above the charts.
        $add('approved', $this->filter($visible()->financial(), $filters)->where('created_at', '>=', $from)->where('created_at', '<', $until)
            ->selectRaw("{$month('created_at')} AS month_key, {$currency} AS currency_group, SUM(CAST(ROUND(COALESCE(total_price, 0) * 100) AS bigint)) AS cents", [self::MISSING_CURRENCY])
            ->groupBy('month_key', 'currency_group')->toBase()->get());
        $add('paid', RequestTranche::query()
            ->joinSub($visible()->financial()->select('id', 'currency'), 'visible_requests', 'visible_requests.id', '=', 'request_tranches.approval_request_id')
            ->where('request_tranches.status', 'paid')->where('paid_at', '>=', $from)->where('paid_at', '<', $until)
            ->when($filters['date_from'] ?? null, fn ($q, $date) => $q->whereDate('paid_at', '>=', $date))
            ->when($filters['date_to'] ?? null, fn ($q, $date) => $q->whereDate('paid_at', '<=', $date))
            ->selectRaw("{$month('paid_at')} AS month_key, {$currency} AS currency_group, SUM(CAST(ROUND(amount * 100) AS bigint)) AS cents", [self::MISSING_CURRENCY])
            ->groupBy('month_key', 'currency_group')->toBase()->get());
        ksort($money);

        return [
            'months' => array_map(fn ($m) => ['key' => $m['key'], 'label' => $m['label']], $months),
            'moneyByMonth' => $money,
            'decisionDays' => $this->decisionDays($visible(), $keys, $from, $until, $filters),
            'paymentsDue' => $this->paymentsDue($visible()),
        ];
    }

    /** @return list<array{key: string, label: string, start: CarbonImmutable}> */
    private function months(array $filters): array
    {
        $to = isset($filters['date_to']) ? CarbonImmutable::parse($filters['date_to']) : CarbonImmutable::now();
        $to = $to->startOfMonth();
        $from = isset($filters['date_from']) ? CarbonImmutable::parse($filters['date_from'])->startOfMonth() : $to->subMonths(5);
        // A period that starts after this month still shows its own month, never an empty axis.
        $to = $to->max($from);
        $from = $from->max($to->subMonths(11));
        $months = [];
        for ($start = $from; $start <= $to; $start = $start->addMonth()) {
            $months[] = ['key' => $start->format('Y-m'), 'label' => $start->locale('ru')->translatedFormat('M Y'), 'start' => $start];
        }

        return $months;
    }

    /**
     * Median days an approver took to decide, by month of the decision made
     * within the period. A stage starts when the previous level approved
     * (RequestApproval::stageStartedSql).
     *
     * @param  Builder<ApprovalRequest>  $visible
     * @return list<array{median: float|null, count: int}>
     */
    private function decisionDays(Builder $visible, array $keys, $from, $until, array $filters): array
    {
        $rows = RequestApproval::query()
            ->whereIn('approval_request_id', $visible->select('id'))
            // A return for revision is stored as `rejected` with a «На доработку» comment.
            ->whereIn('status', ['approved', 'rejected'])
            ->where('action_date', '>=', $from)->where('action_date', '<', $until)
            ->when($filters['date_from'] ?? null, fn ($q, $date) => $q->whereDate('action_date', '>=', $date))
            ->when($filters['date_to'] ?? null, fn ($q, $date) => $q->whereDate('action_date', '<=', $date))
            ->selectRaw('action_date, '.RequestApproval::stageStartedSql().' AS stage_started_at')
            ->toBase()->get();
        $days = array_fill_keys($keys, []);
        foreach ($rows as $row) {
            $decided = CarbonImmutable::parse($row->action_date);
            $days[$decided->format('Y-m')][] = max(0, CarbonImmutable::parse($row->stage_started_at)->diffInHours($decided) / 24);
        }

        return array_values(array_map(function (array $values) {
            sort($values);
            $count = count($values);
            $median = $count === 0 ? null : ($count % 2 ? $values[intdiv($count, 2)] : ($values[$count / 2 - 1] + $values[$count / 2]) / 2);

            // Hundredths of a day (~15 min) keep same-day decisions apart from zero.
            return ['median' => $median === null ? null : round($median, 2), 'count' => $count];
        }, $days));
    }

    /**
     * What remains to pay on approved requests, by how soon it is due: pending
     * tranches by their effective deadline, and requests without a schedule by
     * their own deadline. Refused tranches wait for a decision rather than a
     * date, so they are counted apart, like the «Отказано в оплате» tile.
     *
     * @param  Builder<ApprovalRequest>  $visible
     * @return array<string, array<string, float>>
     */
    private function paymentsDue(Builder $visible): array
    {
        $approved = (clone $visible)->financial()->where('status', RequestStatus::APPROVED);
        $tranches = RequestTranche::query()->unpaid()
            ->joinSub((clone $approved)->select('id', 'currency'), 'visible_requests', 'visible_requests.id', '=', 'request_tranches.approval_request_id')
            ->selectRaw('visible_requests.currency, request_tranches.status, CAST(ROUND(amount * 100) AS bigint) AS cents, DATE('.RequestTranche::effectiveDeadlineSql().') AS due')
            ->toBase()->get();
        $unscheduled = $approved->doesntHave('tranches')
            ->selectRaw("currency, 'pending' AS status, CAST(ROUND(COALESCE(total_price, 0) * 100) AS bigint) AS cents, DATE(deadline_date) AS due")
            ->toBase()->get();

        // Days until due, 0 = today: «в ближайшие 7 дней» is 0–7, then 8–14, 15–21, 22–30, later.
        $buckets = ['overdue' => -1, 'week1' => 8, 'week2' => 15, 'week3' => 22, 'week4' => 31, 'later' => PHP_INT_MAX];
        $due = [];
        foreach ($tranches->concat($unscheduled) as $row) {
            $group = in_array($row->currency, [null, '', '0'], true) ? self::MISSING_CURRENCY : $row->currency;
            $due[$group] ??= array_fill_keys(['overdue', 'rejected', ...array_slice(array_keys($buckets), 1), 'undated'], 0);
            $bucket = 'undated';
            if ($row->status === 'failed') {
                $bucket = 'rejected';
            } elseif ($row->due !== null) {
                $inDays = (int) today()->diffInDays(CarbonImmutable::parse($row->due), false);
                $bucket = collect($buckets)->search(fn ($limit, $key) => $key === 'overdue' ? $inDays < 0 : $inDays < $limit);
            }
            $due[$group][$bucket] += $row->cents / 100;
        }
        ksort($due);

        return $due;
    }

    public function filter($query, array $filters)
    {
        return $query->when($filters['project_id'] ?? null, fn ($q, $id) => $q->where('project_id', $id))
            ->when($filters['date_from'] ?? null, fn ($q, $date) => $q->whereDate('approval_requests.created_at', '>=', $date))
            ->when($filters['date_to'] ?? null, fn ($q, $date) => $q->whereDate('approval_requests.created_at', '<=', $date));
    }
}
