<?php

namespace App\Telegram\Middleware;

use SergiX44\Nutgram\Nutgram;

/** Sender permissions never authorize other members of a destination chat. */
class EnsurePrivateChat
{
    public function __invoke(Nutgram $bot, $next): void
    {
        $userId = $bot->userId();
        $chatId = $bot->chatId();
        if ($userId !== null && $chatId !== null && $chatId > 0 && $chatId === $userId) {
            $next($bot);

            return;
        }

        // Only a generic instruction may leave this boundary, never business content.
        // Use Telegram's sender locale without looking up an account before this boundary.
        $locale = strtolower($bot->user()->language_code ?? 'ru');
        $lang = preg_match('/^en(?:[-_]|$)/', $locale) ? 'en' : 'ru';
        $instruction = __('bot.private_chat_required', [], $lang);
        if ($bot->isCallbackQuery()) {
            $bot->answerCallbackQuery(text: $instruction, show_alert: true);
        } elseif ($userId !== null && $chatId !== null) {
            $bot->sendMessage($instruction);
        }
    }
}
