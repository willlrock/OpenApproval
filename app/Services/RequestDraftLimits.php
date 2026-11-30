<?php

namespace App\Services;

use App\Models\RequestDraft;
use App\Models\RequestDraftFile;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class RequestDraftLimits
{
    public const COUNT = 10;

    public const BYTES = 1024 ** 3;

    public function create(array $data): RequestDraft
    {
        return DB::transaction(function () use ($data) {
            User::lockForUpdate()->findOrFail($data['user_id']);
            if ($this->active($data['user_id'])->count() >= self::COUNT) {
                throw ValidationException::withMessages(['draft' => 'Достигнут лимит в 10 активных черновиков.']);
            }

            return RequestDraft::create($data);
        });
    }

    public function assertStorage(int $userId, int $newBytes = 0, array $additionalPaths = []): void
    {
        User::lockForUpdate()->findOrFail($userId);
        $paths = RequestDraftFile::whereIn('request_draft_id', $this->active($userId)->select('id'))
            ->where('path', '!=', '')->pluck('path')->merge($additionalPaths)->filter()->unique();
        $disk = Storage::disk('local');
        foreach ($paths as $path) {
            if ($disk->exists($path)) {
                $newBytes += $disk->size($path);
            }
        }
        if ($newBytes > self::BYTES) {
            throw ValidationException::withMessages(['file' => 'Вложения активных черновиков превышают лимит в 1 ГБ.']);
        }
    }

    /** @return \Illuminate\Database\Eloquent\Builder<RequestDraft> */
    private function active(int $userId): \Illuminate\Database\Eloquent\Builder
    {
        return RequestDraft::where('user_id', $userId)->whereNull('submitted_request_id');
    }
}
