<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;

class UserAccessAuditTrail
{
    public function snapshot(User $user): array
    {
        return [
            'role_id' => $user->role_id,
            'account_status' => $user->account_status,
            'is_active' => $user->is_active,
            'project_ids' => $user->projects()->orderBy('projects.id')->pluck('projects.id')->all(),
            'department_ids' => $user->departments()->orderBy('departments.id')->pluck('departments.id')->all(),
        ];
    }

    public function record(User $actor, User $target, ?array $previous): void
    {
        $current = $this->snapshot($target);
        if ($current === $previous) {
            return;
        }
        $this->append($actor, $target, $previous, $current);
    }

    public function recordSignatureChange(User $actor, User $target, string $action, ?string $reason): void
    {
        $access = $this->snapshot($target);
        $this->append($actor, $target, $access, $access + ['signature_action' => $action, 'reason' => $reason]);
    }

    private function append(User $actor, User $target, ?array $previous, array $current): void
    {
        DB::table('access_audit_events')->insert([
            'user_id' => $target->id,
            'actor_id' => $actor->id,
            'previous_access' => $previous === null ? null : json_encode($previous, JSON_THROW_ON_ERROR),
            'current_access' => json_encode($current, JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);
    }
}
