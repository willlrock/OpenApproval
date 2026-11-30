<?php

namespace App\Concerns;

use App\Helpers\BotLang;
use App\Models\User;
use Illuminate\Support\Collection;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * «Выберите согласующего уровня N» step shared by the expense dialog and the
 * supply conversion: apr:{id} buttons, the queue so far and apr:done. The host
 * dialog supplies the eligible people, its texts and what happens when done.
 */
trait ApproverChainSteps
{
    public array $approvers = [];

    /** Eligible approvers without the authors; null when the host already replied and stopped. */
    abstract protected function approverCandidates(Nutgram $bot): ?Collection;

    /** @return array{done_btn: string, select: string, select_btns: string, need_one: string, already: string, added: string} */
    abstract protected function approverTexts(): array;

    abstract protected function afterApprovers(Nutgram $bot): void;

    protected function sendApproversKeyboard(Nutgram $bot)
    {
        $lang = BotLang::getLang($bot);
        $texts = $this->approverTexts();

        $candidates = $this->approverCandidates($bot);
        if ($candidates === null) {
            return;
        }
        $available = $candidates->whereNotIn('id', $this->approvers);

        if ($available->isEmpty() && empty($this->approvers)) {
            $this->sendConversationMessage($bot, __('bot.app_no_approvers_at_all', [], $lang), parse_mode: 'HTML');
            $this->sendMenu($bot);
            $this->end();

            return;
        }

        $keyboard = InlineKeyboardMarkup::make();
        foreach ($available as $user) {
            $label = htmlspecialchars($user->full_name ?? '');
            if ($user->title) {
                $label .= ' ('.htmlspecialchars($user->title).')';
            }
            $keyboard->addRow(InlineKeyboardButton::make($label, callback_data: "apr:{$user->id}"));
        }
        if (! empty($this->approvers)) {
            $keyboard->addRow(InlineKeyboardButton::make(__($texts['done_btn'], [], $lang), callback_data: 'apr:done'));
        }
        $this->withCancelButton($keyboard, $bot);

        $selected = '';
        if (! empty($this->approvers)) {
            $selected = "\n\n".__('bot.app_approver_queue', [], $lang)."\n";
            foreach ($this->approvers as $i => $approverId) {
                $u = User::find($approverId);
                $selected .= ($i + 1).'. '.htmlspecialchars($u->full_name ?? '').
                    ($u->title ? ' ('.htmlspecialchars($u->title).')' : '')."\n";
            }
        }

        $this->sendConversationMessage(
            $bot,
            __($texts['select'], ['level' => count($this->approvers) + 1], $lang).$selected,
            parse_mode: 'HTML',
            reply_markup: $keyboard
        );
        $this->next('handleApprover');
    }

    public function handleApprover(Nutgram $bot)
    {
        $lang = BotLang::getLang($bot);
        $texts = $this->approverTexts();

        if (! $bot->isCallbackQuery()) {
            if ($this->isCancelled($bot)) {
                return;
            }
            $this->sendConversationMessage($bot, __($texts['select_btns'], [], $lang));

            return;
        }
        $data = $bot->callbackQuery()->data;
        if (! str_starts_with($data, 'apr:')) {
            return;
        }

        $value = explode(':', $data)[1];
        $this->acknowledgeCallback($bot);

        if ($value === 'done') {
            if (empty($this->approvers)) {
                $this->sendConversationMessage($bot, __($texts['need_one'], [], $lang));
                $this->sendApproversKeyboard($bot);

                return;
            }
            $this->afterApprovers($bot);

            return;
        }

        $approverId = (int) $value;
        $candidates = $this->approverCandidates($bot);
        if ($candidates === null) {
            return;
        }
        if (in_array($approverId, $this->approvers, true) || ! $candidates->contains('id', $approverId)) {
            $this->sendConversationMessage($bot, __($texts['already'], [], $lang));
            $this->sendApproversKeyboard($bot);

            return;
        }

        $this->approvers[] = $approverId;
        $approver = User::find($approverId);
        $this->sendConversationMessage($bot, __($texts['added'], [
            'level' => count($this->approvers),
            'name' => htmlspecialchars($approver->full_name ?? ''),
        ], $lang));
        $this->sendApproversKeyboard($bot);
    }
}
