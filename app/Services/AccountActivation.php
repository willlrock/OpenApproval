<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AccountActivation
{
    public function update(User $actor, int $id, bool $active, bool $telegramBlockedOnly = false): void
    {
        $administration = app(UserAdministration::class);
        $administration->transaction($actor, $id, function (User $user) use ($actor, $id, $active, $telegramBlockedOnly, $administration) {
            $administration->assertCanChangeAccess($actor, $user);

            if (! $active && $actor->id === $user->id) {
                throw ValidationException::withMessages(['is_active' => 'Нельзя деактивировать собственный аккаунт.']);
            }

            if (! $active && $telegramBlockedOnly && ! $user->hasBlockedTelegramBot()) {
                throw ValidationException::withMessages(['is_active' => 'Блокировка бота больше не подтверждается. Обновите список пользователей.']);
            }

            $administration->protectLastAdministrator($user, $user->role_id, $user->account_status, $active);

            $audit = app(UserAccessAuditTrail::class);
            $previous = $audit->snapshot($user);
            $wasActive = $user->is_active;
            $user->is_active = $active;
            if (! $active) {
                $user->remember_token = Str::random(60);
                $user->forceFill(['telegram_link_token_hash' => null, 'telegram_link_expires_at' => null]);
                DB::table('web_password_recoveries')->where('user_id', $user->id)->delete();
            }
            $user->save();
            $audit->record($actor, $user, $previous);
            app(TelegramBroadcastService::class)->cancelIfSenderIneligible($user);
            app(AuthorRequestCancellation::class)->accessChanged($user, $actor, $user->role_id, $wasActive);
            app(ApprovalRouteRecovery::class)->accessChanged($user, $actor);

            if (! $active && config('session.driver') === 'database') {
                DB::connection(config('session.connection'))
                    ->table(config('session.table', 'sessions'))->where('user_id', $id)->delete();
            }
        });
    }
}
