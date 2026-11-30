<?php

namespace App\Services;

use App\Models\Role;

/** Acquire before participant/request locks inside a database transaction. */
class ApprovalWorkflowLock
{
    public function acquire(): void
    {
        $role = Role::firstOrCreate(['name' => 'superadmin']);
        Role::whereKey($role->id)->lockForUpdate()->firstOrFail();
    }
}
