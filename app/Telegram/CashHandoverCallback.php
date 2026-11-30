<?php

namespace App\Telegram;

use App\Models\RequestTranche;
use App\Models\User;
use App\Services\TelegramOperationErrors;
use App\Services\TrancheWorkflow;
use SergiX44\Nutgram\Nutgram;

class CashHandoverCallback
{
    public function __invoke(Nutgram $bot, string $action, string $id, string $token): void
    {
        $telegramId = $bot->userId();
        $user = $telegramId ? User::where('telegram_id', $telegramId)->first() : null;
        $lang = $user->lang ?? 'ru';
        $errors = app(TelegramOperationErrors::class);
        try {
            abort_unless($user?->isApproved(), 403);
            $tranche = RequestTranche::findOrFail((int) $id);
            $changed = app(TrancheWorkflow::class)->cashRecipientAction($user, $tranche->approval_request_id, $tranche->id, $token, $action, $telegramId);
            $key = 'notifications.cash_'.$action.($changed ? '_done' : '_already');
        } catch (\Throwable $error) {
            $errors->reportUnexpected($error, 'cash.'.$action);
            $key = $errors->expected($error) ? 'notifications.cash_action_changed' : 'bot.operation_unavailable';
        }
        $bot->answerCallbackQuery(text: __($key, [], $lang), show_alert: true);
    }
}
