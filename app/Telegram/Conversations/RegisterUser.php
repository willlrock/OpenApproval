<?php

namespace App\Telegram\Conversations;

use App\Concerns\ResilientCallbackAcknowledgements;
use App\Concerns\ResilientTelegramReplies;
use App\Helpers\BotLang;
use App\Models\Project;
use App\Models\Role;
use App\Models\User;
use App\Services\SignatureCleanerService;
use App\Services\UserAdministration;
use App\Telegram\Menu;
use Illuminate\Support\Facades\Storage;
use SergiX44\Nutgram\Conversations\Conversation;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Internal\InputFile;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use SergiX44\Nutgram\Telegram\Types\Keyboard\KeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\ReplyKeyboardMarkup;

class RegisterUser extends Conversation
{
    use ResilientCallbackAcknowledgements;
    use ResilientTelegramReplies {
        __invoke as private invokeWithResilientReplies;
    }

    public ?string $full_name = null;

    public ?int $projectId = null;

    public ?int $departmentId = null;

    public ?string $signature_file_id = null;

    public ?string $signature_clean_path = null;

    public ?string $phone = null;

    public ?string $title = null;

    public string $lang = 'ru';

    public int $signatureAttempts = 0;

    protected ?string $reviewToken = null;

    protected bool $fromRejection = false;

    protected ?string $registrationToken = null;

    protected ?string $savedSignature = null;

    public static function getProjects(): array
    {
        return Project::orderBy('name')->pluck('name', 'id')->toArray();
    }

    public function start(Nutgram $bot, ?User $rejectedUser = null, bool $edit = false)
    {
        if ($rejectedUser === null) {
            $this->askLanguage($bot);

            return;
        }

        $this->fromRejection = true;
        $this->registrationToken = $rejectedUser->registration_token;
        $this->lang = $rejectedUser->lang ?? 'ru';
        if (! $edit || ! $rejectedUser->full_name || ! $rejectedUser->phone || ! $rejectedUser->signature_path
            || ! Storage::disk('local')->exists($rejectedUser->signature_path)) {
            $this->askFullName($bot);

            return;
        }

        $this->full_name = $rejectedUser->full_name;
        $this->phone = $rejectedUser->phone;
        $this->title = $rejectedUser->title;
        $this->savedSignature = $rejectedUser->signature_path;

        match ($rejectedUser->registration_rejection_reason) {
            'name' => $this->askCorrectedName($bot),
            'phone' => $this->askPhone($bot),
            'title' => $this->askTitle($bot),
            default => $this->askSignature($bot),
        };
    }

    public function __invoke(Nutgram $bot, ...$parameters): mixed
    {
        // Nutgram exposes the callback's message as input, including its photo.
        if ($bot->isCallbackQuery() && in_array($this->step, ['handleFullName', 'handlePhone', 'handleTitle', 'handleSignature'], true)) {
            $this->acknowledgeCallback($bot, text: __('bot.reg_review_expired', [], $this->lang));

            return null;
        }

        return $this->invokeWithResilientReplies($bot, ...$parameters);
    }

    protected function askLanguage(Nutgram $bot): void
    {
        $keyboard = InlineKeyboardMarkup::make()
            ->addRow(
                InlineKeyboardButton::make('🇷🇺 Русский', callback_data: 'lang:ru'),
                InlineKeyboardButton::make('🇺🇸 English', callback_data: 'lang:en')
            );

        $this->sendConversationMessage(
            $bot,
            "👋 Добро пожаловать в <b>OpenApproval</b>!\n\n".
            'Выберите язык интерфейса / Choose your language:',
            parse_mode: 'HTML',
            reply_markup: $keyboard
        );
        $this->next('handleLanguage');
    }

    public function handleLanguage(Nutgram $bot)
    {
        if (! $bot->isCallbackQuery()) {
            // The user typed instead of tapping (or the keyboard was lost).
            // Re-send the prompt so the step is never a silent dead end.
            if ($this->isCancelled($bot)) {
                return;
            }
            $this->askLanguage($bot);

            return;
        }

        $data = $bot->callbackQuery()->data;
        $this->acknowledgeCallback($bot);

        if (! str_starts_with($data, 'lang:')) {
            return;
        }
        $this->lang = explode(':', $data)[1];

        $user = User::where('telegram_id', $bot->userId())->first();
        if ($user) {
            $user->update(['lang' => $this->lang]);
        }

        $this->askFullName($bot);
    }

    protected function askFullName(Nutgram $bot): void
    {
        $this->sendConversationMessage(
            $bot,
            __('bot.reg_start_form', [], $this->lang),
            parse_mode: 'HTML',
            reply_markup: Menu::remove()
        );
        $this->next('handleFullName');
    }

    public function handleFullName(Nutgram $bot)
    {
        $lang = $this->lang ?: BotLang::getLang($bot);
        if ($this->isCancelled($bot)) {
            return;
        }

        $text = $this->validateText($bot, $bot->message()?->text, __('bot.field_full_name', [], $lang), 100);
        if ($text === null) {
            return;
        }

        if (! preg_match('/\S+\s+\S+/u', $text)) {
            $this->sendConversationMessage($bot, __('bot.reg_invalid_name', [], $lang));

            return;
        }

        $this->full_name = $text;
        if ($this->phone && ($this->signature_clean_path || $this->savedSignature)) {
            $this->afterPhone($bot);

            return;
        }

        $this->askPhone($bot);
    }

    protected function askCorrectedName(Nutgram $bot): void
    {
        $this->sendConversationMessage($bot, __('bot.reg_correct_name_prompt', [], $this->lang), reply_markup: Menu::remove());
        $this->next('handleFullName');
    }

    protected function askPhone(Nutgram $bot)
    {
        $lang = $this->lang ?: BotLang::getLang($bot);

        $keyboard = ReplyKeyboardMarkup::make(
            resize_keyboard: true,
            one_time_keyboard: true
        )->addRow(
            KeyboardButton::make(
                __('bot.reg_send_phone_btn', [], $lang),
                request_contact: true
            )
        )->addRow(KeyboardButton::make(__('bot.reg_edit_name_btn', [], $lang)));

        $this->sendConversationMessage(
            $bot,
            __('bot.reg_phone_name', ['name' => e($this->full_name)], $lang)."\n\n".__('bot.reg_phone_step', [], $lang),
            parse_mode: 'HTML',
            reply_markup: $keyboard
        );
        $this->next('handlePhone');
    }

    public function handlePhone(Nutgram $bot)
    {
        $lang = $this->lang ?: BotLang::getLang($bot);

        if ($bot->message()?->contact) {
            if ($bot->message()->contact->user_id !== $bot->userId()) {
                $this->sendConversationMessage($bot, __('bot.reg_own_contact', [], $lang));

                return;
            }
            $this->phone = \App\Support\PhoneNumber::canonical($bot->message()->contact->phone_number) ?? '';
            if (strlen($this->phone) < 7 || strlen($this->phone) > 15) {
                $this->sendConversationMessage($bot, __('bot.reg_invalid_phone', [], $lang));

                return;
            }
            if ($this->isPhoneTaken($bot)) {
                return;
            }
            $this->afterPhone($bot);

            return;
        }

        $text = trim($bot->message()->text ?? '');
        if ($this->isCancelled($bot)) {
            return;
        }

        if ($text === __('bot.reg_edit_name_btn', [], $lang)) {
            $this->askCorrectedName($bot);

            return;
        }

        $this->phone = \App\Support\PhoneNumber::canonical($text) ?? '';
        if (strlen($this->phone) < 7 || strlen($this->phone) > 15) {
            $this->sendConversationMessage($bot, __('bot.reg_invalid_phone', [], $lang));

            return;
        }

        if ($this->isPhoneTaken($bot)) {
            return;
        }
        $this->afterPhone($bot);
    }

    protected function afterPhone(Nutgram $bot): void
    {
        if ($this->title === null) {
            $this->askTitle($bot);
        } elseif ($this->signature_clean_path || $this->savedSignature) {
            $this->showSignatureReview($bot);
        } else {
            $this->askSignature($bot);
        }
    }

    protected function askTitle(Nutgram $bot): void
    {
        $this->sendConversationMessage($bot, __('bot.reg_title_step', [], $this->lang), reply_markup: Menu::remove());
        $this->next('handleTitle');
    }

    public function handleTitle(Nutgram $bot): void
    {
        if ($this->isCancelled($bot)) {
            return;
        }

        $text = preg_replace('/\s+/u', ' ', $bot->message()->text ?? '');
        $title = $this->validateText($bot, $text, __('bot.reg_title_field', [], $this->lang), 100);
        if ($title !== null) {
            $this->title = $title;
            $this->afterPhone($bot);
        }
    }

    protected function isPhoneTaken(Nutgram $bot): bool
    {
        $lang = $this->lang ?: BotLang::getLang($bot);

        $existing = app(\App\Services\PhoneIdentity::class)->matches($this->phone)
            ->first(fn ($user) => $user->telegram_id !== $bot->userId());

        if ($existing) {
            $this->sendConversationMessage($bot, __('bot.reg_phone_used', [], $lang));

            return true;
        }

        return false;
    }

    protected function askSignature(Nutgram $bot)
    {
        $lang = $this->lang ?: BotLang::getLang($bot);

        $this->sendConversationMessage(
            $bot,
            __('bot.reg_signature_step', [], $lang),
            parse_mode: 'HTML',
            reply_markup: Menu::remove()
        );
        $this->next('handleSignature');
    }

    public function handleSignature(Nutgram $bot)
    {
        $lang = $this->lang ?: BotLang::getLang($bot);
        $message = $bot->message();

        if (! $message?->photo) {
            if ($this->isCancelled($bot)) {
                return;
            }
            $this->sendConversationMessage($bot, __('bot.reg_send_photo', [], $lang), parse_mode: 'HTML');

            return;
        }

        $photos = $message->photo;
        $photo = end($photos);
        $this->signature_file_id = $photo->file_id;

        // Clean up any leftover preview from a previous retry
        $this->cleanupTempSignature();

        $this->sendConversationMessage($bot, __('bot.reg_signature_processing', [], $lang), parse_mode: 'HTML');
        // Show «processing» before the slow download and cleaning.
        $this->deliverConversationReplies($bot);

        $result = $this->downloadAndCleanSignature($bot);
        $this->signatureAttempts++;

        if ($result === null) {
            // Download itself failed — nothing usable, ask for another photo.
            $this->sendConversationMessage($bot, __('bot.reg_signature_clean_failed', [], $lang), parse_mode: 'HTML');

            return; // stays on handleSignature — user can resend a photo
        }

        [$path, $wasCleaned] = $result;

        // Cleaning may be unavailable on this host (missing python/opencv) or the
        // photo may be unreadable. Give the user one retry, then fall back to the
        // original photo so registration is never a dead end.
        if (! $wasCleaned && $this->signatureAttempts < 2) {
            Storage::disk('local')->delete($path);
            $this->sendConversationMessage($bot, __('bot.reg_signature_clean_failed', [], $lang), parse_mode: 'HTML');

            return;
        }

        $this->signature_clean_path = $path;
        $this->showSignatureReview($bot);
    }

    protected function showSignatureReview(Nutgram $bot): void
    {
        $lang = $this->lang ?: BotLang::getLang($bot);
        $path = $this->signature_clean_path ?? $this->savedSignature;
        if ($path === null || ! Storage::disk('local')->exists($path)) {
            $this->cleanupTempSignature();
            $this->savedSignature = null;
            $this->askSignature($bot);

            return;
        }
        if ($this->title === null) {
            $this->askTitle($bot);

            return;
        }

        $this->reviewToken = bin2hex(random_bytes(8));
        $keyboard = InlineKeyboardMarkup::make()
            ->addRow(
                InlineKeyboardButton::make(__('bot.reg_confirm_btn', [], $lang), callback_data: 'reg:confirm:'.$this->reviewToken)
            )->addRow(
                InlineKeyboardButton::make(__('bot.reg_edit_name_btn', [], $lang), callback_data: 'reg:edit_name:'.$this->reviewToken),
                InlineKeyboardButton::make(__('bot.reg_retry_btn', [], $lang), callback_data: 'reg:retry:'.$this->reviewToken)
            )->addRow(
                InlineKeyboardButton::make(__('bot.reg_edit_title_btn', [], $lang), callback_data: 'reg:edit_title:'.$this->reviewToken)
            );

        $captionKey = match (true) {
            $this->signature_clean_path === null => 'bot.reg_data_review',
            str_ends_with($path, '_clean.png') => 'bot.reg_signature_cleaned_review',
            default => 'bot.reg_signature_raw_review',
        };
        $abs = Storage::disk('local')->path($path);
        $stream = fopen($abs, 'rb');
        // The photo is sent at once; earlier replies must not arrive after it.
        $this->deliverConversationReplies($bot);
        try {
            $bot->sendPhoto(
                InputFile::make($stream),
                caption: __($captionKey, [
                    'name' => e($this->full_name),
                    'phone' => e($this->phone),
                    'title' => e($this->title),
                ], $lang),
                parse_mode: 'HTML',
                reply_markup: $keyboard
            );
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
        $this->next('handleConfirm');
    }

    /**
     * Downloads the signature photo and tries to clean it.
     *
     * @return array{0:string,1:bool}|null [relativePath, wasCleaned], or null if
     *                                     the photo could not be downloaded/stored at all.
     */
    protected function downloadAndCleanSignature(Nutgram $bot): ?array
    {
        $rawRel = null;

        try {
            $cached = app(\App\Services\TelegramFileCache::class)->resolve($this->signature_file_id);

            $stamp = $bot->userId().'_'.time().'_'.bin2hex(random_bytes(3));
            $rawRel = "signatures/temp/{$stamp}_raw.jpg";
            $cleanRel = "signatures/temp/{$stamp}_clean.png";

            Storage::disk('local')->copy($cached, $rawRel);

            $cleaner = app(SignatureCleanerService::class);
            $rawAbs = Storage::disk('local')->path($rawRel);
            $cleanAbs = Storage::disk('local')->path($cleanRel);

            $ok = $cleaner->clean($rawAbs, $cleanAbs);

            if ($ok && Storage::disk('local')->exists($cleanRel)) {
                Storage::disk('local')->delete($rawRel);

                return [$cleanRel, true];
            }

            // Keep the raw photo as a usable fallback.
            Storage::disk('local')->delete($cleanRel);

            return [$rawRel, false];
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Signature processing failed', ['exception_type' => get_class($e)]);
            if ($rawRel && Storage::disk('local')->exists($rawRel)) {
                return [$rawRel, false];
            }

            return null;
        }
    }

    protected function cleanupTempSignature(): void
    {
        if ($this->signature_clean_path && Storage::disk('local')->exists($this->signature_clean_path)) {
            Storage::disk('local')->delete($this->signature_clean_path);
        }
        $this->signature_clean_path = null;
    }

    public function handleConfirm(Nutgram $bot)
    {
        $lang = $this->lang ?: BotLang::getLang($bot);

        if (! $bot->isCallbackQuery()) {
            if ($this->isCancelled($bot)) {
                return;
            }
            $this->sendConversationMessage($bot, __('bot.reg_confirm_hint', [], $lang), parse_mode: 'HTML');

            return;
        }

        $data = $bot->callbackQuery()->data ?? '';
        $suffix = $this->reviewToken === null ? '' : ':'.$this->reviewToken;
        if (! in_array($data, ['reg:confirm'.$suffix, 'reg:retry'.$suffix, 'reg:edit_name'.$suffix, 'reg:edit_title'.$suffix], true)) {
            $this->acknowledgeCallback($bot, text: __('bot.reg_review_expired', [], $lang));

            return;
        }
        $this->acknowledgeCallback($bot);

        if ($data === 'reg:edit_name'.$suffix) {
            $this->askCorrectedName($bot);

            return;
        }

        if ($data === 'reg:retry'.$suffix) {
            $this->cleanupTempSignature();
            $this->sendConversationMessage($bot, __('bot.reg_retry_photo', [], $lang));
            $this->next('handleSignature');

            return;
        }

        $user = User::where('telegram_id', $bot->userId())->first();

        $statuses = $this->fromRejection ? ['rejected'] : ['new', 'pending'];
        if (! $user || ! $user->is_active || $user->registration_token !== $this->registrationToken
            || ! in_array($user->account_status, $statuses, true)) {
            $this->cleanupTempSignature();
            $this->sendConversationMessage($bot, __('bot.reg_error_start', [], $lang));
            $this->end();

            return;
        }
        if ($data === 'reg:edit_title'.$suffix || $this->title === null) {
            $this->askTitle($bot);

            return;
        }
        if ($this->isPhoneTaken($bot)) {
            return;
        }

        $disk = Storage::disk('local');
        $signature = $this->signature_clean_path ?? $this->savedSignature;
        if ($signature === null || ! $disk->exists($signature)) {
            $this->savedSignature = null;
            $this->sendConversationMessage($bot, __('bot.reg_retry_photo', [], $lang));
            $this->next('handleSignature');

            return;
        }

        $token = bin2hex(random_bytes(8));
        $newSignature = null;
        if ($this->signature_clean_path !== null) {
            $ext = pathinfo($this->signature_clean_path, PATHINFO_EXTENSION) ?: 'png';
            $newSignature = "signatures/user_{$user->id}_{$token}.{$ext}";
            try {
                if (! $disk->move($this->signature_clean_path, $newSignature) || ! $disk->exists($newSignature)) {
                    throw new \RuntimeException('Signature could not be stored.');
                }
                $this->signature_clean_path = null;
                $signature = $newSignature;
            } catch (\Throwable $error) {
                \Illuminate\Support\Facades\Log::warning('Signature move failed', ['user_id' => $user->id, 'exception_type' => $error::class]);
                $this->sendConversationMessage($bot, __('bot.reg_retry_photo', [], $lang));
                $this->next('handleSignature');

                return;
            }
        }

        try {
            $user = \Illuminate\Support\Facades\DB::transaction(function () use ($user, $signature, $token, $statuses, $disk) {
                $user = User::lockForUpdate()->findOrFail($user->id);
                abort_unless($user->is_active && $user->registration_token === $this->registrationToken
                    && in_array($user->account_status, $statuses, true), 403);
                if (app(\App\Services\PhoneIdentity::class)->matches($this->phone, $user->id)->isNotEmpty()) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['phone' => 'Phone already registered.']);
                }
                $oldSignature = $user->signature_path;
                $user->forceFill([
                    'full_name' => $this->full_name,
                    'title' => $this->title,
                    'signature_path' => $signature,
                    'account_status' => 'pending',
                    'phone' => $this->phone,
                    'registration_token' => $token,
                    'registration_rejection_reason' => null,
                ])->save();
                if ($oldSignature && $oldSignature !== $signature) {
                    \Illuminate\Support\Facades\DB::afterCommit(fn () => $disk->delete($oldSignature));
                }

                return $user;
            });
        } catch (\Throwable $e) {
            if ($newSignature !== null) {
                $disk->delete($newSignature);
            }
            \Illuminate\Support\Facades\Log::warning('Registration could not be saved', ['user_id' => $user->id, 'exception_type' => $e::class]);
            $this->sendConversationMessage($bot, __('bot.reg_save_failed', [], $lang));
            $this->end();

            return;
        }

        $this->end();
        try {
            $this->sendConversationMessage($bot, __('bot.reg_submitted', [], $lang), parse_mode: 'HTML');
        } finally {
            $this->notifyAdmins($bot, $user);
        }
    }

    protected function notifyAdmins(Nutgram $bot, User $user): void
    {
        $admins = User::whereHas('roleRelation', function ($q) {
            $q->whereIn('name', Role::ADMINISTRATIVE);
        })
            ->where('is_active', true)
            ->where('account_status', 'approved')
            ->whereNotNull('telegram_id')
            ->with('roleRelation:id,name')
            ->get();

        $administration = app(UserAdministration::class);
        foreach ($admins as $admin) {
            $lang = $admin->lang ?? 'ru';
            $message = implode('', app(\App\Services\TelegramNotificationMessage::class)->translatedPages('bot.reg_admin_notify', [
                'name' => $user->full_name,
                'title' => $user->title ?? '—',
                'phone' => $user->phone ?? __('bot.reg_phone_not_set', [], $lang),
                'username' => $user->username,
                'id' => $user->id,
            ], $lang));
            $keyboard = InlineKeyboardMarkup::make()->addRow(
                InlineKeyboardButton::make(__('bot.reg_configure_btn', [], $lang), callback_data: "reg_approve:{$user->id}"),
                InlineKeyboardButton::make(__('bot.reg_reject_btn', [], $lang), callback_data: 'reg_reject:'.$user->id.':'.($user->registration_token ?? 'legacy'))
            );
            if ($administration->canRename($admin, $user)) {
                $keyboard->addRow(InlineKeyboardButton::make(__('bot.reg_edit_name_btn', [], $lang), callback_data: "user_rename:{$user->id}"));
            }
            $stream = null;
            try {
                if ($user->signature_path) {
                    $signaturePath = Storage::disk('local')->path($user->signature_path);
                    $stream = fopen($signaturePath, 'r');
                    $bot->sendPhoto(
                        \SergiX44\Nutgram\Telegram\Types\Internal\InputFile::make($stream),
                        chat_id: $admin->telegram_id,
                        caption: $message,
                        parse_mode: 'HTML',
                        reply_markup: $keyboard
                    );
                } else {
                    // Direct on purpose: another admin's chat. Its failure (e.g. the
                    // bot is blocked) is caught and logged here per admin; a deferred
                    // reply would raise it after the dialog and drop the user's reply.
                    $bot->sendMessage(
                        $message,
                        chat_id: $admin->telegram_id,
                        parse_mode: 'HTML',
                        reply_markup: $keyboard
                    );
                }
            } catch (\Exception $e) {
                \Illuminate\Support\Facades\Log::warning('telegram.registration_notification_failed', ['admin_id' => $admin->id, 'exception_type' => $e::class, 'error_code' => $e->getCode()]);
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }
        }
    }

    protected function closing(Nutgram $bot): void
    {
        try {
            $this->cleanupTempSignature();
        } catch (\Throwable $error) {
            \Illuminate\Support\Facades\Log::warning('Registration temporary signature cleanup failed', ['exception_type' => $error::class]);
        }
    }
}
