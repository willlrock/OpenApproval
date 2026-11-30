<?php

namespace App\Models;

use App\Services\ApprovalParticipantPolicy;
use App\Support\RequestStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property int $revision
 */
class ApprovalRequest extends Model
{
    // Удаление заявки обратимо: строка скрывается из всех выборок, но
    // связанные позиции/согласования/вложения остаются на месте, поэтому
    // заявку можно восстановить целиком.
    use SoftDeletes;

    protected $attributes = ['revision' => 1];

    /** Include the original author after supply transfers to its financial owner. */
    public function scopeSubmittedBy(Builder $query, User $user): Builder
    {
        return $query->where(fn (Builder $q) => $q->where('applicant_id', $user->id)
            ->orWhere('supply_applicant_id', $user->id));
    }

    /** Current decisions only; used by the inbox, overview and navigation count. */
    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  \Illuminate\Database\Eloquent\Builder<TModel>  $query
     * @return \Illuminate\Database\Eloquent\Builder<TModel>
     */
    public function scopeAwaitingDecisionBy(Builder $query, User $user): Builder
    {
        if (! $user->isApproved() || ! $user->hasRole(ApprovalParticipantPolicy::ROLES)) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where('status', RequestStatus::PENDING_APPROVAL)
            ->whereIn('project_id', $user->projects()->where('projects.is_active', true)->select('projects.id'))
            ->where('applicant_id', '!=', $user->id)
            ->where(fn ($q) => $q->whereNull('supply_applicant_id')->orWhere('supply_applicant_id', '!=', $user->id))
            ->when($user->signature_path === null, fn ($q) => $q->where('type', '!=', 'management_document'))
            ->whereHas('approvals', fn ($q) => $q->where('approver_id', $user->id)
                ->where('status', 'pending')->whereColumn('level', 'approval_requests.expected_approval_level'));
    }

    protected $fillable = [
        'submission_key',
        'cancellation_reason',
        'cancelled_by',
        'cancelled_at',
        'revision',
        'route_unavailable',
        'route_draft',
        'route_recovery_sequence',
        'approval_paused_at',
        'type',
        'document_kind',
        'effective_date_mode',
        'effective_date',
        'project_id',
        'applicant_id',
        'supply_applicant_id',
        'name',
        'description',
        'currency',
        'price_per_unit',
        'quantity',
        'total_price',
        'transaction_type',
        'supplier_name',
        'supplier_inn',
        'supplier_id',
        'status',
        'expected_approval_level',
        'pdf_url',
        'source_docx_path',
        'preview_pdf_path',
        'source_sha256',
        'applicant_signature_snapshot_path',
        'applicant_signature_sha256',
        'document_number',
        'document_version',
        'finalized_at',
        'deadline_date',
        'factual_delivery_date',
        'payment_commitment_date',
        'payment_commitment_comment',
        'deadline_from_supplier',
        'is_overdue',
    ];

    protected $casts = [
        'cancelled_at' => 'datetime',
        'cancelled_by' => 'integer',
        'revision' => 'integer',
        'route_unavailable' => 'array',
        'route_draft' => 'array',
        'route_recovery_sequence' => 'integer',
        'approval_paused_at' => 'datetime',
        'total_price' => 'decimal:2',
        'price_per_unit' => 'decimal:2',
        'quantity' => 'float',
        'deadline_date' => 'datetime',
        'deadline_from_supplier' => 'datetime',
        'factual_delivery_date' => 'datetime',
        'payment_commitment_date' => 'datetime',
        'is_overdue' => 'boolean',
        'document_version' => 'integer',
        'finalized_at' => 'datetime',
        'effective_date' => 'date',
    ];

    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  \Illuminate\Database\Eloquent\Builder<TModel>  $query
     * @return \Illuminate\Database\Eloquent\Builder<TModel>
     */
    public function scopeSearch(
        \Illuminate\Database\Eloquent\Builder $query,
        string $search,
        array $columns = ['name'],
        bool $includeApplicant = false,
    ): \Illuminate\Database\Eloquent\Builder {
        $search = trim($search);
        if ($search === '') {
            return $query;
        }
        // PostgreSQL rejects text and overflowing values compared with bigint IDs.
        $isIdSearch = preg_match('/^#?([0-9]+)$/D', $search, $matches) === 1;
        $digits = $isIdSearch ? ltrim($matches[1], '0') : '';
        $id = $digits !== '' && (strlen($digits) < 19 || (strlen($digits) === 19 && strcmp($digits, '9223372036854775807') <= 0))
            ? $digits : null;

        return $query->where(function ($nested) use ($search, $columns, $id, $isIdSearch, $includeApplicant) {
            foreach ($columns as $column) {
                $nested->orWhereLike($this->qualifyColumn($column), '%'.$search.'%');
            }
            if ($id !== null) {
                $nested->orWhere($this->qualifyColumn('id'), $id);
            }
            if ($includeApplicant && ! $isIdSearch) {
                $applicants = User::query()->select('id');
                $applicants->search($search);
                $nested->orWhereIn($this->qualifyColumn('applicant_id'), $applicants);
            }
        });
    }

    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  \Illuminate\Database\Eloquent\Builder<TModel>  $query
     * @return \Illuminate\Database\Eloquent\Builder<TModel>
     */
    public function scopeFinancial($query)
    {
        return $query->whereIn('status', RequestStatus::FINANCIAL)->where('type', '!=', 'management_document');
    }

    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  \Illuminate\Database\Eloquent\Builder<TModel>  $query
     * @return \Illuminate\Database\Eloquent\Builder<TModel>
     */
    public function scopeAwaitingDelivery($query)
    {
        return $this->scopeFinancial($query)->whereNotNull('deadline_from_supplier')->whereNull('factual_delivery_date');
    }

    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  \Illuminate\Database\Eloquent\Builder<TModel>  $query
     * @return \Illuminate\Database\Eloquent\Builder<TModel>
     */
    public function scopeOverdueSupply($query)
    {
        return $this->scopeAwaitingDelivery($query)->whereDate('deadline_from_supplier', '<', today());
    }

    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  \Illuminate\Database\Eloquent\Builder<TModel>  $query
     * @return \Illuminate\Database\Eloquent\Builder<TModel>
     */
    public function scopeUnscheduledPayment($query)
    {
        return $this->scopeFinancial($query)->where('status', RequestStatus::APPROVED)->doesntHave('tranches');
    }

    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  \Illuminate\Database\Eloquent\Builder<TModel>  $query
     * @return \Illuminate\Database\Eloquent\Builder<TModel>
     */
    public function scopeOverduePayment($query, bool $includeRejected = false)
    {
        return $this->scopeFinancial($query)->where('status', RequestStatus::APPROVED)->where(function ($q) use ($includeRejected) {
            $q->whereHas('tranches', fn ($tranches) => (new RequestTranche)->scopeOverdue($tranches)
                ->unless($includeRejected, fn ($active) => $active->where('request_tranches.status', 'pending')))
                ->orWhere(fn ($r) => $r->doesntHave('tranches')->whereDate('deadline_date', '<', today()));
        });
    }

    public function scopePaymentRejected(Builder $query): Builder
    {
        return $this->scopeFinancial($query)->where('status', RequestStatus::APPROVED)
            ->whereHas('tranches', fn ($tranches) => $tranches->where('status', 'failed'));
    }

    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  \Illuminate\Database\Eloquent\Builder<TModel>  $query
     * @return \Illuminate\Database\Eloquent\Builder<TModel>
     */
    public function scopeStuckInApproval($query)
    {
        return $query->whereHas('approvals', fn ($a) => (new RequestApproval)->scopeStuck($a));
    }

    public function isManagementDocument(): bool
    {
        return $this->type === 'management_document';
    }

    /** @return \Illuminate\Database\Eloquent\Relations\BelongsTo<Project, $this> */
    public function project(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** @return \Illuminate\Database\Eloquent\Relations\BelongsTo<User, $this> */
    public function applicant(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(User::class, 'applicant_id');
    }

    /** @return \Illuminate\Database\Eloquent\Relations\BelongsTo<User, $this> */
    public function supplyApplicant(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(User::class, 'supply_applicant_id');
    }

    /** @return \Illuminate\Database\Eloquent\Relations\HasMany<RequestApproval, $this> */
    public function approvals(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(RequestApproval::class);
    }

    /** @return \Illuminate\Database\Eloquent\Relations\HasMany<RequestAttachment, $this> */
    public function attachments(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(RequestAttachment::class)->whereNull('archived_at');
    }

    /** @return \Illuminate\Database\Eloquent\Relations\HasMany<RequestItem, $this> */
    public function items(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(RequestItem::class);
    }

    /** @return \Illuminate\Database\Eloquent\Relations\HasMany<RequestTranche, $this> */
    public function tranches(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(RequestTranche::class);
    }

    /** @return \Illuminate\Database\Eloquent\Relations\BelongsTo<Supplier, $this> */
    public function supplier(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }
}
