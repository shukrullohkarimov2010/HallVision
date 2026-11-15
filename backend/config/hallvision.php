<?php

return [
    'superadmin' => [
        'email' => env('SUPERADMIN_EMAIL'),
        'password' => env('SUPERADMIN_PASSWORD'),
    ],

    'metrics_token' => env('METRICS_TOKEN'),

    // Interface languages: ru (default), tg (Tajik), en.
    'default_locale' => env('DEFAULT_LOCALE', 'ru'),
];
