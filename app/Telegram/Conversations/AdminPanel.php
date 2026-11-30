<?php

namespace App\Telegram\Conversations;

use App\Concerns\ResilientCallbackAcknowledgements;
use App\Concerns\ResilientTelegramReplies;
use App\Helpers\BotLang;
use App\Models\ApprovalRequest;
use App\Models\Project;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use App\Services\TelegramOperationErrors;
use App\Services\UserAdministration;
use App\Support\RequestStatus;
use SergiX44\Nutgram\Conversations\Conversation;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

class AdminPanel extends Conversation
{
    public ?int $pendingSupplierDeletionId = null;

    use ResilientCallbackAcknowledgements;
    use ResilientTelegramReplies;

    public ?int $editingUserId = null;

    protected ?int $projectMenuUserId = null;

    protected ?string $projectMenuToken = null;

    public static function beginRename(Nutgram $bot, int $id): void
    {
        $conversation = $bot->getContainer()->get(self::class);
        $conversation->editingUserId = $id;
        $conversation->step = 'askUserName';
        $conversation($bot);
    }

    public function start(Nutgram $bot)
    {
        $user = User::where('telegram_id', $bot->userId())->first();
        if (! $user?->isApproved() || ! in_array($user->role, ['admin', 'superadmin', 'supplier'])) {
            $lang = BotLang::getLang($bot);
            $this->sendConversationMessage($bot, __('bot.adm_no_access', [], $lang));
            $this->end();

            return;
        }

        $lang = $user->lang ?? 'ru';

        $keyboard = InlineKeyboardMarkup::make();

        if ($user->isAdmin()) {
            $keyboard
                ->addRow(InlineKeyboardButton::make(__('bot.adm_manage_pool_btn', [], $lang), callback_data: 'adm:manage_pool'))
                ->addRow(InlineKeyboardButton::make(__('bot.adm_stats_btn', [], $lang), callback_data: 'adm:stats'))
                ->addRow(InlineKeyboardButton::make(__('bot.adm_all_requests_btn', [], $lang), callback_data: 'adm:all_requests'))
                ->addRow(InlineKeyboardButton::make(__('bot.adm_logs_btn', [], $lang), callback_data: 'adm:logs'))
                ->addRow(InlineKeyboardButton::make(__('bot.adm_projects_btn', [], $lang), callback_data: 'adm:projects'))
                ->addRow(InlineKeyboardButton::make(__('bot.adm_broadcast_btn', [], $lang), callback_data: 'adm:broadcast'));
        }

        $keyboard->addRow(InlineKeyboardButton::make(__('bot.adm_suppliers_btn', [], $lang), callback_data: 'adm:suppliers'));

        $this->sendConversationMessage($bot, __('bot.adm_title', [], $lang), parse_mode: 'HTML', reply_markup: $keyboard);
        $this->next('handleMainChoice');
    }

    public function handleMainChoice(Nutgram $bot)
    {
        if (! $this->authorize($bot, true)) {
            return;
        }

        if (! $bot->isCallbackQuery()) {
            return;
        }

        $data = $bot->callbackQuery()->data;
        if (! str_starts_with($data, 'adm:')) {
            return;
        }

        $choice = explode(':', $data)[1];
        if ($choice !== 'suppliers' && ! $this->authorize($bot)) {
            return;
        }
        $this->acknowledgeCallback($bot);

        match ($choice) {
            'manage_pool' => $this->managePool($bot),
            'stats' => $this->showStats($bot),
            'all_requests' => $this->showAllRequests($bot),
            'logs' => $this->showLogs($bot),
            'projects' => $this->manageProjects($bot),
            'suppliers' => $this->manageSuppliers($bot),
            'broadcast' => $this->startBroadcast($bot),
            default => $this->start($bot),
        };
    }

    protected function startBroadcast(Nutgram $bot): void
    {
        $this->end();
        BroadcastNotification::begin($bot);
    }

    // ── Pool Management ──────────────────────────────────────────────

    protected function managePool(Nutgram $bot)
    {
        $lang = BotLang::getLang($bot);
        $users = User::join('roles', 'users.role_id', '=', 'roles.id')
            ->select('users.*')
            ->orderBy('roles.name')
            ->orderBy('users.full_name')
            ->get();

        $keyboard = InlineKeyboardMarkup::make();

        foreach ($users as $u) {
            $roleLabel = match ($u->role) {
                'superadmin' => '👑',
                'admin' => '🔑',
                'approver' => '✅',
                'supplier' => '📦',
                default => '👤',
            };
            $titleLabel = $u->title ? " • {$u->title}" : '';
            $keyboard->addRow(
                InlineKeyboardButton::make(
                    "{$roleLabel} {$u->full_name}{$titleLabel}",
                    callback_data: "pool_edit:{$u->id}"
                )
            );
        }

        $keyboard->addRow(InlineKeyboardButton::make(__('bot.adm_back_btn', [], $lang), callback_data: 'pool_edit:back'));

        $this->sendConversationMessage($bot, __('bot.adm_pool_header', [], $lang), parse_mode: 'HTML', reply_markup: $keyboard);
        $this->next('handlePoolEdit');
    }

    public function handlePoolEdit(Nutgram $bot)
    {
        if (! $this->authorize($bot, false)) {
            return;
        }

        $lang = BotLang::getLang($bot);

        if (! $bot->isCallbackQuery()) {
            return;
        }

        $data = $bot->callbackQuery()->data;
        if (! str_starts_with($data, 'pool_edit:')) {
            return;
        }

        $value = explode(':', $data)[1];
        $this->acknowledgeCallback($bot);

        if ($value === 'back') {
            $this->start($bot);

            return;
        }

        $userId = (int) $value;
        $user = User::find($userId);
        if (! $user) {
            $this->sendConversationMessage($bot, __('bot.adm_user_not_found', [], $lang));
            $this->start($bot);

            return;
        }

        $this->showUserCard($bot, $user);
    }

    protected function showUserCard(Nutgram $bot, User $user): void
    {
        $actor = User::where('telegram_id', $bot->userId())->first();
        $lang = $actor->lang ?? 'ru';
        $this->editingUserId = $user->id;

        $roleLabels = [
            'superadmin' => __('bot.adm_role_superadmin', [], $lang),
            'admin' => __('bot.adm_role_admin', [], $lang),
            'supplier' => __('bot.adm_role_supplier', [], $lang),
            'approver' => __('bot.adm_role_approver', [], $lang),
            'requester' => __('bot.adm_role_requester', [], $lang),
        ];
        $currentRole = $roleLabels[$user->role] ?? $user->role;

        $keyboard = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make(__('bot.adm_btn_superadmin', [], $lang), callback_data: 'set_role:superadmin'))
            ->addRow(InlineKeyboardButton::make(__('bot.adm_btn_admin', [], $lang), callback_data: 'set_role:admin'))
            ->addRow(InlineKeyboardButton::make(__('bot.adm_btn_supplier', [], $lang), callback_data: 'set_role:supplier'))
            ->addRow(InlineKeyboardButton::make(__('bot.adm_btn_approver', [], $lang), callback_data: 'set_role:approver'))
            ->addRow(InlineKeyboardButton::make(__('bot.adm_btn_requester', [], $lang), callback_data: 'set_role:requester'))
            ->addRow(InlineKeyboardButton::make(__('bot.adm_back_to_list_btn', [], $lang), callback_data: 'set_role:back'))
            ->addRow(InlineKeyboardButton::make(__('bot.adm_user_projects_btn', [], $lang), callback_data: 'adm:user_projects_direct'));

        if ($actor && app(UserAdministration::class)->canRename($actor, $user)) {
            $keyboard->addRow(InlineKeyboardButton::make(__('bot.reg_edit_name_btn', [], $lang), callback_data: "user_rename:{$user->id}"));
        }

        $this->sendConversationMessage(
            $bot,
            __('bot.adm_user_card', [
                'name' => e($user->full_name ?: '—'),
                'role' => $currentRole,
                'title' => e($user->title ?? '—'),
            ], $lang),
            parse_mode: 'HTML',
            reply_markup: $keyboard
        );
        $this->next('handleUserAction');
    }

    protected function askUserName(Nutgram $bot): void
    {
        $actor = User::where('telegram_id', $bot->userId())->first();
        $lang = $actor->lang ?? 'ru';
        $target = User::find($this->editingUserId);
        if (! $actor || ! $target || ! app(UserAdministration::class)->canRename($actor, $target)) {
            $this->sendConversationMessage($bot, __('bot.cb_no_permission', [], $lang));
            $this->end();

            return;
        }

        $this->sendConversationMessage($bot, __('bot.adm_rename_prompt', ['name' => $target->full_name ?: '—'], $lang));
        $this->next('handleUserName');
    }

    public function handleUserName(Nutgram $bot): void
    {
        if ($bot->isCallbackQuery()) {
            $this->acknowledgeCallback($bot);

            return;
        }
        if ($this->isCancelled($bot)) {
            return;
        }
        $actor = User::where('telegram_id', $bot->userId())->first();
        $lang = $actor->lang ?? 'ru';
        if (! $actor || $this->editingUserId === null) {
            $this->sendConversationMessage($bot, __('bot.cb_no_permission', [], $lang));
            $this->end();

            return;
        }
        $name = $this->validateText($bot, $bot->message()?->text, __('bot.field_full_name', [], $lang), 255);
        if ($name === null) {
            return;
        }

        try {
            $user = app(UserAdministration::class)->rename($actor, $this->editingUserId, $name);
        } catch (\Throwable $error) {
            $this->sendConversationMessage($bot, app(TelegramOperationErrors::class)->message($error, 'bot.cb_no_permission', $lang, 'user.rename'));
            $this->end();

            return;
        }

        $this->sendConversationMessage($bot, __('bot.adm_name_saved', [], $lang));
        $this->showUserCard($bot, $user);
    }

    public function handleUserAction(Nutgram $bot)
    {
        if (! $this->authorize($bot, false)) {
            return;
        }

        if (! $bot->isCallbackQuery()) {
            return;
        }
        $data = $bot->callbackQuery()->data;

        if (str_starts_with($data, 'set_role:')) {
            $this->handleSetRole($bot);

            return;
        }

        if ($data === 'adm:user_projects_direct') {
            $this->acknowledgeCallback($bot);
            $this->manageUserProjects($bot);

            return;
        }
    }

    public function handleSetRole(Nutgram $bot)
    {
        if (! $this->authorize($bot, false)) {
            return;
        }

        $lang = BotLang::getLang($bot);

        if (! $bot->isCallbackQuery()) {
            return;
        }

        $data = $bot->callbackQuery()->data;
        if (! str_starts_with($data, 'set_role:')) {
            return;
        }

        $role = explode(':', $data)[1];
        $this->acknowledgeCallback($bot);

        if ($role === 'back') {
            $this->managePool($bot);

            return;
        }

        $actor = User::where('telegram_id', $bot->userId())->first();
        // Role restriction: only superadmin can assign admin/superadmin
        if (Role::isAdministrative($role) && $actor?->role !== 'superadmin') {
            $this->sendConversationMessage($bot, __('bot.adm_role_restricted', [], $lang));
            $this->managePool($bot);

            return;
        }

        $user = User::find($this->editingUserId);
        if (! $user) {
            $this->sendConversationMessage($bot, __('bot.adm_user_not_found', [], $lang));
            $this->end();

            return;
        }

        $roleModel = Role::where('name', $role)->first();
        if (! $roleModel) {
            $this->sendConversationMessage($bot, __('bot.adm_role_not_found', ['role' => $role], $lang));
            $this->end();

            return;
        }

        try {
            app(\App\Services\UserAdministration::class)->update($actor, $user->id, ['role_id' => $roleModel->id]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->sendConversationMessage($bot, implode("\n", \Illuminate\Support\Arr::flatten($e->errors())));

            return;
        } catch (\Throwable $error) {
            $this->sendConversationMessage($bot, app(\App\Services\TelegramOperationErrors::class)->message($error, 'bot.adm_role_restricted', $lang, 'user.role'));

            return;
        }

        $roleLabels = [
            'superadmin' => __('bot.adm_role_superadmin', [], $lang),
            'admin' => __('bot.adm_role_admin', [], $lang),
            'supplier' => __('bot.adm_role_supplier', [], $lang),
            'approver' => __('bot.adm_role_approver', [], $lang),
            'requester' => __('bot.adm_role_requester', [], $lang),
        ];
        $roleLabel = $roleLabels[$role] ?? $role;

        $this->sendConversationMessage(
            $bot,
            __('bot.adm_role_changed', ['name' => htmlspecialchars($user->full_name), 'role' => $roleLabel], $lang),
            parse_mode: 'HTML'
        );
        $this->next('handleSetTitle');
    }

    public function handleSetTitle(Nutgram $bot)
    {
        if (! $this->authorize($bot, false)) {
            return;
        }

        $lang = BotLang::getLang($bot);

        if (! $bot->message()?->text) {
            return;
        }

        $text = trim($bot->message()->text);

        if ($text !== '/skip' && $this->editingUserId) {
            $user = User::find($this->editingUserId);
            if ($user) {
                $actor = User::where('telegram_id', $bot->userId())->first();
                if (! $actor) {
                    return;
                }
                try {
                    app(\App\Services\UserAdministration::class)->update($actor, $user->id, ['title' => $text]);
                } catch (\Throwable $error) {
                    $this->sendConversationMessage($bot, app(\App\Services\TelegramOperationErrors::class)->message($error, 'bot.adm_role_restricted', $lang, 'user.title'));

                    return;
                }
                $this->sendConversationMessage($bot, __('bot.adm_title_saved', ['title' => htmlspecialchars($text)], $lang), parse_mode: 'HTML');
            }
        } else {
            $this->sendConversationMessage($bot, __('bot.adm_skipped', [], $lang));
        }

        $this->askManageProjects($bot);
    }

    protected function askManageProjects(Nutgram $bot)
    {
        $lang = BotLang::getLang($bot);

        $keyboard = InlineKeyboardMarkup::make()
            ->addRow(
                InlineKeyboardButton::make(__('bot.adm_ask_projects_btn', [], $lang), callback_data: 'adm:user_projects'),
                InlineKeyboardButton::make(__('bot.adm_home_btn', [], $lang), callback_data: 'adm:back_home')
            );

        $this->sendConversationMessage($bot, __('bot.adm_ask_projects_msg', [], $lang), reply_markup: $keyboard);
        $this->next('handleManageProjectsChoice');
    }

    public function handleManageProjectsChoice(Nutgram $bot)
    {
        if (! $this->authorize($bot, false)) {
            return;
        }

        if (! $bot->isCallbackQuery()) {
            return;
        }
        $data = $bot->callbackQuery()->data;
        $this->acknowledgeCallback($bot);

        if ($data === 'adm:user_projects') {
            $this->manageUserProjects($bot);
        } else {
            $this->start($bot);
        }
    }

    protected function manageUserProjects(Nutgram $bot)
    {
        $lang = BotLang::getLang($bot);

        $user = User::find($this->editingUserId);
        if (! $user) {
            $this->start($bot);

            return;
        }

        $projects = Project::all();
        $userProjects = $user->projects()->pluck('projects.id')->toArray();
        $this->projectMenuUserId = $user->id;
        $this->projectMenuToken = bin2hex(random_bytes(12));

        $keyboard = InlineKeyboardMarkup::make();
        foreach ($projects as $project) {
            $hasAccess = in_array($project->id, $userProjects);
            $status = $hasAccess ? '✅' : '❌';
            $keyboard->addRow(
                InlineKeyboardButton::make(
                    "{$status} {$project->name}",
                    callback_data: "up_toggle:{$this->projectMenuToken}:{$project->id}:".($hasAccess ? '0' : '1')
                )
            );
        }
        $keyboard->addRow(InlineKeyboardButton::make(__('bot.adm_back_to_user_btn', [], $lang), callback_data: "pool_edit:{$user->id}"));
        $keyboard->addRow(InlineKeyboardButton::make(__('bot.adm_home_main_btn', [], $lang), callback_data: 'adm:back_home'));

        $this->sendConversationMessage(
            $bot,
            __('bot.adm_user_proj_header', ['name' => htmlspecialchars($user->full_name)], $lang),
            parse_mode: 'HTML',
            reply_markup: $keyboard
        );
        $this->next('handleUserProjectToggle');
    }

    public function handleUserProjectToggle(Nutgram $bot)
    {
        if (! $this->authorize($bot, false)) {
            return;
        }

        $lang = BotLang::getLang($bot);

        if (! $bot->isCallbackQuery()) {
            return;
        }
        $data = $bot->callbackQuery()->data;

        if ($data === 'adm:back_home') {
            $this->acknowledgeCallback($bot);
            $this->start($bot);

            return;
        }

        if (str_starts_with($data, 'pool_edit:')) {
            $this->acknowledgeCallback($bot);
            $this->handlePoolEdit($bot);

            return;
        }

        if (! str_starts_with($data, 'up_toggle:')) {
            return;
        }

        $parts = explode(':', $data);
        if (count($parts) !== 4 || $this->projectMenuToken === null
            || $this->projectMenuUserId !== $this->editingUserId
            || ! hash_equals($this->projectMenuToken, $parts[1])
            || ! ctype_digit($parts[2]) || ! in_array($parts[3], ['0', '1'], true)) {
            $this->acknowledgeCallback($bot, text: __('bot.cb_creation_button_expired', [], $lang), show_alert: true);

            return;
        }
        $projectId = (int) $parts[2];
        $user = User::find($this->editingUserId);

        if ($user) {
            $actor = User::where('telegram_id', $bot->userId())->first();
            if (! $actor) {
                return;
            }
            try {
                app(\App\Services\UserAdministration::class)->toggleProject($actor, $user->id, $projectId, $parts[3] === '1');
            } catch (\Illuminate\Validation\ValidationException $e) {
                $this->acknowledgeCallback($bot);
                $this->sendConversationMessage($bot, implode("\n", \Illuminate\Support\Arr::flatten($e->errors())));

                return;
            } catch (\Throwable $error) {
                $this->acknowledgeCallback($bot, text: app(\App\Services\TelegramOperationErrors::class)->message($error, 'bot.adm_role_restricted', $lang, 'user.project'), show_alert: true);

                return;
            }
            $this->acknowledgeCallback($bot, text: __('bot.adm_access_toggled', [], $lang));
            $this->manageUserProjects($bot);
        }
    }

    // ── Statistics ───────────────────────────────────────────────────

    protected function showStats(Nutgram $bot)
    {
        $lang = BotLang::getLang($bot);
        $admin = User::where('telegram_id', $bot->userId())->firstOrFail();

        // Status counts, money and "needs attention" come from DashboardMetrics —
        // the same calculation as the website dashboard, so the numbers match.
        $metrics = app(\App\Services\DashboardMetrics::class)->forUser($admin);

        $totalUsers = User::count();
        $approverCount = User::whereHas('roleRelation', fn ($q) => $q->whereIn('name', \App\Services\ApprovalParticipantPolicy::ROLES))->count();

        $msg = __('bot.adm_stats_header', [], $lang)."\n\n";
        $msg .= __('bot.adm_users_count', ['total' => $totalUsers, 'approvers' => $approverCount], $lang)."\n\n";
        $msg .= e(app(\App\Services\TelegramStatistics::class)->report($admin, []))."\n";

        $attention = array_filter([
            'stuck-approval' => [$metrics['attention']['stuckApproval'], 'bot.adm_attention_stuck'],
            'overdue-supply' => [$metrics['attention']['overdueSupply'], 'bot.adm_attention_supply'],
            'overdue-payment' => [$metrics['attention']['overduePayment'], 'bot.adm_attention_payment'],
        ], fn ($row) => $row[0] > 0);
        if ($attention) {
            $msg .= "\n".__('bot.adm_red_flags', [], $lang)."\n";
            foreach ($attention as $filter => [$count, $label]) {
                $msg .= '   • '.__($label, ['count' => $count], $lang)."\n";
                $msg .= '     '.e(route('requests', ['attention' => $filter]))."\n";
            }
        }

        // Approved = approved or already paid, as on the website.
        $approvedStatuses = RequestStatus::FINANCIAL;
        $projects = Project::withCount(['approvalRequests as total_count'])
            ->withCount(['approvalRequests as approved_count' => function ($q) use ($approvedStatuses) {
                $q->whereIn('status', $approvedStatuses);
            }])
            ->get();
        $projectSums = ApprovalRequest::whereIn('status', $approvedStatuses)->whereNotNull('currency')
            ->selectRaw('project_id, currency, SUM(total_price) as total')
            ->groupBy('project_id', 'currency')->orderBy('currency')->get()->groupBy('project_id');

        if ($projects->isNotEmpty()) {
            $msg .= "\n".__('bot.adm_by_projects', [], $lang)."\n";
            foreach ($projects as $project) {
                $projectSum = $projectSums->get($project->id, collect())
                    ->filter(fn ($row) => (float) $row->getAttribute('total') > 0)
                    ->map(fn ($row) => \App\Support\TelegramFormat::amount($row->getAttribute('total')).' '.e($row->currency))
                    ->implode('; ');
                $safeProjectName = e($project->name);
                $msg .= "   • {$safeProjectName}: {$project->getAttribute('approved_count')}/{$project->getAttribute('total_count')}";
                if ($projectSum !== '') {
                    $msg .= ' | '.$projectSum;
                }
                $msg .= "\n";
            }
        }

        $this->sendReportPages($bot, $msg);
        $this->sendMenu($bot);
        $this->end();
    }

    // ── All Requests ─────────────────────────────────────────────────

    protected function showAllRequests(Nutgram $bot)
    {
        $lang = BotLang::getLang($bot);

        $requests = ApprovalRequest::with(['project', 'applicant'])
            ->orderByDesc('created_at')
            ->limit(15)
            ->get();

        if ($requests->isEmpty()) {
            $this->sendConversationMessage($bot, __('bot.adm_no_requests', [], $lang));
            $this->start($bot);

            return;
        }

        $statusLabels = [
            RequestStatus::APPROVAL_PAUSED => __('notifications.approval_paused', [], $lang),
            RequestStatus::DRAFT => '📝',
            RequestStatus::PENDING_APPROVAL => '⏳',
            RequestStatus::PENDING_SUPPLY => '📦',
            RequestStatus::APPROVED => '✅',
            RequestStatus::REJECTED => '❌',
        ];

        $msg = __('bot.adm_last_requests', ['count' => $requests->count()], $lang)."\n\n";

        foreach ($requests as $req) {
            $status = $statusLabels[$req->status] ?? '❓';
            $projectName = e($req->project->name ?? 'N/A');
            $applicantName = $req->applicant
                ? ($req->applicant->full_name ?? __('bot.adm_unknown', [], $lang))
                : __('bot.adm_unknown', [], $lang);
            $amount = $req->total_price
                ? \App\Support\TelegramFormat::money($req->total_price, $req->currency)
                : '—';

            $isDelayed = false;
            if ($req->status === RequestStatus::PENDING_APPROVAL) {
                $pendingLevel = $req->approvals()->where('status', 'pending')->first();
                if ($pendingLevel && $pendingLevel->notified_at && $pendingLevel->notified_at < now()->subHours(24)) {
                    $isDelayed = true;
                }
            } elseif ($req->status === RequestStatus::PENDING_SUPPLY && $req->updated_at < now()->subHours(24)) {
                $isDelayed = true;
            } elseif ($req->status === RequestStatus::APPROVED && $req->updated_at < now()->subHours(48)) {
                $hasUnpaid = $req->tranches()->where('status', 'pending')->exists();
                if ($hasUnpaid) {
                    $isDelayed = true;
                }
            }

            $delayIcon = $isDelayed ? '🚩 ' : '';

            $msg .= "{$status} {$delayIcon}<b>#{$req->id}</b> | {$projectName}\n";
            $msg .= '   📌 '.e($req->name).' | 👤 '.e($applicantName)."\n";
            $msg .= "   💰 {$amount} | 📅 {$req->created_at->format('d.m.Y')}\n\n";
        }

        $this->sendReportPages($bot, $msg);
        $this->sendMenu($bot);
        $this->end();
    }

    // ── Logs ─────────────────────────────────────────────────────────

    protected function showLogs(Nutgram $bot)
    {
        $lang = BotLang::getLang($bot);

        // Same journal as the website's «Журнал решений», including decisions of
        // earlier versions and deleted requests.
        $recentActions = collect(app(\App\Services\ApprovalDecisionHistory::class)
            ->paginate(new \Illuminate\Http\Request)->items())->take(15);

        if ($recentActions->isEmpty()) {
            $this->sendConversationMessage($bot, __('bot.adm_no_logs', [], $lang));
            $this->start($bot);

            return;
        }

        $msg = __('bot.adm_logs_header', [], $lang)."\n\n";

        foreach ($recentActions as $action) {
            $approverName = e($action['approver']['full_name'] ?? __('bot.adm_unknown', [], $lang));
            $statusIcon = $action['status'] === 'approved' ? '✅' : '❌';
            $requestId = $action['request']['id'] ?? '—';

            $msg .= "{$statusIcon} <b>#{$requestId}</b> | {$approverName} | Lv.{$action['level']}\n";
            $msg .= '   📅 '.($action['action_date'] ?? '—');
            if ($action['comment']) {
                $msg .= ' | 💬 '.e($action['comment']);
            }
            $msg .= "\n\n";
        }

        $this->sendReportPages($bot, $msg);
        $this->sendMenu($bot);
        $this->end();
    }

    private function sendReportPages(Nutgram $bot, string $html): void
    {
        foreach (app(\App\Services\TelegramHtmlMessage::class)->pages($html) as $page) {
            $this->sendConversationMessage($bot, $page, parse_mode: 'HTML');
        }
    }

    // ── Projects Management ──────────────────────────────────────────

    protected function manageProjects(Nutgram $bot)
    {
        $lang = BotLang::getLang($bot);
        $projects = Project::all();

        $keyboard = InlineKeyboardMarkup::make();
        foreach ($projects as $project) {
            $count = ApprovalRequest::where('project_id', $project->id)->count();
            $keyboard->addRow(
                InlineKeyboardButton::make(
                    "📁 {$project->name} ({$count})",
                    callback_data: "proj_del:{$project->id}"
                )
            );
        }
        $keyboard->addRow(InlineKeyboardButton::make(__('bot.adm_add_proj_btn', [], $lang), callback_data: 'proj_del:add'));
        $keyboard->addRow(InlineKeyboardButton::make(__('bot.adm_back_btn', [], $lang), callback_data: 'proj_del:back'));

        $this->sendConversationMessage($bot, __('bot.adm_proj_header', [], $lang), parse_mode: 'HTML', reply_markup: $keyboard);
        $this->next('handleProjectAction');
    }

    public function handleProjectAction(Nutgram $bot)
    {
        if (! $this->authorize($bot, false)) {
            return;
        }

        $lang = BotLang::getLang($bot);

        if (! $bot->isCallbackQuery()) {
            return;
        }

        $data = $bot->callbackQuery()->data;
        if (! str_starts_with($data, 'proj_del:')) {
            return;
        }

        $value = explode(':', $data)[1];
        $this->acknowledgeCallback($bot);

        if ($value === 'back') {
            $this->start($bot);

            return;
        }

        if ($value === 'add') {
            $this->sendConversationMessage($bot, __('bot.adm_add_proj_prompt', [], $lang));
            $this->next('handleAddProject');

            return;
        }

        $projectId = (int) $value;
        $project = Project::find($projectId);
        if (! $project) {
            $this->sendConversationMessage($bot, __('bot.adm_proj_not_found', [], $lang));
            $this->manageProjects($bot);

            return;
        }

        $count = ApprovalRequest::where('project_id', $projectId)->count();
        $keyboard = InlineKeyboardMarkup::make()
            ->addRow(
                InlineKeyboardButton::make(__('bot.adm_delete_proj_btn', [], $lang), callback_data: "proj_confirm_del:{$projectId}"),
                InlineKeyboardButton::make(__('bot.adm_back_btn', [], $lang), callback_data: 'proj_confirm_del:back')
            );

        $this->sendConversationMessage(
            $bot,
            __('bot.adm_proj_card', ['name' => e($project->name), 'count' => $count], $lang),
            parse_mode: 'HTML',
            reply_markup: $keyboard
        );
        $this->next('handleConfirmDelete');
    }

    public function handleConfirmDelete(Nutgram $bot)
    {
        if (! $this->authorize($bot, false)) {
            return;
        }

        $lang = BotLang::getLang($bot);

        if (! $bot->isCallbackQuery()) {
            return;
        }

        $data = $bot->callbackQuery()->data;
        if (! str_starts_with($data, 'proj_confirm_del:')) {
            return;
        }

        $value = explode(':', $data)[1];
        $this->acknowledgeCallback($bot);

        if ($value === 'back') {
            $this->manageProjects($bot);

            return;
        }

        $project = Project::find((int) $value);
        if ($project) {
            $name = $project->name;
            try {
                $actor = User::where('telegram_id', $bot->userId())->firstOrFail();
                $deleted = app(\App\Services\DirectoryDeletion::class)->project($project->id, $actor);
            } catch (\Throwable $error) {
                $this->sendConversationMessage($bot, app(\App\Services\TelegramOperationErrors::class)->message($error, 'bot.adm_no_access', $lang, 'project.delete'));

                return;
            }
            $this->sendConversationMessage($bot, __('bot.'.($deleted ? 'adm_proj_deleted' : 'adm_proj_archived'), ['name' => e($name)], $lang), parse_mode: 'HTML');
        }

        $this->manageProjects($bot);
    }

    // ── Suppliers Management ──────────────────────────────────────────

    protected function manageSuppliers(Nutgram $bot)
    {
        $lang = BotLang::getLang($bot);
        $suppliers = Supplier::orderBy('name')->limit(50)->get();

        $keyboard = InlineKeyboardMarkup::make();
        foreach ($suppliers as $sup) {
            $label = "🏢 {$sup->name}";
            if ($sup->inn) {
                $label .= __('bot.adm_supplier_inn', ['inn' => $sup->inn], $lang);
            }
            $keyboard->addRow(InlineKeyboardButton::make($label, callback_data: "sup_del:{$sup->id}"));
        }
        $keyboard->addRow(InlineKeyboardButton::make(__('bot.adm_add_sup_btn', [], $lang), callback_data: 'sup_del:add'));
        $keyboard->addRow(InlineKeyboardButton::make(__('bot.adm_back_btn', [], $lang), callback_data: 'sup_del:back'));

        $this->sendConversationMessage($bot, __('bot.adm_sup_header', [], $lang), parse_mode: 'HTML', reply_markup: $keyboard);
        $this->next('handleSupplierAction');
    }

    public function handleSupplierAction(Nutgram $bot)
    {
        if (! $this->authorize($bot, true)) {
            return;
        }

        $lang = BotLang::getLang($bot);

        if (! $bot->isCallbackQuery()) {
            return;
        }

        $data = $bot->callbackQuery()->data;
        if (! str_starts_with($data, 'sup_del:') && ! str_starts_with($data, 'sup_confirm:')) {
            return;
        }

        $value = explode(':', $data)[1];
        $this->acknowledgeCallback($bot);

        if ($value === 'back') {
            $this->pendingSupplierDeletionId = null;
            $this->start($bot);

            return;
        }

        if ($value === 'add') {
            $this->sendConversationMessage($bot, __('bot.adm_add_sup_prompt', [], $lang), parse_mode: 'HTML');
            $this->next('handleAddSupplier');

            return;
        }

        $supId = (int) $value;
        $sup = Supplier::find($supId);
        if ($sup) {
            $name = $sup->name;
            if (! str_starts_with($data, 'sup_confirm:')) {
                $this->pendingSupplierDeletionId = $supId;
                $this->sendConversationMessage($bot, __('bot.supplier_delete_confirm', ['name' => htmlspecialchars($name)], $lang), parse_mode: 'HTML',
                    reply_markup: InlineKeyboardMarkup::make()->addRow(
                        InlineKeyboardButton::make(__('bot.supplier_delete_action', [], $lang), callback_data: 'sup_confirm:'.$supId),
                        InlineKeyboardButton::make(__('bot.cancel_btn', [], $lang), callback_data: 'sup_del:back')));

                return;
            }
            if ($this->pendingSupplierDeletionId !== $supId) {
                return;
            }
            try {
                app(\App\Services\DirectoryDeletion::class)->supplier($supId, User::where('telegram_id', $bot->userId())->firstOrFail());
                $this->pendingSupplierDeletionId = null;
                $this->sendConversationMessage($bot, __('bot.adm_sup_deleted', ['name' => htmlspecialchars($name)], $lang), parse_mode: 'HTML');
            } catch (\Throwable $error) {
                $this->sendConversationMessage($bot, app(\App\Services\TelegramOperationErrors::class)->message($error, 'bot.operation_access_changed', $lang, 'supplier.delete'));
            }
        }

        $this->manageSuppliers($bot);
    }

    public function handleAddSupplier(Nutgram $bot)
    {
        if (! $this->authorize($bot, true)) {
            return;
        }

        $lang = BotLang::getLang($bot);
        $text = trim($bot->message()->text ?? '');

        if (! $text) {
            $this->sendConversationMessage($bot, __('bot.adm_sup_enter_name', [], $lang));

            return;
        }

        $parts = explode(',', $text);
        $name = trim($parts[0]);
        $inn = isset($parts[1]) ? trim($parts[1]) : null;

        if (strlen($name) < 2) {
            $this->sendConversationMessage($bot, __('bot.adm_sup_too_short', [], $lang));

            return;
        }

        if ($error = \App\Support\SupplierRules::error(compact('name', 'inn'))) {
            $this->sendConversationMessage($bot, $error);

            return;
        }
        try {
            app(\App\Services\SupplierDirectory::class)->resolve(['name' => $name] + ($inn !== null && $inn !== '' ? ['inn' => $inn] : []));
        } catch (\Illuminate\Validation\ValidationException) {
            $this->sendConversationMessage($bot, __('bot.supplier_identity_conflict', [], $lang));

            return;
        }
        $this->sendConversationMessage($bot, __('bot.adm_sup_saved', ['name' => e($name)], $lang), parse_mode: 'HTML');
        $this->manageSuppliers($bot);
    }

    public function handleAddProject(Nutgram $bot)
    {
        if (! $this->authorize($bot, false)) {
            return;
        }

        $lang = BotLang::getLang($bot);

        if (! $bot->message()?->text) {
            $this->sendConversationMessage($bot, __('bot.adm_enter_proj_name', [], $lang));

            return;
        }

        $name = trim($bot->message()->text);
        if (strlen($name) < 2) {
            $this->sendConversationMessage($bot, __('bot.adm_proj_too_short', [], $lang));

            return;
        }

        $actor = User::where('telegram_id', $bot->userId())->firstOrFail();
        $created = \Illuminate\Support\Facades\DB::transaction(function () use ($actor, $name) {
            app(\App\Services\UserAdministration::class)->lockAuthorizedAdministrator($actor);
            if (Project::nameIsTaken($name)) {
                return false;
            }
            Project::create(['name' => $name]);

            return true;
        });
        if (! $created) {
            $this->sendConversationMessage($bot, __('bot.adm_proj_exists', ['name' => e($name)], $lang), parse_mode: 'HTML');
            $this->manageProjects($bot);

            return;
        }

        $this->sendConversationMessage($bot, __('bot.adm_proj_created', ['name' => e($name)], $lang), parse_mode: 'HTML');
        $this->manageProjects($bot);
    }

    private function authorize(Nutgram $bot, bool $allowSupplier = false): bool
    {
        $actor = User::where('telegram_id', $bot->userId())->first();
        if ($actor?->isApproved() && ($actor->isAdmin() || ($allowSupplier && $actor->role === 'supplier'))) {
            return true;
        }
        $this->sendConversationMessage($bot, __('bot.adm_no_access', [], $actor->lang ?? 'ru'));
        $this->end();

        return false;
    }
}
