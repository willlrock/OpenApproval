<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class SignatureSnapshotRecovery
{
    private const PREFIX = 'management_documents/signatures/';

    private const PATTERN = '~^management_documents/signatures/request_[1-9][0-9]*/(?:applicant|level_[1-9][0-9]*)_[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\.(?:png|jpg|jpeg|webp)$~D';

    /** Explicit maintenance only. A preview never changes files or database rows. */
    public function run(bool $apply = false, int $minimumAgeSeconds = 86400): array
    {
        if ($minimumAgeSeconds < 86400 || config('filesystems.disks.local.driver') !== 'local') {
            throw new RuntimeException('A local private disk and at least 24 hours of grace are required.');
        }
        $cutoff = now()->timestamp - $minimumAgeSeconds;
        if (! $apply) {
            return $this->inspect($cutoff, false);
        }
        // Coordinate with the existing legacy signature cleanup/restore command.
        $disk = Storage::disk('local');
        $disk->makeDirectory('signature-cleanup');
        $root = realpath($disk->path(''));
        if ($root === false || is_link($disk->path('signature-cleanup')) || is_link($disk->path('signature-cleanup/.lock'))
            || realpath($disk->path('signature-cleanup')) !== $root.DIRECTORY_SEPARATOR.'signature-cleanup') {
            throw new RuntimeException('Unsafe signature maintenance directory.');
        }
        $lock = @fopen($disk->path('signature-cleanup/.lock'), 'c');
        if (! $lock) {
            throw new RuntimeException('Cannot open the signature maintenance lock.');
        }
        try {
            if (! flock($lock, LOCK_EX | LOCK_NB)) {
                throw new RuntimeException('Another signature maintenance operation is running.');
            }

            return DB::transaction(function () use ($cutoff) {
                app(ApprovalWorkflowLock::class)->acquire();

                return $this->inspect($cutoff, true);
            });
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function inspect(int $cutoff, bool $apply): array
    {
        $disk = Storage::disk('local');
        $root = realpath($disk->path(''));
        if ($root === false) {
            throw new RuntimeException('Private storage is unavailable.');
        }
        $refs = [];
        $remember = function ($value) use (&$remember, &$refs): void {
            if (is_array($value) || is_object($value)) {
                foreach ($value as $child) {
                    $remember($child);
                }
            } elseif (is_string($value) && str_contains(str_replace('\\', '/', $value), 'management_documents')) {
                // Match the local disk's resolver: ./, leading slashes, backslashes
                // and internal parent segments may refer to the same stored file.
                $path = (new \League\Flysystem\WhitespacePathNormalizer)->normalizePath($value);
                if (str_starts_with($path, self::PREFIX)) {
                    $refs[$path] = true;
                }
            }
        };
        // Raw tables include soft-deleted parents, archived decisions and every type.
        foreach (['approval_requests', 'request_approvals', 'users', 'request_attachments', 'request_draft_files'] as $table) {
            foreach (DB::table($table)->orderBy('id')->cursor() as $row) {
                $remember($row);
            }
        }
        foreach (['request_revisions' => 'snapshot', 'request_drafts' => 'payload'] as $table => $column) {
            foreach (DB::table($table)->orderBy('id')->cursor() as $row) {
                $json = json_decode($row->$column, true, 512, JSON_THROW_ON_ERROR);
                if (! is_array($json)) {
                    throw new RuntimeException('Signature references contain an invalid document.');
                }
                $remember($json);
                $remember($row);
            }
        }
        foreach ($disk->allFiles('signature-cleanup') as $manifest) {
            if (str_ends_with($manifest, '.json')) {
                if (! $this->safeFile($root, $manifest, PHP_INT_MAX)) {
                    throw new RuntimeException('Unsafe signature recovery manifest.');
                }
                $json = json_decode($disk->get($manifest), true, 512, JSON_THROW_ON_ERROR);
                if (! is_array($json)) {
                    throw new RuntimeException('Invalid signature recovery manifest.');
                }
                $remember($json);
            }
        }
        // Complete all reference reads and metadata checks before the first deletion.
        $result = ['candidates' => [], 'deleted' => 0, 'preserved' => 0, 'skipped' => 0];
        foreach ($disk->allFiles(self::PREFIX) as $path) {
            if (isset($refs[$path])) {
                $result['preserved']++;

                continue;
            }
            if (! preg_match(self::PATTERN, $path) || ! $this->safeFile($root, $path, $cutoff)) {
                $result['skipped']++;

                continue;
            }
            $result['candidates'][] = $path;
        }
        if ($apply) {
            foreach ($result['candidates'] as $path) {
                if (! $this->safeFile($root, $path, $cutoff) || ! $disk->delete($path)) {
                    throw new RuntimeException('Signature deletion failed or candidate changed; earlier deletions may have completed. Rerun preview.');
                }
                $result['deleted']++;
            }
        }

        return $result;
    }

    private function safeFile(string $root, string $path, int $cutoff): bool
    {
        $absolute = $root;
        foreach (explode('/', $path) as $part) {
            $absolute .= DIRECTORY_SEPARATOR.$part;
            if (is_link($absolute)) {
                return false;
            }
        }
        clearstatcache(true, $absolute);
        $stat = @lstat($absolute);

        return $stat !== false && is_file($absolute) && realpath($absolute) === $absolute
            && $stat['mtime'] <= $cutoff;
    }
}
