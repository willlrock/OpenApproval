<?php

namespace App\Services;

use App\Exceptions\RequestEffectDeliveryDeferred;
use App\Exceptions\RequestNotificationAccessChanged;
use App\Models\ApprovalRequest;
use App\Models\User;
use App\Support\RequestStatus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;
use SergiX44\Nutgram\Telegram\Types\Internal\InputFile;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

class RequestEffects
{
    /** Persist with the business change; the scheduler dispatches after commit. */
    public function record(ApprovalRequest $request, string $event, array $payload = []): void
    {
        DB::table('request_effects')->insertOrIgnore([
            'approval_request_id' => $request->id, 'revision' => $request->revision, 'event' => $event,
            'payload' => json_encode($payload + ['status' => $request->status, 'level' => $request->expected_approval_level], JSON_THROW_ON_ERROR),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function deliver(int $id): void
    {
        $effect = DB::table('request_effects')->where('id', $id)->first();
        if (! $effect || $effect->completed_at || $this->isDeferred($effect)) {
            return;
        }
        // Events for the same request share the PDF path. Serialize their delivery.
        Cache::lock('request-effects:'.$effect->approval_request_id, 600)->block(1, function () use ($id) {
            $effect = DB::table('request_effects')->where('id', $id)->first();
            if (! $effect || $effect->completed_at || $this->isDeferred($effect)) {
                return;
            }
            DB::table('request_effects')->where('id', $id)->update(['last_attempt_at' => now()]);
            $request = ApprovalRequest::with(['applicant', 'supplyApplicant', 'approvals.approver', 'project', 'tranches', 'attachments'])->find((int) $effect->approval_request_id);
            $payload = json_decode($effect->payload, true);
            if (! $request || $request->revision !== (int) $effect->revision) {
                DB::table('request_effects')->where('id', $id)->update(['completed_at' => now()]);

                return;
            }
            // Approval queued before payment must not resend the final paid protocol.
            if (str_starts_with($effect->event, 'approved:') && ($payload['status'] ?? null) === RequestStatus::APPROVED && $request->status === RequestStatus::PAID) {
                DB::table('request_effects')->where('id', $id)->update(['completed_at' => now()]);

                return;
            }
            $steps = json_decode($effect->completed_steps ?? '[]', true);
            // A PDF upload may take 30 seconds. Stop starting new steps after
            // 20 seconds so a slow recipient cannot exhaust the 60s job limit.
            $startedAt = $this->monotonicSeconds();
            $failed = [];
            $deferrals = json_decode($effect->telegram_deferrals ?? '{}', true, flags: JSON_THROW_ON_ERROR);
            $retryAt = null;
            $step = function (string $key, callable $action, ?User $recipient = null, string $purpose = 'view', ?int $approvalId = null) use ($id, $effect, $request, $startedAt, &$steps, &$failed, &$deferrals, &$retryAt): bool {
                if (in_array($key, $steps, true)) {
                    return true;
                }
                $recipientKey = 'user_'.($recipient->id ?? '');
                $deferral = $deferrals[$recipientKey] ?? null;
                if ($recipient && $deferral && $deferral['chat'] === (string) $recipient->telegram_id && $deferral['until'] > now()->toDateTimeString()) {
                    $retryAt = $retryAt === null ? $deferral['until'] : min($retryAt, $deferral['until']);

                    return false;
                }
                if ($this->monotonicSeconds() - $startedAt >= 20) {
                    throw new RequestEffectDeliveryDeferred;
                }
                if ($recipient) {
                    app(RequestNotificationAccess::class)->assertCanSend($request, $recipient, $purpose, (int) $effect->revision, $approvalId);
                }
                try {
                    $action();
                } catch (RequestNotificationAccessChanged $error) {
                    throw $error;
                } catch (\Throwable $error) {
                    app(RequestDeliveryStatus::class)->failed('effect', $id, (int) $effect->revision, $key, $error);
                    if ($recipient && $error instanceof TelegramException && $error->getCode() === 403) {
                        $blocked = app(TelegramBotAvailability::class)->recordFailure($recipient, $error);
                        $until = now()->addHour()->toDateTimeString();
                        $deferrals[$recipientKey] = ['chat' => (string) $recipient->telegram_id, 'until' => $until];
                        DB::table('request_effects')->where('id', $id)->update([
                            'telegram_deferrals' => json_encode($deferrals, JSON_THROW_ON_ERROR),
                        ]);
                        $retryAt = $retryAt === null ? $until : min($retryAt, $until);
                        Log::warning('telegram.request_delivery_deferred', [
                            'effect_id' => $id, 'request_id' => $effect->approval_request_id,
                            'step' => $key, 'reason' => $blocked ? 'bot_blocked' : $this->telegramForbiddenReason($error), 'retry_at' => $until,
                        ]);

                        return false;
                    }
                    // Transport messages can contain bot tokens, credentials or response bodies.
                    $failed[$key] = get_class($error).' (code '.$error->getCode().')';
                    Log::warning('Request effect delivery step failed', [
                        'effect_id' => $id, 'request_id' => $effect->approval_request_id,
                        'event' => $effect->event, 'step' => $key,
                        'error_type' => get_class($error), 'error_code' => $error->getCode(),
                        'error_file' => basename($error->getFile()), 'error_line' => $error->getLine(),
                    ]);

                    return false;
                }
                if ($recipient) {
                    app(TelegramBotAvailability::class)->recordSuccess($recipient);
                }
                app(RequestDeliveryStatus::class)->succeeded('effect', $id, (int) $effect->revision, $key);
                $steps[] = $key;
                DB::table('request_effects')->where('id', $id)->update(['completed_steps' => json_encode($steps), 'updated_at' => now()]);

                return true;
            };
            try {
                $this->deliverEvent($effect, $request, $payload, $step, $steps);
            } catch (RequestNotificationAccessChanged) {
                // Preserve the remaining steps for a fresh eligibility pass.
                return;
            }
            if ($failed) {
                throw $this->deliveryException($id, $failed);
            }
            DB::table('request_effects')->where('id', $id)->update([
                'retry_after_at' => $retryAt,
                'completed_at' => $retryAt === null ? now() : null,
                'telegram_deferrals' => $retryAt === null ? null : json_encode($deferrals, JSON_THROW_ON_ERROR),
            ]);
        });
    }

    public function resumeTelegramFor(User $recipient): void
    {
        $recipientKey = 'user_'.$recipient->id;
        DB::table('request_effects')->whereNull('completed_at')->whereNotNull('telegram_deferrals->'.$recipientKey)
            ->eachById(function (\stdClass $effect) use ($recipientKey): void {
                Cache::lock('request-effects:'.$effect->approval_request_id, 600)->get(function () use ($effect, $recipientKey): void {
                    $pending = DB::table('request_effects')->where('id', $effect->id)->whereNull('completed_at')->first();
                    $deferrals = json_decode($pending->telegram_deferrals ?? '{}', true, flags: JSON_THROW_ON_ERROR);
                    if (isset($deferrals[$recipientKey])) {
                        unset($deferrals[$recipientKey]);
                        DB::table('request_effects')->where('id', $effect->id)->update([
                            'telegram_deferrals' => $deferrals ? json_encode($deferrals, JSON_THROW_ON_ERROR) : null,
                            'retry_after_at' => null,
                        ]);
                    }
                });
            });
    }

    private function isDeferred(\stdClass $effect): bool
    {
        return $effect->retry_after_at !== null && $effect->retry_after_at > now()->toDateTimeString();
    }

    private function telegramForbiddenReason(TelegramException $error): string
    {
        $message = strtolower($error->getMessage());

        return match (true) {
            str_contains($message, 'user is deactivated') => 'account_deactivated',
            str_contains($message, "bot can't initiate conversation") => 'chat_not_started',
            default => 'telegram_forbidden',
        };
    }

    private function deliverEvent(\stdClass $effect, ApprovalRequest $request, array $payload, callable $step, array &$steps): void
    {
        if (str_starts_with($effect->event, 'cash-')) {
            $this->deliverCashHandover(explode(':', $effect->event, 2)[0], $request, $payload, $step);

            return;
        }
        if (str_starts_with($effect->event, 'route-')) {
            $this->deliverRoute($effect, $request, $payload, $step);

            return;
        }
        if (str_starts_with($effect->event, 'approver-added:')) {
            $this->deliverAddedApprover($effect, $request, $payload, $step);

            return;
        }
        $isDecision = str_starts_with($effect->event, 'approved:');
        $isPaid = $effect->event === 'paid';
        $terminal = $isPaid || ($isDecision && $payload['status'] === RequestStatus::APPROVED);
        if ($terminal && $request->isManagementDocument() && $request->status === RequestStatus::APPROVED && ! $request->pdf_url) {
            $step('pdf', function () use ($request, $effect) {
                DB::transaction(function () use ($request, $effect) {
                    $locked = ApprovalRequest::lockForUpdate()->findOrFail($request->id);
                    if ($locked->revision === (int) $effect->revision && $locked->status === RequestStatus::APPROVED && ! $locked->pdf_url) {
                        app(ManagementDocumentService::class)->finalize($locked);
                    }
                });
            });
            $request->refresh();
        }
        if (($terminal || $effect->event === 'delivered') && in_array($request->status, RequestStatus::FINANCIAL, true) && ! $request->isManagementDocument()) {
            $step('pdf', function () use ($request, $effect) {
                DB::transaction(function () use ($request, $effect) {
                    $locked = ApprovalRequest::lockForUpdate()->findOrFail($request->id);
                    if ($locked->revision !== (int) $effect->revision) {
                        return;
                    }
                    abort_unless(in_array($locked->status, RequestStatus::FINANCIAL, true), 409);
                    app(PdfGeneratorService::class)->generateProtocol($locked);
                });
            });
            $request->refresh();
        }
        if ($request->revision !== (int) $effect->revision) {
            return;
        }
        if ($terminal || $effect->event === 'rejected') {
            $step('sheets', fn () => GoogleSheetsService::append($request));
        }
        $recipients = collect([$request->applicant, $request->supplyApplicant])->filter();
        if ($terminal) {
            $recipients = $recipients->merge($request->approvals->pluck('approver'))->merge(app(ApprovalRequestAccess::class)->financialRecipients($request));
        }
        if ($effect->event === 'cancelled' && isset($payload['author_access_cause'])) {
            $recipients = $recipients->merge($request->approvals->pluck('approver'));
        }
        if ($isDecision && $request->status === RequestStatus::PENDING_SUPPLY) {
            $recipients = $recipients->merge(User::where('account_status', 'approved')->where('is_active', true)->whereHas('roleRelation', fn ($q) => $q->whereIn('name', ['supplier', 'superadmin']))->get());
        }
        foreach ($recipients->filter()->unique('id') as $recipient) {
            if (! $recipient->telegram_id || ! app(ApprovalRequestAccess::class)->canView($request, $recipient)) {
                continue;
            }
            $lang = $recipient->lang ?? 'ru';
            $text = app(RequestEventMessage::class)->text($request, $effect->event, $payload, $lang);
            $keyboard = InlineKeyboardMarkup::make();
            if ($isDecision && $request->status === RequestStatus::PENDING_SUPPLY && app(\App\Policies\ApprovalRequestPolicy::class)->manageSupply($recipient, $request)) {
                $keyboard->addRow(InlineKeyboardButton::make(__('notifications.manage_supply', [], $lang), callback_data: 'convert_supply:'.$request->id));
            }
            $keyboard->addRow(InlineKeyboardButton::make(__('notifications.open_request', [], $lang), url: route('requests.detail', $request->id)));
            if (! in_array('message:'.$recipient->id, $steps, true)) {
                $pages = app(TelegramNotificationMessage::class)->pages($text);
                foreach ($pages as $index => $page) {
                    $last = $index === array_key_last($pages);
                    $key = $last ? 'message:'.$recipient->id : 'message-page:'.$recipient->id.':'.$index;
                    if (! $step($key, fn () => app(Nutgram::class)->sendMessage($page, chat_id: $recipient->telegram_id, parse_mode: 'HTML', reply_markup: $last ? $keyboard : null), $recipient)) {
                        break;
                    }
                }
            }
            if ($terminal && ($request->isManagementDocument() || in_array('pdf', $steps, true)) && $request->pdf_url && Storage::disk('local')->exists($request->pdf_url)) {
                $step('pdf:'.$recipient->id, function () use ($request, $recipient, $isPaid, $lang, $effect) {
                    $stream = fopen(Storage::disk('local')->path($request->pdf_url), 'r');
                    try {
                        $caption = app(RequestEventMessage::class)->protocolCaption($request, $isPaid, $lang);
                        app(RequestNotificationAccess::class)->assertCanSend($request, $recipient, 'view', (int) $effect->revision);
                        app(Nutgram::class)->sendDocument(
                            InputFile::make($stream),
                            chat_id: $recipient->telegram_id,
                            caption: $caption,
                            clientOpt: ['timeout' => 30, 'connect_timeout' => 10],
                        );
                    } finally {
                        if (is_resource($stream)) {
                            fclose($stream);
                        }
                    }
                }, $recipient);
            }
        }
        if ($isDecision && $request->status === RequestStatus::PENDING_APPROVAL && $request->expected_approval_level === $payload['level']) {
            $approval = $request->approvals->firstWhere('level', $payload['level']);
            $next = $approval?->approver;
            if ($next?->telegram_id && app(ApprovalParticipantPolicy::class)->canDecide($request, $next)) {
                $lang = $next->lang ?? 'ru';
                $pages = app(ApprovalNotificationMessage::class)->pages($request, $lang);
                foreach ($pages as $pageIndex => $page) {
                    $isLast = $pageIndex === array_key_last($pages);
                    $key = $isLast ? 'next:'.$next->id : 'next-page:'.$next->id.':'.$pageIndex;
                    $delivered = $step($key, function () use ($request, $next, $approval, $lang, $page, $isLast) {
                        $keyboard = \App\Telegram\DecisionKeyboard::make($request, $lang);
                        app(Nutgram::class)->sendMessage(text: $page, chat_id: $next->telegram_id, parse_mode: 'HTML', reply_markup: $isLast ? $keyboard : null);
                        if ($isLast) {
                            $approval->update(['notified_at' => now()]);
                        }
                    }, $next, 'decision');
                    if (! $delivered) {
                        break;
                    }
                }
                foreach ($request->attachments as $attachment) {
                    $step('file:'.$next->id.':'.$attachment->id, function () use ($request, $next, $attachment) {
                        $copy = clone $request;
                        $copy->setRelation('attachments', collect([$attachment]));
                        app(RequestCreationNotifier::class)->forwardAttachments($copy, $next, true);
                    }, $next, 'decision');
                }
            }
        }
    }

    private function deliverCashHandover(string $event, ApprovalRequest $request, array $payload, callable $step): void
    {
        $tranche = $request->tranches->find($payload['tranche_id']);
        $handover = $tranche?->cash_handover;
        if (! $handover || ! hash_equals($handover['token'], $payload['token'])
            || ($event === 'cash-ready' && ($request->status !== RequestStatus::APPROVED || $tranche->status !== 'pending'))) {
            return;
        }

        $access = app(ApprovalRequestAccess::class);
        if ($event === 'cash-disputed') {
            $recipients = $access->financialRecipients($request);
            $finance = User::find($payload['finance_id']);
            if ($finance?->isApproved() && $finance->hasRole(['admin', 'superadmin', 'treasurer'])
                && $access->financialQuery(ApprovalRequest::query(), $finance)->whereKey($request->id)->exists()) {
                $recipients->push($finance);
            }
        } else {
            $recipients = collect([User::find($payload['recipient_id'])]);
        }

        foreach ($recipients->filter()->unique('id') as $recipient) {
            if (! $recipient->isApproved() || ! $recipient->telegram_id || ! $access->canView($request, $recipient)) {
                continue;
            }
            $lang = $recipient->lang ?? 'ru';
            $parameters = [
                'request' => $request->id,
                'tranche' => $tranche->id,
                'amount' => number_format((float) $payload['amount'], 2, '.', ' ').' '.$payload['currency'],
                'person' => $payload['actor'] ?: '—',
                'at' => $payload['at'],
            ];
            $key = 'notifications.'.str_replace('-', '_', $event);
            $text = __($key, $parameters, $lang);
            if ($event === 'cash-ready' && filled($payload['pickup_note'])) {
                $text .= "\n".__('notifications.cash_pickup_note', ['note' => $payload['pickup_note']], $lang);
            }
            $keyboard = InlineKeyboardMarkup::make();
            $action = match (true) {
                $event === 'cash-ready' => 'confirm',
                $event === 'cash-manual' && ! isset($handover['disputed_at']) => 'dispute',
                default => null,
            };
            if ($action) {
                $keyboard->addRow(InlineKeyboardButton::make(__('notifications.cash_'.$action.'_button', [], $lang),
                    callback_data: 'cash:'.$action.':'.$tranche->id.':'.$handover['token']));
            }
            $keyboard->addRow(InlineKeyboardButton::make(__('notifications.open_request', [], $lang),
                url: route('requests.detail', ['id' => $request->id, 'section' => 'payments'])));
            $pages = app(TelegramNotificationMessage::class)->pages($text);
            foreach ($pages as $index => $page) {
                $last = $index === array_key_last($pages);
                $stepKey = $last ? 'message:'.$recipient->id : 'message-page:'.$recipient->id.':'.$index;
                if (! $step($stepKey, fn () => app(Nutgram::class)->sendMessage($page, chat_id: $recipient->telegram_id,
                    parse_mode: 'HTML', reply_markup: $last ? $keyboard : null), $recipient)) {
                    break;
                }
            }
        }
    }

    private function deliverRoute(\stdClass $effect, ApprovalRequest $request, array $payload, callable $step): void
    {
        $recovery = app(ApprovalRecoveryAccess::class);
        $paused = $effect->event !== 'route-resubmitted';
        if ($paused && $request->status !== RequestStatus::APPROVAL_PAUSED) {
            return;
        }
        $recipients = $paused ? $recovery->recipients($request) : collect([$request->applicant])->filter();
        foreach ($recipients as $recipient) {
            if (! $recipient->telegram_id || ! $recipient->isApproved() || ! app(ApprovalRequestAccess::class)->canView($request, $recipient)) {
                continue;
            }
            $lang = $recipient->lang ?? 'ru';
            $text = app(RequestEventMessage::class)->text($request, $effect->event, $payload, $lang);
            $keyboard = InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make(
                __('notifications.'.($paused ? 'edit_approvers' : 'open_request'), [], $lang),
                url: route($paused ? 'requests.approval-route.edit' : 'requests.detail', $request->id)));
            if ($paused) {
                $keyboard->addRow(InlineKeyboardButton::make(__('notifications.edit_approvers_bot', [], $lang),
                    callback_data: "recover_route:{$request->id}_{$request->revision}"));
            }
            foreach (app(TelegramNotificationMessage::class)->pages($text) as $index => $page) {
                if (! $step('route-message:'.$recipient->id.':'.$index, fn () => app(Nutgram::class)->sendMessage(
                    $page, chat_id: $recipient->telegram_id, parse_mode: 'HTML', reply_markup: $keyboard), $recipient, $paused ? 'recovery' : 'view')) {
                    break;
                }
            }
        }

    }

    private function deliverAddedApprover(\stdClass $effect, ApprovalRequest $request, array $payload, callable $step): void
    {
        $recipient = User::find($payload['approver_id'] ?? 0);
        $approval = $request->approvals->firstWhere('id', (int) substr($effect->event, strlen('approver-added:')));
        if ($request->status === RequestStatus::PENDING_APPROVAL && $approval?->status === 'pending'
            && $recipient?->telegram_id && app(ApprovalParticipantPolicy::class)->canDecide($request, $recipient)) {
            $lang = $recipient->lang ?? 'ru';
            $text = app(RequestEventMessage::class)->text($request, $effect->event, $payload, $lang);
            $pages = app(TelegramNotificationMessage::class)->pages($text);
            $keyboard = InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make(__('notifications.open_request', [], $lang), url: route('requests.detail', $request->id)));
            foreach ($pages as $index => $page) {
                $last = $index === array_key_last($pages);
                $key = $last ? 'added:'.$recipient->id : 'added-page:'.$recipient->id.':'.$index;
                if (! $step($key, fn () => app(Nutgram::class)->sendMessage($page, chat_id: $recipient->telegram_id, parse_mode: 'HTML', reply_markup: $last ? $keyboard : null), $recipient, 'added', $approval->id)) {
                    break;
                }
            }
        }

    }

    protected function monotonicSeconds(): float
    {
        return hrtime(true) / 1_000_000_000;
    }

    private function deliveryException(int $id, array $failed): \RuntimeException
    {
        $details = [];
        foreach ($failed as $key => $error) {
            $details[] = $key.': '.$error;
        }

        return new \RuntimeException('Request effect '.$id.' has unfinished delivery steps. Failed steps: '.implode('; ', $details));
    }
}
