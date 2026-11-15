<?php

return [
    'superadmin' => [
        'email' => env('SUPERADMIN_EMAIL'),
        'password' => env('SUPERADMIN_PASSWORD'),
    ],

    'metrics_token' => env('METRICS_TOKEN'),

    // Object storage disk for snapshots and clips (S3 / MinIO); pre-signed URLs need an S3-compatible disk.
    'media_disk' => env('MEDIA_DISK', 's3'),
    'snapshot_ttl' => 300,          // seconds a pre-signed GET lives (docs/03 section 5)
    'snapshot_upload_ttl' => 900,   // seconds a pre-signed PUT lives
    'snapshot_max_bytes' => 512000, // 500 KB (docs/03 section 10)

    // Interface languages: ru (default), tg (Tajik), en.
    'default_locale' => env('DEFAULT_LOCALE', 'ru'),
];
