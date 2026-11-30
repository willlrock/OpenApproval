<?php

namespace App\Telegram\Conversations;

use App\Concerns\ApproverChainSteps;
use App\Concerns\PaymentScheduleSteps;
use App\Concerns\RequestItemSteps;
use App\Concerns\ResilientCallbackAcknowledgements;
use App\Concerns\ScopedCreationCallbacks;
use App\Helpers\BotLang;
use App\Models\Project;
use App\Models\Supplier;
use App\Models\User;
use App\Services\PdfImport\PaymentRequestPdfImportService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;
use SergiX44\Nutgram\Conversations\Conversation;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

class CreateApprovalRequest extends Conversation
{
    use ApproverChainSteps;
    use PaymentScheduleSteps;
    use RequestItemSteps;
    use ResilientCallbackAcknowledgements;
    use ScopedCreationCallbacks;

    // Общие поля заявки
    public ?int $projectId = null;

    public ?string $currency = null;

    public ?string $transaction_type = null;

    public ?string $supplier_name = null;

    public ?string $supplier_inn = null;

    public ?int $supplier_id = null;

    public ?string $deadlineDate = null;

    public array $attachmentFileIds = [];

    public ?int $editRequestId = null;

    public int $editRevision = 1;

    public bool $preserveImportedAttachments = false;

    // Текущий добавляемый товар
    public ?string $currentItemName = null;

    public ?string $currentItemDesc = null;

    public ?float $currentItemPrice = null;

    public ?float $currentItemQty = null;

    // Список добавленных товаров: [['name','description','price_per_unit','quantity','total_price']]
    public array $items = [];

    public ?string $submissionKey = null;

    // ── Старт ────────────────────────────────────────────────────────────────

    public function start(Nutgram $bot, ?string $mode = null)
    {
        $this->submissionKey ??= (string) Str::uuid();
        if ($mode === 'pdf') {
            $this->askPdfUpload($bot);

            return;
        }

        if ($this->editRequestId) {
            $this->askProject($bot);

            return;
        }

        $this->askProject($bot);
    }

    protected function askPdfUpload(Nutgram $bot)
    {
        $lang = BotLang::getLang($bot);

        $this->sendConversationMessage(
            $bot,
            __('bot.app_pdf_prompt', [], $lang),
            parse_mode: 'HTML',
            reply_markup: $this->cancelButton($bot)
        );
        $this->next('handlePdfUpload');
    }

    public function handlePdfUpload(Nutgram $bot)
    {
        $lang = BotLang::getLang($bot);

        if ($this->isCancelled($bot)) {
            return;
        }

        $doc = $bot->message()?->document;
        $mime = $doc->mime_type ?? '';
        $fileName = $doc->file_name ?? '';

        if (! $doc || (! str_contains($mime, 'pdf') && ! str_ends_with(mb_strtolower($fileName), '.pdf'))) {
            $this->sendConversationMessage($bot, __('bot.app_pdf_only', [], $lang), parse_mode: 'HTML');

            return;
        }

        $user = User::where('telegram_id', $bot->userId())->first();
        if (! $user) {
            $this->end();

            return;
        }

        $projects = app(\App\Services\ApprovalRequestCreation::class)->projects($user);
        if ($projects->isEmpty()) {
            $this->sendConversationMessage($bot, __('bot.no_projects_access', [], $lang));
            $this->end();

            return;
        }

        $this->sendConversationMessage($bot, __('bot.app_pdf_reading', [], $lang), parse_mode: 'HTML');
        $tempPath = null;

        try {
            $tempPath = $this->downloadTelegramDocument($bot, $doc);
            $analysis = app(PaymentRequestPdfImportService::class)->analyze($tempPath, $projects);

            $importIssue = $this->applyPdfAnalysis($analysis, $doc->file_id);
            if ($importIssue !== null) {
                $this->sendConversationMessage($bot, __($importIssue, [], $lang), parse_mode: 'HTML');
                $this->askProject($bot);

                return;
            }

            foreach ($this->attachmentFileIds as &$attachment) {
                if ($attachment['file_id'] === $doc->file_id) {
                    $attachment['original_name'] = mb_substr($doc->file_name ?? '', 0, 255) ?: null;
                    $attachment['file_size'] = $doc->file_size ?? null;
                }
            }
            unset($attachment);
            $this->sendConversationMessage($bot, $this->pdfImportPreviewMessage($analysis, $lang), parse_mode: 'HTML');
            $this->sendApproversKeyboard($bot);
        } catch (\Throwable $e) {
            Log::warning('PDF import failed', ['user_id' => $user->id, 'exception_type' => get_class($e)]);
            $this->sendConversationMessage($bot, __('bot.app_pdf_parse_failed', [], $lang), parse_mode: 'HTML');
            $this->askProject($bot);
        } finally {
            if ($tempPath && is_file($tempPath)) {
                @unlink($tempPath);
            }
        }
    }

    protected function downloadTelegramDocument(Nutgram $bot, object $doc): string
    {
        return app(\App\Services\TelegramFileCache::class)->temporaryCopy($doc->file_id);
    }

    protected function applyPdfAnalysis(array $analysis, string $telegramFileId): ?string
    {
        /** @var \App\Services\PdfImport\ParsedPaymentRequest $parsed */
        $parsed = $analysis['parsed'];
        $match = $analysis['match'];
        $project = $match['project'] ?? null;
        $supplierParty = $match['supplier_party'] ?? null;
        $amount = $parsed->suggestedPaymentAmount ?? $parsed->totalAmount;

        if (! $project) {
            return 'bot.app_pdf_project_not_found';
        }
        if (! $supplierParty) {
            return 'bot.app_pdf_supplier_not_found';
        }
        if (! $amount) {
            return 'bot.app_pdf_amount_not_found';
        }

        try {
            $supplier = $this->resolvePdfSupplier($supplierParty);
        } catch (\Illuminate\Validation\ValidationException) {
            return 'bot.supplier_identity_conflict';
        }
        $this->projectId = $project->id;
        $this->currency = $parsed->currency ?: 'UZS';
        $this->transaction_type = 'bank';
        $this->supplier_name = $supplier->name;
        $this->supplier_inn = $supplier->inn;
        $this->supplier_id = $supplier->id;
        $this->deadlineDate = null;
        $this->isPrepayment = false;
        $this->tranches = [];
        $this->items = [[
            'name' => $this->pdfItemName($parsed),
            'description' => $this->pdfItemDescription($parsed, $supplierParty),
            'price_per_unit' => $amount,
            'quantity' => 1,
            'total_price' => $amount,
        ]];
        $this->attachmentFileIds = [[
            'file_id' => $telegramFileId,
            'file_type' => 'pdf',
        ]];
        $this->preserveImportedAttachments = true;

        return null;
    }

    protected function resolvePdfSupplier(array $supplierParty): Supplier
    {
        $inn = isset($supplierParty['inn']) ? preg_replace('/\D+/', '', $supplierParty['inn']) : null;
        $name = trim((string) ($supplierParty['name'] ?? ''));
        $name = $name !== '' ? mb_substr($name, 0, 255) : 'Supplier from PDF';

        $supplier = app(\App\Services\SupplierDirectory::class)->findForProposal(['name' => $name, 'inn' => $inn]);

        // Extraction proposes values only. Selecting a matched directory entry
        // must never silently change its tax data; an unmatched party remains
        // an unsaved proposal until the ordinary request is confirmed.
        return $supplier ?? new Supplier([
            'name' => $name,
            'inn' => $inn,
            'is_active' => true,
        ]);
    }

    protected function pdfItemName(\App\Services\PdfImport\ParsedPaymentRequest $parsed): string
    {
        $type = $parsed->documentType ?: 'PDF';
        $number = $parsed->documentNumber ? " №{$parsed->documentNumber}" : '';

        return mb_substr("Оплата по {$type}{$number}", 0, 255);
    }

    protected function pdfItemDescription(\App\Services\PdfImport\ParsedPaymentRequest $parsed, array $supplierParty): string
    {
        $parts = [];

        if ($parsed->documentDate) {
            $parts[] = "Дата документа: {$parsed->documentDate}";
        }
        if (! empty($supplierParty['name'])) {
            $parts[] = "Поставщик: {$supplierParty['name']}";
        }
        if (! empty($supplierParty['inn'])) {
            $parts[] = "ИНН поставщика: {$supplierParty['inn']}";
        }
        if ($parsed->totalAmount) {
            $parts[] = 'Сумма документа: '.$this->formatPdfMoney($parsed->totalAmount, $parsed->currency);
        }
        if ($parsed->prepaymentPercent) {
            $parts[] = "Найдена предоплата: {$parsed->prepaymentPercent}%";
        }

        return implode("\n", $parts);
    }

    protected function pdfImportPreviewMessage(array $analysis, string $lang): string
    {
        /** @var \App\Services\PdfImport\ParsedPaymentRequest $parsed */
        $parsed = $analysis['parsed'];
        $match = $analysis['match'];
        $project = $match['project'];
        $supplier = $match['supplier_party'];
        $amount = $parsed->suggestedPaymentAmount ?? $parsed->totalAmount;

        $message = __('bot.app_pdf_ready_header', [], $lang)."\n\n";
        $message .= __('bot.notify_project', ['name' => htmlspecialchars($project->name)], $lang)."\n";
        $message .= __('bot.notify_supplier', ['name' => htmlspecialchars($supplier['name'] ?? 'N/A')], $lang)."\n";
        if (! empty($supplier['inn'])) {
            $message .= __('bot.app_pdf_inn', ['inn' => htmlspecialchars($supplier['inn'])], $lang)."\n";
        }
        if ($parsed->documentNumber) {
            $message .= __('bot.app_pdf_document', ['document' => htmlspecialchars(($parsed->documentType ?: 'PDF').' №'.$parsed->documentNumber)], $lang)."\n";
        }
        if ($parsed->documentDate) {
            $message .= __('bot.app_pdf_date', ['date' => htmlspecialchars($parsed->documentDate)], $lang)."\n";
        }
        if ($parsed->totalAmount) {
            $message .= __('bot.app_pdf_total', ['amount' => $this->formatPdfMoney($parsed->totalAmount, $parsed->currency)], $lang)."\n";
        }
        if ($parsed->prepaymentPercent && $amount) {
            $message .= __('bot.app_pdf_pay_prepayment', ['amount' => $this->formatPdfMoney($amount, $parsed->currency), 'percent' => $parsed->prepaymentPercent], $lang)."\n";
        } elseif ($amount) {
            $message .= __('bot.app_pdf_pay', ['amount' => $this->formatPdfMoney($amount, $parsed->currency)], $lang)."\n";
        }
        $message .= __('bot.app_pdf_deadline_empty', [], $lang)."\n";

        return $message."\n".__('bot.app_pdf_ready_footer', [], $lang);
    }

    protected function formatPdfMoney(float $amount, ?string $currency): string
    {
        return \App\Support\TelegramFormat::amount($amount).' '.($currency ?: 'UZS');
    }

    protected function askProject(Nutgram $bot)
    {
        $user = User::where('telegram_id', $bot->userId())->first();
        if (! $user) {
            $this->end();

            return;
        }

        $this->askProjectChoice($bot, $user, 'bot.app_title');
    }

    public function handleProject(Nutgram $bot)
    {
        $lang = BotLang::getLang($bot);

        if (! $bot->isCallbackQuery()) {
            if ($this->isCancelled($bot)) {
                return;
            } $this->sendConversationMessage($bot, __('bot.select_project_list', [], $lang));

            return;
        }
        $projectId = $this->acceptProjectChoice($bot, $lang);
        if ($projectId === null) {
            return;
        }

        $this->projectId = $projectId;
        $project = Project::find($this->projectId);

        $keyboard = InlineKeyboardMarkup::make()
            ->addRow(
                InlineKeyboardButton::make('🇺🇸 USD', callback_data: 'cur:USD'),
                InlineKeyboardButton::make('🇷🇺 RUB', callback_data: 'cur:RUB')
            )
            ->addRow(
                InlineKeyboardButton::make('🇪🇺 EUR', callback_data: 'cur:EUR'),
                InlineKeyboardButton::make('🇺🇿 UZS', callback_data: 'cur:UZS')
            );
        $this->withCancelButton($keyboard, $bot);

        $this->sendConversationMessage(
            $bot,
            __('bot.app_select_currency', ['project' => htmlspecialchars($project->name)], $lang),
            parse_mode: 'HTML',
            reply_markup: $keyboard
        );
        $this->next('handleCurrency');
    }

    public function handleCurrency(Nutgram $bot)
    {
        $lang = BotLang::getLang($bot);

        if (! $bot->isCallbackQuery()) {
            if ($this->isCancelled($bot)) {
                return;
            } $this->sendConversationMessage($bot, __('bot.select_currency_btns', [], $lang));

            return;
        }
        $data = $bot->callbackQuery()->data;
        if ($data === 'global:cancel') {
            return;
        }
        if (! str_starts_with($data, 'cur:')) {
            return;
        }

        $this->currency = explode(':', $data)[1];
        $this->acknowledgeCallback($bot);

        $keyboard = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make(__('bot.app_cash_btn', [], $lang), callback_data: 'tx:cash'))
            ->addRow(InlineKeyboardButton::make(__('bot.app_bank_btn', [], $lang), callback_data: 'tx:bank'));
        $this->withCancelButton($keyboard, $bot);

        $this->sendConversationMessage(
            $bot,
            __('bot.app_select_payment', ['currency' => $this->currency], $lang),
            parse_mode: 'HTML',
            reply_markup: $keyboard
        );
        $this->next('handleTransactionType');
    }

    public function handleTransactionType(Nutgram $bot)
    {
        $lang = BotLang::getLang($bot);

        if (! $bot->isCallbackQuery()) {
            if ($this->isCancelled($bot)) {
                return;
            } $this->sendConversationMessage($bot, __('bot.select_from_btns', [], $lang));

            return;
        }
        $data = $bot->callbackQuery()->data;
        if ($data === 'global:cancel') {
            return;
        }
        if (! str_starts_with($data, 'tx:')) {
            return;
        }

        $this->transaction_type = explode(':', $data)[1];
        $this->acknowledgeCallback($bot);

        $methodLabel = $this->transaction_type === 'cash'
            ? __('bot.app_method_cash', [], $lang)
            : __('bot.app_method_bank', [], $lang);

        $this->sendConversationMessage(
            $bot,
            __('bot.app_enter_supplier', ['method' => $methodLabel], $lang),
            parse_mode: 'HTML',
            reply_markup: $this->cancelButton($bot)
        );
        $this->next('handleSupplier');
    }

    public function handleSupplier(Nutgram $bot)
    {
        $lang = BotLang::getLang($bot);

        if ($bot->isCallbackQuery()) {
            $data = $bot->callbackQuery()->data;

            // "Keep as new" — create supplier from previously entered name
            if ($data === 'sup:new') {
                $this->acknowledgeCallback($bot);
                if ($error = \App\Support\SupplierRules::error(['name' => $this->supplier_name])) {
                    $this->sendConversationMessage($bot, $error);

                    return;
                }
                try {
                    $supplierRecord = app(\App\Services\SupplierDirectory::class)->resolve(['name' => $this->supplier_name]);
                } catch (\Illuminate\Validation\ValidationException) {
                    $this->sendConversationMessage($bot, __('bot.supplier_identity_conflict', [], $lang));

                    return;
                }
                $this->supplier_name = $supplierRecord->name;
                $this->supplier_inn = $supplierRecord->inn;
                $this->supplier_id = $supplierRecord->id;
                $this->askDeadline($bot);

                return;
            }

            // Select existing supplier by ID
            if (str_starts_with($data, 'sup:')) {
                $id = (int) explode(':', $data)[1];
                $supplier = Supplier::find($id);
                if ($supplier) {
                    $this->supplier_name = $supplier->name;
                    $this->supplier_inn = $supplier->inn;
                    $this->supplier_id = $supplier->id;
                    $this->acknowledgeCallback($bot);
                    $this->sendConversationMessage(
                        $bot,
                        __('bot.app_supplier_from_db', ['name' => htmlspecialchars($this->supplier_name)], $lang),
                        parse_mode: 'HTML'
                    );
                    $this->askDeadline($bot);

                    return;
                }
            }

            // Unknown callback — ignore
            return;
        }

        if ($this->isCancelled($bot)) {
            return;
        }
        $text = $bot->message()?->text;

        if (! $text) {
            $this->sendConversationMessage($bot, __('bot.app_enter_supplier_txt', [], $lang));

            return;
        }

        if ($error = \App\Support\SupplierRules::error(['name' => trim($text)])) {
            $this->sendConversationMessage($bot, $error);

            return;
        }

        // Поиск похожих в базе
        $suppliers = \App\Telegram\SupplierSuggestions::search($text);

        if ($suppliers->isNotEmpty()) {
            $keyboard = \App\Telegram\SupplierSuggestions::keyboard($suppliers, __('bot.app_supplier_keep_btn', ['text' => $text], $lang));
            $this->withCancelButton($keyboard, $bot);

            $this->sendConversationMessage(
                $bot,
                __('bot.app_supplier_search', ['text' => $text], $lang),
                reply_markup: $keyboard
            );
            $this->supplier_name = trim($text);

            return;
        }

        // No matches — create directly
        $this->supplier_name = trim($text);
        try {
            $supplierRecord = app(\App\Services\SupplierDirectory::class)->resolve(['name' => $this->supplier_name]);
        } catch (\Illuminate\Validation\ValidationException) {
            $this->sendConversationMessage($bot, __('bot.supplier_identity_conflict', [], $lang));

            return;
        }
        $this->supplier_name = $supplierRecord->name;
        $this->supplier_inn = $supplierRecord->inn;
        $this->supplier_id = $supplierRecord->id;

        $this->askDeadline($bot);
    }

    public function handleItemDesc(Nutgram $bot)
    {
        $lang = BotLang::getLang($bot);

        if ($this->isCancelled($bot)) {
            return;
        }
        $text = trim($bot->message()->text ?? '');
        $this->currentItemDesc = $text === '-' ? null : $text;

        $this->sendConversationMessage(
            $bot,
            __('bot.app_price_prompt', ['currency' => $this->currency], $lang),
            reply_markup: $this->cancelButton($bot)
        );
        $this->next('handleItemPrice');
    }

    public function handleItemPrice(Nutgram $bot)
    {
        $lang = BotLang::getLang($bot);

        if ($this->isCancelled($bot)) {
            return;
        }
        $value = $this->validatePositiveNumber($bot, $bot->message()?->text, __('bot.field_price', [], $lang));
        if ($value === null) {
            return;
        }

        if ($value > 1000000000 || round((float) $value, 2) !== (float) $value) {
            $this->sendConversationMessage($bot, __('bot.invalid_number_value', ['value' => $value], $lang));

            return;
        }
        $this->currentItemPrice = $value;
        $this->sendConversationMessage($bot, __('bot.app_qty_prompt', [], $lang), reply_markup: $this->cancelButton($bot));
        $this->next('handleItemQty');
    }

    protected function addItem(Nutgram $bot, string $lang): void
    {
        $total = \App\Support\RequestAmount::lineTotalCents($this->currentItemQty, $this->currentItemPrice) / 100;

        $this->items[] = [
            'name' => $this->currentItemName,
            'description' => $this->currentItemDesc,
            'price_per_unit' => $this->currentItemPrice,
            'quantity' => $this->currentItemQty,
            'total_price' => $total,
        ];

        $this->sendConversationMessage(
            $bot,
            __('bot.app_item_added', [
                'name' => htmlspecialchars($this->currentItemName),
                'price' => \App\Support\TelegramFormat::amount($this->currentItemPrice),
                'qty' => $this->currentItemQty,
                'total' => \App\Support\TelegramFormat::amount($total),
                'currency' => $this->currency,
            ], $lang),
            parse_mode: 'HTML'
        );
        $this->currentItemPrice = null;
    }

    protected function askSupplierAfterItems(Nutgram $bot)
    {
        $lang = BotLang::getLang($bot);

        $keyboard = InlineKeyboardMarkup::make()
            ->addRow(
                InlineKeyboardButton::make(__('bot.app_prepay_yes_btn', [], $lang), callback_data: 'prepay:yes'),
                InlineKeyboardButton::make(__('bot.app_prepay_no_btn', [], $lang), callback_data: 'prepay:no')
            );
        $this->withCancelButton($keyboard, $bot);

        $this->sendConversationMessage($bot, __('bot.app_prepay_prompt', [], $lang), parse_mode: 'HTML', reply_markup: $keyboard);
        $this->next('handlePrepayment');
    }

    // Позиции и срок — App\Concerns\RequestItemSteps (общие с CreateSupplyRequest).
    protected function itemStepTexts(): array
    {
        return [
            'items_first' => 'bot.app_items_first', 'items_more' => 'bot.app_items_more',
            'excel_prompt' => 'bot.app_excel_prompt', 'item_desc_prompt' => 'bot.app_item_desc_prompt',
            'deadline_prompt' => 'bot.app_deadline_prompt',
            'import_without_price' => false, 'import_operation' => 'request.excel',
        ];
    }

    protected function afterItems(Nutgram $bot): void
    {
        $this->askSupplierAfterItems($bot);
    }

    protected function afterDeadline(Nutgram $bot): void
    {
        $this->askNextItem($bot);
    }

    // Шаги траншей — App\Concerns\PaymentScheduleSteps (общие с ConvertSupplyRequest).
    protected function paymentScheduleTotal(Nutgram $bot): ?float
    {
        return (float) array_sum(array_column($this->items, 'total_price'));
    }

    // ── Согласующие — App\Concerns\ApproverChainSteps (общие с ConvertSupplyRequest) ──

    protected function approverCandidates(Nutgram $bot): ?Collection
    {
        $author = User::where('telegram_id', $bot->userId())->firstOrFail();

        return app(\App\Services\ApprovalRequestCreation::class)->approvers($this->projectId, $author->id);
    }

    protected function approverTexts(): array
    {
        return [
            'done_btn' => 'bot.app_approver_done_btn', 'select' => 'bot.app_approver_select',
            'select_btns' => 'bot.select_from_btns', 'need_one' => 'bot.app_approver_need_one',
            'already' => 'bot.app_approver_already', 'added' => 'bot.app_approver_added',
        ];
    }

    protected function afterApprovers(Nutgram $bot): void
    {
        $this->askAttachments($bot);
    }

    // ── Вложения ──────────────────────────────────────────────────────────────

    protected function askAttachments(Nutgram $bot)
    {
        $lang = BotLang::getLang($bot);

        // Reset cache-based attachment accumulator to avoid race conditions with media groups
        $initialAttachments = $this->preserveImportedAttachments ? $this->attachmentFileIds : [];
        Cache::put("attach:{$bot->userId()}", $initialAttachments, 3600);
        $this->attachmentFileIds = $initialAttachments;
        $this->preserveImportedAttachments = false;

        $keyboard = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make(__('bot.app_skip_btn', [], $lang), callback_data: 'attach:skip'));
        $this->withCancelButton($keyboard, $bot);

        $this->sendConversationMessage($bot, __('bot.app_attach_prompt', [], $lang), reply_markup: $keyboard);
        $this->next('handleAttachment');
    }

    public function handleAttachment(Nutgram $bot)
    {
        $lang = BotLang::getLang($bot);

        if ($bot->isCallbackQuery()) {
            $data = $bot->callbackQuery()->data;
            if ($data === 'attach:skip') {
                $this->acknowledgeCallback($bot);
                // Sync from cache before proceeding (source of truth)
                $this->attachmentFileIds = Cache::get("attach:{$bot->userId()}", $this->attachmentFileIds);
                $this->showSummary($bot);

                return;
            }

            return;
        }

        if ($this->isCancelled($bot)) {
            return;
        }

        $files = app(\App\Services\TelegramRequestAttachments::class);
        $file = $files->fromMessage($bot->message());

        if ($file) {
            $attachments = $files->append("attach:{$bot->userId()}", $this->attachmentFileIds, $file);
            if ($attachments === null) {
                $this->sendConversationMessage($bot, __('bot.attachment_limits', [], $lang));

                return;
            }
            $this->attachmentFileIds = $attachments;
            $count = count($this->attachmentFileIds);
            $keyboard = InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make(
                    __('bot.app_finish_btn', ['num' => $count], $lang),
                    callback_data: 'attach:skip'
                ));
            $this->withCancelButton($keyboard, $bot);
            $this->sendConversationMessage($bot, __('bot.app_file_accepted', ['num' => $count], $lang), reply_markup: $keyboard);
            $this->next('handleAttachment');
        } else {
            $this->sendConversationMessage($bot, __('bot.app_send_file_photo', [], $lang));
        }
    }

    // ── Итоговый просмотр ─────────────────────────────────────────────────────

    protected function showSummary(Nutgram $bot)
    {
        $lang = BotLang::getLang($bot);
        $project = Project::find($this->projectId);
        $methodLabel = $this->transaction_type === 'cash'
            ? __('bot.app_method_cash', [], $lang)
            : __('bot.app_method_bank', [], $lang);
        $grandTotal = array_sum(array_column($this->items, 'total_price'));

        $summary = __('bot.app_summary_header', [], $lang)."\n\n";
        $summary .= __('bot.notify_project', ['name' => htmlspecialchars($project->name)], $lang)."\n";
        $summary .= __('bot.app_summary_currency', ['currency' => $this->currency], $lang)."\n";
        $summary .= __('bot.app_summary_method', ['method' => $methodLabel], $lang)."\n";
        $summary .= __('bot.notify_supplier', ['name' => htmlspecialchars($this->supplier_name)], $lang)."\n";
        if ($this->deadlineDate) {
            $summary .= __('bot.notify_deadline', ['date' => \Carbon\Carbon::parse($this->deadlineDate)->format('d.m.Y')], $lang)."\n";
        }
        $summary .= "\n";
        $summary .= __('bot.app_summary_items', ['count' => count($this->items)], $lang)."\n";

        foreach ($this->items as $i => $item) {
            $summary .= ($i + 1).'. <b>'.htmlspecialchars($item['name']).'</b>';
            if (! empty($item['description'])) {
                $summary .= ' — '.htmlspecialchars($item['description']);
            }
            $summary .= "\n   ".\App\Support\TelegramFormat::amount($item['price_per_unit'])." × {$item['quantity']} = ".
                '<b>'.\App\Support\TelegramFormat::amount($item['total_price'])." {$this->currency}</b>\n";
        }

        $summary .= "\n".__('bot.notify_total', [
            'total' => \App\Support\TelegramFormat::amount($grandTotal),
            'currency' => $this->currency,
        ], $lang)."\n";
        $summary .= __('bot.app_summary_files', ['count' => count($this->attachmentFileIds)], $lang)."\n\n";
        $summary .= __('bot.app_summary_route', [], $lang)."\n";

        foreach ($this->approvers as $i => $approverId) {
            $u = User::find($approverId);
            $summary .= ($i + 1).'. '.htmlspecialchars($u->full_name ?? '').
                ($u->title ? ' ('.htmlspecialchars($u->title).')' : '')."\n";
        }

        if ($this->isPrepayment && ! empty($this->tranches)) {
            $summary .= "\n".__('bot.app_summary_tranches', [], $lang)."\n";
            foreach ($this->tranches as $i => $t) {
                $date = \Carbon\Carbon::parse($t['due_date'])->format('d.m.Y');
                $summary .= ($i + 1).". {$date} — <b>".\App\Support\TelegramFormat::amount($t['amount'])." {$this->currency}</b>";
                if ($t['percent']) {
                    $summary .= " ({$t['percent']}%)";
                }
                $summary .= "\n   💬 <i>".htmlspecialchars($t['comment'])."</i>\n";
            }
        }

        $keyboard = InlineKeyboardMarkup::make()
            ->addRow(
                InlineKeyboardButton::make(__('bot.app_confirm_btn', [], $lang), callback_data: 'confirm:yes'),
                InlineKeyboardButton::make(__('bot.app_cancel_btn', [], $lang), callback_data: 'global:cancel')
            );

        $this->submissionKey ??= (string) Str::uuid();
        $pages = app(\App\Services\TelegramHtmlMessage::class)->pages($summary);
        foreach ($pages as $index => $page) {
            $this->sendConversationMessage($bot, $page, parse_mode: 'HTML', reply_markup: $index === array_key_last($pages) ? $keyboard : null);
        }
        $this->next('handleConfirm');
    }

    // ── Сохранение ────────────────────────────────────────────────────────────

    public function handleConfirm(Nutgram $bot)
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
        if ($data !== 'confirm:yes') {
            return;
        }

        $this->acknowledgeCallback($bot);

        // A double-tap or retried webhook must not create the request twice.
        if (! $this->claimCallbackOnce($bot, 'app_confirm')) {
            return;
        }
        try {
            $bot->editMessageReplyMarkup(reply_markup: null);
        } catch (\Exception $error) {
            app(\App\Services\TelegramOperationErrors::class)->reportBestEffort($error, 'request.create.clear-keyboard');
        }

        $applicant = User::where('telegram_id', $bot->userId())->first();
        if (! $applicant) {
            $this->sendConversationMessage($bot, __('bot.app_user_not_found', [], $lang));
            $this->end();

            return;
        }
        if (! app(\App\Services\ApprovalRequestCreation::class)->canUseProject($applicant, (int) $this->projectId)
            || collect($this->approvers)->diff($this->allowedApproverIds())->isNotEmpty()) {
            $this->releaseCallbackClaim($bot, 'app_confirm');
            $this->sendConversationMessage($bot, __('bot.app_save_failed', [], $lang));

            return;
        }

        $grandTotal = array_sum(array_column($this->items, 'total_price'));
        $firstName = $this->items[0]['name'] ?? 'Request';

        try {
            $request = app(\App\Services\ApprovalRequestCreation::class)->create($applicant, [
                'type' => 'approval', 'project_id' => $this->projectId, 'currency' => $this->currency,
                'transaction_type' => $this->transaction_type, 'supplier_id' => $this->supplier_id,
                'supplier_name' => $this->supplier_name, 'supplier_inn' => $this->supplier_inn,
                'deadline_date' => $this->deadlineDate ? substr($this->deadlineDate, 0, 10) : null, 'items' => $this->items,
                'approvers' => $this->approvers, 'tranches' => $this->isPrepayment ? array_map(fn ($t) => array_merge($t, ['due_date' => substr($t['due_date'], 0, 10)]), $this->tranches) : [],
            ], array_map(fn ($a) => ['file_type' => $a['file_type'], 'telegram_file_id' => $a['file_id'], 'original_name' => $a['original_name'] ?? null, 'file_size' => $a['file_size'] ?? null], $this->attachmentFileIds), $this->editRequestId, $this->editRevision,
                submissionKey: $this->editRequestId ? null : $this->submissionKeyFor($bot));
        } catch (\Throwable $e) {
            $this->releaseCallbackClaim($bot, 'app_confirm');
            $this->sendConversationMessage($bot, app(\App\Services\TelegramOperationErrors::class)->message($e, 'bot.app_save_failed', $lang, 'request.create'));

            return;
        }

        $grandTotal = (float) $request->total_price;
        $this->sendConversationMessage(
            $bot,
            __('bot.app_created', [
                'id' => $request->id,
                'total' => \App\Support\TelegramFormat::amount($grandTotal),
                'currency' => $this->currency,
            ], $lang),
            parse_mode: 'HTML',
            reply_markup: \App\Telegram\Menu::main($applicant)
        );

        $this->end();
    }

    // ── Уведомление первого согласующего ─────────────────────────────────────

    protected function allowedApproverIds(): \Illuminate\Support\Collection
    {
        return app(\App\Services\ApprovalRequestCreation::class)->approvers($this->projectId)->pluck('id');
    }

    protected function submissionKeyFor(Nutgram $bot): string
    {
        // Old serialized dialogs predate submissionKey. The confirmation's
        // chat/message identity survives process death and cache expiry, while
        // a separate identical submission has a different prompt message ID.
        return $this->submissionKey ??= Uuid::uuid5(Uuid::NAMESPACE_URL,
            'teg:expense:'.$bot->userId().':'.$bot->chatId().':'.($bot->callbackQuery()?->message->message_id ?? 0))->toString();
    }
}
