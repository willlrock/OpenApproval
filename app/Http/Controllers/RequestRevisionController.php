<?php

namespace App\Http\Controllers;

use App\Models\ApprovalRequest;
use App\Services\ApprovalRequestAccess;
use App\Support\RequestStatus;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;

class RequestRevisionController extends Controller
{
    public function requestChanges(Request $http, int $id)
    {
        $data = $http->validate(['reason' => 'required|string|max:2000', 'revision' => 'required|integer']);
        app(\App\Services\ApprovalWorkflow::class)->reject($id, $http->user(), $data['reason'], (int) $data['revision'], true);

        return back()->with('success', 'Заявка возвращена автору на доработку.');
    }

    public function history(Request $http, int $id)
    {
        $r = app(ApprovalRequestAccess::class)->scope(ApprovalRequest::query(), $http->user())->findOrFail($id);
        $versions = DB::table('request_revisions')->where('approval_request_id', $id)->orderBy('version')->get()->map(function ($v) {
            $s = json_decode($v->snapshot, true);

            return ['version' => $v->version, 'saved_at' => $v->created_at, 'data' => $this->present($s), 'files' => collect($s['attachments'] ?? [])->filter(fn ($f) => ! empty($f['file_path']) || ! empty($f['telegram_file_id']))->map(fn ($f) => ['id' => $f['id'], 'name' => \App\Models\RequestAttachment::safeName($f['original_name'] ?? null, (int) $f['id'], $f['file_type'] ?? 'bin'), 'url' => route('requests.history-file', [$v->approval_request_id, $v->version, $f['id']])])->values()];
        });

        $proofs = $this->archivedProofs($id)->orderByDesc('id')->get()->map(function ($proof) use ($id) {
            $details = json_decode($proof->details, true, flags: JSON_THROW_ON_ERROR);
            $local = str_starts_with($details['payment_proof'], 'payment_proofs/');
            $file = $local || ! empty($details['payment_proof_telegram_id']);

            return ['id' => $proof->id, 'saved_at' => $proof->created_at,
                'text' => $file ? null : $details['payment_proof'],
                'url' => $file ? route('requests.history-proof', [$id, $proof->id]) : null];
        });
        $documents = $this->publishedDocuments($id)->orderByDesc('id')->get()->map(fn ($doc) => [
            'id' => $doc->id, 'issued_at' => $doc->issued_at, 'revoked_at' => $doc->revoked_at,
            'url' => route('requests.history-document', [$id, $doc->id]),
        ]);

        return Inertia::render('RequestDrafts/History', ['id' => $id, 'versions' => $versions, 'current' => $this->present($r->load(['items', 'approvals.approver', 'tranches', 'project', 'attachments'])->toArray()), 'revision' => $r->revision, 'archivedProofs' => $proofs,
            'documents' => $documents, 'canRevokeDocuments' => $http->user()->isSuperAdmin()]);
    }

    public function proof(Request $http, int $id, int $eventId)
    {
        app(ApprovalRequestAccess::class)->scope(ApprovalRequest::query(), $http->user())->findOrFail($id);
        $proof = $this->archivedProofs($id)->where('id', $eventId)->first();
        abort_unless($proof !== null, 404);
        $details = json_decode($proof->details, true, flags: JSON_THROW_ON_ERROR);
        $local = str_starts_with($details['payment_proof'], 'payment_proofs/');
        abort_unless($local || ! empty($details['payment_proof_telegram_id']), 404);

        return app(\App\Services\TelegramFileCache::class)->download($local ? $details['payment_proof'] : null,
            $local ? null : $details['payment_proof_telegram_id'], 'payment-proof-history-'.$eventId);
    }

    private function archivedProofs(int $id): \Illuminate\Database\Query\Builder
    {
        return DB::table('request_audit_events')->where('approval_request_id', $id)->where('event', 'tranche_proof_replaced');
    }

    public function document(Request $http, int $id, int $publicationId)
    {
        app(ApprovalRequestAccess::class)->scope(ApprovalRequest::query(), $http->user())->findOrFail($id);
        $file = $this->publishedDocuments($id)->where('id', $publicationId)->value('pdf_path');
        abort_unless(is_string($file) && Storage::disk('local')->exists($file), 404);

        return Storage::disk('local')->download($file, "document-{$id}-{$publicationId}.pdf");
    }

    public function revokeDocument(Request $http, int $id, int $publicationId)
    {
        $data = $http->validate(['reason' => 'required|string|max:1000']);
        DB::transaction(function () use ($http, $id, $publicationId, $data): void {
            $actor = app(\App\Services\UserAdministration::class)->lockAuthorizedAdministrator($http->user());
            abort_unless($actor->isSuperAdmin(), 403);
            $request = ApprovalRequest::lockForUpdate()->findOrFail($id);
            $document = $this->publishedDocuments($id)->where('id', $publicationId);
            abort_unless((clone $document)->exists(), 404);
            if ($document->whereNull('revoked_at')->update([
                'revoked_at' => now(), 'revoked_by' => $actor->id, 'revocation_reason' => $data['reason'],
            ])) {
                app(\App\Services\RequestAuditTrail::class)->record($request, $actor, 'document_revoked', [
                    'publication_id' => $publicationId, 'reason' => $data['reason'],
                ]);
            }
        });

        return back()->with('success', 'Документ отозван. QR показывает статус отзыва.');
    }

    private function publishedDocuments(int $id): \Illuminate\Database\Query\Builder
    {
        return DB::table('document_publications')->where('approval_request_id', $id)->whereNotNull('issued_at');
    }

    public function file(Request $http, int $id, int $version, int $fileId)
    {
        app(ApprovalRequestAccess::class)->scope(ApprovalRequest::query(), $http->user())->findOrFail($id);
        $record = DB::table('request_revisions')->where('approval_request_id', $id)->where('version', $version)->first();
        abort_unless((bool) $record, 404);
        $file = collect(json_decode($record->snapshot, true)['attachments'] ?? [])->firstWhere('id', $fileId);
        abort_unless((bool) $file, 404);

        return app(\App\Services\TelegramFileCache::class)->download($file['file_path'] ?? null, $file['telegram_file_id'] ?? null, \App\Models\RequestAttachment::safeName($file['original_name'] ?? null, $fileId, $file['file_type'] ?? 'bin'));
    }

    private function dateLabel(?string $value): ?string
    {
        return $value ? \Carbon\Carbon::parse($value)->setTimezone(config('app.timezone'))->format('d.m.Y') : null;
    }

    private function statusLabel(string $status): string
    {
        return [RequestStatus::APPROVAL_PAUSED => 'Согласование приостановлено', 'pending' => 'Ожидает', RequestStatus::PENDING_APPROVAL => 'На согласовании', RequestStatus::APPROVED => 'Утверждено', RequestStatus::PAID => 'Оплачено', RequestStatus::REJECTED => 'Отклонено', RequestStatus::REVISION_REQUESTED => 'На доработке', RequestStatus::PENDING_SUPPLY => 'В снабжении'][$status] ?? $status;
    }

    private function present(array $s): array
    {
        return [
            'Недоступные согласующие' => collect($s['route_unavailable'] ?? [])->pluck('name')->implode(', '),
            'Восстановление отправлено' => $s['route_draft']['saved_at'] ?? null,
            'Вложения' => count($s['attachments'] ?? []),
            'Название' => $s['name'], 'Статус' => $this->statusLabel($s['status']), 'Проект' => $s['project']['name'] ?? $s['project_id'],
            'Поставщик' => $s['supplier_name'] ?? null, 'ИНН' => $s['supplier_inn'] ?? null,
            'Валюта' => $s['currency'] ?? null, 'Способ оплаты' => ($s['transaction_type'] ?? null) === 'bank' ? 'Перечисление' : (($s['transaction_type'] ?? null) === 'cash' ? 'Наличные' : null),
            'Сумма' => $s['total_price'] ?? null, 'Срок' => $this->dateLabel($s['deadline_date'] ?? null),
            'Позиции' => collect($s['items'] ?? [])->map(fn ($i) => ['Название' => $i['name'], 'Описание' => $i['description'] ?? null, 'Количество' => $i['quantity'], 'Цена' => $i['price_per_unit'], 'Сумма' => $i['total_price']])->all(),
            'Согласование' => collect($s['approvals'] ?? [])->sortBy('level')->map(fn ($a) => ['Уровень' => $a['level'], 'Согласующий' => $a['approver']['full_name'] ?? $a['approver_id'], 'Решение' => $this->statusLabel($a['status']), 'Комментарий' => $a['comment'] ?? null])->values()->all(),
            'Платежи' => collect($s['tranches'] ?? [])->map(fn ($t) => ['Сумма' => $t['amount'], 'Срок' => $this->dateLabel($t['due_date'] ?? null), 'Статус' => $this->statusLabel($t['status'])])->all(),
        ];
    }
}
