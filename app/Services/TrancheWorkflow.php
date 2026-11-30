<?php

namespace App\Services;

use App\Models\ApprovalRequest;
use App\Models\RequestTranche;
use App\Models\User;
use App\Support\RequestStatus;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class TrancheWorkflow
{
    public function update(User $user, int $requestId, int $trancheId, array $data, ?UploadedFile $proof = null, ?string $telegramProof = null, bool $recordEffect = true, bool $requireStateToken = false): array
    {
        \Illuminate\Support\Facades\Validator::make($data, [
            'operation' => 'sometimes|in:payment,promise,rejection,cash_ready,cash_manual',
            'state_token' => 'required_with:operation|string|size:64',
            'promised_date' => 'present_if:operation,promise|nullable|date_format:Y-m-d',
            'status' => 'required_without:operation|in:pending,paid,failed', 'comment' => 'nullable|string|max:1000',
            'failure_reason' => 'nullable|string|max:1000',
            'cash_recipient_id' => 'nullable|integer|min:1',
            'pickup_note' => 'nullable|string|max:500',
            'manual_reason' => 'nullable|string|max:1000',
        ])->validate();

        $upload = new \App\Support\StoredUpload;
        try {
            return DB::transaction(function () use ($user, $requestId, $trancheId, $data, $proof, $telegramProof, $recordEffect, $upload, $requireStateToken) {
                $user = $this->lockActor($user);
                $query = app(ApprovalRequestAccess::class)->financialQuery(ApprovalRequest::query(), $user);
                $request = $query->lockForUpdate()->findOrFail($requestId);
                $tranche = $request->tranches()->lockForUpdate()->findOrFail($trancheId);
                if (($requireStateToken || isset($data['state_token'])) && ! hash_equals($tranche->stateToken(), $data['state_token'] ?? '')) {
                    throw ValidationException::withMessages(['state_token' => 'Транш изменён другим сотрудником. Обновите данные перед повторной отправкой.']);
                }
                $oldStatus = $tranche->status;
                $oldRequestStatus = $request->status;
                // Legacy promise forms also submit their old status and failure reason.
                // Determine this operation under the lock, never from that stale status.
                $operation = $data['operation'] ?? (array_key_exists('promised_date', $data) ? 'promise' : null);
                if (in_array($operation, ['cash_ready', 'cash_manual'], true)) {
                    abort_unless($request->transaction_type === 'cash', 409);
                    $this->validateTransition($request, $tranche, ['status' => 'paid']);
                    $handover = $this->cashHandover($user, $request, $tranche, $data, $operation);
                    if ($operation === 'cash_ready') {
                        $tranche->update(['status' => 'pending', 'failure_reason' => null, 'cash_handover' => $handover]);
                        $this->recordCashEvent($request, $tranche, $user, 'ready');

                        return [$request->load(['applicant', 'project']), $tranche, $oldStatus, $oldRequestStatus];
                    }
                } elseif ($request->transaction_type === 'cash' && ($operation === 'payment' || ($operation === null && $data['status'] === 'paid'))) {
                    throw ValidationException::withMessages(['status' => 'Для наличных подготовьте деньги к выдаче или зафиксируйте фактическую выдачу вручную.']);
                }
                if ($operation === 'promise') {
                    $data = array_intersect_key($data, array_flip(['promised_date', 'reschedule_reason', 'comment']));
                    $data['status'] = $oldStatus;
                } elseif ($operation !== null) {
                    $isPayment = in_array($operation, ['payment', 'cash_manual'], true);
                    $data = array_intersect_key($data, array_flip($isPayment
                        ? ['amount', 'due_date', 'comment', 'payment_proof'] : ['amount', 'due_date', 'comment', 'failure_reason']));
                    $data['status'] = $isPayment ? 'paid' : 'failed';
                }
                $this->validateTransition($request, $tranche, $data);
                $changes = array_intersect_key($data, array_flip(['status', 'comment', 'failure_reason']));
                $changes += $this->promiseChanges($user, $tranche, $data);
                if ($operation === 'cash_manual') {
                    $changes['cash_handover'] = $handover;
                    $changes['failure_reason'] = null;
                } elseif ($data['status'] === 'failed' && $tranche->cash_handover) {
                    $changes['cash_handover'] = null;
                }
                if (array_key_exists('payment_proof', $data) && $data['payment_proof'] !== $tranche->payment_proof) {
                    if (str_starts_with($data['payment_proof'] ?? '', 'payment_proofs/')) {
                        throw ValidationException::withMessages(['payment_proof' => 'Подтверждение следует загрузить файлом.']);
                    }
                    $changes['payment_proof'] = $data['payment_proof'];
                    $changes['payment_proof_telegram_id'] = null;
                }
                if ($proof) {
                    try {
                        $upload->path = $proof->store('payment_proofs', 'local');
                        if (! $upload->path || ! Storage::disk('local')->exists($upload->path)) {
                            throw \League\Flysystem\UnableToWriteFile::atLocation('payment_proofs');
                        }
                    } catch (\League\Flysystem\FilesystemException) {
                        throw ValidationException::withMessages([
                            'payment_proof_file' => 'Не удалось сохранить подтверждение оплаты. Статус платежа не изменён. Повторите загрузку.',
                        ]);
                    }
                    $changes['payment_proof'] = $upload->path;
                    $changes['payment_proof_telegram_id'] = null;
                }
                if ($telegramProof !== null) {
                    $changes['payment_proof'] = $telegramProof;
                    $changes['payment_proof_telegram_id'] = $telegramProof;
                }
                if ($data['status'] === 'paid') {
                    $changes['paid_at'] = now();
                }
                $previousProof = $tranche->only(['payment_proof', 'payment_proof_telegram_id']);
                $tranche->update($changes);
                if ($tranche->wasChanged(['payment_proof', 'payment_proof_telegram_id'])
                    && filled($previousProof['payment_proof'])) {
                    app(RequestAuditTrail::class)->record($request, $user, 'tranche_proof_replaced', $previousProof, $tranche->id);
                }
                $auditEvent = match (true) {
                    $tranche->status === 'paid' && $oldStatus !== 'paid' => 'tranche_paid',
                    $tranche->status === 'failed' && ($oldStatus !== 'failed' || $tranche->wasChanged('failure_reason')) => 'tranche_rejected',
                    default => null,
                };
                if ($auditEvent !== null) {
                    app(RequestAuditTrail::class)->record($request, $user, $auditEvent, [
                        'previous_status' => $oldStatus,
                        'amount' => $tranche->amount,
                        'currency' => $request->currency,
                        'reason' => $auditEvent === 'tranche_rejected' ? $tranche->failure_reason : null,
                        'proof_attached' => $auditEvent === 'tranche_paid' && filled($tranche->payment_proof),
                    ], $tranche->id);
                }
                $this->markRequestPaid($request);

                if ($operation === 'cash_manual') {
                    $this->recordCashEvent($request, $tranche, $user, 'manual');
                } elseif ($tranche->wasChanged() && $recordEffect) {
                    $eventOperation = $operation === 'promise' && ! $tranche->wasChanged('promised_date') ? 'update' : ($operation ?? match (true) {
                        $tranche->status === 'paid' && $oldStatus !== 'paid' => 'payment',
                        $tranche->status === 'failed' && ($oldStatus !== 'failed' || $tranche->wasChanged('failure_reason')) => 'rejection',
                        default => 'update',
                    });
                    app(RequestEffects::class)->record($request, 'tranche:'.$tranche->id.':'.\Illuminate\Support\Str::uuid(), [
                        'operation' => $eventOperation, 'failure_reason' => $tranche->failure_reason,
                        'tranche_id' => $tranche->id, 'tranche_status' => $tranche->status, 'promised_date' => $tranche->promised_date?->toDateString(),
                        'tranche_amount' => $tranche->amount,
                        'reason' => match ($eventOperation) {
                            'promise' => $data['reschedule_reason'] ?? null,
                            'rejection' => $data['failure_reason'] ?? $tranche->failure_reason,
                            default => null,
                        },
                        'proof' => (bool) $tranche->payment_proof_telegram_id || str_starts_with($tranche->payment_proof ?? '', 'payment_proofs/'),
                    ]);
                }
                if ($request->status === RequestStatus::PAID && $oldRequestStatus !== RequestStatus::PAID) {
                    app(RequestEffects::class)->record($request, 'paid', ['previous_pdf_path' => $request->pdf_url]);
                }

                return [$request->load(['applicant', 'project']), $tranche, $oldStatus, $oldRequestStatus];
            });
        } catch (\Throwable $error) {
            if ($upload->path) {
                try {
                    if (! Storage::disk('local')->delete($upload->path)) {
                        Log::warning('Payment proof cleanup failed', ['request_id' => $requestId, 'path' => $upload->path]);
                    }
                } catch (\League\Flysystem\FilesystemException) {
                    Log::warning('Payment proof cleanup failed', ['request_id' => $requestId, 'path' => $upload->path]);
                }
            }
            throw $error;
        }
    }

    public function cashRecipientAction(User $user, int $requestId, int $trancheId, string $token, string $action, ?int $telegramId = null): bool
    {
        return DB::transaction(function () use ($user, $requestId, $trancheId, $token, $action, $telegramId) {
            $user = $this->lockActor($user);
            abort_unless($user->isApproved() && ($telegramId === null || (int) $user->telegram_id === $telegramId), 403);
            $request = ApprovalRequest::where('transaction_type', 'cash')->whereIn('status', RequestStatus::FINANCIAL)
                ->where('type', '!=', 'management_document')->lockForUpdate()->findOrFail($requestId);
            $tranche = $request->tranches()->lockForUpdate()->findOrFail($trancheId);
            $handover = $tranche->cash_handover;
            if ($user->id !== $request->applicant_id && $user->id !== $request->supply_applicant_id) {
                abort(403);
            }
            abort_if(empty($handover), 409);
            abort_unless($user->id === $handover['recipient_id'], 403);
            abort_unless(hash_equals($handover['token'], $token), 409);

            if ($action === 'dispute') {
                abort_unless($tranche->status === 'paid' && ($handover['confirmation'] ?? null) === 'manual', 409);
                if (isset($handover['disputed_at'])) {
                    return false;
                }
                $handover['disputed_at'] = now()->toDateTimeString();
                $tranche->update(['cash_handover' => $handover]);
                $this->recordCashEvent($request, $tranche, $user, 'disputed');

                return true;
            }

            abort_unless($action === 'confirm', 409);
            if ($tranche->status === 'paid' && ($handover['confirmation'] ?? null) === 'recipient') {
                return false;
            }
            abort_unless($request->status === RequestStatus::APPROVED && $tranche->status === 'pending' && isset($handover['prepared_at']), 409);
            $this->validateTransition($request, $tranche, ['status' => 'paid']);
            $handover['confirmation'] = 'recipient';
            $handover['closed_by'] = $user->full_name;
            $tranche->update(['status' => 'paid', 'paid_at' => now(), 'cash_handover' => $handover]);
            $this->recordCashEvent($request, $tranche, $user, 'confirmed');
            if ($this->markRequestPaid($request)) {
                app(RequestEffects::class)->record($request, 'paid', ['previous_pdf_path' => $request->pdf_url]);
            }

            return true;
        });
    }

    private function cashHandover(User $actor, ApprovalRequest $request, RequestTranche $tranche, array $data, string $operation): array
    {
        $handover = $tranche->cash_handover;
        if ($operation === 'cash_ready' && $handover) {
            throw ValidationException::withMessages(['operation' => 'Наличные по этому траншу уже готовы к выдаче.']);
        }
        if (! $handover) {
            $recipientId = (int) ($data['cash_recipient_id'] ?? $request->applicant_id);
            if (! in_array($recipientId, array_filter([$request->applicant_id, $request->supply_applicant_id]), true)) {
                throw ValidationException::withMessages(['cash_recipient_id' => 'Выберите получателя из участников заявки.']);
            }
            $recipient = $recipientId === $request->applicant_id ? $request->applicant : $request->supplyApplicant;
            if ($operation === 'cash_ready' && ! $recipient?->isApproved()) {
                throw ValidationException::withMessages(['cash_recipient_id' => 'Получатель должен иметь действующий аккаунт для подтверждения выдачи.']);
            }
            $handover = ['recipient_id' => $recipientId, 'recipient_name' => $recipient->full_name, 'token' => bin2hex(random_bytes(12))];
        }
        if ($operation === 'cash_ready') {
            return $handover + [
                'prepared_at' => now()->toDateTimeString(),
                'prepared_by' => $actor->full_name,
                'pickup_note' => trim($data['pickup_note'] ?? ''),
            ];
        }
        $reason = trim($data['manual_reason'] ?? '');

        return $handover + [
            'confirmation' => 'manual',
            'closed_by' => $actor->full_name,
            'closed_by_id' => $actor->id,
            'manual_reason' => $reason === '' ? null : $reason,
        ];
    }

    private function recordCashEvent(ApprovalRequest $request, RequestTranche $tranche, User $actor, string $event): void
    {
        $handover = $tranche->cash_handover;
        $details = [
            'amount' => $tranche->amount,
            'currency' => $request->currency,
            'recipient_id' => $handover['recipient_id'],
            'reason' => $event === 'manual' ? $handover['manual_reason'] : null,
        ];
        app(RequestAuditTrail::class)->record($request, $actor, 'cash_'.$event, $details, $tranche->id);
        if ($event !== 'confirmed') {
            app(RequestEffects::class)->record($request, 'cash-'.$event.':'.$tranche->id.':'.$handover['token'], $details + [
                'tranche_id' => $tranche->id,
                'token' => $handover['token'],
                'actor' => $actor->full_name,
                'at' => now()->format('d.m.Y H:i'),
                'pickup_note' => $handover['pickup_note'] ?? '',
                'finance_id' => $handover['closed_by_id'] ?? null,
            ]);
        }
    }

    private function markRequestPaid(ApprovalRequest $request): bool
    {
        if ($request->status === RequestStatus::PAID || $request->tranches()->where('status', '!=', 'paid')->exists()) {
            return false;
        }

        return $request->update(['status' => RequestStatus::PAID]);
    }

    private function validateTransition(ApprovalRequest $request, \App\Models\RequestTranche $tranche, array $data): void
    {
        $oldStatus = $tranche->status;
        if (isset($data['amount']) && round((float) $data['amount'] * 100) !== round((float) $tranche->amount * 100)) {
            throw ValidationException::withMessages(['amount' => 'Сумма утверждённого транша зафиксирована. Изменение требует нового согласования.']);
        }
        if ($oldStatus === 'paid') {
            throw ValidationException::withMessages(['status' => 'Оплаченный транш изменять нельзя.']);
        }
        if ($oldStatus === 'failed' && $data['status'] === 'pending') {
            throw ValidationException::withMessages(['status' => 'Перенос срока не отменяет отказ в оплате.']);
        }
        if ($data['status'] === 'failed' && ($oldStatus !== 'failed' || array_key_exists('failure_reason', $data))
            && ! trim($data['failure_reason'] ?? '')) {
            throw ValidationException::withMessages(['failure_reason' => 'Укажите причину отказа в оплате.']);
        }
        if ($data['status'] === 'paid' && round((float) $request->tranches()->sum('amount') * 100) !== round((float) $request->total_price * 100)) {
            throw ValidationException::withMessages(['amount' => 'Сумма графика платежей не совпадает с утверждённой суммой заявки.']);
        }
        if (array_key_exists('due_date', $data)) {
            $requested = $data['due_date'] ? \Carbon\Carbon::parse($data['due_date'])->toDateString() : null;
            if ($requested !== $tranche->due_date?->toDateString()) {
                throw ValidationException::withMessages(['due_date' => 'Согласованный срок зафиксирован. Укажите новую обещанную дату отдельно.']);
            }
        }
    }

    private function promiseChanges(User $user, \App\Models\RequestTranche $tranche, array $data): array
    {
        $changes = [];
        if (array_key_exists('promised_date', $data)) {
            $promise = ($data['promised_date'] ?? null) ?: null;
            \Illuminate\Support\Facades\Validator::make(['promised_date' => $promise, 'reschedule_reason' => $data['reschedule_reason'] ?? null], [
                'promised_date' => 'nullable|date_format:Y-m-d', 'reschedule_reason' => 'nullable|string|max:1000',
            ])->validate();
            if ($promise !== $tranche->promised_date?->toDateString()) {
                \Illuminate\Support\Facades\Validator::make(['promised_date' => $promise], [
                    'promised_date' => 'nullable|after_or_equal:today',
                ], [
                    'promised_date.after_or_equal' => 'Укажите сегодняшнюю или будущую дату оплаты.',
                ])->validate();
                if (! trim($data['reschedule_reason'] ?? '')) {
                    throw ValidationException::withMessages(['reschedule_reason' => 'Укажите причину изменения обещанного срока.']);
                }
                DB::table('tranche_deadline_changes')->insert(['request_tranche_id' => $tranche->id, 'user_id' => $user->id,
                    'previous_date' => $tranche->promised_date?->toDateString(), 'promised_date' => $promise,
                    'reason' => $data['reschedule_reason'], 'created_at' => now()]);
                $changes['promised_date'] = $promise;
            }
        }

        return $changes;
    }

    public function promise(User $actor, int $id, string $date, string $reason): void
    {
        DB::transaction(function () use ($actor, $id, $date, $reason) {
            $actor = $this->lockActor($actor);
            $request = app(ApprovalRequestAccess::class)->financialQuery(ApprovalRequest::query(), $actor)
                ->lockForUpdate()->findOrFail($id);
            $tranches = $request->tranches()->where('status', '!=', 'paid')->get();
            abort_if($tranches->isEmpty(), 409);
            foreach ($tranches as $tranche) {
                $this->update($actor, $id, $tranche->id, ['status' => $tranche->status, 'promised_date' => $date, 'reschedule_reason' => $reason]);
            }
        });
    }

    public function rejectUnpaid(User $actor, int $id, string $reason): int
    {
        \Illuminate\Support\Facades\Validator::make(['reason' => $reason], ['reason' => 'required|string|max:1000'])->validate();

        return DB::transaction(function () use ($actor, $id, $reason) {
            $actor = $this->lockActor($actor);
            $request = app(ApprovalRequestAccess::class)->financialQuery(ApprovalRequest::query(), $actor)
                ->where('status', RequestStatus::APPROVED)->lockForUpdate()->findOrFail($id);
            $pending = $request->tranches()->where('status', 'pending')->lockForUpdate()->pluck('id');
            foreach ($pending as $trancheId) {
                $this->update($actor, $id, $trancheId, ['status' => 'failed', 'failure_reason' => trim($reason)], recordEffect: false);
            }
            if ($pending->isNotEmpty()) {
                app(RequestEffects::class)->record($request, 'payment-rejected:'.\Illuminate\Support\Str::uuid(), [
                    'reason' => trim($reason), 'tranche_ids' => $pending->all(),
                ]);
            }

            return $pending->count();
        });
    }

    /** Serialize every outer finance transaction with account/project access changes. */
    private function lockActor(User $actor): User
    {
        app(ApprovalParticipantPolicy::class)->lockParticipants([$actor->id]);

        return User::findOrFail($actor->id);
    }
}
