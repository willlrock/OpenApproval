<?php

namespace App\Services;

use SergiX44\Nutgram\Nutgram;

class TelegramDeploymentNotifier
{
    public function configured(): bool
    {
        return filled(config('nutgram.token'));
    }

    public function send(array $settings, string $text): void
    {
        if (! $this->configured() || ! $settings['deploy_chat_id']) {
            throw new \RuntimeException('Telegram deployment notifications are not configured.');
        }

        $message = app(Nutgram::class)->sendMessage(
            text: $text,
            chat_id: $settings['deploy_chat_id'],
        );
        if ($message === null) {
            throw new \RuntimeException('Telegram did not confirm delivery.');
        }
    }
}
