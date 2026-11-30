<?php

namespace App\Exceptions;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException as HttpRequestException;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Retains diagnostics without retaining the credential-bearing SDK exception. */
class TelegramFileTransferException extends HttpException
{
    private function __construct(string $message, public readonly array $diagnostics)
    {
        parent::__construct(502, $message);
    }

    public static function fromFailure(string $stage, string $message, \Throwable $error): self
    {
        $cause = $error instanceof ConnectionException ? $error->getPrevious() : $error;
        $errno = $cause instanceof ConnectException || $cause instanceof RequestException
            ? ($cause->getHandlerContext()['errno'] ?? null) : null;
        $status = match (true) {
            $error instanceof HttpRequestException => $error->response->status(),
            $error instanceof RequestException => $error->getResponse()?->getStatusCode(),
            $error instanceof TelegramException => $error->getCode(),
            default => null,
        };

        return new self($message, [
            'transfer_stage' => $stage,
            'exception_type' => $error::class,
            'curl_errno' => is_int($errno) ? $errno : null,
            'upstream_status' => $status >= 100 && $status <= 599 ? $status : null,
        ]);
    }
}
