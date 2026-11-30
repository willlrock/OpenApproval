<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\BackupSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Throwable;

class BackupSettingsController extends Controller
{
    public function edit(Request $request, BackupSettings $settings)
    {
        $response = Inertia::render('Dashboard/Backups', [
            ...$settings->read(),
            'timezone' => config('backup.timezone'),
            'editable' => in_array(config('backup.settings_driver'), ['native', 'docker'], true),
            'driver' => config('backup.settings_driver'),
            'scheduler' => $settings->schedulerStatus(),
        ])->toResponse($request);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    public function update(Request $request, BackupSettings $settings)
    {
        abort_unless(in_array(config('backup.settings_driver'), ['native', 'docker'], true), 409,
            'Резервным копированием управляет сервер. Настройки сайта неприменимы.');

        $data = $request->validate($settings->rules(), [], [
            'daily_enabled' => 'ежедневное копирование',
            'daily_time' => 'время копирования',
            'keep_daily' => 'количество ежедневных копий',
            'keep_deploy' => 'количество копий перед обновлением',
            'min_free_mb' => 'резерв свободного места',
            'online_attempts' => 'количество попыток',
        ]);

        try {
            $settings->save($data);
        } catch (Throwable) {
            return back()->withErrors(['settings' => 'Не удалось сохранить настройки. Проверьте права записи в хранилище и повторите попытку.']);
        }

        Log::info('Backup settings updated', ['user_id' => $request->user()->id, 'settings' => $data]);

        return to_route('backups.edit');
    }
}
