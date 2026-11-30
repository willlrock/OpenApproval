<?php

namespace App\Telegram\Conversations;

use App\Concerns\ResilientCallbackAcknowledgements;
use App\Concerns\ResilientTelegramReplies;
use App\Helpers\BotLang;
use App\Models\ApprovalRequest;
use App\Models\User;
use App\Policies\ApprovalRequestPolicy;
use App\Services\ApprovalParticipantPolicy;
use App\Services\ApprovalWorkflow;
use SergiX44\Nutgram\Conversations\Conversation;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * Bot counterpart of the website's «Добавить согласующего»: the approver whose
 * turn it is (and who is last in the chain) appends one more approver.
 * All checks and the write itself live in ApprovalWorkflow::addApprover.
 */
class AddApprover extends Conversation
{
    use ResilientCallbackAcknowledgements;
    use ResilientTelegramReplies;

    public ?int $requestId = null;

    public int $revision = 1;

    public function start(Nutgram $bot, ?int $requestId = null, int $revision = 1)
    {
        $this->requestId = $requestId;
        $this->revision = $revision;
        $lang = BotLang::getLang($bot);

        $actor = User::where('telegram_id', $bot->userId())->first();
        $request = $requestId ? ApprovalRequest::with('approvals')->find($requestId) : null;
        if (! $actor || ! $request || $request->revision !== $revision
            || ! app(ApprovalRequestPolicy::class)->approve($actor, $request)
            || ! ApprovalRequestPolicy::allowsAddingApprover($request)) {
            $this->sendConversationMessage($bot, __('bot.add_apr_unavailable', [], $lang));
            $this->end();

            return;
        }

        $candidates = app(ApprovalParticipantPolicy::class)->additionalApprovers($request, $actor)
            ->orderBy('full_name')->limit(50)->get();
        if ($candidates->isEmpty()) {
            $this->sendConversationMessage($bot, __('bot.add_apr_none', [], $lang));
            $this->end();

            return;
        }

        $keyboard = InlineKeyboardMarkup::make();
        foreach ($candidates as $candidate) {
            $label = $candidate->full_name.($candidate->title ? " ({$candidate->title})" : '');
            $keyboard->addRow(InlineKeyboardButton::make(mb_strimwidth($label, 0, 60, '…'), callback_data: "add_apr_pick:{$candidate->id}"));
        }
        $this->withCancelButton($keyboard, $bot);

        $this->sendConversationMessage($bot, __('bot.add_apr_prompt', ['id' => $request->id], $lang), parse_mode: 'HTML', reply_markup: $keyboard);
        $this->next('handlePick');
    }

    public function handlePick(Nutgram $bot)
    {
        $lang = BotLang::getLang($bot);
        if (! $bot->isCallbackQuery()) {
            if ($this->isCancelled($bot)) {
                return;
            }
            $this->sendConversationMessage($bot, __('bot.select_from_btns', [], $lang));

            return;
        }

        $data = $bot->callbackQuery()->data ?? '';
        if ($data === 'global:cancel') {
            return;
        }
        if (! str_starts_with($data, 'add_apr_pick:')) {
            return;
        }
        $this->acknowledgeCallback($bot);
        try {
            $bot->editMessageReplyMarkup(reply_markup: null);
        } catch (\Exception) {
        }

        try {
            $actor = User::where('telegram_id', $bot->userId())->firstOrFail();
            [, $new, $level] = app(ApprovalWorkflow::class)->addApprover(
                (int) $this->requestId, $actor, (int) substr($data, strlen('add_apr_pick:')), $this->revision
            );
            $this->sendConversationMessage($bot, __('bot.add_apr_done', ['name' => e($new->full_name), 'level' => $level, 'id' => $this->requestId], $lang), parse_mode: 'HTML');
        } catch (\Throwable $error) {
            $this->sendConversationMessage($bot, app(\App\Services\TelegramOperationErrors::class)->message($error, 'bot.operation_access_changed', $lang, 'request.add-approver'));
        }
        $this->end();
    }
}
