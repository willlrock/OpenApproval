<?php

namespace App\Services;

use App\Exceptions\TelegramFileTransferException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class TelegramOperationErrors
{
    public function reportImport(\Throwable $error, string $operation, string $stage): void
    {
        $context = [
            'import_operation' => $operation,
            'import_stage' => $stage,
            'exception_type' => $error::class,
            'failure_status' => $error instanceof HttpExceptionInterface ? $error->getStatusCode() : null,
        ];
        if ($error instanceof TelegramFileTransferException) {
            $context = array_merge($context, $error->diagnostics);
        }
        Context::scope(function () use ($context): void {
            $unexpected = $context['failure_status'] === null || $context['failure_status'] >= 500;
            Log::log($unexpected ? 'error' : 'warning', 'telegram.import_failed', $context);
            if (config('sentry.dsn') && $unexpected) {
                try {
                    app(\Sentry\State\HubInterface::class)->captureMessage('telegram.import_failed', \Sentry\Severity::error());
                } catch (\Throwable $reportingError) {
                    // Reporting must not interrupt the dialog's recovery path.
                    Log::warning('telegram.import_reporting_failed', ['exception_type' => $reportingError::class]);
                }
            }
        }, $context);
    }

    public function expected(\Throwable $error): bool
    {
        return $error instanceof ValidationException || $error instanceof ModelNotFoundException || ($error instanceof HttpExceptionInterface && in_array($error->getStatusCode(), [403, 404, 409], true));
    }

    public function reportBestEffort(\Throwable $error, string $operation): void
    {
        // SDK messages and exception objects can contain tokens, URLs and text.
        Log::warning('telegram.best_effort_failed', [
            'operation' => $operation, 'exception_type' => $error::class,
        ]);
    }

    public function reportUnexpected(\Throwable $error, string $operation): void
    {
        if ($this->expected($error)) {
            return;
        }
        Log::error('telegram.operation_failed', [
            'operation' => $operation, 'exception_type' => $error::class,
            'error_code' => $error->getCode(), 'error_file' => basename($error->getFile()), 'error_line' => $error->getLine(),
        ]);
    }

    public function message(\Throwable $error, string $expected, string $lang, string $operation): string
    {
        if ($error instanceof ValidationException) {
            return implode("\n", \Illuminate\Support\Arr::flatten($error->errors()));
        }
        if ($error instanceof ModelNotFoundException || ($error instanceof HttpExceptionInterface && in_array($error->getStatusCode(), [403, 404, 409], true))) {
            return __($expected, [], $lang);
        }
        $this->reportUnexpected($error, $operation);

        return __('bot.operation_unavailable', [], $lang);
    }
}
