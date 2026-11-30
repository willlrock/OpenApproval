<?php

namespace App\Jobs;

use GuzzleHttp\Exception\ConnectException;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;
use SergiX44\Nutgram\Nutgram;

/** A retry sends a reply only; it never replays a business action. */
class SendTelegramReply implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $timeout = 30;

    public function __construct(public array $parameters) {}

    public function backoff(): array
    {
        return [15, 60, 180, 600];
    }

    public function handle(Nutgram $bot): void
    {
        $chatId = $this->parameters['chat_id'] ?? null;
        if (! ((is_int($chatId) && $chatId > 0)
            || (is_string($chatId) && ctype_digit($chatId) && (int) $chatId > 0))) {
            // Discard legacy deferred business replies addressed to a group/channel.
            return;
        }
        try {
            $bot->sendMessage(...$this->parameters);
        } catch (ConnectException $exception) {
            // Do not persist the SDK exception or its credential-bearing URL.
            throw new RuntimeException('Telegram reply transport failed (curl errno '.
                ($exception->getHandlerContext()['errno'] ?? 'unknown').').');
        }
    }
}
