<?php

namespace App\Services;

use App\Models\ApprovalRequest;
use App\Support\RequestStatus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class DocumentPublication
{
    public function prepare(ApprovalRequest $request): \stdClass
    {
        $pending = DB::table('document_publications')->where('approval_request_id', $request->id)
            ->where('revision', $request->revision)->whereNull('issued_at')->orderByDesc('id')->first();
        if ($pending) {
            return $pending;
        }

        $id = DB::table('document_publications')->insertGetId([
            'approval_request_id' => $request->id,
            'revision' => $request->revision,
            'code' => Str::random(48),
            'snapshot' => json_encode($this->snapshot($request), JSON_THROW_ON_ERROR),
        ]);

        return DB::table('document_publications')->where('id', $id)->first();
    }

    /** SVG QR code (data URI) pointing to the public verification page of this publication. */
    public function qrDataUri(ApprovalRequest $request, string $code, int $size = 200): string
    {
        $renderer = new \BaconQrCode\Renderer\ImageRenderer(
            new \BaconQrCode\Renderer\RendererStyle\RendererStyle($size),
            new \BaconQrCode\Renderer\Image\SvgImageBackEnd
        );
        $svg = (new \BaconQrCode\Writer($renderer))->writeString(route('verify', [$request->id, $code]));

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }

    public function publish(\stdClass $publication, string $path): void
    {
        DB::table('document_publications')->where('id', $publication->id)->whereNull('issued_at')
            ->update(['pdf_path' => $path, 'issued_at' => now()]);
    }

    public function publicSnapshot(ApprovalRequest $request, string $code): array
    {
        $publication = null;
        if (preg_match('/^[a-zA-Z0-9]{48}$/D', $code)) {
            $publication = DB::table('document_publications')->where('approval_request_id', $request->id)
                ->where('code', $code)->whereNotNull('issued_at')->first();
        }
        if ($publication) {
            $data = json_decode($publication->snapshot, true, flags: JSON_THROW_ON_ERROR);
            // Older snapshots could store the approval time in the creation field.
            if (! array_key_exists('finalized_at', $data)) {
                $data['created_at'] = $request->created_at->format('d.m.Y H:i');
                $data['finalized_at'] = null;
            }
        } else {
            $legacyKeys = array_filter([config('app.key'), ...config('app.previous_keys', [])]);
            abort_unless(strlen($code) === 40 && collect($legacyKeys)->contains(
                fn (string $key) => hash_equals(sha1($request->id.$request->created_at.$key), $code)
            ), 403, 'Неверный код проверки');
            $data = $this->snapshot($request);
        }
        $data['publication_status'] = match (true) {
            $publication?->revoked_at !== null || in_array($request->status, RequestStatus::STOPPED, true) => 'revoked',
            $request->trashed() || ($publication && $publication->pdf_path !== $request->pdf_url) => 'archived',
            default => 'current',
        };
        $data['legacy_verification'] = $publication === null;
        $data['total_price'] = null;
        $data['currency'] = null;

        return $data;
    }

    private function snapshot(ApprovalRequest $request): array
    {
        $request->loadMissing(['project', 'applicant', 'approvals.approver']);

        return [
            'id' => $request->id,
            'type' => $request->type,
            'document_kind' => $request->document_kind,
            'document_number' => $request->document_number,
            'effective_date_label' => $request->isManagementDocument()
                ? \App\Support\ManagementEffectiveDate::label(
                    $request->effective_date_mode, $request->effective_date, $request->finalized_at)
                : null,
            'name' => $request->name,
            'status' => $request->status,
            'project' => $request->project?->name,
            'applicant' => $request->applicant?->full_name,
            'created_at' => $request->created_at->format('d.m.Y H:i'),
            'finalized_at' => $request->finalized_at?->format('d.m.Y H:i'),
            'approvals' => $request->approvals->sortBy('level')->map(fn ($approval) => [
                'level' => $approval->level,
                'status' => $approval->status,
                'approver' => $approval->approver?->full_name,
                'action_date' => $approval->action_date
                    ? \Carbon\Carbon::parse($approval->action_date)->format('d.m.Y H:i') : null,
            ])->values()->all(),
        ];
    }
}
