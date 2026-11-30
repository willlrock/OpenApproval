<?php

namespace App\Telegram;

use App\Models\ApprovalRequest;
use App\Models\User;
use App\Support\RequestStatus;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * Pieces of the request card shared by «Мои заявки» and «Мои согласования»
 * in the bot, so both show a request the same way.
 */
class RequestCard
{
    /** Separate notice for a paused route, with the site link and, when allowed, route recovery. */
    public static function sendPausedNotice(Nutgram $bot, ApprovalRequest $request, User $viewer, string $lang): void
    {
        if ($request->status !== RequestStatus::APPROVAL_PAUSED) {
            return;
        }
        $pages = app(\App\Services\TelegramNotificationMessage::class)->pages(app(\App\Services\RequestEventMessage::class)->text(
            $request, 'route-paused:detail', ['unavailable' => $request->route_unavailable ?? []], $lang));
        $keyboard = InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make(__('notifications.open_request', [], $lang), url: route('requests.detail', $request->id)));
        if (app(\App\Services\ApprovalRouteRecovery::class)->canRecover($request, $viewer)) {
            $keyboard->addRow(InlineKeyboardButton::make(__('notifications.edit_approvers_bot', [], $lang), callback_data: "recover_route:{$request->id}_{$request->revision}"));
        }
        foreach ($pages as $page) {
            // Same channel as the card itself, so the notice keeps its place before it.
            app(\App\Services\TelegramReplies::class)->send($bot, $page, parse_mode: 'HTML', reply_markup: $keyboard);
        }
    }

    /** «Зафиксировать поставку» when the viewer may record the factual delivery (same rule as the site). */
    public static function addDeliveryButton(InlineKeyboardMarkup $keyboard, ApprovalRequest $request, User $viewer, string $lang): void
    {
        if (! $request->factual_delivery_date && app(\App\Policies\ApprovalRequestPolicy::class)->recordDelivery($viewer, $request)) {
            $keyboard->addRow(InlineKeyboardButton::make(__('bot.record_delivery_btn', [], $lang), callback_data: "record_delivery:{$request->id}"));
        }
    }

    /** Amount, supplier, optional payment method, creation date and number of files. */
    public static function facts(ApprovalRequest $request, string $lang, bool $withMethod = false): string
    {
        $msg = '';
        if ($request->total_price) {
            $msg .= __('bot.my_detail_amount', [
                'amount' => \App\Support\TelegramFormat::amount($request->total_price),
                'currency' => $request->currency,
            ], $lang)."\n";
        }
        if ($request->supplier_name) {
            $msg .= __('bot.my_detail_supplier', ['name' => e($request->supplier_name)], $lang)."\n";
        }
        if ($withMethod && $request->transaction_type) {
            $method = match ($request->transaction_type) {
                'cash' => __('bot.my_tx_cash', [], $lang),
                'bank' => __('bot.my_tx_bank', [], $lang),
                default => '—',
            };
            $msg .= __('bot.my_detail_method', ['method' => $method], $lang)."\n";
        }
        $msg .= __('bot.my_detail_created', ['date' => $request->created_at->format('d.m.Y H:i')], $lang)."\n";

        return $msg.__('bot.my_detail_files', ['count' => $request->attachments->count()], $lang)."\n\n";
    }

    /** Approval route with each level's decision, date and comment. */
    public static function route(ApprovalRequest $request, string $lang): string
    {
        if ($request->approvals->isEmpty()) {
            return '';
        }

        $msg = __('bot.my_approval_route', [], $lang)."\n";
        foreach ($request->approvals->sortBy('level') as $approval) {
            $name = $approval->approver->full_name ?? __('bot.my_approver_unknown', [], $lang);
            $title = $approval->approver?->title ? " ({$approval->approver->title})" : '';
            $icon = match ($approval->status) {
                'approved' => '✅',
                'rejected' => '❌',
                default => '⏳',
            };

            $msg .= __('bot.my_approval_level', ['icon' => $icon, 'level' => $approval->level, 'name' => e($name.$title)], $lang);
            if ($approval->action_date) {
                $msg .= ' — '.\Carbon\Carbon::parse($approval->action_date)->format('d.m.Y H:i');
            }
            if ($approval->comment) {
                $msg .= "\n   💬 ".e($approval->comment);
            }
            $msg .= "\n";
        }

        return $msg;
    }
}
