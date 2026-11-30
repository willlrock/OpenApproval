<?php

use App\Services\TelegramFileCache;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

beforeEach(function () {
    Storage::fake('local');
    $this->fileId = 'retention_boundary_file';
    $this->path = 'telegram-cache/'.hash('sha256', $this->fileId);
});

test('downloads refuse a missing or nonregular cache entry without a Telegram identifier', function (bool $directory) {
    if ($directory) {
        Storage::disk('local')->makeDirectory($this->path);
    }
    try {
        app(TelegramFileCache::class)->download($this->path, null);
        $this->fail('Unavailable cache entry was returned');
    } catch (HttpException $error) {
        expect($error->getStatusCode())->toBe(404);
    }
})->with([true, false]);

test('a directory at the cache key cannot be reused as a completed download', function () {
    Storage::disk('local')->makeDirectory($this->path);
    $this->mock(SergiX44\Nutgram\Nutgram::class)->shouldReceive('getFile')->once()->andThrow(new RuntimeException('Metadata unavailable'));
    try {
        app(TelegramFileCache::class)->resolve($this->fileId);
        $this->fail('Directory reused as a download');
    } catch (HttpException $error) {
        expect($error->getStatusCode())->toBe(502);
    }
});

test('an older cache entry is safely touched after the owner wait expires and a lock becomes available', function () {
    Http::preventStrayRequests();
    Storage::disk('local')->put($this->path, 'cached');
    $absolute = Storage::disk('local')->path($this->path);
    touch($absolute, now()->subDays(40)->getTimestamp());
    $lock = Mockery::mock(Lock::class);
    Cache::shouldReceive('lock')->times(3)->andReturn($lock);
    $attempt = 0;
    $lock->shouldReceive('get')->twice()->andReturnUsing(function ($callback) use (&$attempt) {
        return ++$attempt === 1 ? false : $callback();
    });
    $lock->shouldReceive('block')->once()->andThrow(new LockTimeoutException);
    expect(app(TelegramFileCache::class)->resolve($this->fileId))->toBe($this->path);
    clearstatcache(true, $absolute);
    expect(filemtime($absolute))->toBe(now()->getTimestamp());
    Http::assertNothingSent();
});

test('a cache entry removed before the touch lock is acquired does not become a valid download', function () {
    Storage::disk('local')->put($this->path, 'cached');
    $absolute = Storage::disk('local')->path($this->path);
    $lock = Mockery::mock(Lock::class);
    Cache::shouldReceive('lock')->twice()->andReturn($lock);
    $lock->shouldReceive('get')->once()->andReturnUsing(function ($callback) use ($absolute) {
        unlink($absolute);

        return $callback();
    });
    $lock->shouldReceive('block')->once()->andThrow(new LockTimeoutException);
    expect(fn () => app(TelegramFileCache::class)->resolve($this->fileId))->toThrow(ServiceUnavailableHttpException::class);
    Storage::disk('local')->assertMissing($this->path);
});

test('an allocated import copy is removed if the cached source becomes unavailable', function () {
    Storage::disk('local')->put($this->path, 'cached');
    $temporary = tempnam(sys_get_temp_dir(), 'cache-copy-boundary-');
    $service = new class($this->path, $temporary) extends TelegramFileCache
    {
        public function __construct(private string $cachedPath, private string $temporary) {}

        public function resolve(string $fileId): string
        {
            return $this->cachedPath;
        }

        protected function createTemporaryPath(): string|false
        {
            return $this->temporary;
        }
    };
    $disk = Mockery::mock(Storage::disk('local'))->makePartial();
    $disk->shouldReceive('path')->with($this->path)->once()->andThrow(new RuntimeException('Storage unavailable'));
    Storage::set('local', $disk);
    try {
        expect(fn () => $service->temporaryCopy($this->fileId))->toThrow(RuntimeException::class, 'Storage unavailable');
        expect(file_exists($temporary))->toBeFalse();
        expect(Storage::disk('local')->get($this->path))->toBe('cached');
    } finally {
        if (is_file($temporary)) {
            unlink($temporary);
        }
    }
});

test('cache cleanup stops at its file budget and leaves other expired entries intact', function () {
    foreach (['a', 'b'] as $character) {
        $path = 'telegram-cache/'.str_repeat($character, 64);
        Storage::disk('local')->put($path, 'proof');
        touch(Storage::disk('local')->path($path), now()->subDays(40)->getTimestamp());
    }
    expect(app(TelegramFileCache::class)->pruneExpired(30, true, 1))->toBe(['files' => 1, 'bytes' => 5]);
    expect(Storage::disk('local')->allFiles('telegram-cache'))->toHaveCount(1);
});

test('cache cleanup reports filesystem deletion failure without claiming success', function () {
    if (PHP_OS_FAMILY === 'Windows') {
        $this->markTestSkipped('Requires Unix directory permissions.');
    }
    Storage::disk('local')->put($this->path, 'proof');
    $absolute = Storage::disk('local')->path($this->path);
    touch($absolute, now()->subDays(40)->getTimestamp());
    $root = dirname($absolute);
    chmod($root, 0500);
    try {
        if (is_writable($root)) {
            $this->markTestSkipped('Filesystem does not enforce Unix directory permissions.');
        }
        set_error_handler(fn () => true, E_WARNING);
        try {
            expect(fn () => app(TelegramFileCache::class)->pruneExpired(30, true))->toThrow(RuntimeException::class, 'Unable to prune expired Telegram cache file.');
            expect(is_file($absolute))->toBeTrue();
        } finally {
            restore_error_handler();
        }
    } finally {
        chmod($root, 0700);
    }
});
