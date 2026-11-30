<?php

namespace App\Http\Controllers;

use App\Models\ApprovalRequest;
use App\Models\RequestAttachment;
use App\Models\RequestDraft;
use App\Models\Supplier;
use App\Services\ApprovalRequestCreation;
use App\Services\PdfImport\PaymentRequestPdfImportService;
use App\Services\RequestDraftLimits;
use App\Support\RequestStatus;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;

class RequestDraftController extends Controller
{
    public function index(Request $http)
    {
        return Inertia::render('RequestDrafts/Index', [
            'drafts' => RequestDraft::where('user_id', $http->user()->id)->whereNull('submitted_request_id')->latest('updated_at')->get()->map(fn ($d) => [
                'id' => $d->id, 'name' => $d->payload['title'] ?? $d->payload['items'][0]['name'] ?? 'Новая заявка', 'type' => $d->payload['type'] ?? 'approval', 'version' => $d->version, 'updated_at' => $d->updated_at->format('d.m.Y H:i'),
                'expiring' => $d->updated_at->lte(now()->subDays(\App\Services\RequestDraftRetention::DAYS - \App\Services\RequestDraftRetention::WARNING_DAYS)),
            ]),
            'submitted' => ApprovalRequest::submittedBy($http->user())->latest()->paginate(15)->through(fn ($r) => $r->only(['id', 'name', 'type', 'status', 'total_price', 'currency'])),
        ]);
    }

    public function destroy(Request $http, string $id)
    {
        try {
            DB::transaction(function () use ($http, $id) {
                $draft = $this->locked($http, $id);
                app(\App\Services\DraftFileCleanup::class)->removeDraft($draft);
            });
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException|\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
            // JSON clients keep the plain 404/409. The page gets an answer its
            // delete dialog can show instead of Inertia's error window.
            $status = $e instanceof \Illuminate\Database\Eloquent\ModelNotFoundException ? 404 : $e->getStatusCode();
            if ($http->expectsJson() || ! in_array($status, [404, 409], true)) {
                throw $e;
            }
            if ($status === 404) {
                return to_route('request-drafts.index')->with('success', 'Черновик уже удалён.');
            }

            return to_route('request-drafts.index')->withErrors([
                'draft' => 'Черновик изменили в другой вкладке или уже отправили. Список обновлён: проверьте черновик и подтвердите удаление ещё раз.',
            ]);
        }

        return to_route('request-drafts.index')->with('success', 'Черновик удалён.');
    }

    public function revise(Request $http, int $id)
    {
        $draft = DB::transaction(function () use ($http, $id) {
            $source = ApprovalRequest::where('applicant_id', $http->user()->id)->lockForUpdate()->findOrFail($id);
            abort_unless(in_array($source->status, RequestStatus::RETURNED) && in_array($source->type, ['approval', 'supply']) && ! $source->supply_applicant_id && ! $source->tranches()->where('status', 'paid')->exists(), 409);
            $existing = RequestDraft::where('user_id', $http->user()->id)->where('source_request_id', $id)->where('is_revision', true)->where('source_revision', $source->revision)->whereNull('submitted_request_id')->first();
            if ($existing) {
                return $existing;
            }

            $draft = app(RequestDraftLimits::class)->create(['id' => (string) Str::uuid(), 'user_id' => $http->user()->id, 'source_request_id' => $id, 'is_revision' => true, 'source_revision' => $source->revision, 'payload' => [
                ...$source->only(['type', 'project_id', 'currency', 'transaction_type', 'supplier_id', 'supplier_name', 'supplier_inn']),
                'deadline_date' => $source->deadline_date?->toDateString(),
                'items' => $source->items->map->only(['name', 'description', 'quantity', 'price_per_unit'])->all(),
                'approvers' => $source->approvals->sortBy('level')->pluck('approver_id')->values()->all(),
                'tranches' => $source->tranches->map(fn ($t) => ['amount' => $t->amount, 'due_date' => $t->due_date?->toDateString(), 'comment' => $t->comment])->all(),
            ]]);
            $this->initializeRevisionFiles($draft);

            return $draft;
        });

        return to_route('request-drafts.edit', $draft->id);
    }

    public function store(Request $http, ApprovalRequestCreation $creation)
    {
        $data = $http->validate(['type' => 'sometimes|required|in:approval,supply']);
        $projects = $creation->projects($http->user());
        $projectId = $projects->count() === 1 ? $projects->first()?->id : null;

        $draft = app(RequestDraftLimits::class)->create(['id' => (string) Str::uuid(), 'user_id' => $http->user()->id, 'payload' => [
            'type' => $data['type'] ?? 'approval', 'project_id' => $projectId ?? '', 'currency' => 'UZS', 'transaction_type' => 'bank',
            'supplier_id' => '', 'supplier_name' => '', 'supplier_inn' => '', 'deadline_date' => '',
            'items' => [['name' => '', 'description' => '', 'quantity' => '1', 'price_per_unit' => '']], 'approvers' => [], 'tranches' => [],
        ]]);

        return to_route('request-drafts.edit', $draft->id);
    }

    public function edit(Request $http, string $id, ApprovalRequestCreation $creation)
    {
        $draft = DB::transaction(function () use ($http, $id) {
            $draft = RequestDraft::where('user_id', $http->user()->id)->lockForUpdate()->findOrFail($id);
            $this->initializeRevisionFiles($draft);

            return $draft;
        });
        if ($draft->submitted_request_id) {
            return to_route('requests.detail', $draft->submitted_request_id);
        }
        if (($draft->payload['type'] ?? '') === 'management_document') {
            return app(ManagementDraftController::class)->edit($http, $id);
        }
        $projects = $creation->projects($http->user());
        $projectId = (int) ($draft->payload['project_id'] ?? 0);
        $selectedProject = $projects->firstWhere('id', $projectId);
        $supplierId = $draft->payload['supplier_id'] ?? null;
        $supplierId = is_int($supplierId) || is_string($supplierId)
            ? (filter_var($supplierId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0)
            : 0;

        return Inertia::render('RequestDrafts/Edit', [
            'draft' => $this->present($draft), 'projects' => $projects->map->only(['id', 'name']),
            'approversByProject' => $selectedProject ? [$projectId => $creation->approvers($projectId, $http->user()->id)->map->only(['id', 'full_name', 'title'])] : (object) [],
            'supplyApproversByProject' => $selectedProject ? [$projectId => $creation->supplyApprovers($projectId, $http->user()->id)->map->only(['id', 'full_name', 'title'])] : (object) [],
            'suppliers' => Supplier::where('is_active', true)->whereKey($supplierId)->get(['id', 'name', 'inn']),
        ]);
    }

    public function suppliers(Request $http, string $id)
    {
        $this->owned($http, $id);
        $data = $http->validate(['q' => 'nullable|string|max:255']);
        $suppliers = app(\App\Services\SupplierDirectory::class)->search($data['q'] ?? null, 20);

        return response()->json(['options' => $suppliers])->header('Cache-Control', 'no-store, private');
    }

    public function projectOptions(Request $http, string $id, ApprovalRequestCreation $creation)
    {
        $this->owned($http, $id);
        $data = $http->validate(['project_id' => ['required', 'integer', \Illuminate\Validation\Rule::in($creation->projects($http->user())->pluck('id')->all())]]);
        $projectId = (int) $data['project_id'];

        return response()->json(['options' => [
            'approvers' => $creation->approvers($projectId, $http->user()->id)->map->only(['id', 'full_name', 'title'])->values(),
            'supplyChain' => $creation->supplyApprovers($projectId, $http->user()->id)->map->only(['id', 'full_name', 'title'])->values(),
        ]])->header('Cache-Control', 'no-store, private');
    }

    public function update(Request $http, string $id)
    {
        $data = $http->validate(['version' => 'required|integer|min:1', 'payload' => 'required|array',
            'payload.items' => 'sometimes|array|max:100', 'payload.approvers' => 'sometimes|array|max:30', 'payload.tranches' => 'sometimes|array|max:50']);
        $data['payload'] = \Illuminate\Support\Arr::only($http->input('payload'), ['type', 'project_id', 'currency', 'transaction_type', 'supplier_id', 'supplier_name', 'supplier_inn', 'deadline_date', 'items', 'approvers', 'tranches', 'title', 'document_kind', 'effective_date_mode', 'effective_date', 'source_file_id']);
        abort_if(strlen(json_encode($data['payload'])) > 150000, 422, 'Черновик слишком большой.');

        return DB::transaction(function () use ($http, $id, $data) {
            $draft = $this->locked($http, $id);
            $draft->update(['payload' => $data['payload'], 'version' => $draft->version + 1]);

            return response()->json($this->present($draft));
        });
    }

    public function upload(Request $http, string $id)
    {
        $http->validate(['version' => 'required|integer|min:1', 'file' => 'required|file|max:'.RequestAttachment::MAX_KILOBYTES.'|mimes:pdf,jpg,jpeg,png,doc,docx,xls,xlsx,csv,txt,ods']);
        $upload = new \App\Support\StoredUpload;
        try {
            return DB::transaction(function () use ($http, $id, $upload) {
                $draft = $this->locked($http, $id);
                abort_if($draft->files()->count() >= RequestAttachment::MAX_FILES, 422, 'Не больше '.RequestAttachment::MAX_FILES.' вложений.');
                $file = $http->file('file');
                app(RequestDraftLimits::class)->assertStorage($draft->user_id, (int) $file->getSize());
                try {
                    $upload->path = $file->store('attachments/drafts/'.$draft->id, 'local');
                    if (! $upload->path || ! Storage::disk('local')->exists($upload->path)) {
                        throw \League\Flysystem\UnableToWriteFile::atLocation('attachments/drafts/'.$draft->id);
                    }
                } catch (\League\Flysystem\FilesystemException) {
                    Log::warning('Draft attachment storage failed', ['draft_id' => $draft->id]);
                    abort(503, 'Не удалось сохранить вложение. Повторите загрузку. Если ошибка повторится, обратитесь к администратору.');
                }
                $uploaded = $draft->files()->create(['name' => mb_substr(basename($file->getClientOriginalName()), 0, 200), 'path' => $upload->path, 'file_type' => $file->extension()]);
                $draft->update(['version' => $draft->version + 1]);

                return response()->json($this->present($draft) + ['uploaded_file_id' => $uploaded->id]);
            });
        } catch (\Throwable $e) {
            if ($upload->path) {
                Storage::disk('local')->delete($upload->path);
            }
            throw $e;
        }
    }

    public function removeFile(Request $http, string $id, int $fileId)
    {
        return DB::transaction(function () use ($http, $id, $fileId) {
            $draft = $this->locked($http, $id);
            $file = $draft->files()->findOrFail($fileId);
            $path = $file->path;
            $file->delete();
            $changes = ['version' => $draft->version + 1];
            if (($draft->payload['type'] ?? null) === 'management_document'
                && (int) ($draft->payload['source_file_id'] ?? 0) === $fileId) {
                $changes['payload'] = array_replace($draft->payload, ['source_file_id' => null]);
            }
            $draft->update($changes);
            app(\App\Services\DraftFileCleanup::class)->afterCommit([$path]);

            return response()->json($this->present($draft));
        });
    }

    public function file(Request $http, string $id, int $fileId)
    {
        $file = $this->owned($http, $id)->files()->findOrFail($fileId);

        return app(\App\Services\TelegramFileCache::class)->download($file->path, $file->telegram_file_id, $file->name);
    }

    public function analyze(Request $http, string $id, int $fileId, PaymentRequestPdfImportService $import, ApprovalRequestCreation $creation)
    {
        $file = $this->owned($http, $id)->files()->findOrFail($fileId);
        abort_unless($file->file_type === 'pdf', 422);
        $temporary = null;
        try {
            $disk = Storage::disk('local');
            $path = $file->path && $disk->exists($file->path) ? $disk->path($file->path) : null;
            if ($path === null && $file->telegram_file_id) {
                $path = $temporary = app(\App\Services\TelegramFileCache::class)->temporaryCopy($file->telegram_file_id);
            }
            if ($path === null) {
                throw new \RuntimeException('PDF attachment is missing.');
            }
            $result = $import->analyze($path, $creation->projects($http->user()));
        } catch (\Throwable) {
            return response()->json(['message' => 'Не удалось прочитать PDF. Файл сохранён; заполните поля вручную.'], 422);
        } finally {
            if ($temporary !== null && is_file($temporary)) {
                unlink($temporary);
            }
        }
        $parsed = $result['parsed'];
        $match = $result['match'];

        return response()->json(['suggestion' => [
            'project_id' => $match['project']->id ?? null,
            'supplier_name' => $match['supplier_party']['name'] ?? null,
            'supplier_inn' => $match['supplier_party']['inn'] ?? null,
            'currency' => $parsed->currency,
            'amount' => $parsed->suggestedPaymentAmount ?? $parsed->totalAmount,
            'name' => trim(($parsed->documentType ?? 'Оплата по PDF').' '.($parsed->documentNumber ?? '')),
        ], 'message' => 'Проверьте распознанные данные. Импорт заменит позиции одной суммой из документа.']);
    }

    public function importItems(Request $http, string $id, int $fileId, \App\Services\RequestItemsTable $import)
    {
        $http->validate(['version' => 'required|integer|min:1']);
        $draft = $this->owned($http, $id);
        abort_if($draft->submitted_request_id || $draft->version !== $http->integer('version'), 409, 'Черновик изменён. Обновите данные.');
        $file = $draft->files()->findOrFail($fileId);
        abort_unless($file->path && Storage::disk('local')->exists($file->path), 422, 'Загрузите таблицу файлом перед импортом.');
        try {
            $items = $import->parse(Storage::disk('local')->path($file->path), $file->name, ($draft->payload['type'] ?? '') === 'supply');
        } catch (\Illuminate\Validation\ValidationException $error) {
            throw $error;
        } catch (\Throwable $error) {
            Log::warning('request.items_import_failed', ['exception_type' => $error::class, 'draft_id' => $id]);
            throw \Illuminate\Validation\ValidationException::withMessages(['file' => 'Не удалось прочитать таблицу. Проверьте формат и заголовки.']);
        }

        return response()->json(['items' => $items]);
    }

    public function submit(Request $http, string $id, ApprovalRequestCreation $creation)
    {
        $http->validate(['version' => 'required|integer|min:1']);
        $requestId = DB::transaction(function () use ($http, $id, $creation) {
            app(\App\Services\ApprovalParticipantPolicy::class)->lockWorkflow();
            $draft = RequestDraft::where('user_id', $http->user()->id)->lockForUpdate()->findOrFail($id);
            if ($draft->submitted_request_id) {
                abort_unless(ApprovalRequest::whereKey($draft->submitted_request_id)->exists(), 409, 'Заявка из этого черновика удалена.');

                return $draft->submitted_request_id;
            }
            abort_unless($draft->version === (int) $http->input('version'), 409, 'Черновик изменён в другой вкладке. Обновите страницу.');
            $this->initializeRevisionFiles($draft);
            if ($draft->is_revision) {
                $source = ApprovalRequest::where('applicant_id', $http->user()->id)->lockForUpdate()->findOrFail($draft->source_request_id);
                abort_unless($source->revision === $draft->source_revision, 409, 'Заявка уже исправлена. Откройте её заново.');
            }
            $request = ($draft->payload['type'] ?? '') === 'management_document'
                ? app(\App\Services\ManagementDocumentCreation::class)->fromDraft($http->user(), $draft)
                : $creation->create($http->user(), $draft->payload, $draft->files->map(fn ($f) => ['file_type' => $f->file_type, 'file_path' => $f->path ?: null, 'telegram_file_id' => $f->telegram_file_id, 'original_name' => $f->name, 'file_size' => $f->path && Storage::disk('local')->exists($f->path) ? Storage::disk('local')->size($f->path) : null])->all(), $draft->is_revision ? $draft->source_request_id : null, $draft->is_revision ? $draft->source_revision : null, (bool) $draft->is_revision);
            $draft->update(['submitted_request_id' => $request->id, 'version' => $draft->version + 1]);

            return $request->id;
        });

        return response()->json(['url' => route('requests.detail', $requestId)]);
    }

    public function show(Request $http, int $id)
    {
        ApprovalRequest::submittedBy($http->user())->findOrFail($id);

        // The applicant opened their own request: «К списку» returns to «Мои заявки».
        return to_route('requests.detail', ['id' => $id, 'back' => route('request-drafts.index', absolute: false)]);
    }

    public function submittedFile(Request $http, int $id, int $fileId)
    {
        $request = ApprovalRequest::submittedBy($http->user())->findOrFail($id);
        $file = $request->attachments()->findOrFail($fileId);

        return app(\App\Services\TelegramFileCache::class)->download($file->file_path, $file->telegram_file_id, $file->display_name);
    }

    public function copy(Request $http, int $id)
    {
        $source = ApprovalRequest::where('applicant_id', $http->user()->id)->whereIn('type', ['approval', 'supply'])->with(['items', 'approvals', 'attachments', 'tranches'])->findOrFail($id);
        $draft = DB::transaction(function () use ($source, $http) {
            $draft = app(RequestDraftLimits::class)->create(['id' => (string) Str::uuid(), 'user_id' => $http->user()->id, 'source_request_id' => $source->id, 'payload' => [
                ...$source->only(['type', 'project_id', 'currency', 'transaction_type', 'supplier_id', 'supplier_name', 'supplier_inn']),
                'deadline_date' => '', 'items' => $source->items->map->only(['name', 'description', 'quantity', 'price_per_unit'])->all(),
                'approvers' => $source->approvals->sortBy('level')->pluck('approver_id')->values()->all(), 'tranches' => [],
            ]]);
            app(RequestDraftLimits::class)->assertStorage($draft->user_id, additionalPaths: $source->attachments->pluck('file_path')->all());
            foreach ($source->attachments as $file) {
                if ($file->telegram_file_id || ($file->file_path && Storage::disk('local')->exists($file->file_path))) {
                    $draft->files()->create(['name' => $file->display_name, 'path' => $file->file_path ?: '',
                        'file_type' => $file->file_type, 'telegram_file_id' => $file->telegram_file_id]);
                }
            }

            return $draft;
        });

        return to_route('request-drafts.edit', $draft->id);
    }

    private function initializeRevisionFiles(RequestDraft $draft): void
    {
        if (! $draft->is_revision || $draft->submitted_request_id || $draft->revision_files_initialized) {
            return;
        }
        $source = ApprovalRequest::where('applicant_id', $draft->user_id)->lockForUpdate()->findOrFail($draft->source_request_id);
        abort_unless($source->revision === $draft->source_revision, 409, 'Исходная версия уже изменилась.');
        app(RequestDraftLimits::class)->assertStorage($draft->user_id, additionalPaths: $source->attachments->pluck('file_path')->all());
        foreach ($source->attachments as $file) {
            $draft->files()->create(['name' => $file->display_name,
                'path' => $file->file_path ?: '', 'file_type' => $file->file_type, 'telegram_file_id' => $file->telegram_file_id]);
        }
        $draft->update(['revision_files_initialized' => true]);
        $draft->unsetRelation('files');
    }

    private function owned(Request $http, string $id): RequestDraft
    {
        return RequestDraft::where('user_id', $http->user()->id)->findOrFail($id);
    }

    private function locked(Request $http, string $id): RequestDraft
    {
        $http->validate(['version' => 'required|integer|min:1']);
        $draft = RequestDraft::where('user_id', $http->user()->id)->lockForUpdate()->findOrFail($id);
        abort_if($draft->submitted_request_id || $draft->version !== (int) $http->input('version'), 409, 'Черновик уже отправлен или изменён в другой вкладке. Обновите страницу.');

        return $draft;
    }

    private function present(RequestDraft $draft): array
    {
        return ['id' => $draft->id, 'payload' => $draft->payload, 'version' => $draft->version, 'updated_at' => $draft->updated_at->toIso8601String(),
            'files' => $draft->files()->get()->map(fn ($f) => ['id' => $f->id, 'name' => $f->name, 'file_type' => $f->file_type, 'url' => $f->path || $f->telegram_file_id ? route('request-drafts.file', [$draft->id, $f->id]) : null]),
            'source_id' => $draft->source_request_id, 'is_revision' => $draft->is_revision];
    }
}
