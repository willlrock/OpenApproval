<?php

namespace App\Models;

use App\Support\RequestStatus;
use Illuminate\Database\Eloquent\Model;

/**
 * @property \Illuminate\Support\Carbon|\Carbon\CarbonImmutable|null $promised_date
 * @property string|null $payment_proof_telegram_id
 */
class RequestTranche extends Model
{
    protected $hidden = ['cash_handover'];

    protected $fillable = [
        'approval_request_id',
        'amount',
        'percent',
        'due_date',
        'comment',
        'failure_reason',
        'status',
        'payment_proof',
        'payment_proof_telegram_id',
        'paid_at',
        'promised_date',
        'cash_handover',
    ];

    protected $casts = [
        'due_date' => 'datetime',
        'paid_at' => 'datetime',
        'promised_date' => 'date',
        'amount' => 'decimal:2',
        'percent' => 'decimal:2',
        'cash_handover' => 'array',
    ];

    public function cashStatusLabel(?string $lang = null): ?string
    {
        return match (true) {
            isset($this->cash_handover['disputed_at']) => __('notifications.cash_disputed_status', [], $lang),
            $this->status === 'pending' && isset($this->cash_handover['prepared_at']) => __('notifications.cash_ready_status', [], $lang),
            default => null,
        };
    }

    /** Compare the complete editable snapshot, including changes within one second. */
    public function stateToken(): string
    {
        return hash('sha256', json_encode($this->only([
            'id', 'status', 'amount', 'due_date', 'promised_date', 'paid_at',
            'comment', 'failure_reason', 'payment_proof', 'payment_proof_telegram_id', 'updated_at', 'cash_handover',
        ]), JSON_THROW_ON_ERROR));
    }

    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  \Illuminate\Database\Eloquent\Builder<TModel>  $query
     * @return \Illuminate\Database\Eloquent\Builder<TModel>
     */
    public function scopeUnpaid($query)
    {
        return $query->where('request_tranches.status', '!=', 'paid')
            ->whereHas('approvalRequest', fn ($r) => (new ApprovalRequest)->scopeFinancial($r)->where('status', RequestStatus::APPROVED));
    }

    public static function effectiveDeadlineSql(): string
    {
        return 'COALESCE(request_tranches.due_date, (SELECT deadline_date FROM approval_requests WHERE approval_requests.id = request_tranches.approval_request_id))';
    }

    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  \Illuminate\Database\Eloquent\Builder<TModel>  $query
     * @return \Illuminate\Database\Eloquent\Builder<TModel>
     */
    public function scopeOverdue($query)
    {
        return $this->scopeUnpaid($query)->whereRaw('DATE('.self::effectiveDeadlineSql().') < ?', [today()->toDateString()]);
    }

    /** @return \Illuminate\Database\Eloquent\Relations\BelongsTo<ApprovalRequest, $this> */
    public function approvalRequest(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(ApprovalRequest::class);
    }
}
