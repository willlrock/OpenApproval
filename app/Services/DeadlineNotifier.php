<?php

namespace App\Services;

use App\Models\ApprovalRequest;
use App\Models\Role;
use App\Models\User;
use App\Support\RequestStatus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use SergiX44\Nutgram\Nutgram;

class DeadlineNotifier
{
    public function __construct(private Nutgram $bot) {}

    /**
     * Шлёт сообщение пользователю в Telegram. Возвращает true если успешно.
     * Молча проглатывает любые ошибки (заблокированный бот, нет telegram_id и т.д.) —
     * ошибка одного получателя не должна валить весь job.
     */
    public function send(User $user, string $textKey, array $params = [], ?callable $eligible = null): bool
    {
        // Jobs can hold an account loaded before its access was revoked.
        $user = $user->fresh();
        if (! $user?->isApproved() || empty($user->telegram_id)) {
            return false;
        }

        $lang = $user->lang ?? 'ru';
        if (array_key_exists('days', $params)) {
            $days = max(0, (int) $params['days']);
            $params['timing'] = __('notifications.'.match ($days) {
                0 => 'deadline_today',
                1 => 'deadline_tomorrow',
                default => 'deadline_in_days',
            }, ['days' => $days], $lang);
        }
        if (isset($params['deadline_kind'])) {
            $params['type'] = __('notifications.deadline_type_'.$params['deadline_kind'], [], $lang);
        }
        $pages = app(TelegramNotificationMessage::class)->translatedPages($textKey, $params, $lang);
        $keyboard = null;
        if (str_starts_with($textKey, 'bot.dl_') && ! empty($params['id'])) {
            $keyboard = \SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup::make()->addRow(
                \SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton::make(
                    __('notifications.open_request', [], $lang), url: route('requests.detail', $params['id'])
                )
            );
        }

        try {
            $sent = false;
            $day = today();
            foreach ($pages as $index => $page) {
                $user = $user->fresh();
                if (! $user?->isApproved() || empty($user->telegram_id) || ($eligible && ! $eligible($user))) {
                    return false;
                }
                $key = 'deadline-delivery:'.hash('sha256', json_encode([
                    $day->toDateString(), $user->id, $textKey, $params['id'] ?? null,
                    $params['tranche_id'] ?? null, $params['approval_id'] ?? null, $params['deadline_kind'] ?? null, $index,
                ], JSON_THROW_ON_ERROR));
                // Keep the claim for the day even if Telegram times out after receiving it.
                if (! Cache::add($key, true, $day->copy()->addDay())) {
                    continue;
                }
                $this->bot->sendMessage(
                    text: $page,
                    chat_id: $user->telegram_id,
                    parse_mode: 'HTML',
                    reply_markup: $index === array_key_last($pages) ? $keyboard : null,
                );
                $sent = true;
                app(TelegramBotAvailability::class)->recordSuccess($user);
            }

            return $sent;
        } catch (\Throwable $e) {
            $blocked = $user && app(TelegramBotAvailability::class)->recordFailure($user, $e);
            // Логирование само может упасть (например, нет прав на laravel.log).
            // Не дадим этому уронить весь job — глотаем любую ошибку логгера.
            try {
                Log::warning('DeadlineNotifier send failed', [
                    'user_id' => $user->id,
                    'key' => $textKey,
                    'error_type' => $e::class,
                    'error_code' => $e->getCode(),
                    'reason' => $blocked ? 'bot_blocked' : null,
                ]);
            } catch (\Throwable) {
                // ignore
            }

            return false;
        }
    }

    /**
     * Шлёт всем пользователям с одной из перечисленных ролей.
     * Используется для эскалации/массовых уведомлений (фин.директор, админы и т.д.).
     */
    public function sendToRoles(array $roleNames, string $textKey, array $params = [], ?int $projectId = null): int
    {
        $sent = 0;
        $users = User::query()
            ->whereHas('roleRelation', fn ($q) => $q->whereIn('name', $roleNames))
            ->whereNotNull('telegram_id')
            ->where('account_status', 'approved')->where('is_active', true)
            ->when($projectId !== null, fn ($q) => $q->where(function ($q) use ($projectId) {
                $q->whereHas('roleRelation', fn ($role) => $role->whereIn('name', Role::ADMINISTRATIVE))
                    ->orWhereHas('projects', fn ($project) => $project->where('projects.id', $projectId));
            }))
            ->get();

        foreach ($users as $user) {
            $eligible = fn (User $recipient) => $recipient->hasRole($roleNames)
                && ($projectId === null || $recipient->isAdmin()
                    || $recipient->projects()->where('projects.id', $projectId)->exists());
            if ($this->send($user, $textKey, $params, $eligible)) {
                $sent++;
            }
        }

        return $sent;
    }

    public function sendToSupplyParticipants(ApprovalRequest $request, array $params, bool $overdue = false): int
    {
        $request->loadMissing(['applicant', 'supplyApplicant']);
        $recipients = User::whereHas('roleRelation', fn ($q) => $q->where('name', 'supplier'))
            ->where('account_status', 'approved')->where('is_active', true)->get()
            ->merge(collect([$request->applicant, $request->supplyApplicant])->filter())->unique('id');
        $sent = 0;
        foreach ($recipients as $recipient) {
            $key = $overdue ? 'bot.dl_overdue_supply'
                : ($recipient->isSupplyDirector() ? 'bot.dl_supply_warn_supplier' : 'bot.dl_supply_warn_applicant');
            $eligible = function (User $user) use ($request): bool {
                $current = $request->fresh();

                return $current && in_array($current->status, RequestStatus::FINANCIAL, true)
                    && $current->deadline_from_supplier && ! $current->factual_delivery_date
                    && ($user->hasRole('supplier') || in_array($user->id, [$current->applicant_id, $current->supply_applicant_id], true))
                    && app(ApprovalRequestAccess::class)->canView($current, $user);
            };
            if ($this->send($recipient, $key, $params, $eligible)) {
                $sent++;
            }
        }

        return $sent;
    }
}
