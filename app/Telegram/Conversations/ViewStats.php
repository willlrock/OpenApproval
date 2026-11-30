<?php

namespace App\Telegram\Conversations;

use App\Concerns\ResilientCallbackAcknowledgements;
use App\Concerns\ResilientTelegramReplies;
use App\Helpers\BotLang;
use App\Jobs\SendTelegramStatistics;
use App\Models\User;
use App\Services\TelegramStatistics;
use Illuminate\Support\Str;
use SergiX44\Nutgram\Conversations\Conversation;
use SergiX44\Nutgram\Nutgram;

class ViewStats extends Conversation
{
    use ResilientCallbackAcknowledgements;
    use ResilientTelegramReplies;

    protected ?string $promptId = null;

    public function start(Nutgram $bot)
    {
        $user = User::where('telegram_id', $bot->userId())->first();
        if (! $user?->isApproved()) {
            $this->sendConversationMessage($bot, __('bot.user_not_found_start', [], 'ru'));
            $this->end();

            return;
        }

        $this->promptId = (string) Str::uuid();
        $this->next('handleChoice');
        $this->sendOrDefer($bot, $user, null, $this->promptId);
    }

    public function handleChoice(Nutgram $bot)
    {
        if (! $bot->isCallbackQuery()) {
            $lang = BotLang::getLang($bot);
            $this->sendConversationMessage($bot, __('bot.select_from_btns', [], $lang));

            return;
        }

        $callback = $bot->callbackQuery();
        $data = $callback->data ?? '';
        $this->acknowledgeCallbackWithin($bot, $callback->id, 1.5);

        $user = User::where('telegram_id', $bot->userId())->first();
        if (! $user?->isApproved()) {
            $this->sendConversationMessage($bot, __('bot.fin_no_access', [], $user->lang ?? 'ru'));
            $this->end();

            return;
        }

        $filters = match (true) {
            $data === 'stats:general' => [],
            str_starts_with($data, 'stats:project:') => ['project_id' => (int) explode(':', $data)[2]],
            $data === 'stats:month', $data === 'stats:year' => [
                'date_from' => ($data === 'stats:month' ? now()->startOfMonth() : now()->startOfYear())->toDateString(),
                'date_to' => today()->toDateString(),
            ],
            default => null,
        };

        $this->end();
        if ($filters === null) {
            $this->sendMenu($bot);

            return;
        }

        $this->sendOrDefer($bot, $user, $filters);
    }

    public function isWaitingForStatisticsPrompt(string $promptId): bool
    {
        return $this->promptId === $promptId;
    }

    private function sendOrDefer(Nutgram $bot, User $user, ?array $filters, ?string $promptId = null): void
    {
        $chatId = (int) $bot->chatId();
        if ($chatId <= 0 || $chatId !== (int) $user->telegram_id) {
            return;
        }

        if (! app(TelegramStatistics::class)->trySend($bot, $user, $chatId, $filters)) {
            $connection = config('queue.default');
            SendTelegramStatistics::dispatch($user->id, $chatId, $filters, $promptId)
                ->onConnection($connection === 'sync' ? 'database' : $connection)
                ->delay(5);
        }
    }
}
