<?php

namespace App\Console\Commands;

use App\Models\ApprovalRequest;
use App\Support\RequestStatus;
use Illuminate\Console\Command;

class AuditApprovalRoutes extends Command
{
    protected $signature = 'requests:audit-approval-routes';

    protected $description = 'Check open approval routes for missing levels and decisions without changing requests';

    public function handle(): int
    {
        $issues = 0;
        ApprovalRequest::whereIn('status', RequestStatus::OPEN)->with('approvals')
            ->eachById(function (ApprovalRequest $request) use (&$issues): void {
                $approvals = $request->approvals->sortBy('level');
                $levels = $approvals->pluck('level')->all();
                $gapped = $levels !== [] && $levels !== range(1, count($levels));
                $missingCurrent = in_array($request->status, RequestStatus::IN_APPROVAL, true)
                    && ! $approvals->where('status', 'pending')->contains('level', $request->expected_approval_level);
                $unfinishedSupply = $request->status === RequestStatus::PENDING_SUPPLY
                    && $approvals->where('status', '!=', 'approved')->isNotEmpty();
                if ($gapped || $missingCurrent || $unfinishedSupply) {
                    $issues++;
                    $this->line(sprintf('#%d: %s, current=%d, levels=%s', $request->id,
                        $request->status, $request->expected_approval_level, implode(',', $levels)));
                }
            });

        $this->info("Open routes requiring review: {$issues}");

        return $issues === 0 ? self::SUCCESS : self::FAILURE;
    }
}
