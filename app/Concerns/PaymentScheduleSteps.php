<?php

namespace App\Concerns;

use App\Helpers\BotLang;
use App\Services\TelegramPaymentSchedule;
use SergiX44\Nutgram\Nutgram;

/**
 * Bot steps «предоплата → количество траншей → сумма / дата / комментарий» shared by
 * the expense-request dialog and the supply-to-expense conversion. The host
 * conversation supplies the request total, the currency and the next step.
 *
 * Requires: sendConversationMessage(), acknowledgeCallback(), isCancelled(),
 * validatePositiveNumber(), validateText(), cancelButton().
 */
trait PaymentScheduleSteps
{
    public bool $isPrepayment = false;

    public int $totalTranches = 0;

    public array $tranches = [];

    public ?float $currentTrancheVal = null;

    public ?float $currentTranchePercent = null;

    public ?string $currentTrancheDate = null;

    /** Total the tranches must add up to; null ends the step (the host already replied). */
    abstract protected function paymentScheduleTotal(Nutgram $bot): ?float;

    /** Next step once the schedule is complete or prepayment was declined. */
    abstract protected function sendApproversKeyboard(Nutgram $bot);

    public function handlePrepayment(Nutgram $bot)
    {
        $lang = BotLang::getLang($bot);

        if (! $bot->isCallbackQuery()) {
            if ($this->isCancelled($bot)) {
                return;
            }
            $this->sendConversationMessage($bot, __('bot.select_from_btns', [], $lang));

            return;
        }
        $data = $bot->callbackQuery()->data;
        if ($data === 'global:cancel') {
            return;
        }

        $this->acknowledgeCallback($bot);

        if ($data === 'prepay:no') {
            $this->isPrepayment = false;
            $this->sendApproversKeyboard($bot);

            return;
        }

        $this->isPrepayment = true;
        $this->sendConversationMessage($bot, __('bot.app_tranches_count', [], $lang));
        $this->next('handleTranchesCount');
    }

    public function handleTranchesCount(Nutgram $bot)
    {
        $lang = BotLang::getLang($bot);

        if ($this->isCancelled($bot)) {
            return;
        }
        $count = $this->validatePositiveNumber($bot, $bot->message()?->text, __('bot.field_tranches_count', [], $lang), integerOnly: true);
        if ($count === null) {
            return;
        }

        if ($count < 2) {
            $this->sendConversationMessage($bot, __('bot.app_tranches_min', [], $lang));

            return;
        }

        if ($count > 50) {
            $this->sendConversationMessage($bot, __('bot.app_tranches_max', [], $lang));

            return;
        }
        $this->tranches = [];
        $this->totalTranches = $count;
        $this->askNextTranche($bot);
    }

    protected function askNextTranche(Nutgram $bot)
    {
        $lang = BotLang::getLang($bot);

        $this->sendConversationMessage(
            $bot,
            __('bot.app_tranche_prompt', [
                'current' => count($this->tranches) + 1,
                'total' => $this->totalTranches,
                'currency' => $this->currency,
            ], $lang),
            parse_mode: 'HTML',
            reply_markup: $this->cancelButton($bot)
        );
        $this->next('handleTrancheAmount');
    }

    public function handleTrancheAmount(Nutgram $bot)
    {
        $lang = BotLang::getLang($bot);

        if ($this->isCancelled($bot)) {
            return;
        }
        $text = trim($bot->message()->text ?? '');

        $grandTotal = $this->paymentScheduleTotal($bot);
        if ($grandTotal === null) {
            return;
        }
        try {
            $parsed = app(TelegramPaymentSchedule::class)->amount($text, $grandTotal, $this->tranches, count($this->tranches) + 1 === $this->totalTranches);
        } catch (\Illuminate\Validation\ValidationException) {
            $this->sendConversationMessage($bot, __('bot.invalid_number_value', ['value' => $text], $lang));

            return;
        }

        $this->currentTrancheVal = $parsed['amount'];
        $this->currentTranchePercent = $parsed['percent'];

        $this->sendConversationMessage(
            $bot,
            __('bot.app_tranche_date', [], $lang),
            parse_mode: 'HTML',
            reply_markup: $this->cancelButton($bot)
        );
        $this->next('handleTrancheDate');
    }

    public function handleTrancheDate(Nutgram $bot)
    {
        $lang = BotLang::getLang($bot);

        if ($this->isCancelled($bot)) {
            return;
        }
        $date = $this->parseFutureDate($bot, trim($bot->message()->text ?? ''));
        if ($date === null) {
            return;
        }
        $this->currentTrancheDate = $date->format('Y-m-d H:i:s');

        $this->sendConversationMessage(
            $bot,
            __('bot.app_tranche_comment', [], $lang),
            parse_mode: 'HTML',
            reply_markup: $this->cancelButton($bot)
        );
        $this->next('handleTrancheComment');
    }

    public function handleTrancheComment(Nutgram $bot)
    {
        $lang = BotLang::getLang($bot);

        if ($this->isCancelled($bot)) {
            return;
        }
        $text = $this->validateText($bot, $bot->message()?->text, __('bot.field_comment', [], $lang), 255);
        if ($text === null) {
            return;
        }

        $this->tranches[] = [
            'amount' => $this->currentTrancheVal,
            'percent' => $this->currentTranchePercent ?? null,
            'due_date' => $this->currentTrancheDate,
            'comment' => $text,
        ];

        if (count($this->tranches) < $this->totalTranches) {
            $this->askNextTranche($bot);

            return;
        }

        $grandTotal = $this->paymentScheduleTotal($bot);
        if ($grandTotal === null) {
            return;
        }
        if (! app(TelegramPaymentSchedule::class)->matches($grandTotal, $this->tranches)) {
            $this->sendConversationMessage(
                $bot,
                __('bot.app_tranches_mismatch', [
                    'tranches' => number_format(array_sum(array_column($this->tranches, 'amount')), 2),
                    'total' => number_format($grandTotal, 2),
                ], $lang),
                parse_mode: 'HTML'
            );
            array_pop($this->tranches);
            $this->askNextTranche($bot);

            return;
        }

        $this->sendConversationMessage($bot, __('bot.app_tranches_done', [], $lang));
        $this->sendApproversKeyboard($bot);
    }
}
