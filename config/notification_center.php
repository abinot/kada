<?php

return [
    'timezone' => env('NOTIFICATION_TIMEZONE', 'Asia/Tehran'),

    'email' => [
        'enabled' => (bool) env('NOTIFICATION_EMAIL_ENABLED', false),
    ],

    'sms' => [
        'url' => env('NOTIFICATION_SMS_URL'),
        'token' => env('NOTIFICATION_SMS_TOKEN'),
    ],

    'push' => [
        'url' => env('NOTIFICATION_PUSH_URL'),
        'token' => env('NOTIFICATION_PUSH_TOKEN'),
        'public_key' => env('NOTIFICATION_PUSH_PUBLIC_KEY'),
    ],
];
