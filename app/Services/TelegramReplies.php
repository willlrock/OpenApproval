<?php

namespace App\Services;

use App\Jobs\SendTelegramReply;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;
use SergiX44\Nutgram\Nutgram;

/** Keeps conversation persistence independent of Telegram response delivery. */
class TelegramReplies
{
    private bool $collecting = false;

    private array $pending = [];

    public function run(Nutgram $bot, callable $action): mixed
    {
        if ($this->collecting) {
            return $action();
        }

        $this->collecting = true;
        try {
            $result = $action();
            $replies = $this->pending;
        } finally {
            $this->collecting = false;
            $this->pending = [];
        }

        // next()/end() have saved the conversation before any network calls.
        $this->deliver($bot, $replies);

        return $result;
    }

    public function send(Nutgram $bot, string $text, mixed ...$options): void
    {
        $reply = ['text' => $text, ...$options];
        if ($this->collecting) {
            $this->pending[] = $reply;

            return;
        }

        $this->deliver($bot, [$reply]);
    }

    /**
     * Delivers the replies collected so far, before a file, photo or long
     * operation that must not overtake them. Collection continues afterwards.
     */
    public function flush(Nutgram $bot): void
    {
        $replies = $this->pending;
        $this->pending = [];
        $this->deliver($bot, $replies);
    }

    private function deliver(Nutgram $bot, array $replies): void
    {
        foreach ($replies as $index => $reply) {
            try {
                $bot->sendMessage(...$reply);
            } catch (ConnectException $exception) {
                // Persist only the remaining replies, never the conversation or bot.
                // Preserve their order, including the next prompt and its keyboard.
                $jobs = array_map(function (array $parameters) use ($bot) {
                    $parameters['chat_id'] ??= $bot->chatId();
                    $parameters['message_thread_id'] ??= $bot->messageThreadId();

                    return new SendTelegramReply($parameters);
                }, array_slice($replies, $index));
                $connection = config('queue.default');
                Bus::chain($jobs)
                    ->onConnection($connection === 'sync' ? 'database' : $connection)
                    ->delay(15)
                    ->dispatch();

                // Exception URLs contain the bot token; never log the exception.
                Log::warning('telegram.reply_deferred', [
                    'operation' => 'sendMessage',
                    'curl_errno' => $exception->getHandlerContext()['errno'] ?? null,
                    'reply_count' => count($jobs),
                ]);

                return;
            }
        }
    }
}
