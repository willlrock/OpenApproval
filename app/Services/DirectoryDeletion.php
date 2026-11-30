<?php

namespace App\Services;

use App\Models\ApprovalRequest;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DirectoryDeletion
{
    public function supplier(int $id, User $actor): void
    {
        DB::transaction(function () use ($id, $actor) {
            app(ApprovalWorkflowLock::class)->acquire();
            $actor = $actor->fresh();
            abort_unless($actor?->isApproved() && $actor->hasRole(['superadmin', 'admin', 'supplier']), 403);
            $supplier = \App\Models\Supplier::lockForUpdate()->findOrFail($id);
            if (ApprovalRequest::withTrashed()->where('supplier_id', $id)->exists()) {
                throw ValidationException::withMessages(['error' => 'Нельзя удалить поставщика — к нему привязаны заявки, включая удалённые с возможностью восстановления.']);
            }
            $supplier->delete();
        });
    }

    public function user(int $id, ?User $actor = null): void
    {
        throw ValidationException::withMessages(['error' => 'Удаление аккаунтов отключено. Деактивируйте аккаунт, чтобы сохранить историю.']);
    }

    public function deleteRegistrationPlaceholder(int $id): void
    {
        DB::transaction(function () use ($id) {
            $user = User::lockForUpdate()->findOrFail($id);
            if ($user->account_status !== 'new' || $user->role !== 'requester'
                || $user->full_name || $user->phone || $user->signature_path || $user->password
                || $user->approvalRequests()->withTrashed()->exists() || $user->requestApprovals()->exists()
                || $user->projects()->exists() || $user->departments()->exists()) {
                throw ValidationException::withMessages(['telegram' => 'Этот Telegram уже связан с аккаунтом. Обратитесь к администратору.']);
            }

            $user->delete();
        });
    }

    public function project(int $id, User $actor): bool
    {
        return DB::transaction(function () use ($id, $actor) {
            $actor = app(UserAdministration::class)->lockAuthorizedAdministrator($actor);
            $project = Project::lockForUpdate()->findOrFail($id);
            if ($project->approvalRequests()->withTrashed()->exists() || $project->users()->exists() || $project->departments()->exists()) {
                $project->update(['is_active' => false]);
                app(ApprovalRouteRecovery::class)->projectAccessChanged($project, $actor);

                return false;
            }
            $project->delete();

            return true;
        });
    }
}
