<?php

namespace App\Telegram;

use App\Models\ApprovalRequest;
use App\Policies\ApprovalRequestPolicy;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * Buttons shown to the approver whose turn it is. One builder for the creation
 * notice, the "next approver" notice and the «Мои согласования» card, so the
 * bot offers the same actions as the website's request page.
 */
class DecisionKeyboard
{
    public static function make(ApprovalRequest $request, string $lang, bool $withSiteLink = true): InlineKeyboardMarkup
    {
        $token = "{$request->id}_{$request->revision}";
        $keyboard = InlineKeyboardMarkup::make()->addRow(
            InlineKeyboardButton::make(__('bot.notify_approve_btn', [], $lang), callback_data: "approve:{$token}"),
            InlineKeyboardButton::make(__('bot.notify_reject_btn', [], $lang), callback_data: "reject:{$token}")
        );

        $extra = [];
        if (ApprovalRequestPolicy::allowsRequestChanges($request)) {
            $extra[] = InlineKeyboardButton::make(__('bot.notify_changes_btn', [], $lang), callback_data: "changes:{$token}");
        }
        if (ApprovalRequestPolicy::allowsAddingApprover($request)) {
            $extra[] = InlineKeyboardButton::make(__('bot.notify_add_approver_btn', [], $lang), callback_data: "add_apr:{$token}");
        }
        if ($extra) {
            $keyboard->addRow(...$extra);
        }

        if ($withSiteLink) {
            $keyboard->addRow(InlineKeyboardButton::make(__('notifications.open_request', [], $lang), url: route('requests.detail', $request->id)));
        }

        return $keyboard;
    }
}
