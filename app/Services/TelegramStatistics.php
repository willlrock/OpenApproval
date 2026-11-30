<?php

namespace App\Services;

use App\Models\ApprovalRequest;
use App\Models\Project;
use App\Models\User;
use App\Telegram\Menu;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use Illuminate\Support\Facades\Log;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

class TelegramStatistics
{
    /** Returns false only if the transport confirms the message was not sent. */
    public function trySend(Nutgram $bot, User $user, int $chatId, ?array $filters): bool
    {
        $opening = $filters === null;
        $text = $opening ? __('bot.stats_title', [], $user->lang ?? 'ru') : $this->report($user, $filters);
        $keyboard = $opening ? $this->sections($user) : Menu::main($user);

        try {
            $bot->sendMessage($text, chat_id: $chatId, parse_mode: $opening ? 'HTML' : null, reply_markup: $keyboard);
        } catch (ConnectException|RequestException $exception) {
            $context = $exception->getHandlerContext();
            $errno = $context['errno'] ?? null;
            if ($exception instanceof RequestException && ($exception->hasResponse() || ! in_array($errno, [28, 52, 55, 56], true))) {
                throw $exception;
            }

            // Once any part of the request has been sent, Telegram may have accepted it.
            $unsent = in_array($errno, [6, 7], true) || (
                isset($context['http_code'], $context['size_upload'], $context['request_size'])
                && $context['http_code'] === 0 && (float) $context['size_upload'] === 0.0 && $context['request_size'] === 0
            );
            Log::warning($unsent ? 'telegram.statistics_transport_unavailable' : 'telegram.statistics_delivery_unknown', [
                'curl_errno' => $errno,
                'stage' => $opening ? 'menu' : 'report',
            ]);

            return ! $unsent;
        }

        return true;
    }

    private function sections(User $user): InlineKeyboardMarkup
    {
        $lang = $user->lang ?? 'ru';
        $keyboard = InlineKeyboardMarkup::make()->addRow(
            InlineKeyboardButton::make(__('bot.stats_general_btn', [], $lang), callback_data: 'stats:general')
        );

        $visible = app(ApprovalRequestAccess::class)->scope(ApprovalRequest::query(), $user);
        $projects = Project::whereIn('id', $visible->select('project_id'))->get();
        foreach ($projects as $project) {
            $keyboard->addRow(InlineKeyboardButton::make("📁 {$project->name}", callback_data: "stats:project:{$project->id}"));
        }

        return $keyboard->addRow(
            InlineKeyboardButton::make(__('bot.stats_month_btn', [], $lang), callback_data: 'stats:month'),
            InlineKeyboardButton::make(__('bot.stats_year_btn', [], $lang), callback_data: 'stats:year'),
        );
    }

    /** Plain-text report built from DashboardMetrics — the same numbers as the website dashboard. */
    public function report(User $user, array $filters): string
    {
        $data = app(DashboardMetrics::class)->forUser($user, $filters);
        $lang = $user->lang ?? 'ru';
        $text = __('bot.stats_visible_requests', ['count' => array_sum($data['counts'])], $lang);
        foreach ($data['counts'] as $status => $count) {
            $text .= "\n".app(TelegramRequestStatus::class)->label($status, $user->lang ?? 'ru').': '.$count;
        }
        $labels = [
            'approved' => __('bot.stats_financial_approved', [], $lang),
            'paid' => __('bot.stats_financial_paid', [], $lang),
            'remaining' => __('bot.stats_financial_remaining', [], $lang),
            'overdue' => __('bot.stats_financial_overdue', [], $lang),
            'rejected' => __('bot.stats_financial_rejected', [], $lang),
        ];
        foreach ($data['financialSummary'] as $currency => $values) {
            $text .= "\n\n".$currency;
            foreach ($labels as $key => $label) {
                $text .= "\n".$label.': '.\App\Support\TelegramFormat::amount($values[$key]);
            }
        }
        $text .= "\n\n".__('bot.stats_payments_period', [], $lang);
        foreach ($data['paymentActivity'] as $currency => $amount) {
            $text .= "\n".$currency.': '.\App\Support\TelegramFormat::amount($amount);
        }

        return $text;
    }
}
