<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RequestItem extends Model
{
    protected $fillable = [
        'approval_request_id',
        'name',
        'description',
        'price_per_unit',
        'quantity',
        'total_price',
    ];

    protected $casts = [
        'quantity' => 'float',
    ];

    /** @return \Illuminate\Database\Eloquent\Relations\BelongsTo<ApprovalRequest, $this> */
    public function approvalRequest(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(ApprovalRequest::class);
    }
}
