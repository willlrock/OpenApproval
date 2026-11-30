<?php

namespace App\Telegram\Conversations;

use App\Concerns\ResilientTelegramReplies;
use App\Models\ApprovalRequest;
use App\Models\User;
use App\Policies\ApprovalRequestPolicy;
use SergiX44\Nutgram\Conversations\Conversation;
use SergiX44\Nutgram\Nutgram;

class EditRejectedRequest extends Conversation
{
    use ResilientTelegramReplies;

    public ?int $requestId = null;

    public function start(Nutgram $bot, ?int $requestId = null)
    {
        $user = User::where('telegram_id', $bot->userId())->first();
        $request = ApprovalRequest::find($requestId ?? $this->requestId);
        if (! $user || ! $request || ! app(ApprovalRequestPolicy::class)->revise($user, $request)) {
            $this->sendConversationMessage($bot, __('bot.edit_unavailable', [], $user->lang ?? 'ru'));
        } else {
            $this->sendConversationMessage($bot, __('bot.edit_link', ['url' => route('request-submissions.show', $request->id)], $user->lang ?? 'ru'));
        }
        $this->end();
    }
}
