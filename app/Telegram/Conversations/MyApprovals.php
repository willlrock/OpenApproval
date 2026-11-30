<?php

namespace App\Telegram\Conversations;

use App\Concerns\ResilientCallbackAcknowledgements;
use App\Concerns\ResilientTelegramReplies;
use App\Helpers\BotLang;
use App\Models\ApprovalRequest;
use App\Models\RequestApproval;
use App\Models\User;
use App\Support\RequestStatus;
use SergiX44\Nutgram\Conversations\Conversation;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

class MyApprovals extends Conversation
{
    use ResilientCallbackAcknowledgements;
    use ResilientTelegramReplies;

    public function start(Nutgram $bot)
    {
        $user = $this->authorizedUser($bot);
        if (! $user) {
            return;
        }

        $lang = $user->lang ?? 'ru';

        $keyboard = InlineKeyboardMarkup::make()
            ->addRow(
                InlineKeyboardButton::make(__('bot.ma_filter_active', [], $lang), callback_data: 'ma:active'),
                InlineKeyboardButton::make(__('bot.ma_filter_history', [], $lang), callback_data: 'ma:history')
            );

        $this->sendConversationMessage($bot, __('bot.ma_title', [], $lang), parse_mode: 'HTML', reply_markup: $keyboard);
        $this->next('handleFilter');
    }

    public function handleFilter(Nutgram $bot)
    {
        if (! $bot->isCallbackQuery()) {
            $lang = BotLang::getLang($bot);
            $this->sendConversationMessage($bot, __('bot.select_filter_btns', [], $lang));

            return;
        }

        $data = $bot->callbackQuery()->data;

        if ($data === 'ma:back') {
            $this->acknowledgeCallback($bot);
            $this->start($bot);

            return;
        }

        if (! str_starts_with($data, 'ma:')) {
            return;
        }

        $filter = explode(':', $data)[1];
        $this->acknowledgeCallback($bot);

        $user = $this->authorizedUser($bot);
        if (! $user) {
            return;
        }
        $lang = $user->lang ?? 'ru';

        if ($filter === 'active') {
            $this->showActive($bot, $user, $lang);
        } elseif ($filter === 'history') {
            $this->showHistory($bot, $user, $lang);
        }
    }

    protected function showActive(Nutgram $bot, User $user, string $lang)
    {
        $requests = ApprovalRequest::with(['project', 'applicant'])->awaitingDecisionBy($user)
            ->orderByDesc('created_at')
            ->limit(20)
            ->get();

        if ($requests->isEmpty()) {
            $keyboard = InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make(__('bot.ma_back_btn', [], $lang), callback_data: 'ma:back'));
            $this->sendConversationMessage($bot, __('bot.ma_no_active', [], $lang), reply_markup: $keyboard);
            $this->next('handleFilter');

            return;
        }

        $msg = __('bot.ma_active_header', ['count' => $requests->count()], $lang)."\n\n";

        foreach ($requests as $req) {
            $projectName = e($req->project->name ?? 'N/A');
            $requestName = e($req->name);
            $applicant = e($req->applicant->full_name ?? 'N/A');
            $amount = $req->total_price
                ? \App\Support\TelegramFormat::money($req->total_price, $req->currency)
                : '—';

            $msg .= "<b>#{$req->id}</b> | ⏳\n";
            $msg .= "📁 {$projectName} | 📌 {$requestName}\n";
            $msg .= "👤 {$applicant}\n";
            $msg .= "💰 {$amount} | 📅 {$req->created_at->format('d.m.Y')}\n\n";
        }

        $keyboard = InlineKeyboardMarkup::make();
        foreach ($requests->take(5) as $req) {
            $keyboard->addRow(
                InlineKeyboardButton::make(
                    __('bot.ma_detail_btn', ['id' => $req->id], $lang),
                    callback_data: "ma_detail:{$req->id}"
                )
            );
        }
        $keyboard->addRow(InlineKeyboardButton::make(__('bot.ma_back_btn', [], $lang), callback_data: 'ma:back'));

        $this->sendConversationMessage($bot, $msg, parse_mode: 'HTML', reply_markup: $keyboard);
        $this->next('handleDetail');
    }

    protected function showHistory(Nutgram $bot, User $user, string $lang)
    {
        $approvals = RequestApproval::with(['approvalRequest.project', 'approvalRequest.applicant'])
            ->where('approver_id', $user->id)
            ->whereIn('approval_request_id', app(\App\Services\ApprovalRequestAccess::class)->scope(ApprovalRequest::query(), $user)->select('id'))
            ->whereIn('status', ['approved', 'rejected'])
            ->orderByDesc('action_date')
            ->limit(20)
            ->get();

        if ($approvals->isEmpty()) {
            $keyboard = InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make(__('bot.ma_back_btn', [], $lang), callback_data: 'ma:back'));
            $this->sendConversationMessage($bot, __('bot.ma_no_history', [], $lang), reply_markup: $keyboard);
            $this->next('handleFilter');

            return;
        }

        $msg = __('bot.ma_history_header', ['count' => $approvals->count()], $lang)."\n\n";

        foreach ($approvals as $approval) {
            $req = $approval->approvalRequest;
            if (! $req) {
                continue;
            }

            $projectName = e($req->project->name ?? 'N/A');
            $requestName = e($req->name);
            $applicant = e($req->applicant->full_name ?? 'N/A');
            $amount = $req->total_price
                ? \App\Support\TelegramFormat::money($req->total_price, $req->currency)
                : '—';
            $statusLabel = $approval->status === 'approved'
                ? __('bot.ma_status_approved', [], $lang)
                : __('bot.ma_status_rejected', [], $lang);
            $date = $approval->action_date
                ? $approval->action_date->format('d.m.Y H:i')
                : '—';

            $msg .= "<b>#{$req->id}</b> | {$statusLabel}\n";
            $msg .= "📁 {$projectName} | 📌 {$requestName}\n";
            $msg .= "👤 {$applicant} | 💰 {$amount}\n";
            $msg .= "📅 {$date}";
            if ($approval->comment) {
                $msg .= "\n💬 <i>".e($approval->comment).'</i>';
            }
            $msg .= "\n\n";
        }

        $keyboard = InlineKeyboardMarkup::make();
        $shown = 0;
        foreach ($approvals as $approval) {
            if ($shown >= 5) {
                break;
            }
            if (! $approval->approvalRequest) {
                continue;
            }
            $keyboard->addRow(
                InlineKeyboardButton::make(
                    __('bot.ma_detail_btn', ['id' => $approval->approvalRequest->id], $lang),
                    callback_data: "ma_detail:{$approval->approvalRequest->id}"
                )
            );
            $shown++;
        }
        $keyboard->addRow(InlineKeyboardButton::make(__('bot.ma_back_btn', [], $lang), callback_data: 'ma:back'));

        $this->sendConversationMessage($bot, $msg, parse_mode: 'HTML', reply_markup: $keyboard);
        $this->next('handleDetail');
    }

    public function handleDetail(Nutgram $bot)
    {
        if (! $bot->isCallbackQuery()) {
            $this->end();

            return;
        }

        $data = $bot->callbackQuery()->data;

        if ($data === 'ma:back') {
            $this->acknowledgeCallback($bot);
            $this->start($bot);

            return;
        }

        if (! str_starts_with($data, 'ma_detail:')) {
            $this->end();

            return;
        }

        $requestId = (int) explode(':', $data)[1];
        $this->acknowledgeCallback($bot);

        $user = $this->authorizedUser($bot);
        if (! $user) {
            return;
        }
        $lang = $user->lang ?? 'ru';

        $request = app(\App\Services\ApprovalRequestAccess::class)->scope(ApprovalRequest::with(['project', 'applicant', 'approvals.approver', 'attachments', 'tranches']), $user)->find($requestId);
        if (! $request) {
            $this->sendConversationMessage($bot, __('bot.my_request_not_found', [], $lang));
            $this->end();

            return;
        }

        $statusLabels = app(\App\Services\TelegramRequestStatus::class);

        $msg = __('bot.my_detail_header', ['id' => $request->id], $lang)."\n\n";
        $msg .= __('bot.my_detail_project', ['name' => e($request->project->name ?? 'N/A')], $lang)."\n";
        $msg .= __('bot.my_detail_name', ['name' => e($request->name)], $lang)."\n";
        $msg .= __('bot.my_detail_status_label', ['status' => $statusLabels->label($request->status, $lang)], $lang)."\n";
        $msg .= '👤 '.e($request->applicant->full_name ?? 'N/A')."\n";

        \App\Telegram\RequestCard::sendPausedNotice($bot, $request, $user, $lang);
        $msg .= \App\Telegram\RequestCard::facts($request, $lang);
        $msg .= \App\Telegram\RequestCard::route($request, $lang);

        // Same buttons as in the approval notice when it is this user's turn; otherwise just a link to the site.
        $keyboard = $request->status === RequestStatus::PENDING_APPROVAL && app(\App\Policies\ApprovalRequestPolicy::class)->approve($user, $request)
            ? \App\Telegram\DecisionKeyboard::make($request, $lang)
            : InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make(__('notifications.open_request', [], $lang), url: route('requests.detail', $request->id)));
        $keyboard->addRow(InlineKeyboardButton::make(__('bot.ma_back_btn', [], $lang), callback_data: 'ma:back'));

        \App\Telegram\RequestCard::addDeliveryButton($keyboard, $request, $user, $lang);

        $this->sendConversationMessage($bot, $msg, parse_mode: 'HTML', reply_markup: $keyboard);
        $this->end();
    }
}
