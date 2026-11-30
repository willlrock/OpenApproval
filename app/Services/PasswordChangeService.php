<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class PasswordChangeService
{
    public function usesLegacyPassword(User $user): bool
    {
        return $user->password && \Illuminate\Support\Facades\Cache::remember(
            'legacy-password:'.hash('sha256', $user->password), 86400,
            fn () => Hash::check('admin123', $user->password),
        );
    }

    public function mustChange(User $user): bool
    {
        return $user->password_change_required || $this->usesLegacyPassword($user);
    }

    public function notice(User $user): ?array
    {
        if (! $this->mustChange($user)) {
            return null;
        }

        // Temporary and legacy credentials never grant access to business pages.
        User::whereKey($user->id)->where('password', $user->getRawOriginal('password'))->whereNull('password_change_due_at')->update([
            'password_change_required' => true,
            'password_change_due_at' => now(),
        ]);
        $user->refresh();
        if (! $user->password_change_required || ! $user->password_change_due_at) {
            return null;
        }

        return [
            'deadline' => $user->password_change_due_at->format('d.m.Y H:i'),
            'overdue' => $user->password_change_due_at->isPast(),
        ];
    }

    /**
     * Set a new password and revoke everything the old one granted. Call inside
     * the caller's transaction with the user row locked. $temporary marks an
     * administrator-issued password that must be changed at the next login.
     */
    public function replace(User $user, string $password, bool $temporary = false, ?string $keepSessionId = null): void
    {
        $user->forceFill([
            'password' => $password,
            'password_change_required' => $temporary,
            'password_change_due_at' => null,
        ])->save();
        $this->revokeCredentials($user, $keepSessionId);
    }

    /** Sign out other sessions and invalidate remember-me, recovery and Telegram-link tokens. */
    public function revokeCredentials(User $user, ?string $keepSessionId = null): void
    {
        $user->forceFill([
            'remember_token' => Str::random(60),
            'telegram_link_token_hash' => null,
            'telegram_link_expires_at' => null,
        ])->save();
        \Illuminate\Support\Facades\DB::table('web_password_recoveries')->where('user_id', $user->id)->delete();
        \Illuminate\Support\Facades\DB::table('sessions')->where('user_id', $user->id)
            ->when($keepSessionId, fn ($query, $id) => $query->where('id', '!=', $id))->delete();
    }

    public function temporaryPassword(): string
    {
        return Str::password(20, symbols: false);
    }
}
