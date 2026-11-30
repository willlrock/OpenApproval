<?php

namespace App\Telegram\Conversations;

use App\Concerns\ResilientCallbackAcknowledgements;
use App\Concerns\ResilientTelegramReplies;
use App\Helpers\BotLang;
use App\Models\User;
use App\Policies\ApprovalRequestPolicy;
use App\Services\SupplyWorkflow;
use Carbon\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use SergiX44\Nutgram\Conversations\Conversation;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

class RecordSupplyDelivery extends Conversation
{
    use ResilientCallbackAcknowledgements;
    use ResilientTelegramReplies;

    public ?int $requestId = null;

    public ?int $revision = null;

    public ?string $deliveryDate = null;

    public ?string $confirmationToken = null;

    public function start(Nutgram $bot, ?int $requestId = null)
    {
        try {
            if ($bot->isCallbackQuery()) {
                $this->acknowledgeCallback($bot);
            }
            $actor = User::where('telegram_id', $bot->userId())->firstOrFail();
            $request = app(SupplyWorkflow::class)->query($actor)->findOrFail($requestId);
            abort_unless(app(ApprovalRequestPolicy::class)->recordDelivery($actor, $request), 403);
            $this->requestId = $request->id;
            $this->revision = $request->revision;
            $this->confirmationToken = Str::random(24);
            if ($request->factual_delivery_date) {
                $this->sendConversationMessage($bot, BotLang::t($bot, 'bot.delivery_already_recorded', [
                    'date' => $request->factual_delivery_date->format('d.m.Y'),
                ]));
                $this->end();

                return;
            }
            $this->sendConversationMessage($bot, BotLang::t($bot, 'bot.delivery_date_prompt'));
            $this->next('handleDate');
        } catch (\Throwable $error) {
            $this->showFailure($bot, $error);
            $this->end();
        }
    }

    public function handleDate(Nutgram $bot)
    {
        if ($this->isCancelled($bot)) {
            return;
        }
        $raw = trim($bot->message()->text ?? '');
        $validator = Validator::make(['date' => $raw], ['date' => 'required|date_format:d.m.Y|before_or_equal:today']);
        if ($validator->fails()) {
            $this->sendConversationMessage($bot, BotLang::t($bot, 'bot.delivery_date_invalid'));

            return;
        }
        $this->deliveryDate = Carbon::createFromFormat('!d.m.Y', $raw)->toDateString();
        $keyboard = InlineKeyboardMarkup::make()->addRow(
            InlineKeyboardButton::make(BotLang::t($bot, 'bot.delivery_record_action'), callback_data: 'delivery_yes:'.$this->confirmationToken),
            InlineKeyboardButton::make(BotLang::t($bot, 'bot.delivery_cancel_action'), callback_data: 'delivery_no:'.$this->confirmationToken),
        );
        $this->sendConversationMessage($bot, BotLang::t($bot, 'bot.delivery_date_confirm', ['date' => $raw]), reply_markup: $keyboard);
        $this->next('handleConfirm');
    }

    public function handleConfirm(Nutgram $bot)
    {
        if (! $bot->isCallbackQuery()) {
            $this->isCancelled($bot);

            return;
        }
        $data = $bot->callbackQuery()->data ?? '';
        if (! $this->confirmationToken || ! in_array($data, ['delivery_yes:'.$this->confirmationToken, 'delivery_no:'.$this->confirmationToken], true)) {
            $this->acknowledgeCallback($bot, text: BotLang::t($bot, 'bot.delivery_button_expired'), show_alert: true);

            return;
        }
        $this->acknowledgeCallback($bot);
        if (str_starts_with($data, 'delivery_no:')) {
            $this->sendConversationMessage($bot, BotLang::t($bot, 'bot.delivery_cancelled'));
            $this->end();

            return;
        }
        try {
            abort_unless($this->requestId && $this->revision && $this->deliveryDate, 409);
            $actor = User::where('telegram_id', $bot->userId())->firstOrFail();
            app(SupplyWorkflow::class)->recordDelivery($this->requestId, $actor, [
                'revision' => $this->revision, 'factual_delivery_date' => $this->deliveryDate,
            ]);
            $this->sendConversationMessage($bot, BotLang::t($bot, 'bot.delivery_recorded'));
        } catch (\Throwable $error) {
            $this->showFailure($bot, $error);
        }
        $this->end();
    }

    private function showFailure(Nutgram $bot, \Throwable $error): void
    {
        $this->sendConversationMessage($bot, app(\App\Services\TelegramOperationErrors::class)->message(
            $error, 'bot.operation_access_changed', BotLang::getLang($bot), 'supply.delivery'
        ));
    }
}
