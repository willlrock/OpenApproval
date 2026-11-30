<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ApprovalRequest;
use App\Models\Supplier;
use App\Support\RequestStatus;
use Illuminate\Http\Request;
use Inertia\Inertia;

class SuppliersController extends Controller
{
    public function index(Request $request)
    {
        $request->validate(['search' => 'nullable|string|max:255']);
        $query = Supplier::withCount('approvalRequests');

        if ($request->filled('search')) {
            $search = $request->search;
            $query->search($search);
        }

        if ($request->filled('active')) {
            $query->where('is_active', $request->active === '1');
        }

        $suppliers = $query->orderBy('name')
            ->paginate(20)
            ->withQueryString()
            ->through(fn ($s) => [
                'id' => $s->id,
                'name' => $s->name,
                'inn' => $s->inn,
                'description' => $s->description,
                'is_active' => $s->is_active,
                'requests_count' => $s->approval_requests_count,
                'created_at' => $s->created_at?->format('d.m.Y'),
            ]);

        return Inertia::render('Dashboard/Suppliers', [
            'suppliers' => $suppliers,
            'filters' => $request->only(['search', 'active']),
        ]);
    }

    public function store(Request $request)
    {
        $request->validate([
            ...\App\Support\SupplierRules::text(),
        ], $this->validationMessages());

        Supplier::create([
            'name' => $request->name,
            'inn' => $request->inn,
            'description' => $request->description,
            'is_active' => true,
        ]);

        return back()->with('success', 'Поставщик добавлен');
    }

    public function update(Request $request, $id)
    {
        $supplier = Supplier::findOrFail($id);

        $request->validate([
            ...\App\Support\SupplierRules::text(),
            'is_active' => 'boolean',
        ], $this->validationMessages());

        $supplier->update([
            'name' => $request->name,
            'inn' => $request->inn,
            'description' => $request->description,
            'is_active' => $request->boolean('is_active', $supplier->is_active),
        ]);

        return back()->with('success', 'Поставщик обновлён');
    }

    public function destroy($id)
    {
        app(\App\Services\DirectoryDeletion::class)->supplier((int) $id, auth()->user());

        return back()->with('success', 'Поставщик удалён');
    }

    private function validationMessages(): array
    {
        return \App\Support\SupplierRules::messages();
    }

    /**
     * Import suppliers from Excel file.
     * Expected columns: name (required), inn (optional), description (optional)
     */
    public function importExcel(Request $request)
    {
        $request->validate(['file' => 'required|file|mimes:xlsx,xls,csv,txt|max:5120']);
        try {
            $plan = app(\App\Services\SupplierTableImport::class)->preview($request->file('file')->getRealPath(), $request->file('file')->getClientOriginalName());
        } catch (\Illuminate\Validation\ValidationException $error) {
            throw $error;
        } catch (\Throwable $error) {
            \Illuminate\Support\Facades\Log::warning('supplier.import_failed', ['exception_type' => $error::class]);
            throw \Illuminate\Validation\ValidationException::withMessages(['file' => 'Не удалось прочитать таблицу. Проверьте формат и заголовки столбцов.']);
        }
        $token = (string) \Illuminate\Support\Str::uuid();
        \Illuminate\Support\Facades\Cache::put('supplier-import:'.$token, ['user_id' => $request->user()->id, 'plan' => $plan], now()->addMinutes(10));

        return response()->json(['token' => $token, 'add_count' => count($plan['accepted']), 'skip_count' => count($plan['skipped']),
            'total' => $plan['total'], 'examples' => array_slice($plan['accepted'], 0, 20), 'skipped' => array_slice($plan['skipped'], 0, 100)]);
    }

    public function confirmImport(Request $request)
    {
        $data = $request->validate(['token' => 'required|uuid']);

        return \Illuminate\Support\Facades\Cache::lock('supplier-import-confirm:'.$data['token'], 60)->block(3, function () use ($request, $data) {
            $key = 'supplier-import:'.$data['token'];
            $preview = \Illuminate\Support\Facades\Cache::get($key);
            abort_unless($preview && $preview['user_id'] === $request->user()->id, 404);
            $actor = $request->user()->fresh();
            abort_unless($actor?->isApproved() && $actor->hasRole(['admin', 'superadmin', 'supplier']), 403);
            if (isset($preview['result'])) {
                return response()->json($preview['result']);
            }
            $result = app(\App\Services\SupplierTableImport::class)->apply($preview['plan']['accepted']);
            $skipped = array_merge($preview['plan']['skipped'], $result['skipped']);
            $preview['result'] = ['imported' => count($result['accepted']), 'skip_count' => count($skipped), 'skipped' => array_slice($skipped, 0, 100)];
            \Illuminate\Support\Facades\Cache::put($key, $preview, now()->addMinutes(10));

            return response()->json($preview['result']);
        });
    }

    /**
     * Attach an existing supplier (or create from request's supplier_name) to an approval request.
     */
    public function attachToRequest(Request $request, $requestId)
    {
        $request->validate([
            'inn' => \App\Support\SupplierRules::text()['inn'],
            'description' => \App\Support\SupplierRules::text()['description'],
            'supplier_id' => 'nullable|exists:suppliers,id',
            'create_from_name' => 'nullable|boolean',
        ], $this->validationMessages());

        return \Illuminate\Support\Facades\DB::transaction(function () use ($request, $requestId) {
            app(\App\Services\ApprovalWorkflowLock::class)->acquire();
            $approvalRequest = app(\App\Services\ApprovalRequestAccess::class)
                ->scopeForParticipation(ApprovalRequest::query(), $request->user())->lockForUpdate()->findOrFail($requestId);
            abort_unless(in_array($approvalRequest->status, RequestStatus::SUPPLIER_EDITABLE, true), 409, 'Реквизиты согласуемой или оплаченной заявки изменять нельзя.');

            if ($request->filled('supplier_id')) {
                $supplier = Supplier::findOrFail($request->supplier_id);
                $approvalRequest->update(['supplier_id' => $supplier->id, 'supplier_name' => $supplier->name, 'supplier_inn' => $supplier->inn]);
            } elseif ($request->boolean('create_from_name') && $approvalRequest->supplier_name) {
                $supplier = app(\App\Services\SupplierDirectory::class)->resolve(
                    [
                        'name' => $approvalRequest->supplier_name,
                        'inn' => $request->inn,
                        'description' => $request->description,
                        'is_active' => true,
                    ]
                );
                $approvalRequest->update(['supplier_id' => $supplier->id, 'supplier_name' => $supplier->name, 'supplier_inn' => $supplier->inn]);
            }

            return back()->with('success', 'Поставщик прикреплён к заявке');
        });
    }
}
