<?php

namespace App\Services;

use App\Models\ApprovalRequest;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class RequestAuditTrail
{
    /** Recorded inside the same transaction as the audited change. */
    public function record(ApprovalRequest $request, User $actor, string $event, array $details = [], ?int $trancheId = null): void
    {
        DB::table('request_audit_events')->insert([
            'approval_request_id' => $request->id,
            'revision' => $request->revision,
            'actor_id' => $actor->id,
            'tranche_id' => $trancheId,
            'event' => $event,
            'details' => json_encode($details, JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);
    }
}
