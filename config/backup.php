<?php

return [
    // Native and Docker schedulers consume the same private settings file.
    'settings_driver' => env('BACKUP_SETTINGS_DRIVER', 'native'),
    // Shared between releases and included in private-file snapshots.
    'settings_path' => storage_path('app/private/operations/backup-settings.json'),
    'timezone' => 'Asia/Tashkent',
    'defaults' => [
        'daily_enabled' => true,
        'daily_time' => '02:30',
        'keep_daily' => 7,
        'keep_deploy' => 3,
        'min_free_mb' => env('BACKUP_SETTINGS_DRIVER', 'native') === 'docker' ? 2048 : 256,
        'online_attempts' => 3,
        ...(env('BACKUP_SETTINGS_DRIVER', 'native') === 'docker' ? [
            'keep_local' => 1,
            'keep_offsite' => 30,
        ] : []),
    ],
    'status_path' => storage_path('app/private/operations/backup-status.json'),
];
