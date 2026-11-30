<?php

namespace App\Services;

use App\Models\RequestDraft;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class RequestDraftRetention
{
    public const DAYS = 90;

    public const WARNING_DAYS = 7;

    public function run(DeadlineNotifier $notifier): void
    {
        $now = now();
        $active = RequestDraft::query()->whereNull('submitted_request_id');
        $warning = (clone $active)->where('updated_at', '<=', $now->copy()->subDays(self::DAYS - self::WARNING_DAYS))
            ->where(fn ($q) => $q->whereNull('expiration_warning_delivered_at')->orWhereColumn('expiration_warning_delivered_at', '<', 'updated_at'));
        (clone $warning)->whereIn('user_id', User::query()->select('id')
            ->where('account_status', 'approved')->where('is_active', true)->whereNotNull('telegram_id'))
            ->eachById(function (RequestDraft $draft) use ($warning, $notifier): void {
                $user = User::find($draft->user_id);
                if ($user && $notifier->send($user, 'notifications.draft_expiring', [
                    'id' => $draft->id, 'url' => route('request-drafts.index'),
                ])) {
                    (clone $warning)->whereKey($draft->id)->where('updated_at', $draft->updated_at)
                        ->toBase()->update(['expiration_warning_delivered_at' => now()]);
                }
            }, 100);

        // Unlinked accounts and failed deliveries have no expiry until a warning is delivered.
        $expired = $active->where('updated_at', '<=', $now->copy()->subDays(self::DAYS))
            ->whereColumn('expiration_warning_delivered_at', '>=', 'updated_at')
            ->where('expiration_warning_delivered_at', '<=', $now->copy()->subDays(self::WARNING_DAYS));
        foreach ((clone $expired)->orderBy('updated_at')->limit(100)->pluck('id') as $id) {
            DB::transaction(function () use ($expired, $id): void {
                $draft = (clone $expired)->whereKey($id)->lockForUpdate()->first();
                if ($draft) {
                    app(DraftFileCleanup::class)->removeDraft($draft);
                }
            });
        }
    }
}
