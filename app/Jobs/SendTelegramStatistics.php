<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\TelegramStatistics;
use App\Telegram\Conversations\ViewStats;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;
use SergiX44\Nutgram\Cache\ConversationCache;
use SergiX44\Nutgram\Nutgram;

class SendTelegramStatistics implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 30;

    public function __construct(
        public int $userId,
        public int $chatId,
        public ?array $filters,
        public ?string $promptId,
    ) {}

    public function backoff(): array
    {
        return [15, 45];
    }

    public function handle(Nutgram $bot, TelegramStatistics $statistics): void
    {
        $user = User::find($this->userId);
        if (! $user?->isApproved() || $this->chatId <= 0 || $this->chatId !== (int) $user->telegram_id) {
            return;
        }

        $conversation = $bot->getContainer()->get(ConversationCache::class)->get($this->chatId, $this->chatId, null);
        if ($this->promptId !== null) {
            if (! $conversation instanceof ViewStats || ! $conversation->isWaitingForStatisticsPrompt($this->promptId)) {
                return;
            }
        } elseif ($conversation !== null) {
            // A delayed result should not replace another conversation's keyboard.
            return;
        }

        // Rebuild from the user's current request scope instead of storing rendered data.
        if (! $statistics->trySend($bot, $user, $this->chatId, $this->filters)) {
            throw new RuntimeException('Telegram statistics transport failed before sending.');
        }
    }
}
