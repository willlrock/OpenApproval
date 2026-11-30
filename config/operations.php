<?php

return [
    'settings_path' => storage_path('app/private/operations/infrastructure.enc'),
    'remote_status_path' => storage_path('app/private/operations/remote-status.json'),
    'progress' => [
        'queues' => array_values(array_unique([env('DB_QUEUE', 'default'), 'deadlines'])),
        'ready_age_seconds' => (int) env('OPERATIONS_QUEUE_MAX_READY_AGE', 300),
        'ready_count' => (int) env('OPERATIONS_QUEUE_MAX_READY_COUNT', 100),
        'outbox_age_seconds' => (int) env('OPERATIONS_OUTBOX_MAX_AGE', 600),
        'outbox_count' => (int) env('OPERATIONS_OUTBOX_MAX_COUNT', 100),
        'alert_repeat_seconds' => (int) env('OPERATIONS_ALERT_REPEAT_SECONDS', 900),
    ],
];
