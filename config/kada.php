<?php

return [

    'modules_path' => base_path('modules'),

    'plugins_path' => base_path('plugins'),

    'otp' => [
        // نمایش کد OTP در صفحه برای تست. برای اجرای واقعی حتماً false شود.
        'expose_code' => (bool) env('OTP_EXPOSE_CODE', in_array(env('APP_ENV', 'production'), ['local', 'testing'], true)),
        'length' => 6,
        'expires_minutes' => 3,
        'max_attempts' => 5,
    ],

];
