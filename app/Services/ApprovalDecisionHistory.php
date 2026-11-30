<?php

namespace App\Services;

use App\Models\ApprovalRequest;
use App\Models\RequestApproval;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;

/** Read existing version snapshots as well as current decisions, without a data migration. */
class ApprovalDecisionHistory
{
    public function paginate(Request $http, ?User $actor = null): LengthAwarePaginator
    {
        $query = $this->query($actor);
        if (! $actor) {
            $query->whereNotNull('action_epoch');
        }
        if ($http->filled('status')) {
            $query->where('status', $http->input('status'));
        }
        if ($http->filled('search')) {
            $term = trim($http->string('search')->toString());
            $digits = preg_match('/^#?([0-9]+)$/D', $term, $matches) ? ltrim($matches[1], '0') : '';
            $id = $digits !== '' && (strlen($digits) < 19 || (strlen($digits) === 19 && strcmp($digits, '9223372036854775807') <= 0)) ? $digits : null;
            $lower = DB::getDriverName() === 'sqlite' ? 'teg_history_lower' : 'LOWER';
            $query->where(function (Builder $q) use ($term, $id, $lower) {
                $q->whereRaw($lower.'(request_name) LIKE ?', ['%'.mb_strtolower($term).'%']);
                if ($id !== null) {
                    $q->orWhere('request_id', $id);
                }
            });
        }
        foreach (['date_from' => '>=', 'date_to' => '<='] as $key => $operator) {
            if ($http->filled($key)) {
                $date = Carbon::parse($http->input($key), config('app.timezone'));
                $query->where('action_epoch', $operator, ($key === 'date_from' ? $date->startOfDay() : $date->endOfDay())->timestamp);
            }
        }
        $perPage = $actor ? 15 : 20;
        $pageName = $actor ? 'history_page' : 'page';
        $pageNumber = Paginator::resolveCurrentPage($pageName);

        return $this->page($query, $actor, $pageNumber, $perPage, $pageName)->withQueryString();
    }

    public function forApprover(User $actor, int $pageNumber, int $perPage): LengthAwarePaginator
    {
        return $this->page($this->query($actor), $actor, $pageNumber, $perPage, 'history_page');
    }

    private function page(Builder $query, ?User $actor, int $pageNumber, int $perPage, string $pageName): LengthAwarePaginator
    {
        // Rank and filter history once for a normal page, including its total.
        $rows = (clone $query)->select('*')->selectRaw('COUNT(*) OVER () AS history_total')
            ->orderByDesc('action_epoch')->orderByDesc('id')->forPage($pageNumber, $perPage)->get();
        $total = (int) ($rows->first()->history_total ?? ($pageNumber === 1 ? 0 : $query->getCountForPagination()));
        $page = (new LengthAwarePaginator($rows, $total, $perPage, $pageNumber, [
            'path' => Paginator::resolveCurrentPath(), 'pageName' => $pageName,
        ]));
        // Load full snapshots only for the requested page, never for the whole journal.
        $snapshots = DB::table('request_revisions')->whereIn('id', $rows->pluck('snapshot_id')->filter())->get()
            ->mapWithKeys(fn ($row) => [$row->id => json_decode($row->snapshot, true, flags: JSON_THROW_ON_ERROR)]);
        $approvals = RequestApproval::with('approver')->whereKey($rows->where('source', 0)->pluck('id'))->get()->keyBy('id');
        $requests = ApprovalRequest::with(['project', 'applicant'])->whereKey($rows->pluck('request_id'))->get()->keyBy('id');
        $authorIds = $snapshots->pluck('applicant_id')->filter()->unique();
        $authors = User::whereKey($authorIds)->get(['id', 'full_name'])->keyBy('id');

        return $page->through(function ($row) use ($actor, $snapshots, $approvals, $requests, $authors) {
            $request = $requests->get($row->request_id);
            $snapshot = $snapshots->get($row->snapshot_id);
            $approval = $snapshot
                ? collect($snapshot['approvals'] ?? [])->firstWhere('id', (int) $row->id)
                : $approvals->get($row->id)?->toArray();
            $person = $approval['approver'] ?? null;
            $data = $request ? ($snapshot ?? $request->toArray()) : null;
            $date = $row->action_epoch === null ? null
                : Carbon::createFromTimestamp((int) $row->action_epoch)->setTimezone(config('app.timezone'))->format('d.m.Y H:i');
            if ($actor) {
                return [
                    'decision_id' => (int) $row->id, 'version' => (int) $row->version,
                    'id' => $data['id'] ?? null, 'type' => $data['type'] ?? null,
                    'name' => $data['name'] ?? null, 'currency' => $data['currency'] ?? null,
                    'total_price' => $data['total_price'] ?? null, 'status' => $data['status'] ?? null,
                    'project' => $data['project']['name'] ?? null,
                    'applicant' => $data['applicant']['full_name'] ?? ($data ? $authors->get($data['applicant_id'])?->full_name : null),
                    'approval_status' => $row->status, 'approval_date' => $date,
                    'approval_comment' => $approval['comment'] ?? null, 'level' => (int) $row->level,
                ];
            }

            return [
                'id' => (int) $row->id, 'version' => (int) $row->version,
                'level' => (int) $row->level, 'status' => $row->status,
                'comment' => $approval['comment'] ?? null, 'action_date' => $date,
                'approver' => $person ? array_intersect_key($person, array_flip(['id', 'full_name', 'title'])) : null,
                'request' => $data ? [
                    'id' => $data['id'], 'name' => $data['name'], 'project' => $data['project']['name'] ?? null,
                    'applicant' => $data['applicant']['full_name'] ?? $authors->get($data['applicant_id'])?->full_name,
                ] : null,
            ];
        });
    }

    private function query(?User $actor): Builder
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        if ($sqlite) {
            $pdo = DB::connection()->getPdo();
            $pdo->sqliteCreateFunction('teg_history_epoch', fn ($value) => $value === null ? null : Carbon::parse($value, config('app.timezone'))->timestamp, 1);
            $pdo->sqliteCreateFunction('teg_history_lower', fn ($value) => mb_strtolower($value ?? ''), 1);
        }
        $current = DB::table('request_approvals as decisions')
            ->join('approval_requests as requests', 'requests.id', '=', 'decisions.approval_request_id')
            ->whereIn('decisions.status', ['approved', 'rejected'])
            ->select(['decisions.id', 'decisions.approval_request_id as request_id', 'requests.revision as version',
                'decisions.approver_id', 'decisions.level', 'decisions.status', 'requests.name as request_name'])
            ->selectRaw('0 AS source, CAST(NULL AS BIGINT) AS snapshot_id')
            ->selectRaw($sqlite ? 'teg_history_epoch(decisions.action_date) AS action_epoch'
                : 'EXTRACT(EPOCH FROM decisions.action_date AT TIME ZONE ?) AS action_epoch', $sqlite ? [] : [config('app.timezone')]);
        if ($actor) {
            $current->where('decisions.approver_id', $actor->id);
        }
        $json = fn (string $column, string $key) => $sqlite
            ? "json_extract({$column}, '$.{$key}')" : "({$column}::jsonb ->> '{$key}')";
        $array = $sqlite ? "json_each(versions.snapshot, '$.approvals') AS decision"
            : "jsonb_array_elements(COALESCE(versions.snapshot::jsonb -> 'approvals', '[]'::jsonb)) AS decision(value)";
        $archived = DB::table('request_revisions as versions')->crossJoin(DB::raw($array))
            ->selectRaw('CAST('.$json('decision.value', 'id').' AS BIGINT) AS id, versions.approval_request_id AS request_id, versions.version')
            ->selectRaw('CAST('.$json('decision.value', 'approver_id').' AS BIGINT) AS approver_id, CAST('.$json('decision.value', 'level').' AS BIGINT) AS level')
            ->selectRaw($json('decision.value', 'status').' AS status, '.$json('versions.snapshot', 'name').' AS request_name')
            ->selectRaw('1 AS source, versions.id AS snapshot_id')
            ->selectRaw($sqlite ? 'teg_history_epoch('.$json('decision.value', 'action_date').') AS action_epoch'
                : 'EXTRACT(EPOCH FROM CAST('.$json('decision.value', 'action_date').' AS timestamptz)) AS action_epoch')
            ->whereIn(DB::raw($json('decision.value', 'status')), ['approved', 'rejected']);
        if ($actor) {
            $archived->whereRaw('CAST('.$json('decision.value', 'approver_id').' AS BIGINT) = ?', [$actor->id]);
        }
        // An unchanged decision can appear in several snapshots (e.g. deletion/restore).
        // Its original approval ID is stable, so keep its earliest version exactly once.
        $candidates = DB::query()->fromSub($current->unionAll($archived), 'candidates')->select('*');
        if ($sqlite) {
            $ranked = $candidates->selectRaw('ROW_NUMBER() OVER (PARTITION BY id ORDER BY version, source, snapshot_id) AS decision_rank');
            $history = DB::query()->fromSub($ranked, 'history')->where('decision_rank', 1);
        } else {
            $earliest = $candidates->distinct('id')->orderBy('id')->orderBy('version')->orderBy('source')->orderBy('snapshot_id');
            $history = DB::query()->fromSub($earliest, 'history');
        }
        if ($actor) {
            $actor = $actor->fresh();
            if (! $actor?->isApproved()) {
                return $history->whereRaw('1 = 0');
            }
            // Current records follow object visibility. A former signer may keep
            // their immutable past decisions only while retaining project access.
            $visible = app(ApprovalRequestAccess::class)->scope(ApprovalRequest::query(), $actor)
                ->select('approval_requests.id');
            $history->where(function (Builder $allowed) use ($actor, $visible) {
                $allowed->whereIn('request_id', $visible);
                if ($actor->hasRole(ApprovalParticipantPolicy::ROLES)) {
                    $memberRequests = ApprovalRequest::query()
                        ->whereIn('project_id', $actor->projects()->select('projects.id'))
                        ->select('approval_requests.id');
                    $allowed->orWhere(fn (Builder $past) => $past->where('source', 1)->whereIn('request_id', $memberRequests));
                }
            });
        }

        return $history;
    }
}
