<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\SearchRequestsRequest;
use App\Models\ApprovalRequest;
use App\Models\Project;
use App\Models\Role;
use App\Models\User;
use App\Services\ApprovalRequestAccess;
use App\Support\RequestStatus;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Inertia\Inertia;

class AdminController extends Controller
{
    public function requests(SearchRequestsRequest $request)
    {
        $user = auth()->user();
        $role = $user->role;

        $query = ApprovalRequest::with(['project', 'applicant', 'approvals.approver']);

        // Корзина удалённых заявок — только финансовым администраторам.
        $isAdmin = Role::isAdministrative($role);
        $showDeleted = $isAdmin && $request->boolean('deleted');
        if ($showDeleted) {
            $query->onlyTrashed();
        }

        // Role-based scope
        if (! $isAdmin) {
            app(ApprovalRequestAccess::class)->scope($query, $user);
        }

        match ($request->get('attention')) {
            'overdue-payment' => $query->overduePayment(),
            'payment-rejected' => $query->paymentRejected(),
            'overdue-supply' => $query->overdueSupply(),
            'stuck-approval' => $query->stuckInApproval(),
            default => null,
        };

        // Filters
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }
        if ($request->filled('project_id')) {
            $query->where('project_id', $request->project_id);
        }
        if ($request->filled('type')) {
            $query->where('type', $request->type);
        }
        if ($request->filled('search')) {
            $query->search($request->string('search')->toString(), ['name', 'description', 'supplier_name'], includeApplicant: true);
        }
        if ($request->filled('date_from')) {
            $query->whereDate('created_at', '>=', $request->date_from);
        }
        if ($request->filled('date_to')) {
            $query->whereDate('created_at', '<=', $request->date_to);
        }

        $sortField = $request->input('sort') ?: 'created_at';
        $sortDir = $request->input('direction') ?: 'desc';
        $allowedSorts = ['id', 'created_at', 'total_price', 'status', 'name'];
        if (in_array($sortField, $allowedSorts)) {
            $query->orderBy($sortField, $sortDir);
        }

        $requests = $this->withPaidTrancheFlag($query)->paginate(15)->withQueryString()->through(fn ($r) => $this->formatRequest($r) + [
            'can_delete' => ! $showDeleted && $this->canDeleteRequest($r, $user),
            'deleted_at' => $r->deleted_at?->format('d.m.Y H:i'),
        ]);

        $projects = $user->canViewAllRequests()
            ? Project::orderBy('name')->get(['id', 'name'])
            : $user->projects()->orderBy('name')->get(['projects.id', 'projects.name']);

        return Inertia::render('Dashboard/Requests', [
            'requests' => $requests,
            'projects' => $projects,
            'filters' => $request->only(['status', 'project_id', 'type', 'search', 'date_from', 'date_to', 'sort', 'direction', 'deleted', 'attention']),
            'showingDeleted' => $showDeleted,
            'canSeeDeleted' => $isAdmin,
            'deletedCount' => $isAdmin ? ApprovalRequest::onlyTrashed()->count() : 0,
        ]);
    }

    public function requestDetail(Request $http, int $id)
    {
        $user = auth()->user();

        $request = $this->visibleRequest($id, [
            'project',
            'applicant',
            'supplyApplicant',
            'approvals' => fn ($q) => $q->orderBy('level'),
            'approvals.approver',
            'attachments',
            'items',
            'supplier',
            'tranches',
        ]);

        $permissions = app(\App\Services\RequestActionPermissions::class)->forRequest($request, $user);
        $delivery = \Illuminate\Support\Facades\DB::table('request_effects')
            ->where('approval_request_id', $request->id)->where('event', 'delivered')->orderByDesc('id')->first();
        $deliveryData = $delivery ? json_decode($delivery->payload, true) : [];
        $protocolUpdating = ! $request->isManagementDocument() && $request->status === RequestStatus::PAID && $request->pdf_url
            && \Illuminate\Support\Facades\DB::table('request_effects')
                ->where('approval_request_id', $request->id)->where('revision', $request->revision)->where('event', 'paid')
                ->where('payload->previous_pdf_path', $request->pdf_url)->whereNull('completed_at')->exists();
        $deadlineHistory = \Illuminate\Support\Facades\DB::table('tranche_deadline_changes')
            ->whereIn('request_tranche_id', $request->tranches->pluck('id'))
            ->leftJoin('users', 'users.id', '=', 'tranche_deadline_changes.user_id')
            ->orderByDesc('tranche_deadline_changes.id')
            ->get(['request_tranche_id', 'previous_date', 'promised_date', 'reason', 'tranche_deadline_changes.created_at', 'user_id', 'users.full_name as user_name'])
            ->groupBy('request_tranche_id');
        $section = $http->query('section', 'overview');
        $available = ['overview', 'approval', 'documents'];
        if (! $request->isManagementDocument()) {
            $available[] = 'payments';
        }
        if ($request->type === 'supply' || $request->supply_applicant_id) {
            $available[] = 'supply';
        }
        $back = $http->query('back', '/dashboard/requests');
        $backPath = is_string($back) ? parse_url($back, PHP_URL_PATH) : null;
        if (! is_string($back) || ! str_starts_with($back, '/') || str_starts_with($back, '//')
            || ! in_array($backPath, ['/dashboard/requests', '/dashboard/my-requests', '/dashboard/my-approvals', '/request-drafts', '/supply/requests', '/supply', '/finance/requests'], true)) {
            $back = '/dashboard/requests';
        }

        // Тот же критерий, что у кнопок бота: ApprovalRequestPolicy::approve.
        $policy = app(\App\Policies\ApprovalRequestPolicy::class);
        $canApprove = $policy->approve($user, $request);
        $currentApprovalId = $canApprove ? $request->approvals
            ->where('level', $request->expected_approval_level)
            ->where('approver_id', $user->id)
            ->where('status', 'pending')
            ->first()?->id : null;

        return Inertia::render('Dashboard/RequestDetail', [
            'section' => in_array($section, $available, true) ? $section : 'overview',
            'back_url' => $back,
            'request' => [
                ...$permissions,
                'id' => $request->id,
                'type' => $request->type,
                'document_kind' => $request->document_kind,
                'document_number' => $request->document_number,
                'effective_date_label' => $request->isManagementDocument()
                    ? app(\App\Services\ManagementDocumentService::class)->effectiveDateLabel(
                        $request->effective_date_mode,
                        $request->effective_date,
                        $request->finalized_at
                    )
                    : null,
                'name' => $request->name,
                'description' => $request->description,
                'currency' => $request->currency,
                'price_per_unit' => $request->price_per_unit,
                'quantity' => $request->quantity,
                'total_price' => $request->total_price,
                'transaction_type' => $request->transaction_type,
                'supplier_name' => $request->supplier_name,
                'supplier_inn' => $request->supplier_inn,
                'supplier_id' => $request->supplier_id,
                'supplier' => $request->supplier ? [
                    'id' => $request->supplier->id,
                    'name' => $request->supplier->name,
                    'inn' => $request->supplier->inn,
                ] : null,
                'status' => $request->status,
                'expected_approval_level' => $request->expected_approval_level,
                'pdf_url' => $request->pdf_url
                    ? ($request->isManagementDocument()
                        ? route('requests.document.final', $request->id)
                        : route('requests.protocol', $request->id))
                    : null,
                'protocol_updating' => $protocolUpdating,
                'document_preview_url' => $request->isManagementDocument() && $request->preview_pdf_path
                    ? route('requests.document.preview', $request->id)
                    : null,
                'deadline_date' => $request->deadline_date?->format('d.m.Y'),
                'deadline_date_iso' => $request->deadline_date?->toDateString(),
                'factual_delivery_date' => $request->factual_delivery_date?->toDateString(),
                'delivery_recorded_by' => isset($deliveryData['recorded_by']) ? User::find($deliveryData['recorded_by'])?->full_name : null,
                'delivery_recorded_at' => $delivery ? Carbon::parse($delivery->created_at)->format('d.m.Y H:i') : null,
                'deadline_from_supplier' => $request->deadline_from_supplier?->format('d.m.Y'),
                'created_at' => $request->created_at->format('d.m.Y H:i'),
                'updated_at' => $request->updated_at->format('d.m.Y H:i'),
                'can_approve' => $canApprove,
                'past_date_confirmation' => $canApprove && app(\App\Services\ManagementDocumentService::class)->requiresPastDateConfirmation($request),
                'can_request_changes' => $canApprove && \App\Policies\ApprovalRequestPolicy::allowsRequestChanges($request),
                'can_add_approver' => $canApprove && \App\Policies\ApprovalRequestPolicy::allowsAddingApprover($request),
                'revision' => $request->revision,
                'can_delete' => $this->canDeleteRequest($request, $user),
                'can_copy' => \App\Policies\ApprovalRequestPolicy::allowsCopy($user, $request),
                'can_revise' => $policy->revise($user, $request),
                'source_id' => \App\Models\RequestDraft::where('submitted_request_id', $request->id)->where('is_revision', false)->value('source_request_id'),
                'current_approval_id' => $currentApprovalId,
                'project' => $request->project ? [
                    'id' => $request->project->id,
                    'name' => $request->project->name,
                ] : null,
                'applicant' => $request->applicant ? [
                    'id' => $request->applicant->id,
                    'full_name' => $request->applicant->full_name,
                    'username' => $request->applicant->username,
                    'phone' => $request->applicant->phone,
                    'title' => $request->applicant->title,
                ] : null,
                'supply_applicant' => $request->supplyApplicant ? [
                    'id' => $request->supplyApplicant->id, 'full_name' => $request->supplyApplicant->full_name,
                    'username' => $request->supplyApplicant->username, 'title' => $request->supplyApplicant->title,
                    'phone' => $request->supplyApplicant->phone,
                ] : null,
                'approvals' => $request->approvals->map(fn ($a) => [
                    'id' => $a->id,
                    'level' => $a->level,
                    'status' => $a->status,
                    'comment' => $a->comment,
                    'action_date' => $a->action_date ? Carbon::parse($a->action_date)->format('d.m.Y H:i') : null,
                    'approver' => $a->approver ? [
                        'id' => $a->approver->id,
                        'full_name' => $a->approver->full_name,
                        'username' => $a->approver->username,
                        'title' => $a->approver->title,
                    ] : null,
                ]),
                'attachments' => $request->attachments->map(fn ($att) => [
                    'id' => $att->id,
                    'name' => $att->display_name,
                    'file_size' => $att->file_size,
                    'file_type' => $att->file_type,
                    'telegram_file_id' => $att->telegram_file_id,
                    'url' => route('requests.attachment', [$request->id, $att->id]),
                ]),
                'items' => $request->items->map(fn ($item) => [
                    'id' => $item->id,
                    'name' => $item->name,
                    'description' => $item->description,
                    'quantity' => $item->quantity,
                    'price_per_unit' => $item->price_per_unit,
                    'total_price' => $item->total_price,
                ]),
                'tranches' => $request->tranches->sortBy('id')->values()->map(fn ($tranche) => [
                    'id' => $tranche->id,
                    'state_token' => $tranche->stateToken(),
                    'cash_handover' => in_array($request->status, RequestStatus::FINANCIAL, true)
                        ? $this->cashHandoverDetails($tranche, $user->id, $permissions['can_manage_payments']) : null,
                    'amount' => $tranche->amount,
                    'status' => $tranche->status,
                    'due_date' => $tranche->due_date?->format('d.m.Y'),
                    'promised_date' => $tranche->promised_date?->toDateString(),
                    'percent' => $tranche->percent,
                    'payment_proof' => $tranche->payment_proof,
                    'can_manage' => $permissions['can_manage_payments'] && $tranche->status !== 'paid',
                    'deadline_history' => $deadlineHistory->get($tranche->id, collect()),
                    'paid_at' => $tranche->paid_at?->format('d.m.Y H:i'),
                    'comment' => $tranche->comment,
                    'failure_reason' => $tranche->failure_reason,
                    'payment_proof_url' => $tranche->payment_proof && (str_starts_with($tranche->payment_proof, 'payment_proofs/') || $tranche->payment_proof_telegram_id)
                        ? route('requests.proof', [$request->id, $tranche->id]) : null,
                ]),
            ],
        ]);
    }

    private function cashHandoverDetails(\App\Models\RequestTranche $tranche, int $viewerId, bool $canManage): ?array
    {
        $handover = $tranche->cash_handover;
        if (! $handover) {
            return null;
        }

        $isRecipient = $viewerId === $handover['recipient_id'];
        $details = \Illuminate\Support\Arr::only($handover, ['recipient_name', 'prepared_by', 'confirmation', 'closed_by']);
        foreach (['prepared_at', 'disputed_at'] as $field) {
            $details[$field] = isset($handover[$field]) ? \Illuminate\Support\Carbon::parse($handover[$field])->format('d.m.Y H:i') : null;
        }
        if ($canManage || $isRecipient) {
            $details += \Illuminate\Support\Arr::only($handover, ['pickup_note', 'manual_reason']);
        }
        if ($isRecipient) {
            $details['action_token'] = $handover['token'];
        }

        return $details;
    }

    public function downloadManagementDocumentPreview($id)
    {
        return app(\App\Services\ManagementDocumentService::class)->downloadResponse($this->visibleRequest((int) $id), 'preview');
    }

    public function downloadManagementDocumentFinal($id)
    {
        return app(\App\Services\ManagementDocumentService::class)->downloadResponse($this->visibleRequest((int) $id), 'final');
    }

    /** A request the current user may see: administrators see all, others by ApprovalRequestAccess. */
    private function visibleRequest(int $id, array $with = []): ApprovalRequest
    {
        $user = auth()->user();
        $query = ApprovalRequest::with($with);
        if (! $user->isAdmin()) {
            app(ApprovalRequestAccess::class)->scope($query, $user);
        }

        return $query->findOrFail($id);
    }

    public function approveRequestWeb(Request $request, $id)
    {
        $request->validate(['comment' => 'nullable|string|max:2000', 'revision' => 'sometimes|integer|min:1',
            'confirm_past_date' => 'sometimes|boolean', 'past_date_reason' => 'nullable|string|max:1000']);
        app(\App\Services\ApprovalWorkflow::class)->approve((int) $id, $request->user(), $request->input('comment'),
            (int) $request->input('revision', 1), $request->boolean('confirm_past_date') ? $request->input('past_date_reason') : null);

        return back()->with('success', 'Заявка согласована. Уведомления поставлены в очередь.');
    }

    public function rejectRequestWeb(Request $request, $id)
    {
        $request->validate(['reason' => 'required|string|max:2000', 'revision' => 'sometimes|integer|min:1']);
        try {
            app(\App\Services\ApprovalWorkflow::class)->reject((int) $id, $request->user(), (string) $request->input('reason', ''), (int) $request->input('revision', 1));
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            if ($e->getStatusCode() !== 409) {
                throw $e;
            }

            return back()->withErrors(['error' => $e->getMessage()]);
        }

        return back()->with('success', 'Заявка отклонена');
    }

    /**
     * Добавить согласующего на последний уровень (текущий согласующий расширяет цепочку).
     */
    public function addApproverWeb(Request $request, $id)
    {
        $request->validate([
            'approver_id' => 'required|integer|exists:users,id',
            'revision' => 'sometimes|integer|min:1',
        ]);

        $user = auth()->user();

        [, , $newLevel] = app(\App\Services\ApprovalWorkflow::class)
            ->addApprover((int) $id, $user, $request->integer('approver_id'), $request->integer('revision', 1));

        return back()->with('success', "Согласующий добавлен уровнем {$newLevel}");
    }

    public function logs(SearchRequestsRequest $request)
    {
        return Inertia::render('Dashboard/Logs', [
            'logs' => app(\App\Services\ApprovalDecisionHistory::class)->paginate($request),
            'filters' => $request->only(['status', 'date_from', 'date_to']),
        ]);
    }

    /**
     * Export request items as Excel file.
     */
    public function exportRequestItems(int $id)
    {
        return \App\Exports\RequestItemsExport::download($this->visibleRequest($id, ['items']));
    }

    /**
     * Scope approval requests based on user role.
     *
     * - approver: only requests where the user is an assigned approver (within their projects)
     * - accountant: only approved requests with bank transfer (within their projects)
     * - treasurer: assigned approvals and financial requests (within their projects)
     */
    public function myApprovals(SearchRequestsRequest $request)
    {
        $user = auth()->user();

        // Active: requests waiting for this user's approval at current level
        $activeQuery = ApprovalRequest::with(['project', 'applicant', 'approvals.approver'])
            ->awaitingDecisionBy($user);

        if ($request->filled('search')) {
            $activeQuery->search($request->string('search')->toString());
        }

        $active = $activeQuery->orderByDesc('created_at')
            ->paginate(15, ['*'], 'active_page')
            ->withQueryString()
            ->through(fn ($r) => $this->formatRequest($r));

        $history = app(\App\Services\ApprovalDecisionHistory::class)->paginate($request, $user);

        return Inertia::render('Dashboard/MyApprovals', [
            'active' => $active,
            'history' => $history,
            'filters' => $request->only(['search', 'tab']),
            'activeCount' => $activeQuery->count(),
        ]);
    }

    /**
     * Web-аналог кнопки «Мои заявки» в боте — заявки, поданные текущим пользователем.
     */
    public function myRequests(SearchRequestsRequest $request)
    {
        $user = auth()->user();

        $query = ApprovalRequest::with(['project', 'applicant', 'approvals.approver'])
            ->submittedBy($user);

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }
        if ($request->filled('type')) {
            $query->where('type', $request->type);
        }
        if ($request->filled('search')) {
            $query->search($request->string('search')->toString(), ['name', 'supplier_name']);
        }

        $requests = $this->withPaidTrancheFlag($query)->orderByDesc('created_at')
            ->paginate(15)
            ->withQueryString()
            ->through(fn ($r) => $this->formatRequest($r) + [
                'can_delete' => $this->canDeleteRequest($r, $user),
            ]);

        return Inertia::render('Dashboard/MyRequests', [
            'requests' => $requests,
            'filters' => $request->only(['status', 'type', 'search']),
        ]);
    }

    /**
     * Web-аналог кнопки «Удалить заявку» в боте. Удалять может заявитель свою
     * неутверждённую заявку, а также admin/superadmin — любую неутверждённую.
     */
    public function deleteRequestWeb($id)
    {
        $user = auth()->user();

        $approvalRequest = ApprovalRequest::findOrFail($id);

        if (! $this->canDeleteRequest($approvalRequest, $user)) {
            return back()->withErrors(['error' => $approvalRequest->status === RequestStatus::APPROVED
                ? 'Утверждённую заявку удалить нельзя'
                : 'Эту заявку удалить нельзя: она уже обработана, содержит оплаченные транши или принадлежит другому автору.']);
        }

        $requestId = $approvalRequest->id;
        $isOwn = $approvalRequest->applicant_id === $user->id;

        // Мягкое удаление и уведомление текущего согласующего — в RequestDeletion,
        // тот же путь использует бот.
        app(\App\Services\RequestDeletion::class)->delete($approvalRequest->id, $user);

        return redirect()
            ->route($isOwn ? 'my-requests' : 'requests')
            ->with('success', "Заявка #{$requestId} удалена");
    }

    /**
     * Восстановление удалённой заявки. Доступно только admin/superadmin —
     * заявитель свою удалённую заявку уже не видит.
     */
    public function restoreRequestWeb($id)
    {
        app(\App\Services\RequestDeletion::class)->restore((int) $id, auth()->user());

        return redirect()
            ->route('requests', ['deleted' => 1])
            ->with('success', "Заявка #{$id} восстановлена");
    }

    /**
     * Показ кнопки «Удалить» по тому же правилу, что проверяет RequestDeletion
     * (ApprovalRequestPolicy::allowsDeletion), включая оплаченные транши.
     */
    protected function canDeleteRequest(ApprovalRequest $request, User $user): bool
    {
        $hasPaidTranche = match (true) {
            $request->relationLoaded('tranches') => $request->tranches->contains('status', 'paid'),
            array_key_exists('has_paid_tranche', $request->getAttributes()) => (bool) $request->getAttribute('has_paid_tranche'),
            default => $request->tranches()->where('status', 'paid')->exists(),
        };

        return \App\Policies\ApprovalRequestPolicy::allowsDeletion($user, $request, $hasPaidTranche);
    }

    /** Флаг оплаченных траншей одним подзапросом для списков. */
    protected function withPaidTrancheFlag($query)
    {
        return $query->withExists(['tranches as has_paid_tranche' => fn ($q) => $q->where('status', 'paid')]);
    }

    protected function formatRequest($r): array
    {
        return \App\Support\RequestListRow::make($r) + [
            'description' => $r->description,
            'transaction_type' => $r->transaction_type,
            'approvals_count' => $r->approvals?->count() ?? 0,
            'approved_count' => $r->approvals?->where('status', 'approved')->count() ?? 0,
        ];
    }
}
