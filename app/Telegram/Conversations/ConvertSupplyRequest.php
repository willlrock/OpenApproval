<?php

namespace App\Telegram\Conversations;

use App\Concerns\ApproverChainSteps;
use App\Concerns\PaymentScheduleSteps;
use App\Concerns\ResilientCallbackAcknowledgements;
use App\Concerns\ResilientTelegramReplies;
use App\Helpers\BotLang;
use App\Models\ApprovalRequest;
use App\Models\RequestItem;
use App\Models\Supplier;
use App\Models\User;
use SergiX44\Nutgram\Conversations\Conversation;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

class ConvertSupplyRequest extends Conversation
{
    use ApproverChainSteps;
    use PaymentScheduleSteps;
    use ResilientCallbackAcknowledgements;
    use ResilientTelegramReplies;

    public ?int $requestId = null;

    public ?int $revision = null;

    public array $itemQuantities = [];

    public ?int $projectId = null;

    public ?string $currency = null;

    public ?string $supplierName = null;

    public ?string $supplierInn = null;

    public ?int $supplierId = null;

    public ?string $deadlineDate = null;

    public ?string $supplierDeadlineDate = null;

    public ?string $factualDeliveryDate = null;

    public ?string $transactionType = null;

    public ?int $editingItemId = null;

    public array $itemPrices = [];

    public ?int $pricingItemId = null;

    // ── Start ─────────────────────────────────────────────────────────────────

    public function start(Nutgram $bot, int $requestId = 0)
    {
        try {
            $actor = User::where('telegram_id', $bot->userId())->firstOrFail();
            $request = app(\App\Services\SupplyWorkflow::class)->pending($requestId, $actor);
            $this->requestId = $request->id;
            $this->projectId = $request->project_id;
            $this->revision = $request->revision;
            $this->showItemsForEdit($bot, $request->load(['items', 'applicant', 'project']));
        } catch (\Throwable $error) {
            $this->sendConversationMessage($bot, app(\App\Services\TelegramOperationErrors::class)->message($error, 'bot.supply_unavailable', $actor->lang ?? 'ru', 'supply.start'));
            $this->end();
        }
    }

    // ── Step 1: Edit quantities ───────────────────────────────────────────────

    protected function showItemsForEdit(Nutgram $bot, ApprovalRequest $request)
    {
        $lang = BotLang::getLang($bot);

        $summary = __('bot.conv_header', ['id' => $request->id], $lang)."\n\n";
        $summary .= __('bot.notify_project', ['name' => htmlspecialchars($request->project->name ?? 'N/A')], $lang)."\n";
        $summary .= __('bot.conv_initiator', ['name' => htmlspecialchars($request->applicant->full_name ?? '')], $lang)."\n";
        $summary .= __('bot.conv_applicant_phone', ['phone' => $request->applicant->phone ?? __('bot.cb_phone_not_set', [], $lang)], $lang)."\n\n";
        $summary .= __('bot.conv_items_header', [], $lang)."\n";

        foreach ($request->items as $i => $item) {
            $summary .= ($i + 1).'. <b>'.htmlspecialchars($item->name)."</b> — {$item->quantity}";
            if ($item->description) {
                $summary .= "\n   💬 ".htmlspecialchars($item->description);
            }
            $summary .= "\n";
        }

        $keyboard = InlineKeyboardMarkup::make();
        foreach ($request->items as $item) {
            $keyboard->addRow(
                InlineKeyboardButton::make(
                    '✏️ '.mb_strimwidth($item->name, 0, 22, '…')." ({$item->quantity})",
                    callback_data: "edit_qty:{$item->id}"
                )
            );
        }
        $keyboard->addRow(InlineKeyboardButton::make(__('bot.conv_continue_btn', [], $lang), callback_data: 'edit_qty:done'));
        $this->withCancelButton($keyboard, $bot);

        $this->sendConversationMessage($bot, $summary, parse_mode: 'HTML', reply_markup: $keyboard);
        $this->next('handleEditChoice');
    }

    public function handleEditChoice(Nutgram $bot)
    {
        $lang = BotLang::getLang($bot);
        if (! $bot->isCallbackQuery()) {
            if ($this->isCancelled($bot)) {
                return;
            }
            $this->sendConversationMessage($bot, __('bot.conv_use_btns', [], $lang));

            return;
        }
        $data = $bot->callbackQuery()->data;
        if ($data === 'global:cancel') {
            return;
        }
        $this->acknowledgeCallback($bot);

        if ($data === 'edit_qty:done') {
            $this->askPrices($bot);

            return;
        }

        if (str_starts_with($data, 'edit_qty:')) {
            $itemId = (int) explode(':', $data)[1];
            $item = RequestItem::find($itemId);
            if (! $item || $item->approval_request_id !== $this->requestId) {
                $this->sendConversationMessage($bot, __('bot.conv_item_not_found', [], $lang));

                return;
            }
            $this->editingItemId = $itemId;
            $this->sendConversationMessage(
                $bot,
                __('bot.conv_item_edit', [
                    'name' => htmlspecialchars($item->name),
                    'qty' => $item->quantity,
                ], $lang),
                parse_mode: 'HTML',
                reply_markup: $this->cancelButton($bot)
            );
            $this->next('handleNewQty');
        }
    }

    public function handleNewQty(Nutgram $bot)
    {
        if ($this->isCancelled($bot)) {
            return;
        }
        $request = $this->pendingRequest($bot);
        if (! $request) {
            return;
        }
        $value = $this->validatePositiveNumber($bot, $bot->message()?->text, __('bot.field_qty', [], BotLang::getLang($bot)));
        if ($value === null) {
            return;
        }
        $item = $request->items->firstWhere('id', $this->editingItemId);
        if (! $item) {
            return;
        }
        $this->itemQuantities[$item->id] = $value;
        $item->quantity = $value;
        $this->editingItemId = null;
        $this->showItemsForEdit($bot, $request);
    }

    // ── Step 2: Unit prices ───────────────────────────────────────────────────

    protected function askPrices(Nutgram $bot)
    {
        $lang = BotLang::getLang($bot);
        $request = $this->pendingRequest($bot);
        if (! $request) {
            return;
        }

        foreach ($request->items as $item) {
            if (! isset($this->itemPrices[$item->id])) {
                $this->pricingItemId = $item->id;

                $filled = count($this->itemPrices);
                $total = $request->items->count();

                $this->sendConversationMessage(
                    $bot,
                    __('bot.conv_price_prompt', [
                        'filled' => $filled,
                        'total' => $total,
                        'name' => htmlspecialchars($item->name),
                        'qty' => $item->quantity,
                    ], $lang),
                    parse_mode: 'HTML',
                    reply_markup: $this->cancelButton($bot)
                );
                $this->next('handleItemPrice');

                return;
            }
        }

        $this->askCurrency($bot);
    }

    public function handleItemPrice(Nutgram $bot)
    {
        if ($this->isCancelled($bot)) {
            return;
        }
        $request = $this->pendingRequest($bot);
        if (! $request) {
            return;
        }
        $value = $this->validatePositiveNumber($bot, $bot->message()?->text, __('bot.field_price', [], BotLang::getLang($bot)));
        if ($value === null || ! $request->items->contains('id', $this->pricingItemId)) {
            return;
        }
        $this->itemPrices[$this->pricingItemId] = $value;
        $this->pricingItemId = null;
        $this->askPrices($bot);
    }

    // ── Step 3: Currency ──────────────────────────────────────────────────────

    protected function askCurrency(Nutgram $bot)
    {
        $lang = BotLang::getLang($bot);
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

        $this->sendConversationMessage($bot, __('bot.conv_select_currency', [], $lang), reply_markup: $keyboard);
        $this->next('handleCurrency');
    }

    public function handleCurrency(Nutgram $bot)
    {
        $lang = BotLang::getLang($bot);
        if (! $bot->isCallbackQuery()) {
            if ($this->isCancelled($bot)) {
                return;
            }
            $this->sendConversationMessage($bot, __('bot.conv_select_btns', [], $lang));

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
        $this->askSupplier($bot);
    }

    // ── Step 4: Supplier ──────────────────────────────────────────────────────

    protected function askSupplier(Nutgram $bot)
    {
        $lang = BotLang::getLang($bot);
        $this->sendConversationMessage(
            $bot,
            __('bot.conv_enter_supplier', [], $lang),
            reply_markup: $this->cancelButton($bot)
        );
        $this->next('handleSupplier');
    }

    public function handleSupplier(Nutgram $bot)
    {
        if (! $this->pendingRequest($bot)) {
            return;
        }
        $lang = BotLang::getLang($bot);

        if ($bot->isCallbackQuery()) {
            $data = $bot->callbackQuery()->data;

            // Persist a new supplier only when the complete conversion commits.
            if ($data === 'sup:new') {
                $this->acknowledgeCallback($bot);
                if ($error = \App\Support\SupplierRules::error(['name' => $this->supplierName])) {
                    $this->sendConversationMessage($bot, $error);

                    return;
                }
                $this->supplierId = null;
                $this->supplierInn = null;
                $this->askDeadline($bot);

                return;
            }

            // Select existing supplier by ID
            if (str_starts_with($data, 'sup:')) {
                $id = (int) explode(':', $data)[1];
                $supplier = Supplier::find($id);
                if ($supplier) {
                    $this->supplierName = $supplier->name;
                    $this->supplierInn = $supplier->inn;
                    $this->supplierId = $supplier->id;
                    $this->acknowledgeCallback($bot);
                    $this->sendConversationMessage(
                        $bot,
                        __('bot.conv_supplier_from_db', ['name' => htmlspecialchars($this->supplierName)], $lang),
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
            $this->sendConversationMessage($bot, __('bot.conv_enter_sup_text', [], $lang));

            return;
        }

        if ($error = \App\Support\SupplierRules::error(['name' => trim($text)])) {
            $this->sendConversationMessage($bot, $error);

            return;
        }
        $suppliers = \App\Telegram\SupplierSuggestions::search($text);

        if ($suppliers->isNotEmpty()) {
            $keyboard = \App\Telegram\SupplierSuggestions::keyboard($suppliers, __('bot.conv_supplier_keep', ['text' => $text], $lang));
            $this->withCancelButton($keyboard, $bot);

            // «Keep as typed» (sup:new) reads this name in the next update:
            // Nutgram stores the dialog only in next(), so save it here.
            $this->supplierName = trim($text);
            $this->next('handleSupplier');
            $this->sendConversationMessage(
                $bot,
                __('bot.conv_supplier_search', ['text' => $text], $lang),
                reply_markup: $keyboard
            );

            return;
        }

        // No matches — create directly
        $this->supplierName = trim($text);
        try {
            $supplierRecord = app(\App\Services\SupplierDirectory::class)->resolve(['name' => $this->supplierName]);
        } catch (\Illuminate\Validation\ValidationException) {
            $this->sendConversationMessage($bot, __('bot.supplier_identity_conflict', [], $lang));

            return;
        }
        $this->supplierName = $supplierRecord->name;
        $this->supplierInn = $supplierRecord->inn;
        $this->supplierId = $supplierRecord->id;

        $this->askDeadline($bot);
    }

    protected function askDeadline(Nutgram $bot)
    {
        $lang = BotLang::getLang($bot);
        $this->sendConversationMessage(
            $bot,
            __('bot.conv_deadline_prompt', [], $lang),
            parse_mode: 'HTML',
            reply_markup: $this->cancelButton($bot)
        );
        $this->next('handleDeadline');
    }

    public function handleDeadline(Nutgram $bot)
    {
        if ($this->isCancelled($bot)) {
            return;
        }
        $lang = BotLang::getLang($bot);
        $date = $this->parseFutureDate($bot, trim($bot->message()->text ?? ''));
        if ($date === null) {
            return;
        }
        $this->deadlineDate = $date->format('Y-m-d H:i:s');

        $this->sendConversationMessage(
            $bot,
            __('bot.conv_supply_deadline_prompt', [], $lang),
            parse_mode: 'HTML',
            reply_markup: $this->cancelButton($bot)
        );
        $this->next('handleSupplyDeadline');
    }

    public function handleSupplyDeadline(Nutgram $bot)
    {
        if ($this->isCancelled($bot)) {
            return;
        }
        $lang = BotLang::getLang($bot);
        $text = trim($bot->message()->text ?? '');
        $validator = \Illuminate\Support\Facades\Validator::make(['date' => $text], [
            'date' => 'required|date_format:d.m.Y|after_or_equal:today',
        ]);
        if ($validator->fails()) {
            $this->sendConversationMessage($bot, __('bot.pay_promise_date_invalid', [], $lang));

            return;
        }
        $this->supplierDeadlineDate = \Carbon\Carbon::createFromFormat('!d.m.Y', $text)->toDateString();
        $this->askFactualDelivery($bot);
    }

    protected function askFactualDelivery(Nutgram $bot)
    {
        $lang = BotLang::getLang($bot);
        $keyboard = InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make(
            __('bot.conv_delivery_pending', [], $lang), callback_data: 'conv_delivery:pending'
        ));
        $this->withCancelButton($keyboard, $bot);
        $this->sendConversationMessage(
            $bot,
            __('bot.conv_factual_prompt', [], $lang),
            parse_mode: 'HTML',
            reply_markup: $keyboard
        );
        $this->next('handleFactualDelivery');
    }

    public function handleFactualDelivery(Nutgram $bot)
    {
        if ($this->isCancelled($bot)) {
            return;
        }
        $lang = BotLang::getLang($bot);
        if ($bot->isCallbackQuery()) {
            if ($bot->callbackQuery()->data !== 'conv_delivery:pending') {
                return;
            }
            $this->acknowledgeCallback($bot);
            $this->factualDeliveryDate = null;
            $this->askTransactionType($bot);

            return;
        }
        $text = trim($bot->message()->text ?? '');
        $validator = \Illuminate\Support\Facades\Validator::make(['date' => $text], [
            'date' => 'required|date_format:d.m.Y|before_or_equal:today',
        ]);
        if ($validator->fails()) {
            $this->sendConversationMessage($bot, __('bot.conv_factual_date_invalid', [], $lang));

            return;
        }
        $this->factualDeliveryDate = \Carbon\Carbon::createFromFormat('!d.m.Y', $text)->toDateString();
        $this->askTransactionType($bot);
    }

    // ── Step 5: Payment method ────────────────────────────────────────────────

    protected function askTransactionType(Nutgram $bot)
    {
        $lang = BotLang::getLang($bot);
        $keyboard = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make(__('bot.app_cash_btn', [], $lang), callback_data: 'tx:cash'))
            ->addRow(InlineKeyboardButton::make(__('bot.app_bank_btn', [], $lang), callback_data: 'tx:bank'));
        $this->withCancelButton($keyboard, $bot);

        $this->sendConversationMessage($bot, __('bot.conv_payment_method', [], $lang), reply_markup: $keyboard);
        $this->next('handleTransactionType');
    }

    public function handleTransactionType(Nutgram $bot)
    {
        $lang = BotLang::getLang($bot);
        if (! $bot->isCallbackQuery()) {
            if ($this->isCancelled($bot)) {
                return;
            }
            $this->sendConversationMessage($bot, __('bot.conv_select_btns', [], $lang));

            return;
        }
        $data = $bot->callbackQuery()->data;
        if ($data === 'global:cancel') {
            return;
        }
        if (! str_starts_with($data, 'tx:')) {
            return;
        }

        $this->transactionType = explode(':', $data)[1];
        $this->acknowledgeCallback($bot);

        $this->askPrepayment($bot);
    }

    protected function askPrepayment(Nutgram $bot)
    {
        $lang = BotLang::getLang($bot);
        $keyboard = InlineKeyboardMarkup::make()
            ->addRow(
                InlineKeyboardButton::make(__('bot.app_prepay_yes_btn', [], $lang), callback_data: 'prepay:yes'),
                InlineKeyboardButton::make(__('bot.app_prepay_no_btn', [], $lang), callback_data: 'prepay:no')
            );
        $this->withCancelButton($keyboard, $bot);

        $this->sendConversationMessage($bot, __('bot.conv_prepay_prompt', [], $lang), parse_mode: 'HTML', reply_markup: $keyboard);
        $this->next('handlePrepayment');
    }

    // Шаги траншей — App\Concerns\PaymentScheduleSteps (общие с CreateApprovalRequest).
    protected function paymentScheduleTotal(Nutgram $bot): ?float
    {
        $request = $this->pendingRequest($bot);

        return $request ? (float) $request->items->sum('total_price') : null;
    }

    // ── Step 6: Approvers — App\Concerns\ApproverChainSteps (shared with CreateApprovalRequest) ──

    protected function approverCandidates(Nutgram $bot): ?\Illuminate\Support\Collection
    {
        $request = $this->pendingRequest($bot);
        if (! $request) {
            return null;
        }
        $actor = User::where('telegram_id', $bot->userId())->firstOrFail();

        return app(\App\Services\ApprovalParticipantPolicy::class)->eligible($request->project_id, [$request->applicant_id, $actor->id])->get();
    }

    protected function approverTexts(): array
    {
        return [
            'done_btn' => 'bot.conv_approver_done_btn', 'select' => 'bot.conv_approver_select',
            'select_btns' => 'bot.conv_select_btns', 'need_one' => 'bot.conv_need_approver',
            'already' => 'bot.conv_already_added', 'added' => 'bot.conv_approver_added',
        ];
    }

    protected function afterApprovers(Nutgram $bot): void
    {
        // A double-tap or retried webhook must not run the conversion twice.
        if (! $this->claimCallbackOnce($bot, 'conv_done')) {
            return;
        }
        try {
            $bot->editMessageReplyMarkup(reply_markup: null);
        } catch (\Exception $error) {
            app(\App\Services\TelegramOperationErrors::class)->reportBestEffort($error, 'supply.convert.clear-keyboard');
        }
        $this->convert($bot);
    }

    // ── Final: Convert ────────────────────────────────────────────────────────

    protected function convert(Nutgram $bot)
    {
        $request = $this->pendingRequest($bot);
        if (! $request) {
            return;
        }
        try {
            $actor = User::where('telegram_id', $bot->userId())->firstOrFail();
            $request = app(\App\Services\SupplyWorkflow::class)->convert($request->id, $actor, [
                'revision' => $this->revision, 'currency' => $this->currency, 'supplier_id' => $this->supplierId,
                'supplier_name' => $this->supplierName, 'transaction_type' => $this->transactionType,
                'deadline_date' => $this->deadlineDate ? substr($this->deadlineDate, 0, 10) : null,
                'deadline_from_supplier' => $this->supplierDeadlineDate,
                'factual_delivery_date' => $this->factualDeliveryDate ? substr($this->factualDeliveryDate, 0, 10) : null,
                'approvers' => $this->approvers,
                'items' => $request->items->map(fn ($i) => ['id' => $i->id, 'quantity' => $i->quantity, 'price_per_unit' => $i->price_per_unit])->all(),
                'tranches' => $this->isPrepayment ? array_map(fn ($t) => array_merge($t, ['due_date' => substr($t['due_date'], 0, 10)]), $this->tranches) : [],
            ]);
        } catch (\Throwable $e) {
            $this->releaseCallbackClaim($bot, 'conv_done');
            $this->sendConversationMessage($bot, app(\App\Services\TelegramOperationErrors::class)->message($e, 'bot.operation_access_changed', $actor->lang ?? \App\Helpers\BotLang::getLang($bot), 'supply.convert'));

            return;
        }
        $this->end();
        $this->sendConversationMessage($bot, __('bot.supply_forwarded', ['id' => $request->id], \App\Helpers\BotLang::getLang($bot)));
    }

    protected function pendingRequest(Nutgram $bot): ?ApprovalRequest
    {
        try {
            abort_unless((bool) $this->revision, 409);
            $actor = User::where('telegram_id', $bot->userId())->firstOrFail();
            $request = app(\App\Services\SupplyWorkflow::class)->pending($this->requestId, $actor, $this->revision)->load(['items', 'applicant', 'project']);
            foreach ($request->items as $item) {
                $item->quantity = $this->itemQuantities[$item->id] ?? $item->quantity;
                $item->price_per_unit = $this->itemPrices[$item->id] ?? $item->price_per_unit;
                $item->total_price = \App\Support\RequestAmount::lineTotalCents($item->quantity, $item->price_per_unit ?? 0) / 100;
            }

            return $request;
        } catch (\Throwable $error) {
            $this->sendConversationMessage($bot, app(\App\Services\TelegramOperationErrors::class)->message($error, 'bot.operation_access_changed', $actor->lang ?? 'ru', 'supply.pending'));
            if (app(\App\Services\TelegramOperationErrors::class)->expected($error)) {
                $this->end();
            }

            return null;
        }
    }
}
