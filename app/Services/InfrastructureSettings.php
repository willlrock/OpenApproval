<?php

namespace App\Services;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\File;
use RuntimeException;

class InfrastructureSettings
{
    public const SECRETS = ['password', 'repository_password', 'backend_dsn', 'frontend_dsn'];

    public function read(): array
    {
        $path = config('operations.settings_path');
        if (! file_exists($path) && ! is_link($path)) {
            return [];
        }
        if (is_link($path) || ! is_file($path) || filesize($path) > 65536) {
            throw new RuntimeException('Invalid infrastructure settings.');
        }
        $data = json_decode(Crypt::decryptString(File::get($path)), true, 16, JSON_THROW_ON_ERROR);
        if (! is_array($data)) {
            throw new RuntimeException('Invalid infrastructure settings.');
        }

        return $data;
    }

    public function save(string $section, array $values): void
    {
        $this->update($section, fn () => $values);
    }

    public function requestRemoteCheck(string $action): void
    {
        $this->update('remote', function ($values) use ($action) {
            if (! $values) {
                throw new RuntimeException('Remote connection is not configured.');
            }
            $values['action'] = $action;
            $values['request_id'] = (string) \Illuminate\Support\Str::uuid();

            return $values;
        });
    }

    private function update(string $section, callable $change): void
    {
        $path = config('operations.settings_path');
        File::ensureDirectoryExists(dirname($path), 0770);
        // Separate requests must not overwrite the other settings section.
        $lock = fopen(dirname($path).'/.infrastructure.lock', 'c');
        if ($lock === false || ! flock($lock, LOCK_EX)) {
            throw new RuntimeException('Cannot lock infrastructure settings.');
        }
        try {
            $data = $this->read();
            $values = $change($data[$section] ?? []);
            foreach (self::SECRETS as $secret) {
                if (array_key_exists($secret, $values) && empty($values[$secret])) {
                    $values[$secret] = $data[$section][$secret] ?? null;
                }
            }
            $data[$section] = $values;
            File::replace($path, Crypt::encryptString(json_encode($data, JSON_THROW_ON_ERROR)), 0600);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function remote(): ?array
    {
        $remote = $this->read()['remote'] ?? null;
        if ($remote !== null) {
            // Bind requests and successful upload markers to a complete configuration,
            // including secret changes, without exposing a password-derived digest.
            $identity = array_diff_key($remote, array_flip(['request_id', 'action']));
            $remote['revision'] = hash_hmac('sha256', json_encode($identity, JSON_THROW_ON_ERROR), config('app.key'));
        }

        return $remote;
    }

    public function publicSection(string $section): array
    {
        $values = $this->read()[$section] ?? [];
        foreach (self::SECRETS as $secret) {
            if (array_key_exists($secret, $values)) {
                $values[$secret.'_configured'] = ! empty($values[$secret]);
                unset($values[$secret]);
            }
        }

        return $values;
    }

    public function remoteStatus(): ?array
    {
        try {
            $path = config('operations.remote_status_path');
            if (is_link($path) || ! is_file($path) || filesize($path) > 16384) {
                return null;
            }
            $value = json_decode(File::get($path), true, 8, JSON_THROW_ON_ERROR);
            if (($value['revision'] ?? null) !== ($this->remote()['revision'] ?? null)) {
                return null;
            }

            return array_intersect_key($value, array_flip(['phase', 'checked_at', 'request_id']));
        } catch (\Throwable) {
            return null;
        }
    }
}
