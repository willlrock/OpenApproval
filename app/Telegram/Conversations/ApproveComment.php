<?php

namespace App\Telegram\Conversations;

use App\Concerns\ResilientCallbackAcknowledgements;
use App\Concerns\ResilientTelegramReplies;
use App\Helpers\BotLang;
use App\Models\ApprovalRequest;
use App\Models\User;
use App\Services\ApprovalParticipantPolicy;
use App\Services\ManagementDocumentService;
use SergiX44\Nutgram\Conversations\Conversation;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;

class ApproveComment extends Conversation
{
    use ResilientCallbackAcknowledgements;
    use ResilientTelegramReplies;

    public ?int $requestId = null;

    public int $revision = 1;

    public bool $confirmPastDate = false;

    public function start(Nutgram $bot, ?int $requestId = null, int $revision = 1)
    {
        $this->revision = $revision;
        $lang = BotLang::getLang($bot);

        if (! $requestId) {
            $this->end();

            return;
        }

        $this->requestId = $requestId;

        $request = ApprovalRequest::find($requestId);
        $actor = User::where('telegram_id', $bot->userId())->first();
        $this->confirmPastDate = $request && $actor && $request->revision === $revision
            && app(ApprovalParticipantPolicy::class)->canDecide($request, $actor)
            && app(ManagementDocumentService::class)->requiresPastDateConfirmation($request);
        $keyboard = $this->cancelButton($bot);
        if (! $this->confirmPastDate) {
            $keyboard->addRow(InlineKeyboardButton::make(
                __('bot.cb_approve_without_comment', [], $lang), callback_data: $this->skipCallback(),
            ));
        }
        $this->sendConversationMessage(
            $bot,
            __('bot.'.($this->confirmPastDate ? 'cb_approve_past_date' : 'cb_send_comment'), ['id' => $requestId], $lang),
            parse_mode: 'HTML',
            reply_markup: $keyboard,
        );

        $this->next('handleComment');
    }

    public function handleComment(Nutgram $bot)
    {
        $lang = BotLang::getLang($bot);

        if ($bot->isCallbackQuery()) {
            $data = $bot->callbackQuery()->data ?? '';
            if ($data === 'global:cancel' || (! $this->confirmPastDate && $data === $this->skipCallback())) {
                try {
                    // Network and expired-query failures are absorbed here; anything
                    // else is still reported without aborting the decision.
                    $this->acknowledgeCallback($bot);
                } catch (\Exception $error) {
                    app(\App\Services\TelegramOperationErrors::class)->reportBestEffort($error, 'request.approve-comment.answer-callback');
                }
                try {
                    $bot->editMessageReplyMarkup(reply_markup: null);
                } catch (\Exception $error) {
                    app(\App\Services\TelegramOperationErrors::class)->reportBestEffort($error, 'request.approve-comment.clear-keyboard');
                }
                if ($data === $this->skipCallback()) {
                    finalizeApproval($bot, (int) $this->requestId, null, $this->revision);
                } else {
                    $this->sendConversationMessage($bot, __('bot.op_cancelled', [], $lang));
                }
                $this->sendMenu($bot);
                $this->end();

                return;
            }

            return;
        }

        $text = trim($bot->message()->text ?? '');
        if ($this->isCancelWord($text)) {
            $this->sendConversationMessage($bot, __('bot.op_cancelled', [], $lang));
            $this->sendMenu($bot);
            $this->end();

            return;
        }

        if ($text === '') {
            $this->sendConversationMessage($bot, __('bot.'.($this->confirmPastDate ? 'cb_approve_past_date' : 'cb_send_comment_empty'), ['id' => $this->requestId], $lang));

            return;
        }

        // Cap at 1000 chars to avoid runaway long comments
        $comment = mb_substr($text, 0, 1000);

        finalizeApproval($bot, (int) $this->requestId, $this->confirmPastDate ? null : $comment, $this->revision,
            $this->confirmPastDate ? $comment : null);
        $this->sendMenu($bot);
        $this->end();
    }

    private function skipCallback(): string
    {
        return 'approve_comment_skip:'.$this->requestId.':'.$this->revision;
    }
}
