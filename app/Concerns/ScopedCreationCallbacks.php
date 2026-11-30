<?php

namespace App\Concerns;

use App\Helpers\BotLang;
use App\Models\User;
use App\Services\TelegramReplies;
use App\Telegram\Menu;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/** Binds creation keyboards to the saved dialog and its current prompt. */
trait ScopedCreationCallbacks
{
    use ResilientTelegramReplies {
        sendConversationMessage as private sendUnscopedConversationMessage;
    }

    protected ?string $creationCallbackToken = null;

    protected bool $creationKeyboardIssued = false;

    protected bool $creationDialogClosed = false;

    public function skipHandlers(): bool
    {
        // Nutgram otherwise terminates the dialog BEFORE invoking global:cancel.
        // Resolve this callback here, so an old cancel cannot erase a new dialog.
        $data = app(Nutgram::class)->callbackQuery()->data ?? '';

        return $data === 'global:cancel' || str_starts_with($data, 'cr:') || parent::skipHandlers();
    }

    public function __invoke(Nutgram $bot, ...$parameters): mixed
    {
        $callback = $bot->isCallbackQuery() ? $bot->callbackQuery() : null;
        $originalData = $callback?->data;
        if ($callback !== null) {
            $parts = explode(':', $originalData ?? '', 3);
            if ($this->creationDialogClosed || $this->creationCallbackToken === null
                || count($parts) !== 3 || $parts[0] !== 'cr'
                || ! hash_equals($this->creationCallbackToken, $parts[1])) {
                $this->acknowledgeCallback($bot, text: __('bot.cb_creation_button_expired', [], BotLang::getLang($bot)), show_alert: true);

                return null;
            }
            $callback->data = $parts[2];
        }

        $previousToken = $this->creationCallbackToken;
        $previousStep = $this->step;
        $this->creationCallbackToken = bin2hex(random_bytes(12));
        $this->creationKeyboardIssued = false;
        $this->creationDialogClosed = false;

        try {
            return app(TelegramReplies::class)->run($bot, function () use ($bot, $parameters, $callback, $previousToken, $previousStep) {
                if ($callback?->data === 'global:cancel') {
                    $this->bot = $bot;
                    $this->acknowledgeCallback($bot, text: __('bot.op_cancelled', [], BotLang::getLang($bot)));
                    $user = User::where('telegram_id', $bot->userId())->first();
                    $this->sendConversationMessage($bot, __('bot.op_cancelled_full', [], BotLang::getLang($bot)),
                        reply_markup: $user?->isApproved() ? Menu::main($user) : Menu::remove());
                    $this->end();

                    return null;
                }

                $result = parent::__invoke($bot, ...$parameters);
                if (! $this->creationDialogClosed) {
                    if (! $this->creationKeyboardIssued) {
                        // A validation error without a replacement keyboard must
                        // leave the current cancel/retry buttons usable.
                        $this->creationCallbackToken = $this->step === $previousStep ? $previousToken : null;
                    }
                    // Includes keyboards redrawn on the SAME step. Persist the
                    // final binding before TelegramReplies sends or queues it.
                    $this->next($this->step);
                }

                return $result;
            });
        } finally {
            if ($callback !== null) {
                $callback->data = $originalData;
            }
        }
    }

    protected function sendConversationMessage(Nutgram $bot, string $text, mixed ...$options): void
    {
        $keyboard = $options['reply_markup'] ?? null;
        if ($keyboard instanceof InlineKeyboardMarkup) {
            $this->creationCallbackToken ??= bin2hex(random_bytes(12));
            $keyboard = clone $keyboard;
            foreach ($keyboard->inline_keyboard as $rowIndex => $row) {
                foreach ($row as $buttonIndex => $button) {
                    if ($button->callback_data === null) {
                        continue;
                    }
                    $button = clone $button;
                    $button->callback_data = 'cr:'.$this->creationCallbackToken.':'.$button->callback_data;
                    $keyboard->inline_keyboard[$rowIndex][$buttonIndex] = $button;
                }
            }
            $options['reply_markup'] = $keyboard;
            $this->creationKeyboardIssued = true;
        }

        $this->sendUnscopedConversationMessage($bot, $text, ...$options);
    }

    protected function end(): void
    {
        parent::end();
        $this->creationDialogClosed = true;
    }
}
