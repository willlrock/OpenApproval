<?php

namespace App\Support;

use App\Models\ApprovalRequest;

/**
 * Fields every request list on the website shows (all requests, my requests,
 * my approvals, supply queue). Each list adds its own extra columns.
 */
class RequestListRow
{
    public static function make(ApprovalRequest $request): array
    {
        return [
            'id' => $request->id,
            'type' => $request->type,
            'name' => $request->name,
            'status' => $request->status,
            'currency' => $request->currency,
            'total_price' => $request->total_price,
            'supplier_name' => $request->supplier_name,
            'created_at' => $request->created_at->format('d.m.Y H:i'),
            'project' => $request->project?->name,
            'applicant' => $request->applicant?->full_name,
        ];
    }
}
