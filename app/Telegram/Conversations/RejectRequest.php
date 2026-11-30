<?php

namespace App\Telegram\Conversations;

use App\Concerns\ResilientTelegramReplies;
use App\Helpers\BotLang;
use App\Models\ApprovalRequest;
use App\Models\User;
use App\Policies\ApprovalRequestPolicy;
use App\Support\RequestStatus;
use SergiX44\Nutgram\Conversations\Conversation;
use SergiX44\Nutgram\Nutgram;

class RejectRequest extends Conversation
{
    use ResilientTelegramReplies;

    public ?int $requestId = null;

    public int $revision = 1;

    /** true — «На доработку» (revision_requested) instead of a final rejection. */
    public bool $changes = false;

    public function start(Nutgram $bot, ?int $requestId = null, int $revision = 1, bool $changes = false)
    {
        $this->revision = $revision;
        $this->changes = $changes;
        if ($requestId) {
            $this->requestId = $requestId;
        }

        $lang = BotLang::getLang($bot);

        $telegramUser = User::where('telegram_id', $bot->userId())->first();
        if (! $telegramUser) {
            $this->sendConversationMessage($bot, __('bot.rej_user_not_found', [], $lang));
            $this->end();

            return;
        }

        $request = ApprovalRequest::with('approvals')->find($this->requestId);
        if (! $request || $request->revision !== $this->revision || $request->status !== RequestStatus::PENDING_APPROVAL) {
            $this->sendConversationMessage($bot, __('bot.rej_request_not_found', [], $lang));
            $this->end();

            return;
        }

        if (! app(ApprovalRequestPolicy::class)->approve($telegramUser, $request)
            || ($this->changes && ! ApprovalRequestPolicy::allowsRequestChanges($request))) {
            $this->sendConversationMessage($bot, __('bot.rej_cant_reject', [], $lang));
            $this->end();

            return;
        }

        $this->sendConversationMessage(
            $bot,
            __($this->changes ? 'bot.chg_prompt' : 'bot.rej_prompt', ['id' => $this->requestId], $lang),
            parse_mode: 'HTML'
        );
        $this->next('handleComment');
    }

    public function handleComment(Nutgram $bot)
    {
        if ($this->isCancelled($bot)) {
            return;
        }
        $lang = \App\Helpers\BotLang::getLang($bot);
        $comment = $this->validateText($bot, $bot->message()?->text, __('bot.field_reason', [], $lang), 1000);
        if ($comment === null) {
            return;
        }
        try {
            app(\App\Services\ApprovalWorkflow::class)->reject($this->requestId, User::where('telegram_id', $bot->userId())->firstOrFail(), $comment, $this->revision, $this->changes);
            $this->sendConversationMessage($bot, __($this->changes ? 'bot.request_changes_requested' : 'bot.request_rejected', [], $lang));
        } catch (\Throwable $error) {
            $this->sendConversationMessage($bot, app(\App\Services\TelegramOperationErrors::class)->message($error, 'bot.operation_access_changed', $lang, 'request.reject'));
        }
        $this->end();
    }
}
