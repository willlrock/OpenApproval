<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\SearchRequestsRequest;
use App\Models\ApprovalRequest;
use App\Models\Project;
use App\Models\Role;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Inertia\Inertia;

class FinanceController extends Controller
{
    public function requests(SearchRequestsRequest $request)
    {
        $user = auth()->user();
        $role = $user->role;

        $query = app(\App\Services\ApprovalRequestAccess::class)->financialQuery(
            ApprovalRequest::with(['project', 'applicant', 'tranches', 'supplier']), $user
        );

        // Казначей и администраторы могут дополнительно отфильтровать тип операции.
        if (in_array($role, ['treasurer', 'admin', 'superadmin'], true)
            && in_array($request->transaction_type, ['cash', 'bank'], true)) {
            $query->where('transaction_type', $request->transaction_type);
        }

        if ($request->filled('project_id')) {
            $query->where('project_id', $request->project_id);
        }
        if ($request->filled('tranche_status')) {
            $query->whereHas('tranches', function ($q) use ($request) {
                match ($request->tranche_status) {
                    'cash_ready' => $q->where('status', 'pending')->whereNotNull('cash_handover'),
                    'cash_disputed' => $q->whereNotNull('cash_handover->disputed_at'),
                    'pending' => $q->where('status', 'pending')->whereNull('cash_handover'),
                    default => $q->where('status', $request->tranche_status),
                };
            });
        }
        if ($request->filled('search')) {
            $query->search($request->string('search')->toString(), ['name', 'supplier_name'], includeApplicant: true);
        }

        $requests = $query->orderBy('deadline_date')
            ->paginate(20)
            ->withQueryString()
            ->through(fn ($r) => [
                'id' => $r->id,
                'name' => $r->name,
                'currency' => $r->currency,
                'total_price' => $r->total_price,
                'transaction_type' => $r->transaction_type,
                'supplier_name' => $r->supplier_name,
                'deadline_date' => $r->deadline_date?->format('d.m.Y'),
                'created_at' => $r->created_at->format('d.m.Y'),
                'project' => $r->project?->name,
                'applicant' => $r->applicant?->full_name,
                'tranches_total' => $r->tranches->count(),
                'tranches_paid' => $r->tranches->where('status', 'paid')->count(),
                'tranches_pending' => $r->tranches->where('status', 'pending')->whereNull('cash_handover')->count(),
                'tranches_cash_ready' => $r->tranches->where('status', 'pending')->whereNotNull('cash_handover')->count(),
                'tranches_cash_disputed' => $r->tranches->whereNotNull('cash_handover.disputed_at')->count(),
                'paid_amount' => $r->tranches->where('status', 'paid')->sum('amount'),
                'tranches_failed' => $r->tranches->where('status', 'failed')->count(),
                'status' => $r->status,
            ]);

        $projects = Role::isAdministrative($role)
            ? Project::orderBy('name')->get(['id', 'name'])
            : $user->projects()->orderBy('name')->get(['projects.id', 'projects.name']);

        return Inertia::render('Finance/Requests', [
            'requests' => $requests,
            'projects' => $projects,
            'filters' => $request->only(['project_id', 'tranche_status', 'search', 'transaction_type']),
            'role' => $role,
        ]);
    }

    /**
     * Web-аналог кнопки «Выгрузить в Excel» в «Кабинете оплат» бота:
     * тот же TranchesExport с тем же финансовым доступом.
     */
    public function exportTranches(Request $http)
    {
        return \Maatwebsite\Excel\Facades\Excel::download(
            new \App\Exports\TranchesExport($http->user()),
            'tranches_'.now()->format('Y-m-d').'.xlsx'
        );
    }

    public function requestDetail(Request $http, int $id)
    {
        $request = app(\App\Services\ApprovalRequestAccess::class)->financialQuery(ApprovalRequest::query(), $http->user())->findOrFail($id);

        return redirect()->route('requests.detail', [
            'id' => $request->id, 'section' => 'payments',
            'back' => $http->query('back', '/finance/requests'),
        ]);
    }

    public function updateTranche(Request $request, $requestId, $trancheId)
    {
        $request->validate([
            'operation' => 'sometimes|in:payment,promise,rejection,cash_ready,cash_manual',
            'state_token' => 'required_with:operation|string|size:64',
            'status' => 'required_without:operation|in:pending,paid,failed',
            'payment_proof' => 'nullable|string|max:500',
            'payment_proof_file' => 'nullable|file|mimes:pdf,jpg,jpeg,png,doc,docx|max:10240',
            'due_date' => 'nullable|date_format:d.m.Y',
            'promised_date' => 'nullable|date_format:Y-m-d',
            'reschedule_reason' => 'nullable|string|max:1000',
            'comment' => 'nullable|string|max:500',
            'failure_reason' => 'nullable|string|max:1000',
            'cash_recipient_id' => 'nullable|integer|min:1',
            'pickup_note' => 'nullable|string|max:500',
            'manual_reason' => 'nullable|string|max:1000',
            'amount' => 'nullable|numeric|min:0.01',
        ]);

        $data = $request->only(['operation', 'state_token', 'status', 'amount', 'comment', 'failure_reason', 'payment_proof', 'promised_date', 'reschedule_reason', 'cash_recipient_id', 'pickup_note', 'manual_reason']);
        if ($request->filled('due_date')) {
            $data['due_date'] = Carbon::createFromFormat('d.m.Y', $request->due_date);
        }
        [$approvalRequest, $tranche, $oldStatus, $oldRequestStatus] = app(\App\Services\TrancheWorkflow::class)
            ->update($request->user(), (int) $requestId, (int) $trancheId, $data, $request->file('payment_proof_file'), requireStateToken: true);

        return back()->with('success', match ($data['operation'] ?? null) {
            'cash_ready' => 'Наличные готовы к выдаче',
            'cash_manual' => 'Выдача наличных зафиксирована вручную',
            default => 'Транш обновлён',
        });
    }
}
