<?php

namespace App\Telegram\Conversations;

use App\Concerns\ResilientCallbackAcknowledgements;
use App\Concerns\ResilientTelegramReplies;
use App\Helpers\BotLang;
use App\Models\ApprovalRequest;
use App\Models\User;
use App\Services\ApprovalDecisionHistory;
use App\Services\ApprovalRequestAccess;
use App\Services\TelegramHtmlMessage;
use App\Support\RequestStatus;
use App\Support\TelegramFormat;
use Illuminate\Pagination\LengthAwarePaginator;
use SergiX44\Nutgram\Conversations\Conversation;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

class MyApprovals extends Conversation
{
    use ResilientCallbackAcknowledgements;
    use ResilientTelegramReplies;

    private const PAGE_SIZE = 5;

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

        $data = $bot->callbackQuery()->data ?? '';

        if ($data === 'ma:back') {
            $this->acknowledgeCallback($bot);
            $this->start($bot);

            return;
        }

        if (! preg_match('/^ma:(active|history)(?::([1-9][0-9]{0,5}))?$/D', $data, $matches)) {
            return;
        }

        $filter = $matches[1];
        $page = (int) ($matches[2] ?? 1);
        $this->acknowledgeCallback($bot);

        $user = $this->authorizedUser($bot);
        if (! $user) {
            return;
        }
        $lang = $user->lang ?? 'ru';

        if ($filter === 'active') {
            $this->showActive($bot, $user, $lang, $page);
        } else {
            $this->showHistory($bot, $user, $lang, $page);
        }
    }

    protected function showActive(Nutgram $bot, User $user, string $lang, int $pageNumber)
    {
        $requests = ApprovalRequest::with(['project', 'applicant'])->awaitingDecisionBy($user)
            ->orderByDesc('created_at')->orderByDesc('id')->paginate(self::PAGE_SIZE, ['*'], 'page', $pageNumber);

        $message = __('bot.ma_active_header', ['count' => $requests->total()], $lang)."\n\n";
        foreach ($requests as $request) {
            $project = e($request->project->name ?? 'N/A');
            $name = e($request->name);
            $applicant = e($request->applicant->full_name ?? 'N/A');
            $amount = $request->total_price ? TelegramFormat::money($request->total_price, $request->currency) : '—';
            $date = $request->created_at->format('d.m.Y');

            $message .= "<b>#{$request->id}</b> | ⏳\n📁 {$project} | 📌 {$name}\n👤 {$applicant}\n💰 {$amount} | 📅 {$date}\n\n";
        }

        $this->sendPage($bot, $lang, 'active', $requests, $message, $requests->pluck('id')->all());
    }

    protected function showHistory(Nutgram $bot, User $user, string $lang, int $pageNumber)
    {
        $history = app(ApprovalDecisionHistory::class)->forApprover($user, $pageNumber, self::PAGE_SIZE);
        $message = __('bot.ma_history_header', ['count' => $history->total()], $lang)."\n\n";
        foreach ($history as $decision) {
            $project = e($decision['project'] ?? 'N/A');
            $name = e($decision['name'] ?? 'N/A');
            $applicant = e($decision['applicant'] ?? 'N/A');
            $amount = $decision['total_price'] ? TelegramFormat::money($decision['total_price'], $decision['currency']) : '—';
            $status = __($decision['approval_status'] === 'approved' ? 'bot.ma_status_approved' : 'bot.ma_status_rejected', [], $lang);
            $date = $decision['approval_date'] ?? '—';

            $message .= "<b>#{$decision['id']}</b> | {$status}\n📁 {$project} | 📌 {$name}\n👤 {$applicant} | 💰 {$amount}\n📅 {$date}";
            if (filled($decision['approval_comment'])) {
                $message .= "\n💬 <i>".e($decision['approval_comment']).'</i>';
            }
            $message .= "\n\n";
        }

        $ids = $history->pluck('id')->filter()->unique();
        $visibleIds = app(ApprovalRequestAccess::class)->scope(ApprovalRequest::query(), $user)->whereKey($ids)->pluck('id');
        $this->sendPage($bot, $lang, 'history', $history, $message, $ids->intersect($visibleIds)->all());
    }

    private function sendPage(Nutgram $bot, string $lang, string $filter, LengthAwarePaginator $page, string $message, array $ids): void
    {
        $keyboard = InlineKeyboardMarkup::make();
        foreach ($ids as $id) {
            $keyboard->addRow(InlineKeyboardButton::make(
                __('bot.ma_detail_btn', ['id' => $id], $lang),
                callback_data: "ma_detail:{$id}",
            ));
        }
        if ($page->currentPage() > 1) {
            $keyboard->addRow(InlineKeyboardButton::make(
                __('bot.ma_previous_page', [], $lang), callback_data: "ma:{$filter}:".min($page->lastPage(), $page->currentPage() - 1),
            ));
        }
        if ($page->hasMorePages()) {
            $keyboard->addRow(InlineKeyboardButton::make(
                __('bot.ma_next_page', [], $lang), callback_data: "ma:{$filter}:".($page->currentPage() + 1),
            ));
        }
        $keyboard->addRow(InlineKeyboardButton::make(__('bot.ma_back_btn', [], $lang), callback_data: 'ma:back'));

        $this->next($page->isEmpty() ? 'handleFilter' : 'handleDetail');
        $this->sendHtml($bot, $page->isEmpty() ? __("bot.ma_no_{$filter}", [], $lang) : $message, $keyboard);
    }

    private function sendHtml(Nutgram $bot, string $message, InlineKeyboardMarkup $keyboard): void
    {
        $pages = app(TelegramHtmlMessage::class)->pages($message);
        foreach ($pages as $index => $page) {
            $this->sendConversationMessage($bot, $page, parse_mode: 'HTML', reply_markup: $index === array_key_last($pages) ? $keyboard : null);
        }
    }

    public function handleDetail(Nutgram $bot)
    {
        if (! $bot->isCallbackQuery()) {
            $this->end();

            return;
        }

        $data = $bot->callbackQuery()->data ?? '';

        if (str_starts_with($data, 'ma:')) {
            $this->handleFilter($bot);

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

        $request = app(ApprovalRequestAccess::class)->scope(ApprovalRequest::with(['project', 'applicant', 'approvals.approver', 'attachments', 'tranches']), $user)->find($requestId);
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

        $this->sendHtml($bot, $msg, $keyboard);
        $this->end();
    }
}
