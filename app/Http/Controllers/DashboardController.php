<?php

namespace App\Http\Controllers;

use App\Models\ApprovalRequest;
use App\Models\Project;
use App\Services\ApprovalRequestAccess;
use App\Services\DashboardMetrics;
use App\Support\RequestStatus;
use Illuminate\Http\Request;
use Inertia\Inertia;

class DashboardController extends Controller
{
    public function dashboard(Request $http)
    {
        $user = auth()->user();
        $role = $user->role;
        $filters = $http->validate(['project_id' => 'nullable|integer', 'date_from' => 'nullable|date_format:Y-m-d', 'date_to' => ['nullable', 'date_format:Y-m-d', ...($http->filled('date_from') ? ['after_or_equal:date_from'] : [])]]);
        $filters = array_filter($filters, fn ($value) => $value !== null && $value !== '');
        $metrics = app(DashboardMetrics::class);
        $data = $metrics->forUser($user, $filters);
        $counts = $data['counts'];
        $scopeFilter = function ($query) use ($user, $filters, $metrics) {
            app(ApprovalRequestAccess::class)->scope($query, $user);

            return $metrics->filter($query, $filters);
        };

        // Per-project stats — pre-load approved sums to avoid N+1
        $projectApprovedSums = ApprovalRequest::query()->financial()
            ->tap($scopeFilter)
            ->select('project_id')
            ->selectRaw("COALESCE(NULLIF(NULLIF(currency, ''), '0'), ?) AS currency_group", [DashboardMetrics::MISSING_CURRENCY])
            ->selectRaw('SUM(CAST(ROUND(COALESCE(total_price, 0) * 100) AS bigint)) AS approved_cents')
            ->groupBy('project_id', 'currency_group')
            ->orderBy('currency_group')
            ->get()
            ->groupBy('project_id');

        $projectStatsQuery = Project::whereIn('id', $scopeFilter(ApprovalRequest::query())->select('project_id'))
            ->withCount(['approvalRequests as total_count' => $scopeFilter])
            ->withCount(['approvalRequests as approved_count' => fn ($q) => $scopeFilter($q)->where('status', RequestStatus::APPROVED)])
            ->withCount(['approvalRequests as paid_count' => fn ($q) => $scopeFilter($q)->where('status', RequestStatus::PAID)])
            ->withCount(['approvalRequests as rejected_count' => fn ($q) => $scopeFilter($q)->where('status', RequestStatus::REJECTED)])
            ->withCount(['approvalRequests as pending_count' => fn ($q) => $scopeFilter($q)->where('status', RequestStatus::PENDING_APPROVAL)]);

        $projectStats = $projectStatsQuery->get()
            ->map(function ($project) use ($projectApprovedSums) {
                $sums = $projectApprovedSums->get($project->id, collect());
                $approvedSum = $sums->pluck('approved_cents', 'currency_group')->map(fn ($cents) => $cents / 100)->all();

                return [
                    'id' => $project->id,
                    'name' => $project->name,
                    'total_count' => $project->getAttribute('total_count'),
                    'approved_count' => $project->getAttribute('approved_count'),
                    'paid_count' => $project->getAttribute('paid_count'),
                    'rejected_count' => $project->getAttribute('rejected_count'),
                    'pending_count' => $project->getAttribute('pending_count'),
                    'approved_sums' => $approvedSum,
                ];
            });

        return Inertia::render('Dashboard/Dashboard', [
            ...$data,
            'charts' => $metrics->charts($user, $filters),
            'filters' => $filters,
            'projects' => Project::whereIn('id', app(ApprovalRequestAccess::class)->scope(ApprovalRequest::query(), $user)->select('project_id'))->orderBy('name')->get(['id', 'name']),
            'role' => $role,
            // The whole queue, as «На согласование» opens it and the menu badge counts it.
            'myQueueCount' => ApprovalRequest::query()->awaitingDecisionBy($user)->count(),
            'stats' => [
                'totalRequests' => array_sum($counts),
                'approvedRequests' => $counts['approved'] ?? 0,
                'paidRequests' => $counts['paid'] ?? 0,
                'revisionRequests' => $counts['revision_requested'] ?? 0,
                'rejectedRequests' => $counts['rejected'] ?? 0,
                'pendingRequests' => $counts['pending_approval'] ?? 0,
                'supplyRequests' => $counts['pending_supply'] ?? 0,
            ],
            'stuckAfterHours' => (int) config('deadlines.stuck_after_hours', 24),
            'projectStats' => $projectStats,
        ]);
    }
}
