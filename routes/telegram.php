<?php

use App\Models\ApprovalRequest;
use App\Models\Role;
use App\Models\User;
use App\Services\RegistrationReview;
use App\Services\UserAdministration;
use App\Support\RequestStatus;
use App\Telegram\Conversations\AdminPanel;
use App\Telegram\Conversations\CancelSupplyRequest;
use App\Telegram\Conversations\ConvertSupplyRequest;
use App\Telegram\Conversations\CreateApprovalPdfRequest;
use App\Telegram\Conversations\CreateApprovalRequest;
use App\Telegram\Conversations\CreateManagementDocument;
use App\Telegram\Conversations\CreateSupplyRequest;
use App\Telegram\Conversations\EditRejectedRequest;
use App\Telegram\Conversations\FinancePanel;
use App\Telegram\Conversations\ManagePayment;
use App\Telegram\Conversations\MyApprovals;
use App\Telegram\Conversations\MyRequests;
use App\Telegram\Conversations\RegisterUser;
use App\Telegram\Conversations\RejectRequest;
use App\Telegram\Conversations\ViewStats;
use App\Telegram\Menu;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/** @var Nutgram $bot */
$bot->middleware(new \App\Telegram\Middleware\EnsurePrivateChat);
$bot->middleware(new \App\Telegram\Middleware\EnsureActiveAccount);

require_once __DIR__.'/../app/Helpers/telegram.php';

// ─────────────────────────────────────────────────────────────────────────────
// BASIC COMMANDS
// ─────────────────────────────────────────────────────────────────────────────

$bot->onCommand('start', function (Nutgram $bot) {
    $telegramId = $bot->userId();
    $telegramUser = User::where('telegram_id', $telegramId)->first();

    if (! $telegramUser) {
        $applicantRole = Role::where('name', 'requester')->first();
        User::create([
            'telegram_id' => $telegramId,
            'account_status' => 'new',
            'role_id' => $applicantRole?->id,
        ]);
        RegisterUser::begin($bot);

        return;
    }

    if ($telegramUser->account_status === 'new') {
        RegisterUser::begin($bot);

        return;
    }

    $lang = $telegramUser->lang ?? 'ru';

    if ($telegramUser->isPending()) {
        $bot->sendMessage(__('bot.start_pending', [], $lang), parse_mode: 'HTML');

        return;
    }

    if ($telegramUser->isRejected()) {
        app(RegistrationReview::class)->sendRejection($bot, $telegramUser);

        return;
    }

    $telegramUser->update([
        'username' => $bot->user()->username ?? $telegramUser->username,
    ]);

    $roleLabels = [
        'superadmin' => __('bot.role_superadmin', [], $lang),
        'admin' => __('bot.role_admin', [], $lang),
        'supplier' => __('bot.role_supplier', [], $lang),
        'approver' => __('bot.role_approver', [], $lang),
        'requester' => __('bot.role_requester', [], $lang),
    ];

    $project = $telegramUser->projects()->first();
    $dept = $telegramUser->departments()->first();
    $projectLabel = $project?->name;
    $deptLabel = $dept?->label;
    $displayName = $telegramUser->full_name;
    $roleLabel = $roleLabels[$telegramUser->role] ?? $telegramUser->role;

    $msg = __('bot.start_greeting', ['name' => $displayName, 'role' => $roleLabel], $lang);
    if ($projectLabel) {
        $msg .= __('bot.start_project_line', ['project' => $projectLabel], $lang);
    }
    if ($deptLabel) {
        $msg .= __('bot.start_dept_line', ['dept' => $deptLabel], $lang);
    }
    if ($telegramUser->title) {
        $msg .= __('bot.start_title_line', ['title' => e($telegramUser->title)], $lang);
    }
    $msg .= __('bot.start_use_menu', [], $lang);

    $bot->sendMessage($msg, parse_mode: 'HTML', reply_markup: Menu::main($telegramUser));
    app(\App\Services\TelegramBotAvailability::class)->recordSuccess($telegramUser);
    app(\App\Services\RequestEffects::class)->resumeTelegramFor($telegramUser);
});

$bot->onCommand('help', function (Nutgram $bot) {
    $user = checkUserAccess($bot);
    if (! $user) {
        return;
    }

    $lang = $user->lang ?? 'ru';
    $bot->sendMessage(__('bot.help_text', [], $lang), parse_mode: 'HTML', reply_markup: Menu::main($user));
});

$bot->onCommand('cancel', function (Nutgram $bot) {
    $user = User::where('telegram_id', $bot->userId())->first();
    $lang = $user->lang ?? 'ru';
    $bot->sendMessage(
        __('bot.op_cancelled', [], $lang),
        reply_markup: $user?->isApproved() ? Menu::main($user) : Menu::remove()
    );
});

// ─────────────────────────────────────────────────────────────────────────────
// GLOBAL CANCEL CALLBACK
// ─────────────────────────────────────────────────────────────────────────────

$bot->onCallbackQueryData('global:cancel', function (Nutgram $bot) {
    $user = User::where('telegram_id', $bot->userId())->first();
    $lang = $user->lang ?? 'ru';

    dismissTappedButton($bot, text: __('bot.op_cancelled', [], $lang));

    $bot->sendMessage(
        __('bot.op_cancelled_full', [], $lang),
        reply_markup: $user?->isApproved() ? Menu::main($user) : Menu::remove()
    );
});

// ─────────────────────────────────────────────────────────────────────────────
// CONVERSATIONS
// ─────────────────────────────────────────────────────────────────────────────

$bot->onCommand('approval', fn (Nutgram $bot) => checkUserAccess($bot) && CreateApprovalRequest::begin($bot));
$bot->onCommand('approvalpdf', fn (Nutgram $bot) => checkUserAccess($bot) && CreateApprovalPdfRequest::begin($bot));
$bot->onCommand('supply', fn (Nutgram $bot) => checkUserAccess($bot) && CreateSupplyRequest::begin($bot));
$bot->onCommand('document', fn (Nutgram $bot) => checkUserAccess($bot) && CreateManagementDocument::begin($bot));
$bot->onCommand('myrequests', fn (Nutgram $bot) => checkUserAccess($bot) && MyRequests::begin($bot));
$bot->onCommand('stats', fn (Nutgram $bot) => checkUserAccess($bot) && ViewStats::begin($bot));
$bot->onCommand('admin', fn (Nutgram $bot) => checkUserAccess($bot) && AdminPanel::begin($bot));
$bot->onCommand('finance', fn (Nutgram $bot) => checkUserAccess($bot) && FinancePanel::begin($bot));

// ─────────────────────────────────────────────────────────────────────────────
// AUTHENTICATED WEBSITE ACCOUNT LINK
// ─────────────────────────────────────────────────────────────────────────────

$bot->onCommand('link {token}', function (Nutgram $bot, string $token) {
    if ($bot->chatId() !== $bot->userId()) {
        return;
    }
    $lang = \App\Helpers\BotLang::getLang($bot);
    if (\Illuminate\Support\Facades\RateLimiter::tooManyAttempts('telegram-link:'.$bot->userId(), 5)) {
        $bot->sendMessage(__('bot.link_too_many', [], $lang));

        return;
    }
    \Illuminate\Support\Facades\RateLimiter::hit('telegram-link:'.$bot->userId(), 60);
    try {
        app(\App\Services\TelegramAccountLink::class)->consume($token, $bot->userId(), $bot->user()->username);
        $bot->sendMessage(__('bot.link_done', [], $lang));
    } catch (\Illuminate\Validation\ValidationException $e) {
        $bot->sendMessage($e->getMessage());
    }
});

// ─────────────────────────────────────────────────────────────────────────────
// REGISTRATION CALLBACKS
// ─────────────────────────────────────────────────────────────────────────────

$bot->onCallbackQueryData('user_rename:{id}', function (Nutgram $bot, $id) {
    $bot->answerCallbackQuery();
    AdminPanel::beginRename($bot, (int) $id);
});

$bot->onCallbackQueryData('reg_approve:{id}', function (Nutgram $bot, $id) {
    $admin = User::where('telegram_id', $bot->userId())->first();
    $lang = $admin->lang ?? 'ru';
    if (! $admin?->isApproved() || ! $admin->isAdmin()) {
        $bot->answerCallbackQuery(text: __('bot.cb_no_permission', [], $lang), show_alert: true);

        return;
    }

    $bot->answerCallbackQuery();
    $bot->sendMessage(__('bot.reg_configure_on_web', ['url' => route('registrations', ['search' => User::find((int) $id)?->full_name])], $lang));
})->whereNumber('id');

$chooseRegistrationReason = function (Nutgram $bot, $id, string $token = 'legacy') {
    $admin = User::where('telegram_id', $bot->userId())->first();
    $lang = $admin->lang ?? 'ru';
    if (! $admin?->isApproved() || ! $admin->isAdmin()) {
        $bot->answerCallbackQuery(text: __('bot.cb_no_permission', [], $lang), show_alert: true);

        return;
    }

    $user = User::find((int) $id);
    if (! $user || ! $user->isPending() || ($user->registration_token ?? 'legacy') !== $token) {
        $bot->answerCallbackQuery(text: __('bot.reg_review_expired', [], $lang), show_alert: true);

        return;
    }

    try {
        app(UserAdministration::class)->assertCanChangeAccess($admin, $user);
    } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) {
        $bot->answerCallbackQuery(text: __('bot.cb_no_permission', [], $lang), show_alert: true);

        return;
    }

    $keyboard = InlineKeyboardMarkup::make();
    foreach (RegistrationReview::reasonLabels($lang) as $reason => $label) {
        $keyboard->addRow(InlineKeyboardButton::make($label, callback_data: "reg_deny:{$user->id}:{$token}:{$reason}"));
    }
    $bot->answerCallbackQuery();
    $bot->sendMessage(__('bot.reg_choose_reason', ['name' => $user->full_name], $lang), reply_markup: $keyboard);
};
$bot->onCallbackQueryData('reg_reject:{id}:{token}', $chooseRegistrationReason)
    ->whereNumber('id')->whereAlphaNumeric('token');
$bot->onCallbackQueryData('reg_reject:{id}', $chooseRegistrationReason)->whereNumber('id');

$bot->onCallbackQueryData('reg_deny:{id}:{token}:{reason}', function (Nutgram $bot, $id, $token, $reason) {
    $admin = User::where('telegram_id', $bot->userId())->first();
    $lang = $admin->lang ?? 'ru';
    try {
        abort_unless($admin !== null, 403);
        $user = app(UserAdministration::class)->rejectRegistration($admin, (int) $id, $reason, $token === 'legacy' ? null : $token);
    } catch (\Illuminate\Validation\ValidationException|\Illuminate\Database\Eloquent\ModelNotFoundException) {
        $bot->answerCallbackQuery(text: __('bot.reg_review_expired', [], $lang), show_alert: true);

        return;
    } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) {
        $bot->answerCallbackQuery(text: __('bot.cb_no_permission', [], $lang), show_alert: true);

        return;
    }

    app(RegistrationReview::class)->notifyRejected($user);
    dismissTappedButton($bot, text: __('bot.cb_user_rejected_toast', [], $lang));
})->whereNumber('id')->whereAlphaNumeric('token')->whereAlpha('reason');

$resumeRegistration = function (Nutgram $bot, string $token = 'legacy', bool $edit = false) {
    $user = User::where('telegram_id', $bot->userId())->first();
    $lang = $user->lang ?? 'ru';

    if (! $user?->isRejected()
        || ($user->registration_token ?? 'legacy') !== $token
        || $user->registration_rejection_reason === RegistrationReview::NOT_EMPLOYEE
        || ($edit && ! in_array($user->registration_rejection_reason, RegistrationReview::REASONS, true))) {
        $bot->answerCallbackQuery(text: __('bot.reg_review_expired', [], $lang), show_alert: true);

        return;
    }

    $bot->answerCallbackQuery();
    RegisterUser::begin($bot, data: [$user, $edit]);
};
$bot->onCallbackQueryData('reg_fix:{token}', fn (Nutgram $bot, $token) => $resumeRegistration($bot, $token, true))
    ->whereAlphaNumeric('token');
$bot->onCallbackQueryData('reg_restart:{token}', $resumeRegistration)
    ->whereAlphaNumeric('token');
$bot->onCallbackQueryData('reg:reapply', $resumeRegistration);

// ─────────────────────────────────────────────────────────────────────────────
// REQUEST CALLBACKS
// ─────────────────────────────────────────────────────────────────────────────

$bot->onCallbackQueryData('convert_supply:{id}', function (Nutgram $bot, $id) {
    $bot->answerCallbackQuery();
    ConvertSupplyRequest::begin($bot, data: [(int) $id]);
});

$bot->onCallbackQueryData('cancel_supply:{id}', function (Nutgram $bot, $id) {
    dismissTappedButton($bot);
    CancelSupplyRequest::begin($bot, data: [(int) $id]);
});

$bot->onCallbackQueryData('edit_rejected:{id}', function (Nutgram $bot, $id) {
    $bot->answerCallbackQuery();
    EditRejectedRequest::begin($bot, data: [(int) $id]);
});

$bot->onCallbackQueryData('reject:{id}', function (Nutgram $bot, $id) {
    [$id, $revision] = decisionToken($id);
    dismissTappedButton($bot);
    RejectRequest::begin($bot, data: [$id, $revision]);
});

// Website parity: return the request to its author for changes.
$bot->onCallbackQueryData('changes:{id}', function (Nutgram $bot, $id) {
    [$id, $revision] = decisionToken($id);
    dismissTappedButton($bot);
    RejectRequest::begin($bot, data: [$id, $revision, true]);
});

// Website parity: the last approver extends the chain with one more approver.
$bot->onCallbackQueryData('add_apr:{id}', function (Nutgram $bot, $id) {
    [$id, $revision] = decisionToken($id);
    $bot->answerCallbackQuery();
    \App\Telegram\Conversations\AddApprover::begin($bot, data: [$id, $revision]);
});

$bot->onCallbackQueryData('pay_manage:{id}', function (Nutgram $bot, $id) {
    $bot->answerCallbackQuery();
    ManagePayment::begin($bot, data: [(int) $id]);
});

$bot->onCallbackQueryData('approve:{id}', function (Nutgram $bot, $id) {
    [$id, $revision] = decisionToken($id);
    $telegramUser = User::where('telegram_id', $bot->userId())->first();
    if (! $telegramUser) {
        return;
    }

    $lang = $telegramUser->lang ?? 'ru';

    $request = ApprovalRequest::with(['approvals'])->find($id);
    if (! $request || $request->revision !== $revision) {
        $bot->answerCallbackQuery(text: __('bot.cb_request_not_found', [], $lang), show_alert: true);

        return;
    }
    if ($request->status !== RequestStatus::PENDING_APPROVAL) {
        $bot->answerCallbackQuery(text: __('bot.cb_request_processed', [], $lang), show_alert: true);

        return;
    }

    // Same rule as the website's "Согласовать" button.
    if (! app(\App\Policies\ApprovalRequestPolicy::class)->approve($telegramUser, $request)) {
        $bot->answerCallbackQuery(text: __('bot.cb_cant_approve_now', [], $lang), show_alert: true);

        return;
    }

    // Ask whether to add an optional comment before finalizing.
    dismissTappedButton($bot);

    $kb = InlineKeyboardMarkup::make()->addRow(
        InlineKeyboardButton::make(__('bot.cb_btn_with_comment', [], $lang), callback_data: "approve_comment:{$id}_{$revision}"),
        InlineKeyboardButton::make(__('bot.cb_btn_skip_comment', [], $lang), callback_data: "approve_skip:{$id}_{$revision}")
    );

    try {
        $bot->sendMessage(
            __('bot.cb_ask_comment', ['id' => $id], $lang),
            parse_mode: 'HTML',
            reply_markup: $kb
        );
    } catch (\Exception $e) {
        \Illuminate\Support\Facades\Log::warning('Ask comment send failed: '.$e->getMessage());
    }
});

$bot->onCallbackQueryData('approve_skip:{id}', function (Nutgram $bot, $id) {
    [$id, $revision] = decisionToken($id);
    dismissTappedButton($bot);
    $request = ApprovalRequest::find($id);
    $actor = User::where('telegram_id', $bot->userId())->first();
    if ($request && $actor && $request->revision === $revision
        && app(\App\Services\ApprovalParticipantPolicy::class)->canDecide($request, $actor)
        && app(\App\Services\ManagementDocumentService::class)->requiresPastDateConfirmation($request)) {
        \App\Telegram\Conversations\ApproveComment::begin($bot, data: [$id, $revision]);

        return;
    }
    finalizeApproval($bot, $id, null, $revision);
});

$bot->onCallbackQueryData('approve_comment:{id}', function (Nutgram $bot, $id) {
    [$id, $revision] = decisionToken($id);
    dismissTappedButton($bot);
    \App\Telegram\Conversations\ApproveComment::begin($bot, data: [$id, $revision]);
});

// ─────────────────────────────────────────────────────────────────────────────
// DELETE OWN REQUEST (from "My Requests" detail view)
// ─────────────────────────────────────────────────────────────────────────────

$bot->onCallbackQueryData('del_req:{id}', function (Nutgram $bot, $id) {
    $user = User::where('telegram_id', $bot->userId())->first();
    $lang = $user->lang ?? 'ru';

    $request = ApprovalRequest::find((int) $id);
    if (! $user || ! $request) {
        $bot->answerCallbackQuery(text: __('bot.cb_request_not_found', [], $lang), show_alert: true);

        return;
    }
    if ($request->applicant_id !== $user->id) {
        $bot->answerCallbackQuery(text: __('bot.del_not_author', [], $lang), show_alert: true);

        return;
    }
    if (! app(\App\Policies\ApprovalRequestPolicy::class)->delete($user, $request)) {
        $bot->answerCallbackQuery(text: __('bot.del_not_allowed', [], $lang), show_alert: true);

        return;
    }

    $bot->answerCallbackQuery();

    $kb = InlineKeyboardMarkup::make()->addRow(
        InlineKeyboardButton::make(__('bot.del_yes_btn', [], $lang), callback_data: "del_req_yes:{$request->id}"),
        InlineKeyboardButton::make(__('bot.del_no_btn', [], $lang), callback_data: "del_req_no:{$request->id}")
    );

    $bot->sendMessage(
        __('bot.del_confirm_prompt', ['id' => $request->id], $lang),
        parse_mode: 'HTML',
        reply_markup: $kb
    );
});

$bot->onCallbackQueryData('del_req_yes:{id}', function (Nutgram $bot, $id) {
    $user = User::where('telegram_id', $bot->userId())->first();
    $lang = $user->lang ?? 'ru';

    $request = ApprovalRequest::find((int) $id);
    if (! $user || ! $request) {
        dismissTappedButton($bot, text: __('bot.cb_request_not_found', [], $lang), show_alert: true);

        return;
    }
    if ($request->applicant_id !== $user->id) {
        $bot->answerCallbackQuery(text: __('bot.del_not_author', [], $lang), show_alert: true);

        return;
    }

    dismissTappedButton($bot);

    // RequestDeletion checks ApprovalRequestPolicy, soft-deletes and notifies the waiting approver.
    try {
        app(\App\Services\RequestDeletion::class)->delete($request->id, $user);
    } catch (\Illuminate\Validation\ValidationException) {
        $bot->sendMessage(__('bot.del_not_allowed', [], $lang));

        return;
    }

    $bot->sendMessage(__('bot.del_done', ['id' => $request->id], $lang), parse_mode: 'HTML');
});

$bot->onCallbackQueryData('del_req_no:{id}', function (Nutgram $bot, $id) {
    $user = User::where('telegram_id', $bot->userId())->first();
    $lang = $user->lang ?? 'ru';

    dismissTappedButton($bot);
    $bot->sendMessage(__('bot.del_cancelled', [], $lang));
});

// ─────────────────────────────────────────────────────────────────────────────
// MENU BUTTON HANDLERS — one handler per button, registered for every bot
// language from the same translations Menu::main() uses for the keyboard.
// ─────────────────────────────────────────────────────────────────────────────

$menuActions = [
    'menu_expense' => fn (Nutgram $bot) => CreateApprovalRequest::begin($bot),
    'menu_expense_pdf' => fn (Nutgram $bot) => CreateApprovalPdfRequest::begin($bot),
    'menu_management_document' => fn (Nutgram $bot) => CreateManagementDocument::begin($bot),
    'menu_supply' => fn (Nutgram $bot) => CreateSupplyRequest::begin($bot),
    'menu_my_requests' => fn (Nutgram $bot) => MyRequests::begin($bot),
    'menu_stats' => fn (Nutgram $bot) => ViewStats::begin($bot),
    'menu_my_approvals' => fn (Nutgram $bot) => MyApprovals::begin($bot),
    'menu_finance' => fn (Nutgram $bot) => FinancePanel::begin($bot),
];
foreach (['ru', 'en'] as $menuLang) {
    foreach ($menuActions as $key => $action) {
        $bot->onText(__('bot.'.$key, [], $menuLang), function (Nutgram $bot) use ($action) {
            if (checkUserAccess($bot)) {
                $action($bot);
            }
        });
    }
    // The admin panel has its own role check (suppliers manage the supplier directory there).
    $bot->onText(__('bot.menu_admin', [], $menuLang), function (Nutgram $bot) {
        $user = User::where('telegram_id', $bot->userId())->first();
        if (in_array($user?->role, ['admin', 'superadmin', 'supplier'])) {
            AdminPanel::begin($bot);
        }
    });
}

// ─────────────────────────────────────────────────────────────────────────────
// FALLBACK FOR EXPIRED-DIALOG BUTTONS
// Fires only when no conversation step is active and no specific handler above
// matched — i.e. the tapped inline button (Подтвердить, выбор проекта и т.п.)
// belongs to a dialog whose state was lost (bot restart, cache:clear, TTL).
// Previously such taps were silently ignored and the button looked "broken".
// ─────────────────────────────────────────────────────────────────────────────

$bot->onCallbackQuery(function (Nutgram $bot) {
    $user = User::where('telegram_id', $bot->userId())->first();
    $lang = $user->lang ?? 'ru';

    dismissTappedButton($bot, text: __('bot.cb_session_expired_full', [], $lang), show_alert: true);
});

// Recovery operations live in ApprovalRouteRecovery; this endpoint only collects input.
$bot->onCallbackQueryData('recover_route:{id}_{revision}', function (Nutgram $bot, $id, $revision) {
    $bot->answerCallbackQuery();
    \App\Telegram\Conversations\RecoverApprovalRoute::begin($bot, (int) $id, (int) $revision);
});

$bot->onCallbackQueryData('record_delivery:{id}', function (Nutgram $bot, $id) {
    \App\Telegram\Conversations\RecordSupplyDelivery::begin($bot, (int) $id);
});

$bot->onCallbackQueryData('cash:{action}:{id}:{token}', \App\Telegram\CashHandoverCallback::class)
    ->whereIn('action', ['confirm', 'dispute'])->whereNumber('id')->where('token', '[a-f0-9]{24}');
