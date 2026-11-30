<?php

use App\Exceptions\TelegramFileTransferException;
use App\Logging\ScrubSentryEvent;
use App\Services\TelegramOperationErrors;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Sentry\State\HubInterface;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(Tests\TestCase::class);

test('file failures retain safe diagnostics without retaining the original exception', function (Closure $failure, ?int $errno, ?int $status) {
    $original = $failure(new Request('GET', 'https://api.telegram.org/botcredential-secret/getFile'));
    $error = TelegramFileTransferException::fromFailure('get_file', 'Safe download failure', $original);

    expect($error->getStatusCode())->toBe(502)
        ->and($error->getMessage())->toBe('Safe download failure')
        ->and($error->getPrevious())->toBeNull()
        ->and($error->diagnostics)->toBe([
            'transfer_stage' => 'get_file', 'exception_type' => $original::class,
            'curl_errno' => $errno, 'upstream_status' => $status,
        ])
        ->and(json_encode($error->diagnostics))->not->toContain('credential-secret', 'private-file', 'api.telegram.org');
})->with([
    'connection timeout' => [fn ($request) => new ConnectException('credential-secret', $request, null, ['errno' => 28]), 28, null],
    'reset without response' => [fn ($request) => new RequestException('credential-secret', $request, null, null, ['errno' => 56]), 56, null],
    'response error' => [fn ($request) => new RequestException('credential-secret', $request, new Response(503)), null, 503],
    'wrapped Laravel connection' => [fn ($request) => new Illuminate\Http\Client\ConnectionException('private-file', 0, new ConnectException('credential-secret', $request, null, ['errno' => 6])), 6, null],
    'Laravel connection without previous' => [fn () => new Illuminate\Http\Client\ConnectionException('credential-secret'), null, null],
    'Laravel HTTP response' => [fn () => new Illuminate\Http\Client\RequestException(new Illuminate\Http\Client\Response(new Response(429))), null, 429],
    'Telegram API response' => [fn () => new SergiX44\Nutgram\Telegram\Exceptions\TelegramException('private-file', 400), null, 400],
    'unknown Telegram code' => [fn () => new SergiX44\Nutgram\Telegram\Exceptions\TelegramException('private-file'), null, null],
    'noninteger errno' => [fn ($request) => new ConnectException('credential-secret', $request, null, ['errno' => '28']), null, null],
    'local storage failure' => [fn () => new RuntimeException('private-file'), null, null],
]);

test('import failure reaches Sentry once with an allowlisted context and restores the parent context', function () {
    config(['sentry.dsn' => 'https://public@example.com/1']);
    Log::spy();
    Context::flush();
    Context::add(['source' => 'http', 'import_stage' => 'parent', 'payload' => 'private-file']);
    $error = TelegramFileTransferException::fromFailure('get_file', 'Safe failure', new ConnectException('credential-secret', new Request('GET', 'https://example.com/'), null, ['errno' => 28]));
    $hub = Mockery::mock(HubInterface::class);
    $hub->shouldReceive('captureMessage')->once()->with('telegram.import_failed', Mockery::type(Sentry\Severity::class))
        ->andReturnUsing(function () {
            $event = Sentry\Event::createEvent();
            $event->setMessage('telegram.import_failed');
            $safe = app(ScrubSentryEvent::class)($event);
            expect($safe->getTags())->toMatchArray([
                'import_operation' => 'request.excel', 'import_stage' => 'download',
                'transfer_stage' => 'get_file', 'failure_status' => '502', 'curl_errno' => '28',
            ])->not->toHaveKey('payload');
            expect($safe->getExceptions())->toBe([])->and($safe->getRequest())->toBe([]);

            return new Sentry\EventId(str_repeat('a', 32));
        });
    app()->instance(HubInterface::class, $hub);
    app(TelegramOperationErrors::class)->reportImport($error, 'request.excel', 'download');
    expect(Context::all())->toBe(['source' => 'http', 'import_stage' => 'parent', 'payload' => 'private-file']);
    Log::shouldHaveReceived('log')->once()->withArgs(fn ($level, $event, $context) => $level === 'error' && $event === 'telegram.import_failed' && $context['curl_errno'] === 28);
});

test('disabled reporting and client rejections do not send an import error to Sentry', function (?string $dsn, ?int $status) {
    config(['sentry.dsn' => $dsn]);
    Log::spy();
    $hub = Mockery::mock(HubInterface::class);
    $hub->shouldNotReceive('captureMessage');
    app()->instance(HubInterface::class, $hub);
    $error = $status === null ? new RuntimeException('private-file') : new HttpException($status, 'private-file');
    app(TelegramOperationErrors::class)->reportImport($error, 'supply.excel', 'parse');
    Log::shouldHaveReceived('log')->once()->withArgs(fn ($level, $event, $context) => $event === 'telegram.import_failed' && $context['failure_status'] === $status);
})->with([[null, null], [null, 502], ['https://public@example.com/1', 413]]);

test('failed Sentry reporting does not interrupt import recovery or leak the reporting exception', function () {
    config(['sentry.dsn' => 'https://public@example.com/1']);
    Log::spy();
    Context::flush();
    $hub = Mockery::mock(HubInterface::class);
    $hub->shouldReceive('captureMessage')->once()->andThrow(new RuntimeException('credential-secret'));
    app()->instance(HubInterface::class, $hub);
    app(TelegramOperationErrors::class)->reportImport(new HttpException(502), 'request.excel', 'download');
    Log::shouldHaveReceived('warning')->once()->with('telegram.import_reporting_failed', ['exception_type' => RuntimeException::class]);
    expect(Context::all())->toBe([]);
});
