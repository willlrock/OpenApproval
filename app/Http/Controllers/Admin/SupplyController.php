<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\SearchRequestsRequest;
use App\Models\ApprovalRequest;
use App\Support\RequestStatus;
use Illuminate\Http\Request;
use Inertia\Inertia;

class SupplyController extends Controller
{
    /**
     * Дашборд директора снабжения
     */
    public function dashboard()
    {
        $pendingSupply = $this->query()->where('status', RequestStatus::PENDING_SUPPLY)->count();
        $forwardedCount = $this->query()->whereNotNull('supply_applicant_id')
            ->where('status', RequestStatus::PENDING_APPROVAL)->count();
        $approvedCount = $this->query()->whereNotNull('supply_applicant_id')
            ->where('status', RequestStatus::APPROVED)->count();
        $rejectedCount = $this->query()->whereNotNull('supply_applicant_id')
            ->where('status', RequestStatus::REJECTED)->count();
        $cancelledCount = $this->query()->where('status', RequestStatus::CANCELLED)->count();

        $recentRequests = $this->query()->with(['project', 'applicant'])
            ->where(function ($q) {
                $q->where('status', RequestStatus::PENDING_SUPPLY)
                    ->orWhere('status', RequestStatus::CANCELLED)
                    ->orWhereNotNull('supply_applicant_id');
            })
            ->orderByDesc('created_at')
            ->limit(10)
            ->get()
            ->map(fn ($r) => $this->formatRequest($r));

        return Inertia::render('Supply/Dashboard', [
            'stats' => [
                'pendingSupply' => $pendingSupply,
                'forwardedCount' => $forwardedCount,
                'approvedCount' => $approvedCount,
                'rejectedCount' => $rejectedCount,
                'cancelledCount' => $cancelledCount,
            ],
            'recentRequests' => $recentRequests,
        ]);
    }

    /**
     * Список заявок на снабжение
     */
    public function requests(SearchRequestsRequest $request)
    {
        $query = $this->query()->with(['project', 'applicant', 'items']);

        // Только заявки снабжения: pending_supply, cancelled ИЛИ сконвертированные (supply_applicant_id)
        $query->where(function ($q) {
            $q->where('status', RequestStatus::PENDING_SUPPLY)
                ->orWhere('status', RequestStatus::CANCELLED)
                ->orWhereNotNull('supply_applicant_id');
        });

        if ($request->filled('status')) {
            $query->where('status', $request->status === 'forwarded' ? RequestStatus::PENDING_APPROVAL : $request->status);
        }

        if ($request->filled('project_id')) {
            $query->where('project_id', $request->project_id);
        }
        if ($request->filled('search')) {
            $query->search($request->string('search')->toString(), ['name']);
        }

        $requests = $query->orderByDesc('created_at')
            ->paginate(15)
            ->withQueryString()
            ->through(fn ($r) => $this->formatRequest($r));

        $projects = app(\App\Services\ApprovalRequestCreation::class)->projects(auth()->user())->map->only(['id', 'name']);

        return Inertia::render('Supply/Requests', [
            'requests' => $requests,
            'projects' => $projects,
            'filters' => $request->only(['status', 'project_id', 'search']),
        ]);
    }

    /**
     * Детали заявки на снабжение
     */
    public function requestDetail(Request $http, int $id)
    {
        $request = $this->query()->findOrFail($id);
        abort_unless($request->type === 'supply' || $request->supply_applicant_id, 403);

        return redirect()->route('requests.detail', [
            'id' => $request->id, 'section' => 'supply',
            'back' => $http->query('back', '/supply/requests'),
        ]);
    }

    /**
     * Обновить количество позиции
     */
    public function updateItemQuantity(Request $request, $requestId, $itemId)
    {
        app(\App\Services\SupplyWorkflow::class)->updateQuantity((int) $requestId, (int) $itemId, $request->user(), $request->all());

        return back()->with('success', 'Количество обновлено');
    }

    /**
     * Конвертировать заявку на снабжение в заявку на расход
     */
    public function convert(Request $request, $id)
    {
        app(\App\Services\SupplyWorkflow::class)->convert((int) $id, $request->user(), $request->all());

        return redirect()->route('supply.requests')->with('success', 'Заявка передана на финансирование');
    }

    /**
     * Получить список доступных согласующих
     */
    public function approvers(Request $http)
    {
        $http->validate(['request_id' => 'required|integer', 'purpose' => 'sometimes|in:add']);
        $actor = $http->user();
        $request = app(\App\Services\ApprovalRequestAccess::class)->scope(ApprovalRequest::query(), $actor)->findOrFail($http->integer('request_id'));
        if ($actor->role === 'treasurer') {
            abort_unless($actor->can('approve', $request), 403);
        }

        $participants = app(\App\Services\ApprovalParticipantPolicy::class);
        // purpose=add: «Добавить согласующего» — the same list as in the bot, without people already in the route.
        $approvers = ($http->input('purpose') === 'add'
            ? $participants->additionalApprovers($request, $actor)
            : $participants->eligible($request->project_id, [$request->applicant_id, $request->supply_applicant_id, $actor->id], $request->isManagementDocument()))
            ->orderBy('full_name')
            ->get()
            ->map(fn ($u) => [
                'id' => $u->id,
                'name' => $u->full_name,
                'title' => $u->title,
            ]);

        return response()->json($approvers);
    }

    /**
     * Отменить заявку на снабжение
     */
    public function cancel(Request $request, $id)
    {
        $data = $request->validate(['reason' => 'required|string|max:1000', 'revision' => 'required|integer|min:1']);
        app(\App\Services\SupplyWorkflow::class)->cancel((int) $id, $request->user(), $data['reason'], (int) $data['revision']);

        return redirect()->route('supply.requests')->with('success', 'Заявка отменена');
    }

    public function recordDelivery(Request $request, int $id)
    {
        app(\App\Services\SupplyWorkflow::class)->recordDelivery($id, $request->user(), $request->all());

        return back()->with('success', 'Фактическая поставка зафиксирована.');
    }

    /**
     * Скачать позиции заявки в Excel
     */
    public function exportRequestItems($id)
    {
        $approvalRequest = $this->query()->with('items')->findOrFail($id);

        if ($approvalRequest->type !== 'supply' && is_null($approvalRequest->supply_applicant_id)) {
            abort(403, 'Эта заявка не относится к снабжению.');
        }

        return \App\Exports\RequestItemsExport::download($approvalRequest);
    }

    /**
     * Поиск поставщиков по имени (API)
     */
    public function searchSuppliers(Request $request)
    {
        $query = $request->validate(['q' => 'nullable|string|max:255'])['q'] ?? null;

        // {options: […]} — the shape useRemoteOptions expects, same as the draft editor's lookup.
        return response()->json(['options' => app(\App\Services\SupplierDirectory::class)->search($query, 10)])
            ->header('Cache-Control', 'no-store, private');
    }

    /**
     * Создать нового поставщика (API)
     */
    public function storeSupplier(Request $request)
    {
        $validated = $request->validate(\App\Support\SupplierRules::text(), \App\Support\SupplierRules::messages());

        $supplier = app(\App\Services\SupplierDirectory::class)->resolve($validated);

        return response()->json($supplier);
    }

    private function query()
    {
        return app(\App\Services\SupplyWorkflow::class)->query(auth()->user());
    }

    protected function formatRequest($r): array
    {
        return \App\Support\RequestListRow::make($r) + [
            'applicant_phone' => $r->applicant?->phone,
            'items_count' => $r->items?->count() ?? 0,
        ];
    }
}
