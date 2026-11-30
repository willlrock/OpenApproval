<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\TelegramDeploymentNotifier;
use App\Services\TelegramSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Throwable;

class TelegramSettingsController extends Controller
{
    public function edit(Request $request, TelegramSettings $settings, TelegramDeploymentNotifier $notifier)
    {
        $response = Inertia::render('Dashboard/TelegramSettings', [
            ...$settings->read(),
            'botConfigured' => $notifier->configured(),
            'notice' => $request->session()->get('telegram_notice'),
        ])->toResponse($request);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    public function update(Request $request, TelegramSettings $settings, TelegramDeploymentNotifier $notifier)
    {
        $data = $request->validate([
            'channel_enabled' => ['required', 'boolean'],
            'channel_invite_url' => [Rule::requiredIf($request->boolean('channel_enabled')), 'nullable', 'string',
                'max:255', 'regex:'.TelegramSettings::INVITE_PATTERN],
            'deploy_notifications_enabled' => ['sometimes', 'required', 'boolean'],
            'deploy_chat_id' => ['sometimes', 'nullable', 'string', 'max:32', 'regex:'.TelegramSettings::CHAT_PATTERN],
        ], [
            'channel_invite_url.regex' => 'Укажите ссылку вида https://t.me/имя_канала или https://t.me/+приглашение.',
            'deploy_chat_id.regex' => 'Введите числовой ID чата (для группы обычно -100…) или @имя_канала.',
        ]);
        // Invitation-only clients must not reset existing deployment settings.
        $data = array_replace($settings->read()['settings'], $data);
        if ($data['deploy_notifications_enabled']) {
            if (! $data['deploy_chat_id']) {
                throw ValidationException::withMessages(['deploy_chat_id' => 'Укажите чат для уведомлений о деплое.']);
            }
            if (! $notifier->configured()) {
                throw ValidationException::withMessages(['deploy_notifications_enabled' => 'Сначала настройте токен Telegram-бота на сервере.']);
            }
        }
        try {
            $settings->save($data);
        } catch (Throwable) {
            return back()->withErrors(['settings' => 'Не удалось сохранить настройки Telegram. Повторите попытку.']);
        }
        Log::info('Telegram settings updated', ['user_id' => $request->user()->id,
            'channel_enabled' => (bool) $data['channel_enabled'], 'invite_configured' => ! empty($data['channel_invite_url']),
            'deploy_notifications_enabled' => (bool) $data['deploy_notifications_enabled'],
            'deploy_chat_configured' => ! empty($data['deploy_chat_id'])]);

        return to_route('telegram-settings.edit')->with('telegram_notice', 'Настройки Telegram сохранены.');
    }

    public function test(TelegramSettings $settings, TelegramDeploymentNotifier $notifier)
    {
        try {
            $state = $settings->read();
            if ($state['unavailable']) {
                throw new \RuntimeException('Telegram settings are unavailable.');
            }
            $notifier->send($state['settings'], 'OpenApproval: тестовое уведомление о деплое. Настройки Telegram работают.');
        } catch (Throwable) {
            Log::warning('telegram.deployment_test_failed');
            throw ValidationException::withMessages(['telegram_test' => 'Не удалось отправить сообщение. Проверьте сохранённые настройки, токен бота, ID чата и права бота в Telegram, затем повторите.']);
        }

        return to_route('telegram-settings.edit')->with('telegram_notice', 'Тестовое сообщение отправлено в сохранённый чат.');
    }
}
