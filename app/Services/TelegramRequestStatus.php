<?php

namespace App\Services;

use App\Support\RequestStatus;

class TelegramRequestStatus
{
    public function label(string $status, string $lang): string
    {
        $key = match ($status) {
            RequestStatus::DRAFT => 'bot.my_status_draft',
            RequestStatus::PENDING_APPROVAL => 'bot.my_status_pending',
            RequestStatus::APPROVAL_PAUSED => 'notifications.approval_paused',
            RequestStatus::PENDING_SUPPLY => 'bot.my_status_supply',
            RequestStatus::APPROVED => 'bot.my_status_approved',
            RequestStatus::PAID => 'bot.my_status_paid',
            RequestStatus::REVISION_REQUESTED => 'bot.my_status_revision_requested',
            RequestStatus::REJECTED => 'bot.my_status_rejected',
            RequestStatus::CANCELLED => 'bot.my_status_cancelled',
            default => 'bot.my_status_unknown',
        };

        return __($key, [], $lang);
    }
}
