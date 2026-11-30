<?php

namespace App\Services;

use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

class TelegramChannelInvitation
{
    public function keyboard(string $lang): ?InlineKeyboardMarkup
    {
        $settings = app(TelegramSettings::class)->read()['settings'];
        $url = $settings['channel_invite_url'];
        if (! $settings['channel_enabled'] || ! is_string($url) || ! preg_match(TelegramSettings::INVITE_PATTERN, $url)) {
            return null;
        }

        return InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make(
            text: $lang === 'ru' ? '👥 Вступить в канал' : '👥 Join Channel',
            url: $url,
        ));
    }
}
