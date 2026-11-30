<?php

namespace App\Services;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\File;
use Throwable;

class TelegramSettings
{
    public const INVITE_PATTERN = '~^https://t\.me/[A-Za-z0-9_+/-]+$~D';

    public const CHAT_PATTERN = '/\A(?:-?[1-9][0-9]{0,19}|@[A-Za-z][A-Za-z0-9_]{3,31})\z/';

    public function read(): array
    {
        $path = config('telegram.settings_path');
        $fallback = config('telegram.channel_invite_url');
        $defaults = ['channel_enabled' => false, 'channel_invite_url' => null,
            'deploy_notifications_enabled' => false, 'deploy_chat_id' => null];
        if (! file_exists($path) && ! is_link($path)) {
            return ['settings' => array_replace($defaults, ['channel_enabled' => (bool) $fallback, 'channel_invite_url' => $fallback]),
                'configured' => false, 'unavailable' => false];
        }
        try {
            if (is_link($path) || ! is_file($path) || filesize($path) > 16384) {
                throw new \RuntimeException('Invalid Telegram settings file.');
            }
            $data = json_decode(Crypt::decryptString(File::get($path)), true, 16, JSON_THROW_ON_ERROR);
            if (! is_array($data) || ! is_bool($data['channel_enabled'] ?? null)
                || ! array_key_exists('channel_invite_url', $data)
                || (! is_null($data['channel_invite_url'])
                    && (! is_string($data['channel_invite_url']) || strlen($data['channel_invite_url']) > 255
                        || ! preg_match(self::INVITE_PATTERN, $data['channel_invite_url'])))
                || ($data['channel_enabled'] && empty($data['channel_invite_url']))) {
                throw new \RuntimeException('Invalid Telegram settings.');
            }
            // Existing invitation-only files remain valid; deployment is opt-in.
            $data = array_replace($defaults, $data);
            if (! is_bool($data['deploy_notifications_enabled'])
                || ($data['deploy_chat_id'] !== null && (! is_string($data['deploy_chat_id'])
                    || strlen($data['deploy_chat_id']) > 32 || ! preg_match(self::CHAT_PATTERN, $data['deploy_chat_id'])))
                || ($data['deploy_notifications_enabled'] && empty($data['deploy_chat_id']))) {
                throw new \RuntimeException('Invalid Telegram deployment settings.');
            }

            return ['settings' => array_intersect_key($data, $defaults),
                'configured' => true, 'unavailable' => false];
        } catch (Throwable) {
            // Never reactivate an old invitation or recipient after corruption.
            return ['settings' => $defaults, 'configured' => false, 'unavailable' => true];
        }
    }

    public function save(array $data): void
    {
        $path = config('telegram.settings_path');
        File::ensureDirectoryExists(dirname($path), 0770);
        File::replace($path, Crypt::encryptString(json_encode([
            'channel_enabled' => (bool) $data['channel_enabled'],
            'channel_invite_url' => $data['channel_invite_url'] ?? null,
            'deploy_notifications_enabled' => (bool) ($data['deploy_notifications_enabled'] ?? false),
            'deploy_chat_id' => $data['deploy_chat_id'] ?? null,
        ], JSON_THROW_ON_ERROR)), 0600);
    }
}
