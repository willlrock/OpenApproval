<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Log;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

class RegistrationReview
{
    public const NOT_EMPLOYEE = 'nonemployee';

    public const REASONS = ['name', 'phone', 'title', 'signature', self::NOT_EMPLOYEE];

    public static function reasonLabels(string $lang): array
    {
        return array_combine(self::REASONS, array_map(
            fn ($reason) => __("bot.reg_reason_{$reason}", [], $lang),
            self::REASONS
        ));
    }

    public function sendRejection(Nutgram $bot, User $user): void
    {
        $lang = $user->lang ?? 'ru';
        $messages = app(TelegramNotificationMessage::class);
        if ($user->registration_rejection_reason === self::NOT_EMPLOYEE) {
            $messages->sendTranslated($bot, 'bot.reg_rejected_nonemployee', [], $lang, $user->telegram_id);

            return;
        }

        $reason = self::reasonLabels($lang)[$user->registration_rejection_reason] ?? null;
        $token = $user->registration_token ?? 'legacy';
        $keyboard = InlineKeyboardMarkup::make();
        if ($reason !== null) {
            $keyboard->addRow(InlineKeyboardButton::make(
                __('bot.reg_edit_application_btn', [], $lang),
                callback_data: "reg_fix:{$token}"
            ));
        }
        $keyboard->addRow(InlineKeyboardButton::make(
            __('bot.reg_reapply_btn', [], $lang),
            callback_data: "reg_restart:{$token}"
        ));

        $messages->sendTranslated(
            $bot,
            $reason === null ? 'bot.start_rejected' : 'bot.reg_rejected_with_reason',
            ['reason' => $reason],
            $lang,
            $user->telegram_id,
            $keyboard
        );
    }

    public function notifyRejected(User $user): void
    {
        if ($user->telegram_id === null) {
            return;
        }

        try {
            $this->sendRejection(app(Nutgram::class), $user);
        } catch (\Exception $e) {
            Log::warning('registration.notification_failed', ['user_id' => $user->id, 'exception_type' => $e::class, 'error_code' => $e->getCode()]);
        }
    }
}
