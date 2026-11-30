<?php

namespace App\Telegram\Conversations;

use App\Concerns\ResilientCallbackAcknowledgements;
use App\Concerns\ResilientTelegramReplies;
use App\Helpers\BotLang;
use App\Models\ApprovalRequest;
use App\Models\User;
use App\Services\RequestDescriptionMessage;
use App\Support\RequestStatus;
use SergiX44\Nutgram\Conversations\Conversation;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

class MyRequests extends Conversation
{
    use ResilientCallbackAcknowledgements;
    use ResilientTelegramReplies;

    public ?string $statusFilter = null;

    public function start(Nutgram $bot)
    {
        $user = $this->authorizedUser($bot);
        if (! $user) {
            return;
        }

        $lang = $user->lang ?? 'ru';

        $keyboard = InlineKeyboardMarkup::make()
            ->addRow(
                InlineKeyboardButton::make(__('bot.my_filter_all', [], $lang), callback_data: 'filter:all'),
                InlineKeyboardButton::make(__('bot.my_filter_pending', [], $lang), callback_data: 'filter:pending_approval')
            )
            ->addRow(
                InlineKeyboardButton::make(__('bot.my_filter_approved', [], $lang), callback_data: 'filter:approved'),
                InlineKeyboardButton::make(__('bot.my_filter_rejected', [], $lang), callback_data: 'filter:rejected')
            )
            ->addRow(
                InlineKeyboardButton::make(__('bot.my_filter_supply', [], $lang), callback_data: 'filter:pending_supply')
            )
            ->addRow(InlineKeyboardButton::make(__('notifications.approval_paused', [], $lang), callback_data: 'filter:approval_paused'))
            ->addRow(
                InlineKeyboardButton::make(__('bot.my_filter_stats', [], $lang), callback_data: 'filter:stats')
            );

        $this->sendConversationMessage($bot, __('bot.my_title', [], $lang), parse_mode: 'HTML', reply_markup: $keyboard);
        $this->next('handleFilter');
    }

    public function handleFilter(Nutgram $bot)
    {
        if (! $bot->isCallbackQuery()) {
            if ($this->isCancelled($bot)) {
                return;
            }
            $lang = BotLang::getLang($bot);
            $this->sendConversationMessage($bot, __('bot.select_filter_btns', [], $lang));

            return;
        }

        $data = $bot->callbackQuery()->data;
        if ($data === 'filter:back_to_menu') {
            $this->acknowledgeCallback($bot);
            $this->start($bot);

            return;
        }
        if (! str_starts_with($data, 'filter:')) {
            return;
        }

        $filter = explode(':', $data)[1];
        $this->acknowledgeCallback($bot);

        $user = $this->authorizedUser($bot);
        if (! $user) {
            return;
        }
        $lang = $user->lang ?? 'ru';

        if ($filter === 'stats') {
            $this->showStats($bot, $user);

            return;
        }

        $this->statusFilter = $filter;

        $keyboard = InlineKeyboardMarkup::make()
            ->addRow(
                InlineKeyboardButton::make(__('bot.my_period_all', [], $lang), callback_data: 'period:all'),
                InlineKeyboardButton::make(__('bot.my_period_month', [], $lang), callback_data: 'period:month')
            )
            ->addRow(
                InlineKeyboardButton::make(__('bot.my_period_last_month', [], $lang), callback_data: 'period:last_month'),
                InlineKeyboardButton::make(__('bot.my_period_year', [], $lang), callback_data: 'period:year')
            )
            ->addRow(
                InlineKeyboardButton::make(__('bot.my_back_btn', [], $lang), callback_data: 'period:back')
            );

        $this->sendConversationMessage($bot, __('bot.my_period_title', [], $lang), parse_mode: 'HTML', reply_markup: $keyboard);
        $this->next('handlePeriod');
    }

    public function handlePeriod(Nutgram $bot)
    {
        if (! $bot->isCallbackQuery()) {
            if ($this->isCancelled($bot)) {
                return;
            }
            $lang = BotLang::getLang($bot);
            $this->sendConversationMessage($bot, __('bot.select_filter_btns', [], $lang));

            return;
        }

        $data = $bot->callbackQuery()->data;
        if (! str_starts_with($data, 'period:')) {
            return;
        }

        $period = explode(':', $data)[1];
        $this->acknowledgeCallback($bot);

        if ($period === 'back') {
            $this->start($bot);

            return;
        }

        $user = $this->authorizedUser($bot);
        if (! $user) {
            return;
        }
        $lang = $user->lang ?? 'ru';

        $query = ApprovalRequest::with('project')
            ->where('applicant_id', $user->id)
            ->orderByDesc('created_at');

        $filter = $this->statusFilter ?? 'all';
        if ($filter !== 'all') {
            $query->where('status', $filter);
        }

        $now = now();
        match ($period) {
            'month' => $query->where('created_at', '>=', $now->copy()->startOfMonth()),
            'last_month' => $query->whereBetween('created_at', [
                $now->copy()->subMonthNoOverflow()->startOfMonth(),
                $now->copy()->subMonthNoOverflow()->endOfMonth(),
            ]),
            'year' => $query->where('created_at', '>=', $now->copy()->startOfYear()),
            default => null,
        };

        $requests = $query->limit(200)->get();

        if ($requests->isEmpty()) {
            $keyboard = InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make(__('bot.my_back_btn', [], $lang), callback_data: 'filter:back_to_menu'));
            $this->sendConversationMessage($bot, __('bot.my_no_requests', [], $lang), reply_markup: $keyboard);
            $this->next('handleFilter');

            return;
        }

        $statusLabels = app(\App\Services\TelegramRequestStatus::class);

        $periodLabel = __('bot.my_period_'.$period, [], $lang);

        $header = __('bot.my_list_header', ['count' => $requests->count()], $lang)."\n";
        $header .= "📅 {$periodLabel}\n\n";

        // Telegram caps messages at 4096 chars — chunk long lists into several messages.
        $chunks = [];
        $current = $header;
        foreach ($requests as $req) {
            $status = $statusLabels->label($req->status, $lang);
            $projectName = e($req->project->name ?? 'N/A');
            $requestName = e($req->name);
            $amount = $req->total_price
                ? \App\Support\TelegramFormat::money($req->total_price, $req->currency)
                : '—';

            $entry = "<b>#{$req->id}</b> | {$status}\n";
            $entry .= "📁 {$projectName} | 📌 {$requestName}\n";
            $entry .= "💰 {$amount} | 📅 {$req->created_at->format('d.m.Y')}\n\n";

            if (mb_strlen($current) + mb_strlen($entry) > 3800) {
                $chunks[] = $current;
                $current = '';
            }
            $current .= $entry;
        }
        $chunks[] = $current;

        $keyboard = InlineKeyboardMarkup::make();
        foreach ($requests->take(5) as $req) {
            $keyboard->addRow(
                InlineKeyboardButton::make(
                    __('bot.my_detail_btn', ['id' => $req->id], $lang),
                    callback_data: "detail:{$req->id}"
                )
            );
        }

        $last = array_key_last($chunks);
        foreach ($chunks as $i => $chunk) {
            $this->sendConversationMessage(
                $bot,
                $chunk,
                parse_mode: 'HTML',
                reply_markup: $i === $last ? $keyboard : null,
            );
        }

        $this->next('handleDetail');
    }

    public function handleDetail(Nutgram $bot)
    {
        if (! $bot->isCallbackQuery()) {
            if ($this->isCancelled($bot)) {
                return;
            }
            $this->end();

            return;
        }

        $data = $bot->callbackQuery()->data;
        if (! str_starts_with($data, 'detail:')) {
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

        $request = ApprovalRequest::with(['project', 'applicant', 'approvals.approver', 'attachments', 'tranches'])->where('applicant_id', $user->id)->find($requestId);
        if (! $request) {
            $this->sendConversationMessage($bot, __('bot.my_request_not_found', [], $lang));
            $this->end();

            return;
        }

        $statusLabels = app(\App\Services\TelegramRequestStatus::class);
        $typeLabel = match ($request->type) {
            'supply' => __('bot.my_type_supply', [], $lang),
            'management_document' => __('bot.my_type_management_document', [], $lang),
            default => __('bot.my_type_expense', [], $lang),
        };

        $msg = __('bot.my_detail_header', ['id' => $request->id], $lang)."\n\n";
        $msg .= __('bot.my_detail_project', ['name' => e($request->project->name ?? 'N/A')], $lang)."\n";
        $msg .= __('bot.my_detail_name', ['name' => e($request->name)], $lang)."\n";
        $descriptionPages = app(RequestDescriptionMessage::class)->pages($request, $lang);
        $detailHeader = $msg;
        $msg = '';
        $msg .= __('bot.my_detail_type', ['type' => $typeLabel], $lang)."\n";
        $msg .= __('bot.my_detail_status_label', ['status' => $statusLabels->label($request->status, $lang)], $lang)."\n";

        \App\Telegram\RequestCard::sendPausedNotice($bot, $request, $user, $lang);
        $msg .= \App\Telegram\RequestCard::facts($request, $lang, withMethod: true);
        $msg .= \App\Telegram\RequestCard::route($request, $lang);

        if ($request->tranches->isNotEmpty()) {
            $msg .= "\n".__('bot.my_tranches_header', [], $lang)."\n";
            foreach ($request->tranches as $i => $t) {
                $statusLabel = __('notifications.tranche_'.(in_array($t->status, ['paid', 'pending', 'failed'], true) ? $t->status : 'pending'), [], $lang);
                $date = $t->due_date ? $t->due_date->format('d.m.Y') : '—';
                $msg .= "{$statusLabel} · ".($i + 1).". {$date} — ".\App\Support\TelegramFormat::amount($t->amount)." {$request->currency}\n";
                if ($t->status === 'failed') {
                    $msg .= '   '.__('notifications.failure_reason', [], $lang).': '.e($t->failure_reason ?: '—')."\n";
                }
                if ($t->comment) {
                    $msg .= '   💬 <i>'.e($t->comment)."</i>\n";
                }
            }
        }

        // History, files, PDF and «Создать копию» live on the request page.
        $keyboard = InlineKeyboardMarkup::make()->addRow(
            InlineKeyboardButton::make(__('notifications.open_request', [], $lang), url: route('requests.detail', $request->id))
        );

        \App\Telegram\RequestCard::addDeliveryButton($keyboard, $request, $user, $lang);

        if (app(\App\Policies\ApprovalRequestPolicy::class)->revise($user, $request)) {
            $keyboard->addRow(
                InlineKeyboardButton::make(
                    __('bot.my_edit_btn', [], $lang),
                    callback_data: "edit_rejected:{$request->id}"
                )
            );
        }

        // Applicants may delete their own requests as long as they are not approved yet.
        if (app(\App\Policies\ApprovalRequestPolicy::class)->delete($user, $request)) {
            $keyboard->addRow(
                InlineKeyboardButton::make(
                    __('bot.my_delete_btn', [], $lang),
                    callback_data: "del_req:{$request->id}"
                )
            );
        }

        if (in_array($request->status, RequestStatus::FINANCIAL, true) && $request->pdf_url) {
            $msg .= __('bot.my_detail_pdf', [], $lang);
        }

        if (count($descriptionPages) === 1 && mb_strlen($detailHeader.$descriptionPages[0].$msg) < 3500) {
            $msg = $detailHeader.$descriptionPages[0]."\n".$msg;
        } else {
            $this->sendConversationMessage($bot, $detailHeader, parse_mode: 'HTML');
            foreach ($descriptionPages as $descriptionPage) {
                $this->sendConversationMessage($bot, $descriptionPage, parse_mode: 'HTML');
            }
        }
        $pages = app(\App\Services\TelegramHtmlMessage::class)->pages($msg);
        foreach ($pages as $index => $page) {
            $this->sendConversationMessage($bot, $page, parse_mode: 'HTML', reply_markup: $index === array_key_last($pages) ? $keyboard : null);
        }
        $this->end();
    }

    protected function showStats(Nutgram $bot, User $user)
    {
        $lang = $user->lang ?? 'ru';
        $now = now();
        $startOfMonth = $now->copy()->startOfMonth();
        $startOfYear = $now->copy()->startOfYear();

        $statsQuery = ApprovalRequest::where('applicant_id', $user->id)
            ->whereIn('status', RequestStatus::FINANCIAL)->whereNotNull('currency');
        $approvedSince = fn ($since) => (clone $statsQuery)->whereHas('approvals', fn ($approvals) => $approvals
            ->where('status', 'approved')->where('action_date', '>=', $since));

        $currencyTotals = fn ($query) => $query->selectRaw('currency, SUM(total_price) as total')
            ->groupBy('currency')->orderBy('currency')->pluck('total', 'currency')
            ->map(fn ($sum, $currency) => \App\Support\TelegramFormat::money($sum, $currency))
            ->implode('; ');
        $monthSum = $currencyTotals($approvedSince($startOfMonth));
        $yearSum = $currencyTotals($approvedSince($startOfYear));

        $byProject = $approvedSince($startOfMonth)
            ->selectRaw('project_id, SUM(total_price) as sum, currency')
            ->groupBy('project_id', 'currency')
            ->with('project')
            ->get();

        $msg = __('bot.my_stats_header', [], $lang)."\n\n";
        $msg .= __('bot.my_stats_month', ['sum' => $monthSum ?: '0.00'], $lang)."\n";
        $msg .= __('bot.my_stats_year', ['sum' => $yearSum ?: '0.00'], $lang)."\n\n";

        if ($byProject->isNotEmpty()) {
            $msg .= __('bot.my_stats_by_project', [], $lang)."\n";
            foreach ($byProject as $stat) {
                $msg .= '🔹 '.e($stat->project->name ?? 'N/A').': '.\App\Support\TelegramFormat::amount($stat->getAttribute('sum'))." {$stat->currency}\n";
            }
        }

        $keyboard = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make(__('bot.my_back_btn', [], $lang), callback_data: 'filter:back_to_menu'));

        $pages = app(\App\Services\TelegramHtmlMessage::class)->pages($msg);
        foreach ($pages as $index => $page) {
            $this->sendConversationMessage($bot, $page, parse_mode: 'HTML', reply_markup: $index === array_key_last($pages) ? $keyboard : null);
        }
        $this->next('handleFilter');
    }
}
