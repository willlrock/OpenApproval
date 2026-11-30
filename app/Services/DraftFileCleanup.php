<?php

namespace App\Services;

use App\Models\ApprovalRequest;
use App\Models\RequestAttachment;
use App\Models\RequestDraft;
use App\Models\RequestDraftFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\FilesystemException;

class DraftFileCleanup
{
    public function removeDraft(RequestDraft $draft): void
    {
        $paths = [...$draft->files()->pluck('path')->all(), $draft->management_preview_path];
        $draft->files()->delete();
        $draft->delete();
        $this->afterCommit($paths);
    }

    public function afterCommit(array $paths): void
    {
        DB::afterCommit(function () use ($paths) {
            foreach (array_unique(array_filter($paths)) as $path) {
                // Archived attachments and soft-deleted requests can still be restored.
                if (RequestDraftFile::where('path', $path)->exists()
                    || RequestDraft::where('management_preview_path', $path)->exists()
                    || RequestAttachment::where('file_path', $path)->exists()
                    || ApprovalRequest::withTrashed()->where(fn ($query) => $query
                        ->where('source_docx_path', $path)->orWhere('preview_pdf_path', $path))->exists()) {
                    continue;
                }
                try {
                    if (! Storage::disk('local')->delete($path)) {
                        Log::warning('Draft attachment cleanup failed', ['path' => $path]);
                    }
                } catch (FilesystemException) {
                    Log::warning('Draft attachment cleanup failed', ['path' => $path]);
                }
            }
        });
    }
}
