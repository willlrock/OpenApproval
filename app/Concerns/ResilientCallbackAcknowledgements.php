<?php

namespace App\Concerns;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use Illuminate\Support\Facades\Log;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;

trait ResilientCallbackAcknowledgements
{
    /** A failed Telegram spinner acknowledgement must not abort the user's action. */
    protected function acknowledgeCallback(Nutgram $bot, mixed ...$options): void
    {
        $this->tryAcknowledge(fn () => $bot->answerCallbackQuery(...$options));
    }

    protected function acknowledgeCallbackWithin(Nutgram $bot, string $queryId, float $seconds): void
    {
        $this->tryAcknowledge(fn () => $bot->sendRequest('answerCallbackQuery',
            ['callback_query_id' => $queryId],
            ['timeout' => $seconds, 'connect_timeout' => $seconds],
        ));
    }

    private function tryAcknowledge(callable $acknowledge): void
    {
        try {
            $acknowledge();
        } catch (ConnectException|RequestException $exception) {
            $errno = $exception->getHandlerContext()['errno'] ?? null;
            // Guzzle reports a peer reset as RequestException, not ConnectException.
            // Do not suppress responses or unrelated request/configuration errors.
            if ($exception instanceof RequestException && ($exception->hasResponse() || $errno !== 56)) {
                throw $exception;
            }
            // Do not log the request/exception: its URL can contain the bot token.
            Log::warning('telegram.callback_ack_failed', [
                'operation' => 'answerCallbackQuery',
                'curl_errno' => $errno,
            ]);
        } catch (TelegramException $exception) {
            // This only acknowledges the spinner. The handler still validates
            // current access, allowed selections and the request revision.
            if ($exception->getCode() !== 400 || $exception->getMessage() !==
                'Bad Request: query is too old and response timeout expired or query ID is invalid') {
                throw $exception;
            }

            Log::info('telegram.callback_ack_expired', ['operation' => 'answerCallbackQuery']);
        }
    }
}
