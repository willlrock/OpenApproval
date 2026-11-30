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
            ->where(fn ($q) => $q->whereNull('expiration_warned_at')->orWhereColumn('expiration_warned_at', '<', 'updated_at'));
        foreach ((clone $warning)->orderBy('updated_at')->limit(100)->get() as $draft) {
            if ((clone $warning)->whereKey($draft->id)->where('updated_at', $draft->updated_at)
                ->toBase()->update(['expiration_warned_at' => $now])) {
                $user = User::find($draft->user_id);
                if ($user) {
                    $notifier->send($user, 'notifications.draft_expiring', [
                        'id' => $draft->id, 'url' => route('request-drafts.index'),
                    ]);
                }
            }
        }
        $expired = $active->where('updated_at', '<=', $now->copy()->subDays(self::DAYS))
            ->whereColumn('expiration_warned_at', '>=', 'updated_at')
            ->where('expiration_warned_at', '<=', $now->copy()->subDays(self::WARNING_DAYS));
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
