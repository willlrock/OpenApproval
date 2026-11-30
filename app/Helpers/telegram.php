<?php

use App\Models\User;
use SergiX44\Nutgram\Nutgram;

function checkUserAccess(Nutgram $bot): ?User
{
    $user = User::where('telegram_id', $bot->userId())->first();

    if (! $user) {
        return null;
    }

    $lang = $user->lang ?? 'ru';

    if ($user->account_status === 'new') {
        $bot->sendMessage(__('bot.registration_required', [], $lang));

        return null;
    }

    if ($user->isPending()) {
        $bot->sendMessage(__('bot.cb_pending', [], $lang), parse_mode: 'HTML');

        return null;
    }

    if ($user->isRejected()) {
        $bot->sendMessage(__('bot.cb_rejected_reg', [], $lang), parse_mode: 'HTML');

        return null;
    }

    return $user->isApproved() ? $user : null;
}

/**
 * Decision buttons carry "{id}_{revision}" (older ones only "{id}", revision 1).
 *
 * @return array{0: int, 1: int}
 */
function decisionToken(string|int $raw): array
{
    [$id, $revision] = array_pad(explode('_', (string) $raw, 2), 2, '1');

    return [(int) $id, (int) $revision];
}

/**
 * Acknowledge the tapped inline button and remove its keyboard so it cannot be
 * pressed twice. Both calls are best effort: the message may be gone already.
 */
function dismissTappedButton(Nutgram $bot, mixed ...$answer): void
{
    try {
        $bot->answerCallbackQuery(...$answer);
    } catch (\Exception) {
    }
    try {
        $bot->editMessageReplyMarkup(reply_markup: null);
    } catch (\Exception) {
    }
}

/**
 * Complete one level of a management document. The database changes are
 * transactional: if signature capture or final PDF assembly fails, the
 * approval remains pending and the user can safely retry.
 */
function finalizeManagementDocumentApproval(Nutgram $bot, int $requestId, User $telegramUser, ?string $comment): void
{
    finalizeApproval($bot, $requestId, $comment);
}

/**
 * Finalize an approve action after the optional-comment step. Marks the current
 * approval row as approved (with optional comment), advances to the next level
 * if any, otherwise transitions the request to 'approved' and runs the full
 * post-approval workflow (PDF + Sheets + financial notifications).
 *
 * Called by both `approve_skip:{id}` (no comment) and the ApproveComment
 * conversation (with comment). Re-validates state defensively.
 */
function finalizeApproval(Nutgram $bot, int $requestId, ?string $comment, int $revision = 1, ?string $pastDateReason = null): void
{
    $user = User::where('telegram_id', $bot->userId())->first();
    if (! $user) {
        return;
    }
    try {
        [$request] = app(\App\Services\ApprovalWorkflow::class)->approve($requestId, $user, $comment, $revision, $pastDateReason);
    } catch (\Throwable $error) {
        app(\App\Services\TelegramReplies::class)->send($bot, app(\App\Services\TelegramOperationErrors::class)->message(
            $error, 'bot.operation_access_changed', $user->lang ?? 'ru', 'request.approve'
        ));

        return;
    }
    app(\App\Services\TelegramReplies::class)->send($bot, __('bot.approval_saved', ['id' => $request->id], $user->lang ?? 'ru'));
}
