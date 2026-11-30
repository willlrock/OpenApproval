<?php

namespace App\Telegram\Conversations;

use App\Concerns\ResilientCallbackAcknowledgements;
use App\Concerns\ResilientTelegramReplies;
use App\Helpers\BotLang;
use App\Models\ApprovalRequest;
use App\Models\User;
use SergiX44\Nutgram\Conversations\Conversation;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

class ManagePayment extends Conversation
{
    use ResilientCallbackAcknowledgements;
    use ResilientTelegramReplies;

    public ?int $requestId = null;

    public ?int $currentTrancheId = null;

    public ?string $trancheStateToken = null;

    public ?string $promisedDate = null;

    public string $fromFilter = 'pending';

    protected ?string $paymentActionsToken = null;

    public function start(Nutgram $bot, int $requestId = 0, string $fromFilter = 'pending')
    {
        $this->requestId = $requestId;
        $this->fromFilter = $fromFilter;
        $request = $this->loadAuthorizedRequest($bot, ['tranches', 'project', 'applicant']);
        if (! $request) {
            return;
        }

        $this->showTranches($bot, $request);
    }

    protected function showTranches(Nutgram $bot, ApprovalRequest $request)
    {
        $lang = BotLang::getLang($bot);

        $summary = __('bot.pay_title', ['id' => $request->id], $lang)."\n\n";
        $summary .= __('bot.pay_project', ['name' => htmlspecialchars($request->project->name ?? 'N/A')], $lang)."\n";
        $summary .= __('bot.pay_supplier', ['name' => htmlspecialchars($request->supplier_name)], $lang)."\n";
        $summary .= __('bot.pay_total', [
            'total' => \App\Support\TelegramFormat::amount($request->total_price),
            'currency' => $request->currency,
        ], $lang)."\n";

        if ($request->payment_commitment_date) {
            $summary .= __('bot.pay_commitment_date', ['date' => $request->payment_commitment_date->format('d.m.Y')], $lang)."\n";
            if ($request->payment_commitment_comment) {
                $summary .= '💬 <i>'.htmlspecialchars($request->payment_commitment_comment)."</i>\n";
            }
        }
        $summary .= "\n";
        $summary .= __('bot.pay_tranches_header', [], $lang)."\n";

        $keyboard = InlineKeyboardMarkup::make();
        $isCash = $request->transaction_type === 'cash';

        foreach ($request->tranches as $i => $t) {
            $statusIcon = match ($t->status) {
                'paid' => '✅', 'failed' => '❌', default => '⏳'
            };
            $date = $t->due_date ? $t->due_date->format('d.m.Y') : '—';
            $cashStatus = $t->cashStatusLabel($lang);
            $statusLabel = $cashStatus !== null ? ' · '.$cashStatus : match ($t->status) {
                'paid' => __('bot.pay_tranche_paid', [], $lang),
                'failed' => __('bot.pay_tranche_failed', [], $lang),
                default => '',
            };
            $summary .= ($t->promised_date ? __('bot.pay_promised_label', ['date' => $t->promised_date->format('d.m.Y')], $lang)."\n" : '').($i + 1).". {$statusIcon} {$date} — ".\App\Support\TelegramFormat::amount($t->amount)." {$request->currency}{$statusLabel}\n";

            if ($t->status === 'failed') {
                $summary .= __('notifications.failure_reason', [], $lang).': '.htmlspecialchars($t->failure_reason ?: '—')."\n";
            }
            if (! $isCash && $t->status !== 'paid') {
                $keyboard->addRow(InlineKeyboardButton::make(
                    __($t->status === 'failed' ? 'bot.pay_tranche_retry_btn' : 'bot.pay_tranche_pay_btn', [
                        'num' => $i + 1,
                        'amount' => \App\Support\TelegramFormat::amount($t->amount),
                    ], $lang),
                    callback_data: "pay_tranche:{$t->id}"
                ));
            }
        }

        if ($isCash && $request->tranches->contains(fn ($tranche) => $tranche->status !== 'paid')) {
            $keyboard->addRow(InlineKeyboardButton::make(__('notifications.cash_finance_button', [], $lang),
                url: route('finance.requests.detail', ['id' => $request->id])));
        }

        $commitBtnLabel = $isCash
            ? __('bot.pay_commit_cash_btn', [], $lang)
            : __('bot.pay_commit_bank_btn', [], $lang);

        $this->paymentActionsToken = bin2hex(random_bytes(12));
        $keyboard->addRow(InlineKeyboardButton::make($commitBtnLabel, callback_data: 'pay:commit:'.$this->paymentActionsToken));
        if ($request->tranches->contains('status', 'pending')) {
            $keyboard->addRow(InlineKeyboardButton::make(__('bot.pay_reject_btn', [], $lang), callback_data: 'pay:reject:'.$this->paymentActionsToken));
        }
        $keyboard->addRow(InlineKeyboardButton::make(__('bot.pay_download_pdf_btn', [], $lang), callback_data: 'pay:download_pdf'));
        $keyboard->addRow(InlineKeyboardButton::make(__('bot.adm_back_to_list_btn', [], $lang), callback_data: 'pay:back'));

        $pages = app(\App\Services\TelegramHtmlMessage::class)->pages($summary);
        foreach ($pages as $index => $page) {
            $this->sendConversationMessage($bot, $page, parse_mode: 'HTML', reply_markup: $index === array_key_last($pages) ? $keyboard : null);
        }
        $this->next('handleChoice');
    }

    public function handleChoice(Nutgram $bot)
    {
        if (! $bot->isCallbackQuery()) {
            $lang = BotLang::getLang($bot);
            $this->sendConversationMessage($bot, __('bot.pay_select_tranche', [], $lang));

            return;
        }

        $data = $bot->callbackQuery()->data;
        $lang = BotLang::getLang($bot);

        if ($data === 'pay:back') {
            $this->acknowledgeCallback($bot);
            FinancePanel::begin($bot, data: [$this->fromFilter]);
            $this->end();

            return;
        }

        $request = $this->loadAuthorizedRequest($bot, ['tranches', 'project', 'applicant']);
        if (! $request) {
            return;
        }

        if ($data === 'pay:download_pdf') {
            $this->acknowledgeCallback($bot);
            if ($request->pdf_url) {
                $path = \Illuminate\Support\Facades\Storage::disk('local')->path($request->pdf_url);
                if (file_exists($path)) {
                    $document = \SergiX44\Nutgram\Telegram\Types\Internal\InputFile::make(fopen($path, 'r'));
                    try {
                        $bot->sendDocument($document, caption: __('bot.cb_pdf_caption', ['id' => $request->id], $lang));
                    } finally {
                        $document->getResource()->close();
                    }
                } else {
                    $this->sendConversationMessage($bot, __('bot.pay_pdf_not_found', [], $lang));
                }
            } else {
                $this->sendConversationMessage($bot, __('bot.pay_pdf_not_generated', [], $lang));
            }
            $this->showTranches($bot, $request);

            return;
        }

        $parts = explode(':', $data ?? '', 3);
        $action = $parts[1] ?? null;
        if ($parts[0] === 'pay' && in_array($action, ['commit', 'reject'], true)
            && ($this->paymentActionsToken === null || ! hash_equals($this->paymentActionsToken, $parts[2] ?? ''))) {
            $this->acknowledgeCallback($bot, text: __('bot.cb_creation_button_expired', [], $lang), show_alert: true);

            return;
        }

        if ($parts[0] === 'pay' && $action === 'commit') {
            $this->acknowledgeCallback($bot);
            $prompt = __('bot.pay_promise_prompt', [], $lang);

            $this->sendConversationMessage($bot, $prompt, parse_mode: 'HTML', reply_markup: $this->cancelButton($bot));
            $this->next('handleCommitDate');

            return;
        }

        if ($parts[0] === 'pay' && $action === 'reject' && $request->tranches->contains('status', 'pending')) {
            $this->acknowledgeCallback($bot);
            $this->sendConversationMessage(
                $bot,
                __('bot.pay_reject_reason', [], $lang),
                parse_mode: 'HTML',
                reply_markup: $this->cancelButton($bot)
            );
            $this->next('handleRejectPaymentReason');

            return;
        }

        if (str_starts_with($data, 'pay_tranche:')) {
            if ($request->transaction_type === 'cash') {
                $this->acknowledgeCallback($bot);
                $this->showTranches($bot, $request);

                return;
            }
            $this->trancheStateToken = null;
            $this->currentTrancheId = (int) explode(':', $data)[1];
            $this->acknowledgeCallback($bot);

            $tranche = $request->tranches()
                ->where('status', '!=', 'paid')
                ->find($this->currentTrancheId);
            if (! $tranche) {
                $this->sendConversationMessage($bot, __('bot.pay_request_not_found', [], $lang));
                $this->showTranches($bot, $request);

                return;
            }
            $this->trancheStateToken = $tranche->stateToken();
            if ($tranche->status === 'failed') {
                $this->sendConversationMessage($bot, __('bot.pay_retry_reason', ['reason' => $tranche->failure_reason ?? '—'], $lang));
            }
            $this->sendConversationMessage(
                $bot,
                __('bot.pay_proof_prompt', [
                    'amount' => \App\Support\TelegramFormat::amount($tranche->amount),
                    'currency' => $request->currency,
                ], $lang),
                parse_mode: 'HTML',
                reply_markup: $this->cancelButton($bot)
            );
            $this->next('handleProof');
        }
    }

    public function handleProof(Nutgram $bot)
    {
        if ($this->isCancelled($bot)) {
            return;
        }

        $message = $bot->message();
        $fileId = null;

        if ($message?->document) {
            $fileId = $message->document->file_id;
        } elseif ($message?->photo) {
            $fileId = end($message->photo)->file_id;
        }

        $lang = BotLang::getLang($bot);

        if (! $fileId) {
            $this->sendConversationMessage($bot, __('bot.pay_send_proof', [], $lang));

            return;
        }

        $request = $this->loadAuthorizedRequest($bot, ['applicant', 'tranches']);
        if (! $request) {
            return;
        }

        $tranche = $request->tranches()
            ->where('status', '!=', 'paid')
            ->find($this->currentTrancheId);
        if (! $tranche) {
            $this->sendConversationMessage($bot, __('bot.pay_request_not_found', [], $lang));
            $this->start($bot, $this->requestId, $this->fromFilter);

            return;
        }
        try {
            [$request, $tranche] = app(\App\Services\TrancheWorkflow::class)->update(
                User::where('telegram_id', $bot->userId())->firstOrFail(), $request->id, $tranche->id,
                ['status' => 'paid', ...($this->trancheStateToken ? ['state_token' => $this->trancheStateToken] : [])], telegramProof: $fileId, requireStateToken: true
            );
        } catch (\Illuminate\Validation\ValidationException $e) {
            if (isset($e->errors()['state_token'])) {
                $this->currentTrancheId = null;
                $this->trancheStateToken = null;
                $this->sendConversationMessage($bot, __('bot.pay_state_changed', [], $lang));
                $this->start($bot, $request->id, $this->fromFilter);

                return;
            }
            $this->sendConversationMessage($bot, implode("\n", \Illuminate\Support\Arr::flatten($e->errors())));

            return;
        } catch (\Throwable $error) {
            $this->sendConversationMessage($bot, app(\App\Services\TelegramOperationErrors::class)->message($error, 'bot.operation_access_changed', $lang, 'payment.pay'));

            return;
        }
        $this->sendConversationMessage($bot, __('bot.pay_tranche_paid_msg', [
            'amount' => \App\Support\TelegramFormat::amount($tranche->amount),
            'currency' => $request->currency,
        ], $lang));

        $this->start($bot, $request->id, $this->fromFilter);
    }

    public function handleCommitDate(Nutgram $bot)
    {
        if ($this->isCancelled($bot)) {
            return;
        }
        $request = $this->loadAuthorizedRequest($bot);
        if (! $request) {
            return;
        }
        $text = trim($bot->message()->text ?? '');
        try {
            \Illuminate\Support\Facades\Validator::make(['date' => $text], ['date' => 'required|date_format:d.m.Y|after_or_equal:today'])->validate();
            $this->promisedDate = \Carbon\Carbon::createFromFormat('d.m.Y', $text)->toDateString();
        } catch (\Illuminate\Validation\ValidationException) {
            $this->sendConversationMessage($bot, __('bot.pay_promise_date_invalid', [], \App\Helpers\BotLang::getLang($bot)));

            return;
        }
        $this->sendConversationMessage($bot, __('bot.pay_promise_reason_prompt', [], \App\Helpers\BotLang::getLang($bot)));
        $this->next('handleCommitComment');
    }

    public function handleCommitComment(Nutgram $bot)
    {
        if ($this->isCancelled($bot)) {
            return;
        }
        $lang = \App\Helpers\BotLang::getLang($bot);
        $reason = $this->validateText($bot, $bot->message()?->text, __('bot.field_reason', [], $lang), 1000);
        if ($reason === null || ! $this->promisedDate) {
            return;
        }
        try {
            $actor = User::where('telegram_id', $bot->userId())->firstOrFail();
            app(\App\Services\TrancheWorkflow::class)->promise($actor, $this->requestId, $this->promisedDate, $reason);
        } catch (\Throwable $error) {
            $this->sendConversationMessage($bot, app(\App\Services\TelegramOperationErrors::class)->message($error, 'bot.operation_access_changed', $lang, 'payment.promise'));

            return;
        }
        $this->sendConversationMessage($bot, __('bot.pay_promise_saved', [], $lang));
        $this->start($bot, $this->requestId, $this->fromFilter);
    }

    public function handleRejectPaymentReason(Nutgram $bot)
    {
        if ($this->isCancelled($bot)) {
            return;
        }
        $lang = BotLang::getLang($bot);
        $reason = $this->validateText($bot, $bot->message()?->text, __('bot.pay_reject_reason_field', [], $lang), 1000);
        if ($reason === null) {
            return;
        }

        $request = $this->loadAuthorizedRequest($bot, ['applicant']);
        if (! $request) {
            return;
        }

        try {
            $changed = app(\App\Services\TrancheWorkflow::class)->rejectUnpaid(
                User::where('telegram_id', $bot->userId())->firstOrFail(), $request->id, $reason
            );
        } catch (\Throwable $error) {
            $this->sendConversationMessage($bot, app(\App\Services\TelegramOperationErrors::class)->message($error, 'bot.pay_reject_unavailable', $lang, 'payment.reject'));

            return;
        }
        $this->sendConversationMessage($bot, __($changed ? 'bot.pay_reject_sent' : 'bot.pay_reject_already', [], $lang));
        $this->start($bot, $this->requestId, $this->fromFilter);
    }

    protected function loadAuthorizedRequest(Nutgram $bot, array $with = []): ?ApprovalRequest
    {
        $user = User::where('telegram_id', $bot->userId())->first();
        $lang = $user->lang ?? BotLang::getLang($bot);

        if (! $user || ! $user->isApproved() || (! $user->isAccountant() && ! $user->isTreasurer())) {
            $this->sendConversationMessage($bot, __('bot.fin_no_access', [], $lang));
            $this->end();

            return null;
        }

        $query = app(\App\Services\ApprovalRequestAccess::class)->financialQuery(
            ApprovalRequest::query()->with($with), $user
        );

        $request = $query->find($this->requestId);
        if (! $request) {
            $this->sendConversationMessage($bot, __('bot.pay_request_not_found', [], $lang));
            $this->end();
        }

        return $request;
    }
}
