<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\TelegramBroadcast;
use App\Models\User;
use App\Services\TelegramBroadcastService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * Web counterpart of the bot's «Рассылка» in the admin panel. Drafting, the
 * recipient list, the single-queue guarantee and delivery stay in
 * TelegramBroadcastService / SendTelegramBroadcastJob; the delivery report
 * still goes to the sender's Telegram chat.
 */
class BroadcastAdminController extends Controller
{
    public function index(Request $http)
    {
        $broadcasts = TelegramBroadcast::query()
            ->leftJoin('users', 'users.id', '=', 'telegram_broadcasts.created_by')
            ->where('telegram_broadcasts.status', '!=', 'draft')
            ->orderByDesc('telegram_broadcasts.id')
            ->limit(10)
            ->get(['telegram_broadcasts.*', 'users.full_name as author'])
            ->map(fn (TelegramBroadcast $b) => [
                'id' => $b->id,
                'text' => $b->text,
                'status' => $b->status,
                'recipients' => count($b->recipients ?? []),
                'sent' => $b->sent_count,
                'failed' => $b->failed_count,
                'author' => $b->getAttribute('author'),
                'created_at' => $b->created_at?->format('d.m.Y H:i'),
            ]);

        return Inertia::render('Dashboard/Broadcasts', [
            'recipientsCount' => User::where('account_status', 'approved')->where('is_active', true)
                ->where('telegram_id', '>', 0)->count(),
            'hasTelegram' => (bool) $http->user()->telegram_id,
            'broadcasts' => $broadcasts,
        ]);
    }

    public function store(Request $http, TelegramBroadcastService $service)
    {
        $data = $http->validate(['text' => 'required|string|max:4096'], [
            'text.required' => 'Введите текст рассылки.',
            'text.max' => 'Текст рассылки — не длиннее 4096 символов.',
        ]);

        try {
            $broadcast = $service->createDraft($http->user(), $data['text']);
        } catch (AuthorizationException) {
            return back()->withErrors(['text' => 'Отправлять рассылку может администратор с привязанным Telegram: отчёт о доставке приходит в его чат.']);
        } catch (\InvalidArgumentException) {
            return back()->withErrors(['text' => 'Текст рассылки — от 1 до 4096 символов.']);
        }

        $count = count($broadcast->recipients);
        if ($count === 0) {
            $broadcast->update(['status' => 'cancelled']);

            return back()->withErrors(['text' => 'Нет пользователей с привязанным Telegram — отправлять некому.']);
        }

        if (! $service->queue($http->user(), $broadcast->id)) {
            return back()->withErrors(['text' => 'Эта рассылка уже поставлена в очередь.']);
        }

        return redirect()->route('broadcasts.index')
            ->with('success', "Рассылка поставлена в очередь: {$count} получ. Отчёт о доставке придёт вам в Telegram.");
    }
}
