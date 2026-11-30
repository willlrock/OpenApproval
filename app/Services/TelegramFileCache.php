<?php

namespace App\Services;

use App\Exceptions\TelegramFileTransferException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use SergiX44\Nutgram\Nutgram;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

class TelegramFileCache
{
    public function resolve(string $fileId): string
    {
        abort_unless(preg_match('/^[A-Za-z0-9_-]{10,512}$/D', $fileId), 404);
        $path = 'telegram-cache/'.hash('sha256', $fileId);
        if ($this->accessCached($path)) {
            return $path;
        }

        try {
            return $this->resolveLocked($fileId, $path);
        } catch (LockTimeoutException) {
            // The owner may have published the file just as our wait expired.
            $absolute = Storage::disk('local')->path($path);
            clearstatcache(true, $absolute);
            if (is_file($absolute) && ! is_link($absolute) && filemtime($absolute) >= now()->subMinute()->getTimestamp()) {
                return $path; // Freshly published files cannot be retention candidates.
            }
            if ($this->accessCached($path)) {
                return $path;
            }

            throw new ServiceUnavailableHttpException(3, 'Файл ещё загружается. Повторите скачивание через несколько секунд.');
        }
    }

    private function resolveLocked(string $fileId, string $path): string
    {
        // Cover two getFile attempts plus one shared 45-second download budget.
        // Keep the owner lease longer than this wait; never steal its lock.
        $lease = max(90, 2 * max(1, (int) config('nutgram.config.timeout', 10)) + 55);

        return Cache::lock('telegram-file:'.hash('sha256', $fileId), $lease)->block(60, function () use ($fileId, $path) {
            $absolute = Storage::disk('local')->path($path);
            clearstatcache(true, $absolute);
            if (is_file($absolute) && ! is_link($absolute)) {
                touch($absolute, now()->getTimestamp());

                return $path;
            }
            $file = $this->readWithRetry(fn () => app(Nutgram::class)->getFile($fileId), 'get_file', 'Не удалось получить файл из Telegram. Повторите позже.');
            abort_unless($file?->file_path && preg_match('#^[a-zA-Z0-9_./-]+$#D', $file->file_path) && ! str_contains($file->file_path, '..'), 404);
            abort_if(($file->file_size ?? 0) > 20 * 1024 * 1024, 413);
            Storage::disk('local')->makeDirectory('telegram-cache');
            $temporary = Storage::disk('local')->path($path.'.'.\Illuminate\Support\Str::uuid().'.tmp');
            $stage = 'download';
            try {
                $deadline = $this->transferTime() + 45;
                $this->readWithRetry(function () use ($temporary, $file, $deadline) {
                    // A retry must start a fresh file, never append to partial data.
                    if (is_file($temporary)) {
                        unlink($temporary);
                    }

                    return Http::connectTimeout(5)->timeout(max(0.001, $deadline - $this->transferTime()))->withOptions([
                        'sink' => $temporary,
                        'progress' => function ($total, $downloaded) {
                            if ($total > 20 * 1024 * 1024 || $downloaded > 20 * 1024 * 1024) {
                                throw new \RuntimeException('File too large.');
                            }
                        },
                    ])->get('https://api.telegram.org/file/bot'.config('nutgram.token').'/'.$file->file_path)->throw();
                }, 'download', 'Не удалось загрузить файл из Telegram. Повторите позже.', $deadline);
                $stage = 'cache_publish';
                abort_if(filesize($temporary) > 20 * 1024 * 1024, 413);
                if (! rename($temporary, Storage::disk('local')->path($path))) {
                    throw new \RuntimeException('Unable to cache file.');
                }
            } catch (\Throwable $error) {
                // Transport exceptions contain the bot token in the URL. Never log them.
                throw $error instanceof TelegramFileTransferException ? $error : TelegramFileTransferException::fromFailure($stage, 'Не удалось загрузить файл из Telegram. Повторите позже.', $error);
            } finally {
                if (is_file($temporary)) {
                    unlink($temporary);
                }
            }

            return $path;
        });
    }

    /**
     * Only used for read-only metadata and file downloads, never Telegram writes.
     *
     * @template T
     *
     * @param  callable(): T  $read
     * @return T
     */
    private function readWithRetry(callable $read, string $stage, string $message, ?float $deadline = null): mixed
    {
        for ($attempt = 0; ; $attempt++) {
            try {
                return $read();
            } catch (\Throwable $error) {
                $safe = TelegramFileTransferException::fromFailure($stage, $message, $error);
                $status = $safe->diagnostics['upstream_status'];
                $transient = in_array($status, [502, 503, 504], true)
                    || ($status === null && in_array($safe->diagnostics['curl_errno'], [6, 7, 18, 28, 52, 55, 56], true));
                if ($attempt > 0 || ! $transient || ($deadline !== null && $deadline - $this->transferTime() <= 0.25)) {
                    throw $safe;
                }
                $this->pauseForRetry();
                if ($deadline !== null && $this->transferTime() >= $deadline) {
                    throw $safe;
                }
            }
        }
    }

    protected function transferTime(): float
    {
        return hrtime(true) / 1_000_000_000;
    }

    protected function pauseForRetry(): void
    {
        usleep(250_000);
    }

    public function download(?string $path, ?string $fileId, string $name = 'document')
    {
        if ($path && preg_match('#^telegram-cache/[a-f0-9]{64}$#D', $path) && ! $this->accessCached($path)) {
            $path = null;
        }
        if (! $path || ! Storage::disk('local')->exists($path)) {
            abort_unless((bool) $fileId, 404);
            $path = $this->resolve($fileId);
        }

        return Storage::disk('local')->download($path, basename($name));
    }

    public function temporaryCopy(string $fileId): string
    {
        $cached = $this->resolve($fileId);
        $temporary = $this->createTemporaryPath();
        if ($temporary === false) {
            throw new \RuntimeException('Не удалось подготовить временный файл.');
        }
        try {
            if (! copy(Storage::disk('local')->path($cached), $temporary)) {
                throw new \RuntimeException('Не удалось подготовить временный файл.');
            }
        } catch (\Throwable $e) {
            unlink($temporary);
            throw $e;
        }

        return $temporary;
    }

    protected function createTemporaryPath(): string|false
    {
        return tempnam(sys_get_temp_dir(), 'teg-import-');
    }

    /** @phpstan-impure */
    private function accessCached(string $path): bool
    {
        if (! Storage::disk('local')->exists($path)) {
            return false;
        }
        $absolute = Storage::disk('local')->path($path);
        clearstatcache(true, $absolute);
        if (! is_file($absolute) || is_link($absolute)) {
            return false;
        }
        $hash = basename($path);

        return (bool) Cache::lock('telegram-file:'.$hash, 90)->get(function () use ($path) {
            $absolute = Storage::disk('local')->path($path);
            clearstatcache(true, $absolute);
            if (! is_file($absolute) || is_link($absolute)) {
                return false;
            }

            return touch($absolute, now()->getTimestamp());
        });
    }

    /** @return array{files: int, bytes: int} */
    public function pruneExpired(int $days, bool $apply = false, int $limit = 5000): array
    {
        $root = Storage::disk('local')->path('telegram-cache');
        $result = ['files' => 0, 'bytes' => 0];
        if (! is_dir($root) || is_link($root)) {
            return $result;
        }
        $cutoff = now()->subDays(max(1, $days))->getTimestamp();
        foreach (new \DirectoryIterator($root) as $entry) {
            if ($result['files'] >= max(1, $limit)) {
                break;
            }
            $name = $entry->getFilename();
            if (! preg_match('/^[a-f0-9]{64}$/D', $name) || $entry->isLink() || ! $entry->isFile()) {
                continue;
            }
            $inspect = function () use ($entry, $cutoff, $apply): array {
                $path = $entry->getPathname();
                clearstatcache(true, $path);
                if (! is_file($path) || is_link($path) || filemtime($path) >= $cutoff) {
                    return ['files' => 0, 'bytes' => 0];
                }
                $bytes = filesize($path);
                if ($apply && ! unlink($path)) {
                    throw new \RuntimeException('Unable to prune expired Telegram cache file.');
                }

                return ['files' => 1, 'bytes' => $bytes];
            };
            // The downloader uses the same lock. Never wait for or steal an active download.
            $removed = $apply ? Cache::lock('telegram-file:'.$name, 90)->get($inspect) : $inspect();
            if (is_array($removed)) {
                $result['files'] += $removed['files'];
                $result['bytes'] += $removed['bytes'];
            }
        }

        return $result;
    }
}
