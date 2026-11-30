<?php

namespace App\Telegram\Conversations;

use App\Concerns\ResilientTelegramReplies;
use App\Models\User;
use App\Services\SupplyWorkflow;
use SergiX44\Nutgram\Conversations\Conversation;
use SergiX44\Nutgram\Nutgram;

class CancelSupplyRequest extends Conversation
{
    use ResilientTelegramReplies;

    public ?int $requestId = null;

    public ?int $revision = null;

    public function start(Nutgram $bot, ?int $requestId = null)
    {
        try {
            $actor = User::where('telegram_id', $bot->userId())->firstOrFail();
            $request = app(SupplyWorkflow::class)->pending((int) $requestId, $actor);
            $this->requestId = $request->id;
            $this->revision = $request->revision;
            $this->sendConversationMessage($bot, __('bot.cancel_supply_reason', ['id' => $request->id], $actor->lang ?? 'ru'));
            $this->next('handleReason');
        } catch (\Throwable $error) {
            $this->sendConversationMessage($bot, app(\App\Services\TelegramOperationErrors::class)->message($error, 'bot.supply_unavailable', $actor->lang ?? 'ru', 'supply.cancel-start'));
            $this->end();
        }
    }

    public function handleReason(Nutgram $bot)
    {
        if ($this->isCancelled($bot)) {
            return;
        }
        $lang = \App\Helpers\BotLang::getLang($bot);
        $reason = $this->validateText($bot, $bot->message()?->text, __('bot.field_reason', [], $lang), 1000);
        if ($reason === null) {
            return;
        }
        try {
            abort_unless((bool) $this->revision, 409);
            app(SupplyWorkflow::class)->cancel($this->requestId, User::where('telegram_id', $bot->userId())->firstOrFail(), $reason, $this->revision);
            $this->sendConversationMessage($bot, __('bot.request_cancelled', [], $lang));
        } catch (\Throwable $error) {
            $this->sendConversationMessage($bot, app(\App\Services\TelegramOperationErrors::class)->message($error, 'bot.operation_access_changed', $lang, 'supply.cancel'));
        }
        $this->end();
    }
}
