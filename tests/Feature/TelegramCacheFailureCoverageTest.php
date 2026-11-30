<?php

use App\Services\TelegramFileCache;
use Illuminate\Support\Facades\Storage;
use SergiX44\Nutgram\Nutgram;

beforeEach(function () {
    Storage::fake('local');
    $this->fileId = 'fixture_telegram_file_id';
    $this->path = 'telegram-cache/'.hash('sha256', $this->fileId);
});
test('file cache rechecks after acquiring a lock and reuses concurrently stored data', function () {
    $lock = Mockery::mock(\Illuminate\Contracts\Cache\Lock::class);
    \Illuminate\Support\Facades\Cache::shouldReceive('lock')->once()->andReturn($lock);
    $lock->shouldReceive('block')->once()->andReturnUsing(function ($seconds, $callback) {
        Storage::disk('local')->put($this->path, 'cached');

        return $callback();
    });
    $this->mock(Nutgram::class)->shouldNotReceive('getFile');
    expect(app(TelegramFileCache::class)->resolve($this->fileId))->toBe($this->path);
});
test('file cache converts Telegram metadata failure into a safe gateway error', function () {
    $this->mock(Nutgram::class)->shouldReceive('getFile')->once()->andThrow(new RuntimeException('sensitive transport failure'));
    try {
        app(TelegramFileCache::class)->resolve($this->fileId);
        $this->fail('Expected gateway error');
    } catch (\Symfony\Component\HttpKernel\Exception\HttpException $error) {
        expect($error->getStatusCode())->toBe(502)->and($error->getMessage())->not->toContain('sensitive');
        expect($error)->toBeInstanceOf(\App\Exceptions\TelegramFileTransferException::class)
            ->and($error->diagnostics['transfer_stage'])->toBe('get_file')
            ->and($error->diagnostics['exception_type'])->toBe(RuntimeException::class)
            ->and($error->getPrevious())->toBeNull();
    }
});

test('permanent HTTP file download failure retains upstream status and removes the incomplete file without retrying', function () {
    config(['nutgram.token' => 'credential-secret']);
    $metadata = new \SergiX44\Nutgram\Telegram\Types\Media\File;
    $metadata->file_path = 'documents/private.xlsx';
    $this->mock(Nutgram::class)->shouldReceive('getFile')->once()->andReturn($metadata);
    \Illuminate\Support\Facades\Http::fake(['*' => \Illuminate\Support\Facades\Http::response('private-file', 404)]);
    try {
        app(TelegramFileCache::class)->resolve($this->fileId);
        $this->fail('Expected download failure');
    } catch (\App\Exceptions\TelegramFileTransferException $error) {
        expect($error->getStatusCode())->toBe(502)
            ->and($error->diagnostics['transfer_stage'])->toBe('download')
            ->and($error->diagnostics['upstream_status'])->toBe(404)
            ->and($error->getPrevious())->toBeNull()
            ->and(json_encode($error->diagnostics))->not->toContain('credential-secret', 'private-file', 'private.xlsx');
    }
    expect(Storage::disk('local')->allFiles())->toBe([]);
    \Illuminate\Support\Facades\Http::assertSentCount(1);
});
test('file download resolves Telegram cache only when no private path exists', function (bool $id) {
    Storage::disk('local')->put($this->path, 'cached');
    if (! $id) {
        expect(fn () => app(TelegramFileCache::class)->download(null, null))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);

        return;
    }
    $response = app(TelegramFileCache::class)->download(null, $this->fileId, '../file.pdf');
    ob_start();
    $response->sendContent();
    $content = ob_get_clean();
    expect($content)->toBe('cached')->and($response->headers->get('Content-Disposition'))->toContain('file.pdf');
})->with([true, false]);
test('temporary cache copies are removed when reading cached source fails', function () {
    Storage::disk('local')->put($this->path, 'cached');
    $before = glob(sys_get_temp_dir().'/teg-import-*');
    $disk = Mockery::mock(Storage::disk('local'))->makePartial();
    $disk->shouldReceive('path')->with($this->path)->once()->andThrow(new RuntimeException('Storage unavailable'));
    Storage::set('local', $disk);
    expect(fn () => app(TelegramFileCache::class)->temporaryCopy($this->fileId))->toThrow(RuntimeException::class, 'Storage unavailable');
    expect(glob(sys_get_temp_dir().'/teg-import-*'))->toBe($before);
});

test('temporary copy allocation failure does not affect the cached file', function () {
    Storage::disk('local')->put($this->path, 'cached');
    $service = new class extends TelegramFileCache
    {
        protected function createTemporaryPath(): string|false
        {
            return false;
        }
    };
    expect(fn () => $service->temporaryCopy($this->fileId))->toThrow(RuntimeException::class, 'Не удалось подготовить временный файл.');
    expect(Storage::disk('local')->get($this->path))->toBe('cached');
});
