<?php

use App\Exceptions\TelegramFileTransferException;
use App\Services\TelegramFileCache;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Media\File;

beforeEach(function () {
    Storage::fake('local');
    Http::preventStrayRequests();
    $this->fileId = 'read_retry_telegram_file';
    $this->path = 'telegram-cache/'.hash('sha256', $this->fileId);
    $this->metadata = new File;
    $this->metadata->file_path = 'documents/secret.xlsx';
    $this->service = new class extends TelegramFileCache
    {
        public float $clock = 0;

        public float $pause = 0.25;

        protected function transferTime(): float
        {
            return $this->clock;
        }

        protected function pauseForRetry(): void
        {
            $this->clock += $this->pause;
        }
    };
});

test('the observed getFile timeout is retried and imports a complete cached file', function () {
    $bot = $this->mock(Nutgram::class);
    $bot->shouldReceive('getFile')->once()->ordered()->andThrow(new ConnectException('secret-token', new Request('GET', 'https://example.com'), null, ['errno' => 28]));
    $bot->shouldReceive('getFile')->once()->ordered()->andReturn($this->metadata);
    $bot->shouldNotReceive('sendMessage', 'sendDocument');
    Http::fake(['*' => Http::response('complete Excel')]);
    $temporary = $this->service->temporaryCopy($this->fileId);
    try {
        expect(file_get_contents($temporary))->toBe('complete Excel')
            ->and(Storage::disk('local')->get($this->path))->toBe('complete Excel');
    } finally {
        unlink($temporary);
    }
    Http::assertSentCount(1);
});

test('metadata retries stop at two attempts and retain only safe final diagnostics', function () {
    $this->mock(Nutgram::class)->shouldReceive('getFile')->twice()->andThrow(new ConnectException('secret-token', new Request('GET', 'https://example.com'), null, ['errno' => 28]));
    try {
        $this->service->resolve($this->fileId);
        $this->fail('Expected failure');
    } catch (TelegramFileTransferException $error) {
        expect($error->diagnostics['curl_errno'])->toBe(28)
            ->and($error->diagnostics['transfer_stage'])->toBe('get_file')
            ->and($error->getPrevious())->toBeNull()
            ->and($error->getMessage())->not->toContain('secret-token');
    }
    Http::assertNothingSent();
    expect(Storage::disk('local')->allFiles())->toBe([]);
});

test('the actual Telegram SDK recovers a getFile connection timeout without writing to Telegram', function () {
    $history = [];
    $handler = GuzzleHttp\HandlerStack::create(new GuzzleHttp\Handler\MockHandler([
        new ConnectException('fixture timeout', new Request('POST', 'https://example.com'), null, ['errno' => 28]),
        new Response(200, ['Content-Type' => 'application/json'], json_encode(['ok' => true, 'result' => [
            'file_id' => $this->fileId, 'file_unique_id' => 'fixture', 'file_path' => 'documents/fixture.xlsx', 'file_size' => 8,
        ]])),
    ]));
    $handler->push(GuzzleHttp\Middleware::history($history));
    app()->instance(Nutgram::class, new Nutgram('123456789:fixture-test-token', new SergiX44\Nutgram\Configuration(clientOptions: ['handler' => $handler])));
    Http::fake(['*' => Http::response('complete')]);
    expect(app(TelegramFileCache::class)->resolve($this->fileId))->toBe($this->path)
        ->and(Storage::disk('local')->get($this->path))->toBe('complete')
        ->and($history)->toHaveCount(2);
    foreach ($history as $request) {
        expect($request['request']->getUri()->getPath())->toEndWith('/getFile');
    }
});

test('permanent metadata errors are never retried', function (int $status, ?int $errno) {
    $error = new RequestException('secret-token', new Request('GET', 'https://example.com'), $status ? new Response($status) : null, null, ['errno' => $errno]);
    $this->mock(Nutgram::class)->shouldReceive('getFile')->once()->andThrow($error);
    expect(fn () => $this->service->resolve($this->fileId))->toThrow(TelegramFileTransferException::class);
    Http::assertNothingSent();
})->with([[400, 28], [401, null], [403, null], [404, null], [429, null], [0, 60], [0, null]]);

test('a partial file is discarded before retrying a transient read failure', function (int $status, int $errno) {
    $this->mock(Nutgram::class)->shouldReceive('getFile')->once()->andReturn($this->metadata);
    $attempts = 0;
    Http::fake(function ($request, $options) use (&$attempts, $status, $errno) {
        $attempts++;
        if ($attempts === 1) {
            file_put_contents($options['sink'], 'partial secret content');
            $this->service->clock += 5;
            if ($status) {
                return Http::response('upstream error', $status);
            }
            throw new ConnectException('secret-token', new Request('GET', 'https://example.com'), null, ['errno' => $errno]);
        }
        expect(is_file($options['sink']))->toBeFalse()
            ->and($options['timeout'])->toBe(39.75)
            ->and($options['connect_timeout'])->toBe(5);

        return Http::response('complete');
    });
    expect($this->service->resolve($this->fileId))->toBe($this->path)
        ->and(Storage::disk('local')->get($this->path))->toBe('complete')
        ->and(Storage::disk('local')->allFiles())->toBe([$this->path])
        ->and($attempts)->toBe(2);
})->with([[0, 6], [0, 7], [0, 18], [0, 28], [0, 52], [0, 55], [0, 56], [502, 0], [503, 0], [504, 0]]);

test('a failed retry leaves no partial cached file', function () {
    $this->mock(Nutgram::class)->shouldReceive('getFile')->once()->andReturn($this->metadata);
    $attempts = 0;
    Http::fake(function ($request, $options) use (&$attempts) {
        $attempts++;
        file_put_contents($options['sink'], 'partial');

        return Http::response('upstream error', 503);
    });
    expect(fn () => $this->service->resolve($this->fileId))->toThrow(TelegramFileTransferException::class)
        ->and($attempts)->toBe(2)
        ->and(Storage::disk('local')->allFiles())->toBe([]);
});

test('download retries cannot extend the shared download time budget', function (float $elapsed, float $pause) {
    $this->mock(Nutgram::class)->shouldReceive('getFile')->once()->andReturn($this->metadata);
    $this->service->pause = $pause;
    $attempts = 0;
    Http::fake(function () use (&$attempts, $elapsed) {
        $attempts++;
        $this->service->clock += $elapsed;

        return Http::response('upstream error', 503);
    });
    expect(fn () => $this->service->resolve($this->fileId))->toThrow(TelegramFileTransferException::class)
        ->and($attempts)->toBe(1)
        ->and(Storage::disk('local')->allFiles())->toBe([]);
})->with([[45.0, 0.25], [44.0, 1.5]]);

test('a cache hit never starts metadata or file requests', function () {
    Storage::disk('local')->put($this->path, 'cached');
    $this->mock(Nutgram::class)->shouldNotReceive('getFile');
    expect($this->service->resolve($this->fileId))->toBe($this->path);
    Http::assertNothingSent();
});
