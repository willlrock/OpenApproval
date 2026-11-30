<?php

namespace App\Telegram\Conversations;

use App\Concerns\ResilientCallbackAcknowledgements;
use App\Concerns\ResilientTelegramReplies;
use App\Helpers\BotLang;
use App\Models\ApprovalRequest;
use App\Models\User;
use App\Support\RequestStatus;
use SergiX44\Nutgram\Conversations\Conversation;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

class FinancePanel extends Conversation
{
    use ResilientCallbackAcknowledgements;
    use ResilientTelegramReplies;

    public function start(Nutgram $bot, string $filter = '')
    {
        $user = $this->authorizedUser($bot);
        if (! $user) {
            return;
        }

        if ($filter === 'pending') {
            $this->showPendingRequests($bot);

            return;
        }

        $this->showMainMenu($bot, $user);
    }

    protected function showMainMenu(Nutgram $bot, User $user)
    {
        $lang = $user->lang ?? 'ru';

        $keyboard = InlineKeyboardMarkup::make()
            ->addRow(
                InlineKeyboardButton::make(__('bot.fin_pending_btn', [], $lang), callback_data: 'fin:pending'),
                InlineKeyboardButton::make(__('bot.fin_paid_btn', [], $lang), callback_data: 'fin:paid')
            )
            ->addRow(InlineKeyboardButton::make(__('bot.fin_export_btn', [], $lang), callback_data: 'fin:export'))
            ->addRow(InlineKeyboardButton::make(__('bot.fin_home_btn', [], $lang), callback_data: 'fin:back_home'));

        $this->sendConversationMessage(
            $bot,
            __('bot.fin_title', [], $lang),
            parse_mode: 'HTML',
            reply_markup: $keyboard
        );
        $this->next('handleMainChoice');
    }

    public function handleMainChoice(Nutgram $bot)
    {
        if (! $bot->isCallbackQuery()) {
            return;
        }
        $user = $this->authorizedUser($bot);
        if (! $user) {
            return;
        }

        $data = $bot->callbackQuery()->data;
        $this->acknowledgeCallback($bot);

        if ($data === 'fin:back_home') {
            $this->sendMenu($bot);
            $this->end();

            return;
        }

        if ($data === 'fin:pending') {
            $this->showPendingRequests($bot);

            return;
        }

        if ($data === 'fin:paid') {
            $this->showPaidRequests($bot);

            return;
        }

        if ($data === 'fin:export') {
            $lang = $user->lang ?? 'ru';
            $path = 'exports/export_tranches_'.\Illuminate\Support\Str::uuid().'.xlsx';
            $disk = \Illuminate\Support\Facades\Storage::disk('local');
            $stream = null;
            try {
                if (! \Maatwebsite\Excel\Facades\Excel::store(new \App\Exports\TranchesExport($user), $path, 'local')) {
                    throw new \RuntimeException('Could not store the finance export.');
                }
                $stream = $disk->readStream($path);
                if (! is_resource($stream)) {
                    throw new \RuntimeException('Could not read the finance export.');
                }
                $bot->sendDocument(
                    \SergiX44\Nutgram\Telegram\Types\Internal\InputFile::make($stream),
                    caption: __('bot.fin_export_caption', [], $lang)
                );
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
                $disk->delete($path);
            }

            $this->showMainMenu($bot, $user);

            return;
        }
    }

    protected function showPendingRequests(Nutgram $bot)
    {
        $user = $this->authorizedUser($bot);
        if (! $user) {
            return;
        }

        $lang = $user->lang ?? 'ru';
        $requests = $this->financeRequestsQuery($user)
            ->where('status', RequestStatus::APPROVED)
            ->whereHas('tranches', function ($q) {
                $q->whereIn('status', ['pending', 'failed']);
            })
            ->with(['tranches', 'project', 'applicant'])
            ->orderBy('deadline_date')
            ->limit(10)
            ->get();

        if ($requests->isEmpty()) {
            $this->sendConversationMessage($bot, __('bot.fin_no_unpaid', [], $lang));
            $this->showMainMenu($bot, $user);

            return;
        }

        $msg = __('bot.fin_pending_header', [], $lang)."\n\n";
        $keyboard = InlineKeyboardMarkup::make();

        foreach ($requests as $req) {
            $projectName = e($req->project->name ?? 'N/A');
            $pendingTranches = $req->tranches->where('status', 'pending')->count();
            $failedTranches = $req->tranches->where('status', 'failed')->count();
            $totalTranches = $req->tranches->count();

            $msg .= "🔹 <b>#{$req->id}</b> | {$projectName}\n";
            $msg .= '   💰 '.\App\Support\TelegramFormat::amount($req->total_price)." {$req->currency}\n";
            $msg .= __('bot.fin_tranches_count', ['pending' => $pendingTranches, 'total' => $totalTranches], $lang)."\n";
            if ($failedTranches > 0) {
                $msg .= __('bot.fin_failed_tranches_count', ['count' => $failedTranches], $lang)."\n";
            }
            if ($req->deadline_date) {
                $msg .= __('bot.fin_deadline', ['date' => $req->deadline_date->format('d.m.Y')], $lang)."\n";
            }
            $msg .= "\n";

            $keyboard->addRow(InlineKeyboardButton::make(
                __('bot.fin_manage_btn', ['id' => $req->id], $lang),
                callback_data: "pay_manage:{$req->id}"
            ));
        }

        $keyboard->addRow(InlineKeyboardButton::make(__('bot.adm_back_btn', [], $lang), callback_data: 'fin:back'));

        $pages = app(\App\Services\TelegramHtmlMessage::class)->pages($msg);
        foreach ($pages as $index => $page) {
            $this->sendConversationMessage($bot, $page, parse_mode: 'HTML', reply_markup: $index === array_key_last($pages) ? $keyboard : null);
        }
        $this->next('handleRequestChoice');
    }

    public function handleRequestChoice(Nutgram $bot)
    {
        if (! $bot->isCallbackQuery()) {
            return;
        }
        $user = $this->authorizedUser($bot);
        if (! $user) {
            return;
        }

        $data = $bot->callbackQuery()->data;
        $this->acknowledgeCallback($bot);

        if ($data === 'fin:back') {
            $this->showMainMenu($bot, $user);

            return;
        }

        if (str_starts_with($data, 'pay_manage:')) {
            $id = (int) explode(':', $data)[1];
            ManagePayment::begin($bot, data: [$id, 'pending']);
            $this->end();

            return;
        }
    }

    protected function showPaidRequests(Nutgram $bot)
    {
        $user = $this->authorizedUser($bot);
        if (! $user) {
            return;
        }

        $lang = $user->lang ?? 'ru';

        $requests = $this->financeRequestsQuery($user)
            ->where('status', RequestStatus::PAID)
            ->withMax(['tranches as last_paid_at' => fn ($query) => $query->where('status', 'paid')], 'paid_at')
            ->withCasts(['last_paid_at' => 'datetime'])
            ->orderByRaw('last_paid_at DESC NULLS LAST')
            ->orderByDesc('id')
            ->limit(10)
            ->get();

        if ($requests->isEmpty()) {
            $this->sendConversationMessage($bot, __('bot.fin_empty_history', [], $lang));
            $this->showMainMenu($bot, $user);

            return;
        }

        $msg = __('bot.fin_paid_header', [], $lang)."\n\n";
        $keyboard = InlineKeyboardMarkup::make();

        foreach ($requests as $req) {
            $msg .= "🔹 <b>#{$req->id}</b> | ".\App\Support\TelegramFormat::amount($req->total_price)." {$req->currency}\n";
            $msg .= __('bot.fin_paid_at', ['date' => $req->last_paid_at?->format('d.m.Y') ?? '—'], $lang)."\n\n";

            $keyboard->addRow(InlineKeyboardButton::make(
                __('bot.fin_protocol_btn', ['id' => $req->id], $lang),
                callback_data: "pay:pdf_{$req->id}"
            ));
        }

        $keyboard->addRow(InlineKeyboardButton::make(__('bot.adm_back_btn', [], $lang), callback_data: 'fin:back'));

        $this->sendConversationMessage($bot, $msg, parse_mode: 'HTML', reply_markup: $keyboard);
        $this->next('handlePaidChoice');
    }

    public function handlePaidChoice(Nutgram $bot)
    {
        if (! $bot->isCallbackQuery()) {
            return;
        }
        $user = $this->authorizedUser($bot);
        if (! $user) {
            return;
        }

        $data = $bot->callbackQuery()->data;
        $this->acknowledgeCallback($bot);

        if ($data === 'fin:back') {
            $this->showMainMenu($bot, $user);

            return;
        }

        if (str_starts_with($data, 'pay:pdf_')) {
            $id = (int) explode('_', $data)[1];
            $request = $this->financeRequestsQuery($user)
                ->where('status', RequestStatus::PAID)
                ->find($id);
            $lang = BotLang::getLang($bot);
            if ($request && $request->pdf_url) {
                $path = \Illuminate\Support\Facades\Storage::disk('local')->path($request->pdf_url);
                if (file_exists($path)) {
                    $document = \SergiX44\Nutgram\Telegram\Types\Internal\InputFile::make(fopen($path, 'r'));
                    try {
                        $bot->sendDocument($document, caption: __('bot.cb_pdf_caption', ['id' => $request->id], $lang));
                    } finally {
                        $document->getResource()->close();
                    }
                }
            }
            $this->showPaidRequests($bot);

            return;
        }
    }

    protected function authorizedUser(Nutgram $bot): ?User
    {
        $user = User::where('telegram_id', $bot->userId())->first();
        if (! $user || ! $user->isApproved() || (! $user->isAccountant() && ! $user->isTreasurer())) {
            $this->sendConversationMessage($bot, __('bot.fin_no_access', [], $user->lang ?? BotLang::getLang($bot)));
            $this->end();

            return null;
        }

        return $user;
    }

    protected function financeRequestsQuery(User $user)
    {
        return app(\App\Services\ApprovalRequestAccess::class)->financialQuery(ApprovalRequest::query(), $user);
    }
}
