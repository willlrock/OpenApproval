<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Fortify\TwoFactorAuthenticatable;

class User extends Authenticatable
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasFactory, Notifiable, TwoFactorAuthenticatable;

    protected $attributes = ['is_active' => true];

    /** Fortify validates a cached user before calling this method. Recheck under the row lock. */
    public function replaceRecoveryCode($code)
    {
        $this->getConnection()->transaction(function () use ($code) {
            $user = $this->newQuery()->lockForUpdate()->find($this->getKey());
            if (! $user || ! $user->isApproved() || ! $user->hasEnabledTwoFactorAuthentication()
                || $user->two_factor_secret !== $this->two_factor_secret || $user->password !== $this->password
                || ! $user->two_factor_recovery_codes) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'recovery_code' => __('The provided two factor recovery code was invalid.'),
                ]);
            }
            $codes = $user->recoveryCodes();
            $index = array_search($code, $codes, true);
            if ($index === false) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'recovery_code' => __('The provided two factor recovery code was invalid.'),
                ]);
            }
            $codes[$index] = \Laravel\Fortify\RecoveryCode::generate();
            $user->forceFill(['two_factor_recovery_codes' => \Laravel\Fortify\Fortify::currentEncrypter()
                ->encrypt(json_encode($codes, JSON_THROW_ON_ERROR))])->save();
            $this->setAttribute('two_factor_recovery_codes', $user->two_factor_recovery_codes);
            \Laravel\Fortify\Events\RecoveryCodeReplaced::dispatch($user, $code);
        });
    }

    public function scopeSearch(\Illuminate\Database\Eloquent\Builder $query, string $term, bool $includePhone = false): void
    {
        $lower = 'LOWER';
        $connection = $this->getConnection();
        if ($connection->getDriverName() === 'sqlite') {
            $connection->getPdo()->sqliteCreateFunction('teg_user_lower', fn ($value) => mb_strtolower($value ?? ''), 1);
            $lower = 'teg_user_lower';
        }
        $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($term)).'%';
        $query->where(function ($query) use ($lower, $pattern, $term, $includePhone) {
            $query->whereRaw($lower."(full_name) LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw($lower."(username) LIKE ? ESCAPE '!'", [$pattern]);
            if ($includePhone && preg_match('/^[+\d\s().-]+$/u', trim($term))) {
                $digits = preg_replace('/\D/', '', $term);
                if ($digits !== '') {
                    $query->orWhere('phone_normalized', 'like', '%'.$digits.'%')
                        ->orWhereRaw("REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(phone, '+', ''), ' ', ''), '-', ''), '(', ''), ')', ''), '.', '') LIKE ?", ['%'.$digits.'%']);
                }
            }
        });
    }

    public function setPhoneAttribute(?string $value): void
    {
        $this->attributes['phone'] = $value === null ? null : trim($value);
        $this->attributes['phone_normalized'] = \App\Support\PhoneNumber::canonical($value);
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'telegram_id',
        'username',
        'full_name',
        'title',
        'phone',
        'password',
        'role_id',
        'lang',
        'signature_path',
        'account_status',
        'is_active',
        'password_change_required',
        'password_change_due_at',
    ];

    public function getFirstNameAttribute(): string
    {
        return explode(' ', $this->full_name ?? '')[0] ?? '';
    }

    public function getLastNameAttribute(): string
    {
        $parts = explode(' ', $this->full_name ?? '');

        return $parts[1] ?? ($parts[0] ?? '');
    }

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'remember_token',
        'telegram_link_token_hash',
        'phone_normalized',
        'registration_token',
        'registration_rejection_reason',
        'telegram_bot_blocked_at',
    ];

    /** @return array{password: 'hashed', is_active: 'boolean', role_id: 'integer', two_factor_confirmed_at: 'datetime', password_change_required: 'boolean', password_change_due_at: 'immutable_datetime', telegram_link_expires_at: 'immutable_datetime', telegram_bot_blocked_at: 'immutable_datetime'} */
    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'is_active' => 'boolean',
            'role_id' => 'integer',
            'two_factor_confirmed_at' => 'datetime',
            'password_change_required' => 'boolean',
            'password_change_due_at' => 'immutable_datetime',
            'telegram_link_expires_at' => 'immutable_datetime',
            'telegram_bot_blocked_at' => 'immutable_datetime',
        ];
    }

    // ── СТАТУСЫ АККАУНТА ─────────────────────────────────────────────────────

    public function isApproved(): bool
    {
        return $this->is_active && $this->account_status === 'approved';
    }

    public function hasBlockedTelegramBot(): bool
    {
        return $this->isApproved() && $this->telegram_id && $this->telegram_bot_blocked_at !== null;
    }

    public function scopeWithBlockedTelegramBot(\Illuminate\Database\Eloquent\Builder $query): void
    {
        $query->where('users.is_active', true)->where('users.account_status', 'approved')
            ->whereNotNull('users.telegram_id')->whereNotNull('users.telegram_bot_blocked_at');
    }

    public function isPending(): bool
    {
        return $this->account_status === 'pending';
    }

    public function isRejected(): bool
    {
        return $this->account_status === 'rejected';
    }

    // ── РОЛИ ───────────────────────────────────────────────────────────────

    public function isSuperAdmin(): bool
    {
        return $this->role === 'superadmin';
    }

    public function isFinanceDirector(): bool
    {
        return $this->isAdmin();
    }

    // Role membership only; account activation is checked separately.
    public function isAdmin(): bool
    {
        return Role::isAdministrative($this->role);
    }

    public function isSupplyDirector(): bool
    {
        return in_array($this->role, ['supplier', 'superadmin']);
    }

    public function isAccountant(): bool
    {
        return in_array($this->role, ['accountant', 'admin', 'superadmin']);
    }

    public function isTreasurer(): bool
    {
        return in_array($this->role, ['treasurer', 'admin', 'superadmin']);
    }

    public function hasRole(string|array $roles): bool
    {
        $roles = (array) $roles;

        return in_array($this->role, $roles, true);
    }

    /**
     * Вход в панель открыт всем подтверждённым пользователям.
     * Видимость заявок и права действий проверяются отдельно.
     */
    public function canViewApprovalDashboard(): bool
    {
        return $this->isApproved();
    }

    public function canViewAllRequests(): bool
    {
        return $this->isApproved() && $this->hasRole(['admin', 'superadmin', 'supplier']);
    }

    /**
     * Compatibility layer for string roles
     */
    public function getRoleAttribute(): string
    {
        return $this->roleRelation->name ?? 'requester';
    }

    // ── СВЯЗИ ──────────────────────────────────────────────────────────────

    /** @return \Illuminate\Database\Eloquent\Relations\BelongsTo<Role, $this> */
    public function roleRelation(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Role::class, 'role_id');
    }

    /** @return \Illuminate\Database\Eloquent\Relations\BelongsToMany<Project, $this> */
    public function projects(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(Project::class);
    }

    /** @return \Illuminate\Database\Eloquent\Relations\BelongsToMany<Department, $this> */
    public function departments(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(Department::class);
    }

    /** @return \Illuminate\Database\Eloquent\Relations\HasMany<ApprovalRequest, $this> */
    public function approvalRequests(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(ApprovalRequest::class, 'applicant_id');
    }

    /** @return \Illuminate\Database\Eloquent\Relations\HasMany<RequestApproval, $this> */
    public function requestApprovals(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(RequestApproval::class, 'approver_id');
    }

    // ── TASK TRACKER ─────────────────────────────────────────────────────────

    public function isTrackerAdmin(): bool
    {
        return in_array($this->role, ['superadmin', 'admin']);
    }

    public function trackerWorkspaces(): BelongsToMany
    {
        return $this->belongsToMany(
            \App\Models\Tracker\Workspace::class,
            'tracker_workspace_user',
            'user_id',
            'workspace_id'
        )->withPivot('role')->withTimestamps();
    }
}
