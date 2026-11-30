<?php

use App\Services\TelegramFileCache;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\Process\Process;

test('a lock timeout returns a retryable response without starting another download or releasing the owner lock', function () {
    Storage::fake('local');
    Http::preventStrayRequests();
    $lock = Mockery::mock(Lock::class);
    Cache::shouldReceive('lock')->once()->andReturn($lock);
    $lock->shouldReceive('block')->once()->andThrow(new LockTimeoutException);
    $lock->shouldNotReceive('release', 'forceRelease');

    try {
        app(TelegramFileCache::class)->resolve('telegram_file_race_123');
        $this->fail('Expected a retryable response.');
    } catch (ServiceUnavailableHttpException $error) {
        expect($error->getStatusCode())->toBe(503)
            ->and($error->getHeaders()['Retry-After'])->toBe(3)
            ->and($error->getMessage())->toContain('Файл ещё загружается')
            ->and(Storage::disk('local')->allFiles())->toBe([]);
    }
    Http::assertNothingSent();
});

test('a file published at the lock timeout boundary is returned without a second download', function () {
    Storage::fake('local');
    Http::preventStrayRequests();
    $path = 'telegram-cache/'.hash('sha256', 'telegram_file_race_123');
    $lock = Mockery::mock(Lock::class);
    Cache::shouldReceive('lock')->once()->andReturn($lock);
    $lock->shouldReceive('block')->once()->andReturnUsing(function () use ($path) {
        Storage::disk('local')->put($path, 'proof');
        throw new LockTimeoutException;
    });

    expect(app(TelegramFileCache::class)->resolve('telegram_file_race_123'))->toBe($path)
        ->and(Storage::disk('local')->get($path))->toBe('proof');
    Http::assertNothingSent();
});

test('parallel downloads wait for a slow owner and reuse one complete file', function () {
    $parent = storage_path('framework/testing');
    $root = $parent.'/telegram-file-race-'.Str::uuid();
    File::ensureDirectoryExists($root);
    $environment = ['APP_ENV' => 'testing', 'SENTRY_LARAVEL_DSN' => '', 'SENTRY_FRONTEND_DSN' => '', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:'];
    $owner = new Process([PHP_BINARY, base_path('tests/Support/telegram-file-cache-worker.php'), $root, 'owner'], base_path(), $environment);
    $waiter = new Process([PHP_BINARY, base_path('tests/Support/telegram-file-cache-worker.php'), $root, 'waiter'], base_path(), $environment);
    $owner->setTimeout(20);
    $waiter->setTimeout(20);

    try {
        $owner->start();
        $deadline = microtime(true) + 10;
        while (! is_file($root.'/ready') && $owner->isRunning() && microtime(true) < $deadline) {
            usleep(20_000);
        }
        expect(is_file($root.'/ready'))->toBeTrue($owner->getErrorOutput());
        $waiter->start();
        $owner->wait();
        $waiter->wait();

        expect($owner->isSuccessful())->toBeTrue($owner->getErrorOutput())
            ->and($waiter->isSuccessful())->toBeTrue($waiter->getErrorOutput())
            ->and(json_decode($waiter->getOutput(), true))->toBe(json_decode($owner->getOutput(), true))
            ->and(json_decode($waiter->getOutput(), true)['contents'])->toBe('proof')
            ->and(file($root.'/downloads'))->toHaveCount(1);
    } finally {
        $owner->stop();
        $waiter->stop();
        $resolved = realpath($root);
        if ($resolved !== false && str_starts_with($resolved, realpath($parent).DIRECTORY_SEPARATOR.'telegram-file-race-')) {
            File::deleteDirectory($resolved);
        }
    }
});
