<?php

namespace App\Telegram\Conversations;

use App\Concerns\RequestItemSteps;
use App\Concerns\ResilientCallbackAcknowledgements;
use App\Concerns\ScopedCreationCallbacks;
use App\Helpers\BotLang;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;
use SergiX44\Nutgram\Conversations\Conversation;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

class CreateSupplyRequest extends Conversation
{
    use RequestItemSteps;
    use ResilientCallbackAcknowledgements;
    use ScopedCreationCallbacks {
        __invoke as private invokeScopedCreation;
    }

    public ?int $projectId = null;

    public ?string $currentItemName = null;

    public ?string $currentItemDesc = null;

    public ?float $currentItemQty = null;

    public array $items = [];

    public ?string $deadlineDate = null;

    public array $attachmentFileIds = [];

    public ?string $submissionKey = null;

    public function __invoke(Nutgram $bot, ...$parameters): mixed
    {
        $callback = $bot->isCallbackQuery() ? $bot->callbackQuery() : null;
        $originalData = $callback?->data;
        // Previously saved supply dialogs used raw callbacks. Migrate only
        // those preexisting states; newly issued prompts always require scope.
        if ($callback !== null && $this->creationCallbackToken === null && $this->step !== 'start'
            && ! str_starts_with($originalData ?? '', 'cr:')) {
            $this->creationCallbackToken = bin2hex(random_bytes(12));
            $callback->data = 'cr:'.$this->creationCallbackToken.':'.$originalData;
        }
        try {
            return $this->invokeScopedCreation($bot, ...$parameters);
        } finally {
            if ($callback !== null) {
                $callback->data = $originalData;
            }
        }
    }

    protected function submissionKeyFor(Nutgram $bot): string
    {
        return $this->submissionKey ??= Uuid::uuid5(Uuid::NAMESPACE_URL,
            'teg:supply:'.$bot->userId().':'.$bot->chatId().':'.($bot->callbackQuery()?->message->message_id ?? 0))->toString();
    }

    // Позиции и срок — App\Concerns\RequestItemSteps (общие с CreateApprovalRequest).
    protected function itemStepTexts(): array
    {
        return [
            'items_first' => 'bot.sup_first_item', 'items_more' => 'bot.sup_more_items',
            'excel_prompt' => 'bot.sup_excel_prompt', 'item_desc_prompt' => 'bot.sup_item_desc_prompt',
            'deadline_prompt' => 'bot.sup_deadline_prompt',
            'import_without_price' => true, 'import_operation' => 'supply.excel',
        ];
    }

    protected function afterItems(Nutgram $bot): void
    {
        $this->askDeadline($bot);
    }

    protected function afterDeadline(Nutgram $bot): void
    {
        $this->showSummary($bot);
    }

    private function attachmentCacheKey(Nutgram $bot): string
    {
        $this->submissionKey ??= (string) Str::uuid();

        return 'supply-attachments:'.$bot->userId().':'.$this->submissionKey;
    }

    // ── Старт ────────────────────────────────────────────────────────────────

    public function start(Nutgram $bot)
    {
        $this->submissionKey ??= (string) Str::uuid();
        $user = User::where('telegram_id', $bot->userId())->first();
        if (! $user) {
            $this->end();

            return;
        }

        $this->askProjectChoice($bot, $user, 'bot.sup_title');
    }

    public function handleProject(Nutgram $bot)
    {
        $lang = BotLang::getLang($bot);

        if (! $bot->isCallbackQuery()) {
            $this->sendConversationMessage($bot, __('bot.select_project_list', [], $lang));

            return;
        }
        $projectId = $this->acceptProjectChoice($bot, $lang);
        if ($projectId === null) {
            return;
        }

        $this->projectId = $projectId;
        $this->askNextItem($bot);
    }

    // ── Добавление позиций ───────────────────────────────────────────────────

    public function handleItemDesc(Nutgram $bot)
    {
        $lang = BotLang::getLang($bot);

        if ($this->isCancelled($bot)) {
            return;
        }
        $text = trim($bot->message()->text ?? '');
        $this->currentItemDesc = $text === '-' ? null : $text;

        $this->sendConversationMessage($bot, __('bot.sup_qty_prompt', [], $lang), reply_markup: $this->cancelButton($bot));
        $this->next('handleItemQty');
    }

    protected function addItem(Nutgram $bot, string $lang): void
    {
        $this->items[] = [
            'name' => $this->currentItemName,
            'description' => $this->currentItemDesc,
            'quantity' => $this->currentItemQty,
        ];

        $this->sendConversationMessage($bot,
            __('bot.sup_item_added', ['name' => htmlspecialchars($this->currentItemName), 'qty' => $this->currentItemQty], $lang),
            parse_mode: 'HTML'
        );
    }

    protected function showSummary(Nutgram $bot)
    {
        $lang = BotLang::getLang($bot);
        $project = Project::find($this->projectId);

        $summary = __('bot.sup_summary_header', [], $lang)."\n\n";
        $summary .= __('bot.notify_project', ['name' => htmlspecialchars($project->name)], $lang)."\n";
        $summary .= __('bot.notify_deadline', ['date' => \Carbon\Carbon::parse($this->deadlineDate)->format('d.m.Y')], $lang)."\n\n";
        $summary .= __('bot.app_summary_items', ['count' => count($this->items)], $lang)."\n";

        foreach ($this->items as $i => $item) {
            $summary .= ($i + 1).'. <b>'.htmlspecialchars($item['name'])."</b> × {$item['quantity']}";
            if (! empty($item['description'])) {
                $summary .= "\n   💬 ".htmlspecialchars($item['description']);
            }
            $summary .= "\n";
        }

        $keyboard = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make(__('bot.sup_attach_btn', [], $lang), callback_data: 'supply:attach'))
            ->addRow(
                InlineKeyboardButton::make(__('bot.app_confirm_btn', [], $lang), callback_data: 'confirm:yes'),
                InlineKeyboardButton::make(__('bot.app_cancel_btn', [], $lang), callback_data: 'global:cancel')
            );

        $this->submissionKey ??= (string) Str::uuid();
        $pages = app(\App\Services\TelegramHtmlMessage::class)->pages($summary);
        foreach ($pages as $index => $page) {
            $this->sendConversationMessage($bot, $page, parse_mode: 'HTML', reply_markup: $index === array_key_last($pages) ? $keyboard : null);
        }
        $this->next('handleSummaryAction');
    }

    public function handleSummaryAction(Nutgram $bot)
    {
        $lang = BotLang::getLang($bot);

        if (! $bot->isCallbackQuery()) {
            if ($this->isCancelled($bot)) {
                return;
            }
            $this->sendConversationMessage($bot, __('bot.press_any_button', [], $lang));

            return;
        }
        $data = $bot->callbackQuery()->data;
        if ($data === 'global:cancel') {
            return;
        }

        $this->acknowledgeCallback($bot);

        if ($data === 'supply:attach') {
            $this->askAttachments($bot);

            return;
        }

        if ($data === 'confirm:yes') {
            // A double-tap or retried webhook must not create the request twice.
            if (! $this->claimCallbackOnce($bot, 'sup_confirm')) {
                return;
            }
            try {
                $bot->editMessageReplyMarkup(reply_markup: null);
            } catch (\Exception $error) {
                app(\App\Services\TelegramOperationErrors::class)->reportBestEffort($error, 'supply.create.clear-keyboard');
            }
            $this->saveRequest($bot);
        }
    }

    protected function askAttachments(Nutgram $bot)
    {
        $lang = BotLang::getLang($bot);

        // Sync from cache (source of truth for concurrent media group messages)
        $cacheKey = $this->attachmentCacheKey($bot);
        $this->attachmentFileIds = Cache::get($cacheKey, $this->attachmentFileIds);
        $count = count($this->attachmentFileIds);

        $keyboard = InlineKeyboardMarkup::make();
        if ($count > 0) {
            $keyboard->addRow(InlineKeyboardButton::make(
                __('bot.sup_attach_done_btn', ['count' => $count], $lang),
                callback_data: 'attach:done'
            ));
        }
        $keyboard->addRow(InlineKeyboardButton::make(__('bot.sup_skip_btn', [], $lang), callback_data: 'attach:done'));
        $this->withCancelButton($keyboard, $bot);

        $msg = $count === 0
            ? __('bot.sup_attach_first', [], $lang)
            : __('bot.sup_attach_more', ['count' => $count], $lang);

        $this->sendConversationMessage($bot, $msg, parse_mode: 'HTML', reply_markup: $keyboard);
        $this->next('handleAttachment');
    }

    public function handleAttachment(Nutgram $bot)
    {
        $lang = BotLang::getLang($bot);

        if ($bot->isCallbackQuery()) {
            $data = $bot->callbackQuery()->data;
            if ($data === 'attach:done') {
                $this->acknowledgeCallback($bot);
                // Sync from cache before proceeding (source of truth)
                $this->attachmentFileIds = Cache::get($this->attachmentCacheKey($bot), $this->attachmentFileIds);
                $this->showSummary($bot);
            }

            return;
        }

        if ($this->isCancelled($bot)) {
            return;
        }

        $files = app(\App\Services\TelegramRequestAttachments::class);
        $file = $files->fromMessage($bot->message());

        if ($file) {
            $attachments = $files->append($this->attachmentCacheKey($bot), $this->attachmentFileIds, $file);
            if ($attachments === null) {
                $this->sendConversationMessage($bot, __('bot.attachment_limits', [], $lang));

                return;
            }
            $this->attachmentFileIds = $attachments;
            $this->askAttachments($bot);
        } else {
            $this->sendConversationMessage($bot, __('bot.app_send_file_photo', [], $lang));
        }
    }

    public function handleConfirm(Nutgram $bot)
    {
        $this->handleSummaryAction($bot);
    }

    protected function saveRequest(Nutgram $bot)
    {
        $lang = BotLang::getLang($bot);
        $applicant = User::where('telegram_id', $bot->userId())->first();
        if (! $applicant) {
            $this->sendConversationMessage($bot, __('bot.app_user_not_found', [], $lang));
            $this->end();

            return;
        }
        if (! app(\App\Services\ApprovalRequestCreation::class)->canUseProject($applicant, (int) $this->projectId)) {
            $this->releaseCallbackClaim($bot, 'sup_confirm');
            $this->sendConversationMessage($bot, __('bot.no_projects_access', [], $lang));
            $this->end();

            return;
        }

        $firstName = $this->items[0]['name'] ?? 'Supply Request';

        try {
            $request = app(\App\Services\ApprovalRequestCreation::class)->create($applicant, [
                'type' => 'supply', 'project_id' => $this->projectId, 'deadline_date' => $this->deadlineDate ? substr($this->deadlineDate, 0, 10) : null,
                'items' => $this->items,
            ], array_map(fn ($a) => ['file_type' => $a['file_type'], 'telegram_file_id' => $a['file_id'], 'original_name' => $a['original_name'] ?? null, 'file_size' => $a['file_size'] ?? null], $this->attachmentFileIds), submissionKey: $this->submissionKeyFor($bot));
        } catch (\Throwable $e) {
            $this->releaseCallbackClaim($bot, 'sup_confirm');
            $this->sendConversationMessage($bot, app(\App\Services\TelegramOperationErrors::class)->message($e, 'bot.app_save_failed', $lang, 'supply.create'));

            return;
        }

        $attachCount = count($this->attachmentFileIds);
        $attachLine = $attachCount > 0 ? __('bot.sup_attach_line', ['count' => $attachCount], $lang) : '';

        $this->sendConversationMessage($bot,
            __('bot.sup_created', [
                'id' => $request->id,
                'items' => count($this->items),
                'attach_line' => $attachLine,
            ], $lang),
            parse_mode: 'HTML',
            reply_markup: \App\Telegram\Menu::main($applicant)
        );

        $this->end();
    }

    // ── Уведомление директора снабжения ──────────────────────────────────────

}
