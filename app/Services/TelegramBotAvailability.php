<?php

namespace App\Services;

use App\Models\User;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;
use Throwable;

class TelegramBotAvailability
{
    public function recordFailure(User $user, Throwable $error): bool
    {
        if (! $error instanceof TelegramException || $error->getCode() !== 403
            || ! str_contains(strtolower($error->getMessage()), 'bot was blocked by the user')) {
            return false;
        }

        $this->update($user, true);

        return true;
    }

    public function recordSuccess(User $user): void
    {
        $this->update($user, false);
    }

    private function update(User $user, bool $blocked): void
    {
        if (! $user->isApproved() || ! $user->telegram_id) {
            return;
        }

        try {
            $query = User::query()->whereKey($user->id)->where('telegram_id', $user->telegram_id)
                ->where('is_active', true)->where('account_status', 'approved')->toBase();

            if ($blocked) {
                $query->update(['telegram_bot_blocked_at' => now()]);
            } else {
                $query->whereNotNull('telegram_bot_blocked_at')->update(['telegram_bot_blocked_at' => null]);
            }
        } catch (Throwable) {
            // Delivery diagnostics must not interfere with delivery or its checkpoints.
        }
    }
}
