<?php

namespace App\Concerns;

use App\Services\TelegramReplies;
use SergiX44\Nutgram\Nutgram;

trait ResilientTelegramReplies
{
    use ConversationHelpers;

    public function __invoke(Nutgram $bot, ...$parameters): mixed
    {
        return app(TelegramReplies::class)->run($bot, fn () => parent::__invoke($bot, ...$parameters));
    }

    protected function sendConversationMessage(Nutgram $bot, string $text, mixed ...$options): void
    {
        app(TelegramReplies::class)->send($bot, $text, ...$options);
    }

    /** Call before sendDocument/sendPhoto or a long operation so earlier replies arrive first. */
    protected function deliverConversationReplies(Nutgram $bot): void
    {
        app(TelegramReplies::class)->flush($bot);
    }
}
