<?php

namespace App\Services;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Validator;
use RuntimeException;
use Throwable;

class BackupSettings
{
    public function rules(): array
    {
        return [
            'daily_enabled' => ['required', 'boolean'],
            'daily_time' => ['required', 'date_format:H:i'],
            'keep_daily' => ['required', 'integer', 'between:1,3650'],
            'keep_deploy' => ['required', 'integer', 'between:1,1000'],
            'min_free_mb' => ['required', 'integer', 'between:1,1048576'],
            'online_attempts' => ['required', 'integer', 'between:1,10'],
            ...(config('backup.settings_driver') === 'docker' ? [
                'keep_local' => ['required', 'integer', 'between:1,3650'],
                'keep_offsite' => ['required', 'integer', 'between:1,3650'],
            ] : []),
        ];
    }

    public function read(): array
    {
        $path = config('backup.settings_path');
        $defaults = config('backup.defaults');
        if (! file_exists($path) && ! is_link($path)) {
            return ['settings' => $defaults, 'configured' => false, 'unavailable' => false];
        }

        try {
            if (is_link($path) || ! is_file($path) || filesize($path) > 16384) {
                throw new RuntimeException('Invalid backup settings file.');
            }
            $data = json_decode(File::get($path), true, 32, JSON_THROW_ON_ERROR);
            // Existing native-format settings remain readable after a Docker upgrade.
            if (is_array($data)) {
                $data += array_intersect_key($defaults, array_flip(['keep_local', 'keep_offsite']));
                if (($data['min_free_mb'] ?? null) === 0) {
                    $data['min_free_mb'] = $defaults['min_free_mb'];
                }
            }
            if (! is_array($data) || Validator::make($data, $this->rules())->fails()) {
                throw new RuntimeException('Invalid backup settings.');
            }
            foreach ($defaults as $key => $default) {
                if (gettype($data[$key]) !== gettype($default)) {
                    throw new RuntimeException('Invalid backup setting type.');
                }
            }

            return ['settings' => array_intersect_key($data, $defaults), 'configured' => true, 'unavailable' => false];
        } catch (Throwable) {
            return ['settings' => $defaults, 'configured' => false, 'unavailable' => true];
        }
    }

    public function schedulerStatus(): ?array
    {
        try {
            $path = config('backup.status_path');
            if (! is_file($path) || is_link($path) || filesize($path) > 16384) {
                return null;
            }
            $data = json_decode(File::get($path), true, 16, JSON_THROW_ON_ERROR);
            if (! is_array($data) || ! in_array($data['phase'] ?? null, ['idle', 'running', 'completed', 'failed'], true)
                || ! is_string($data['checked_at'] ?? null)) {
                return null;
            }

            $checked = \Illuminate\Support\Carbon::parse($data['checked_at']);
            $stale = $checked->isBefore(now()->subMinutes($data['phase'] === 'running' ? 480 : 5))
                || $checked->isAfter(now()->addMinutes(2));
            $current = $this->read();
            $applied = ! $current['unavailable'] && is_array($data['settings'] ?? null);
            foreach ($current['settings'] as $key => $value) {
                $applied = $applied && array_key_exists($key, $data['settings'] ?? []) && $data['settings'][$key] === $value;
            }

            return [...array_intersect_key($data, array_flip(['phase', 'checked_at', 'last_success_at', 'offsite_enabled', 'last_local_success_at', 'last_offsite_success_at'])),
                'stale' => $stale, 'settings_applied' => $applied];
        } catch (Throwable) {
            return null;
        }
    }

    public function save(array $data): void
    {
        $settings = [];
        foreach (config('backup.defaults') as $key => $default) {
            $settings[$key] = match (true) {
                is_bool($default) => (bool) $data[$key],
                is_int($default) => (int) $data[$key],
                default => $data[$key],
            };
        }
        $path = config('backup.settings_path');
        File::ensureDirectoryExists(dirname($path), 0770);
        // Atomic replacement: a running backup reads either complete version.
        File::replace($path, json_encode($settings, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT)."\n", 0640);
    }
}
