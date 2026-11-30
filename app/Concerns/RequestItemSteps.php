<?php

namespace App\Concerns;

use App\Helpers\BotLang;
use App\Models\Project;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * Steps shared by the expense and supply creation dialogs: the item list
 * (name, Excel import) and the deadline. The host dialog supplies its texts,
 * what comes after the list and after the deadline, and its own description,
 * price and quantity steps (they differ: supply items have no price).
 */
trait RequestItemSteps
{
    /**
     * @return array{items_first: string, items_more: string, excel_prompt: string, item_desc_prompt: string,
     *               deadline_prompt: string, import_without_price: bool, import_operation: string}
     */
    abstract protected function itemStepTexts(): array;

    abstract protected function afterItems(Nutgram $bot): void;

    abstract protected function afterDeadline(Nutgram $bot): void;

    /** Append the item collected so far (currentItem* properties) and confirm it to the user. */
    abstract protected function addItem(Nutgram $bot, string $lang): void;

    public function handleItemQty(Nutgram $bot)
    {
        $lang = BotLang::getLang($bot);

        if ($this->isCancelled($bot)) {
            return;
        }
        $value = $this->validatePositiveNumber($bot, $bot->message()?->text, __('bot.field_qty', [], $lang));
        if ($value === null) {
            return;
        }

        if ($value > 100000000 || round((float) $value, 3) !== (float) $value) {
            $this->sendConversationMessage($bot, __('bot.invalid_number_value', ['value' => $value], $lang));

            return;
        }
        $this->currentItemQty = $value;
        $this->addItem($bot, $lang);

        $this->currentItemName = $this->currentItemDesc = null;
        $this->currentItemQty = null;

        $this->askNextItem($bot);
    }

    /** First step: the projects the user may use (ApprovalRequestCreation::projects) as proj:{id} buttons. */
    protected function askProjectChoice(Nutgram $bot, \App\Models\User $user, string $titleKey): void
    {
        $lang = $user->lang ?? 'ru';
        $projects = app(\App\Services\ApprovalRequestCreation::class)->projects($user);
        if ($projects->isEmpty()) {
            $this->sendConversationMessage($bot, __('bot.no_projects_access', [], $lang));
            $this->end();

            return;
        }

        $keyboard = InlineKeyboardMarkup::make();
        foreach ($projects as $project) {
            $keyboard->addRow(InlineKeyboardButton::make($project->name, callback_data: "proj:{$project->id}"));
        }
        $this->withCancelButton($keyboard, $bot);

        $this->sendConversationMessage($bot, __($titleKey, [], $lang), parse_mode: 'HTML', reply_markup: $keyboard);
        $this->next('handleProject');
    }

    /**
     * The project from a tapped proj:{id} button of askProjectChoice(), after
     * re-checking access; null for other buttons or a project no longer allowed.
     */
    protected function acceptProjectChoice(Nutgram $bot, string $lang): ?int
    {
        $data = $bot->callbackQuery()->data;
        if ($data === 'global:cancel' || ! str_starts_with($data, 'proj:')) {
            return null;
        }

        $user = \App\Models\User::where('telegram_id', $bot->userId())->first();
        $projectId = (int) explode(':', $data)[1];
        if (! $user || ! app(\App\Services\ApprovalRequestCreation::class)->canUseProject($user, $projectId)) {
            $this->acknowledgeCallback($bot, text: __('bot.no_projects_access', [], $lang), show_alert: true);

            return null;
        }

        $this->acknowledgeCallback($bot);

        return $projectId;
    }

    protected function askNextItem(Nutgram $bot)
    {
        $lang = BotLang::getLang($bot);
        $texts = $this->itemStepTexts();
        $count = count($this->items);
        $itemNum = $count + 1;

        $msg = $count === 0
            ? __($texts['items_first'], ['project' => Project::find($this->projectId)?->name, 'num' => $itemNum], $lang)
            : __($texts['items_more'], ['count' => $count, 'num' => $itemNum], $lang);

        $keyboard = InlineKeyboardMarkup::make();
        if ($count > 0) {
            $keyboard->addRow(InlineKeyboardButton::make(
                __('bot.app_items_done_btn', ['count' => $count], $lang),
                callback_data: 'item:done'
            ));
        } else {
            $keyboard->addRow(InlineKeyboardButton::make(
                __('bot.app_excel_btn', [], $lang),
                callback_data: 'item:excel'
            ));
        }
        $this->withCancelButton($keyboard, $bot);

        $this->sendConversationMessage($bot, $msg, parse_mode: 'HTML', reply_markup: $keyboard);
        $this->next('handleItemName');
    }

    public function handleItemName(Nutgram $bot)
    {
        $lang = BotLang::getLang($bot);

        if ($bot->isCallbackQuery()) {
            $data = $bot->callbackQuery()->data;
            if ($data === 'item:done' && count($this->items) > 0) {
                $this->acknowledgeCallback($bot);
                $this->afterItems($bot);

                return;
            }
            if ($data === 'item:excel') {
                $this->acknowledgeCallback($bot);
                $this->sendConversationMessage(
                    $bot,
                    __($this->itemStepTexts()['excel_prompt'], [], $lang),
                    parse_mode: 'HTML',
                    reply_markup: $this->cancelButton($bot)
                );
                $this->next('handleExcelUpload');
            }

            return;
        }

        if ($this->isCancelled($bot)) {
            return;
        }
        $validated = $this->validateText($bot, $bot->message()?->text, __('bot.field_item_name', [], $lang), 255);
        if ($validated === null) {
            return;
        }

        $this->currentItemName = $validated;
        $this->sendConversationMessage(
            $bot,
            __($this->itemStepTexts()['item_desc_prompt'], ['name' => htmlspecialchars($this->currentItemName)], $lang),
            parse_mode: 'HTML',
            reply_markup: $this->cancelButton($bot)
        );
        $this->next('handleItemDesc');
    }

    public function handleExcelUpload(Nutgram $bot)
    {
        $lang = BotLang::getLang($bot);

        if ($this->isCancelled($bot)) {
            return;
        }

        $doc = $bot->message()?->document;
        if (! $doc) {
            $this->sendConversationMessage($bot, __('bot.app_send_as_doc', [], $lang));

            return;
        }

        $texts = $this->itemStepTexts();
        $tempPath = null;
        $stage = 'download';
        try {
            $tempPath = app(\App\Services\TelegramFileCache::class)->temporaryCopy($doc->file_id);
            $stage = 'parse';
            $imported = app(\App\Services\RequestItemsTable::class)->parse($tempPath, $doc->file_name, $texts['import_without_price'], 100 - count($this->items), $lang);
            $this->items = array_merge($this->items, $imported);

            $stage = 'reply';
            $this->sendConversationMessage(
                $bot,
                __('bot.app_excel_success', ['count' => count($this->items)], $lang),
                parse_mode: 'HTML'
            );
            $this->afterItems($bot);
        } catch (\Illuminate\Validation\ValidationException $error) {
            $this->sendConversationMessage($bot, implode("\n", \Illuminate\Support\Arr::flatten($error->errors())));
            $this->askNextItem($bot);
        } catch (\Throwable $e) {
            app(\App\Services\TelegramOperationErrors::class)->reportImport($e, $texts['import_operation'], $stage);
            $this->sendConversationMessage($bot, __('bot.app_excel_error', [], $lang));
            $this->askNextItem($bot);
        } finally {
            if ($tempPath && is_file($tempPath)) {
                unlink($tempPath);
            }
        }
    }

    protected function askDeadline(Nutgram $bot)
    {
        $lang = BotLang::getLang($bot);

        $keyboard = InlineKeyboardMarkup::make()
            ->addRow(
                InlineKeyboardButton::make(__('bot.app_deadline_today', [], $lang), callback_data: 'dl_today'),
                InlineKeyboardButton::make(__('bot.app_deadline_tomorrow', [], $lang), callback_data: 'dl_tomorrow')
            )
            ->addRow(
                InlineKeyboardButton::make(__('bot.app_deadline_15d', [], $lang), callback_data: 'dl_15d'),
                InlineKeyboardButton::make(__('bot.app_deadline_1m', [], $lang), callback_data: 'dl_1m')
            );
        $this->withCancelButton($keyboard, $bot);

        $this->sendConversationMessage(
            $bot,
            __($this->itemStepTexts()['deadline_prompt'], [], $lang),
            parse_mode: 'HTML',
            reply_markup: $keyboard
        );
        $this->next('handleDeadline');
    }

    public function handleDeadline(Nutgram $bot)
    {
        $lang = BotLang::getLang($bot);

        if ($bot->isCallbackQuery()) {
            $date = match ($bot->callbackQuery()->data) {
                'dl_today' => \Carbon\Carbon::today(),
                'dl_tomorrow' => \Carbon\Carbon::tomorrow(),
                'dl_15d' => \Carbon\Carbon::today()->addDays(15),
                'dl_1m' => \Carbon\Carbon::today()->addMonth(),
                default => null,
            };
            if ($date === null) {
                return;
            }

            $this->acknowledgeCallback($bot);
            $this->deadlineDate = $date->format('Y-m-d H:i:s');
            $this->sendConversationMessage(
                $bot,
                __('bot.app_deadline_set', ['date' => $date->format('d.m.Y')], $lang),
                parse_mode: 'HTML'
            );
            $this->afterDeadline($bot);

            return;
        }

        if ($this->isCancelled($bot)) {
            return;
        }
        $date = $this->parseFutureDate($bot, trim($bot->message()->text ?? ''));
        if ($date === null) {
            return;
        }
        $this->deadlineDate = $date->format('Y-m-d H:i:s');

        $this->afterDeadline($bot);
    }
}
