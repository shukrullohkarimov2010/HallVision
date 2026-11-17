<?php

return [
    'superadmin' => [
        'email' => env('SUPERADMIN_EMAIL'),
        'password' => env('SUPERADMIN_PASSWORD'),
    ],

    'metrics_token' => env('METRICS_TOKEN'),

    // Mandatory 2FA for owners and super admins (docs/01 section 8), with a grace period for new accounts.
    'enforce_two_factor' => (bool) env('ENFORCE_TWO_FACTOR', true),
    'two_factor_grace_days' => (int) env('TWO_FACTOR_GRACE_DAYS', 7),

    // Object storage disk for snapshots and clips (S3 / MinIO); pre-signed URLs need an S3-compatible disk.
    'media_disk' => env('MEDIA_DISK', 's3'),
    'snapshot_ttl' => 300,          // seconds a pre-signed GET lives (docs/03 section 5)
    'snapshot_upload_ttl' => 900,   // seconds a pre-signed PUT lives
    'snapshot_max_bytes' => 512000, // 500 KB (docs/03 section 10)

    // Clips (docs/03): pre-signed PUT for the agent, pre-signed GET for people, size cap of one clip.
    'clip_upload_ttl' => 900,
    'clip_url_ttl' => 300,
    'clip_max_bytes' => 104857600, // 100 MB

    // Detector model handed to edge agents in GET /edge/v1/config (docs/03 section 10).
    'edge_model' => [
        'name' => env('EDGE_MODEL_NAME', 'yolox-s'),
        'version' => env('EDGE_MODEL_VERSION', '1.0.0'),
        'url' => env('EDGE_MODEL_URL'),
        'sha256' => env('EDGE_MODEL_SHA256'),
        'input' => [640, 640],
        'conf' => 0.35,
        'nms' => 0.5,
    ],

    // Push channels (docs/06 section 4.4). Empty values: the channel is skipped and the row is marked suppressed.
    'notifications' => [
        // docs/01 names the variable FCM_CREDENTIALS_PATH; FIREBASE_CREDENTIALS is the older spelling and still wins
        'fcm_credentials' => env('FIREBASE_CREDENTIALS', env('FCM_CREDENTIALS_PATH')),
        'vapid' => [
            'public_key' => env('VAPID_PUBLIC_KEY'),
            'private_key' => env('VAPID_PRIVATE_KEY'),
            'subject' => env('VAPID_SUBJECT'),
        ],
    ],

    // Interface languages: ru (default), tg (Tajik), en.
    'default_locale' => env('DEFAULT_LOCALE', 'ru'),
];
