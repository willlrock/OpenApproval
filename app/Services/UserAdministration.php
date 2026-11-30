<?php

namespace App\Services;

use App\Models\Department;
use App\Models\Role;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class UserAdministration
{
    public function lockAdministrators(): void
    {
        app(ApprovalWorkflowLock::class)->acquire();
    }

    public function lockAuthorizedAdministrator(User $actor): User
    {
        $this->lockAdministrators();
        $fresh = $actor->fresh();
        abort_unless($fresh?->isApproved() && $fresh->isAdmin(), 403);

        return $fresh;
    }

    public function assertCanManage(User $actor, User $target): void
    {
        abort_unless($actor->isApproved() && $actor->isAdmin(), 403);
        abort_if($target->isSuperAdmin() && ! $actor->isSuperAdmin(), 403, 'Только суперадмин может изменять аккаунт суперадмина.');
    }

    public function canRename(User $actor, User $target): bool
    {
        return $actor->isApproved() && $actor->isAdmin()
            && (! $target->isSuperAdmin() || $actor->isSuperAdmin());
    }

    public function rename(User $actor, int $id, string $name): User
    {
        return $this->transaction($actor, $id, function (User $user) use ($name) {
            $user->update(['full_name' => $name]);

            return $user;
        });
    }

    public function protectLastAdministrator(User $user, ?int $nextRoleId, ?string $nextStatus, ?bool $nextActive = null): void
    {
        if ($user->isSuperAdmin() && $user->isApproved()
            && ($nextRoleId !== $user->role_id || $nextStatus !== 'approved' || ! ($nextActive ?? $user->is_active))
            && ! User::where('role_id', $user->role_id)->where('account_status', 'approved')->where('is_active', true)->whereKeyNot($user->id)->exists()) {
            throw ValidationException::withMessages(['role' => 'Нельзя удалить, отключить или понизить последнего одобренного суперадмина.']);
        }
    }

    public function assertCanChangeAccess(User $actor, User $target): void
    {
        $actor = $actor->fresh();
        $this->assertCanManage($actor, $target);
        abort_if($target->isAdmin() && ! $actor->isSuperAdmin(), 403,
            'Только суперадмин может изменять доступ административного аккаунта.');
    }

    public function rejectRegistration(User $actor, int $id, ?string $reason, ?string $token): User
    {
        return $this->transaction($actor, $id, function (User $user) use ($actor, $reason, $token) {
            $this->assertCanChangeAccess($actor, $user);
            $this->assertCurrentRegistration($user, $token, ['pending']);
            if (! in_array($reason, RegistrationReview::REASONS, true)) {
                throw ValidationException::withMessages(['reason' => 'Выберите причину отказа.']);
            }
            $audit = app(UserAccessAuditTrail::class);
            $previous = $audit->snapshot($user);
            $user->forceFill([
                'account_status' => 'rejected',
                'registration_token' => bin2hex(random_bytes(8)),
                'registration_rejection_reason' => $reason,
            ])->save();
            $audit->record($actor, $user, $previous);

            return $user;
        });
    }

    public function approveRegistration(User $actor, int $id, array $attributes, array $projects, array $departments, ?string $expectedStatus = null, ?string $token = null): array
    {
        return $this->transaction($actor, $id, function (User $user) use ($actor, $attributes, $projects, $departments, $expectedStatus, $token) {
            if ($user->registration_token !== $token || ! in_array($user->account_status, ['pending', 'rejected'], true)
                || ($expectedStatus !== null && $user->account_status !== $expectedStatus)) {
                throw ValidationException::withMessages(['error' => 'Регистрация уже обработана. Обновите список. Для изменения доступа используйте раздел пользователей.']);
            }

            if (! $user->is_active) {
                throw ValidationException::withMessages(['error' => 'Сначала активируйте аккаунт в разделе «Пользователи».']);
            }

            [$updated, $password] = $this->updateWithMissingCredential($actor, $user->id,
                array_replace($attributes, ['account_status' => 'approved']), $projects, $departments);
            $updated->forceFill(['registration_rejection_reason' => null])->save();

            return [$updated, $password];
        });
    }

    private function assertCurrentRegistration(User $user, ?string $token, array $statuses): void
    {
        if ($user->registration_token !== $token || ! in_array($user->account_status, $statuses, true)) {
            throw ValidationException::withMessages(['error' => 'Заявка уже обработана или изменена. Обновите список и проверьте актуальные данные.']);
        }
    }

    public function transaction(User $actor, int $id, Closure $operation): mixed
    {
        return DB::transaction(function () use ($actor, $id, $operation) {
            $this->lockAdministrators();
            $actor = User::findOrFail($actor->id);
            $target = User::lockForUpdate()->findOrFail($id);
            $this->assertCanManage($actor, $target);

            return $operation($target);
        });
    }

    public function update(User $actor, int $id, array $attributes, ?array $projects = null, ?array $departments = null): User
    {
        return $this->transaction($actor, $id, function (User $user) use ($actor, $attributes, $projects, $departments) {
            if (array_intersect(['role_id', 'account_status', 'is_active', 'phone', 'phone_normalized', 'password', 'password_change_required', 'password_change_due_at', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes'], array_keys($attributes)) || $projects !== null || $departments !== null) {
                $this->assertCanChangeAccess($actor, $user);
            }
            if (isset($attributes['role_id'])) {
                $role = Role::findOrFail($attributes['role_id']);
                abort_if(Role::isAdministrative($role->name) && ! $actor->fresh()->isSuperAdmin(), 403);
            }
            $this->protectLastAdministrator($user, $attributes['role_id'] ?? $user->role_id,
                $attributes['account_status'] ?? $user->account_status, $attributes['is_active'] ?? $user->is_active);
            $audit = app(UserAccessAuditTrail::class);
            $accessChanged = $projects !== null || $departments !== null
                || array_intersect_key($attributes, array_flip(['role_id', 'account_status', 'is_active'])) !== [];
            $previous = $accessChanged ? $audit->snapshot($user) : null;
            $previousRoleId = $user->role_id;
            $wasActive = $user->is_active;
            $user->update($attributes);
            if (array_key_exists('password', $attributes)) {
                app(PasswordChangeService::class)->revokeCredentials($user);
            }
            if (! $user->isApproved()) {
                DB::table('web_password_recoveries')->where('user_id', $user->id)->delete();
            }
            if ($projects !== null) {
                $user->projects()->sync($projects);
            }
            if ($departments !== null) {
                $this->syncDepartments($user, $departments);
            }
            if ($accessChanged) {
                $audit->record($actor, $user, $previous);
                $user->refresh();
                app(TelegramBroadcastService::class)->cancelIfSenderIneligible($user);
                app(AuthorRequestCancellation::class)->accessChanged($user, $actor, $previousRoleId, $wasActive);
            }
            app(ApprovalRouteRecovery::class)->accessChanged($user->fresh(), $actor);

            return $user;
        });
    }

    /** Caller holds the workflow lock and has applied any new project assignments. */
    public function syncDepartments(User $user, array $departments): void
    {
        $new = collect($departments)->map(fn ($id) => (int) $id)->unique()
            ->diff($user->departments()->pluck('departments.id'));
        if ($new->isNotEmpty() && Department::whereKey($new->all())->where('is_active', true)
            ->whereIn('project_id', $user->projects()->where('projects.is_active', true)->select('projects.id'))->count() !== $new->count()) {
            throw ValidationException::withMessages(['department_ids' => 'Новые назначения допустимы только в активных отделах назначенных проектов.']);
        }
        $user->departments()->sync($departments);
    }

    public function toggleProject(User $actor, int $id, int $projectId, ?bool $grant = null): void
    {
        $this->transaction($actor, $id, function (User $user) use ($actor, $projectId, $grant) {
            $this->assertCanChangeAccess($actor, $user);
            $audit = app(UserAccessAuditTrail::class);
            $previous = $audit->snapshot($user);
            if ($grant === null) {
                $user->projects()->toggle($projectId);
            } elseif ($grant) {
                $user->projects()->syncWithoutDetaching([$projectId]);
            } else {
                $user->projects()->detach($projectId);
            }
            $audit->record($actor, $user, $previous);
            app(ApprovalRouteRecovery::class)->accessChanged($user->fresh(), $actor);
        });
    }

    /** Decide and issue a missing credential only after locking the current account. */
    public function updateWithMissingCredential(User $actor, int $id, array $attributes, ?array $projects = null, ?array $departments = null): array
    {
        return $this->transaction($actor, $id, function (User $user) use ($actor, $attributes, $projects, $departments) {
            $password = null;
            if (! $user->password) {
                $this->assertCanChangeAccess($actor, $user);
                $password = app(PasswordChangeService::class)->temporaryPassword();
                $attributes['password'] = $password;
                $attributes['password_change_required'] = true;
            }
            $updated = $this->update($actor, $user->id, $attributes, $projects, $departments);

            return [$updated, $password];
        });
    }
}
