<?php

return [
    'backups' => [
        'key' => env('KADA_BACKUP_KEY', env('APP_KEY')),
        'max_mb' => (int) env('KADA_BACKUP_MAX_MB', 512),
        'retention_hours' => (int) env('KADA_BACKUP_RETENTION_HOURS', 24),
        'timeout' => (int) env('KADA_BACKUP_TIMEOUT', 75),
    ],

    'realtime' => [
        'enabled' => (bool) env('KADA_REALTIME_ENABLED', false),
        'id' => env('REVERB_APP_ID'),
        'key' => env('REVERB_APP_KEY'),
        'secret' => env('REVERB_APP_SECRET'),
        'host' => env('REVERB_HOST'),
        'port' => (int) env('REVERB_PORT', 443),
        'scheme' => env('REVERB_SCHEME', 'https'),
        'poll_seconds' => (int) env('KADA_REALTIME_POLL_SECONDS', 25),
    ],

    'monitor' => [
        'endpoint' => env('KADA_ERROR_ENDPOINT'),
        'token' => env('KADA_ERROR_TOKEN'),
    ],
];
