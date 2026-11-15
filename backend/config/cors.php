<?php

// docs/01 section 8: CORS only for the origins listed in CORS_ALLOWED_ORIGINS (comma separated). The SPA talks to the
// API with Bearer tokens, so credentials (cookies) are not allowed.
$origins = array_values(array_filter(array_map('trim', explode(',', (string) env('CORS_ALLOWED_ORIGINS', env('FRONTEND_URL', 'http://localhost:5173'))))));

return [
    'paths' => ['api/*', 'broadcasting/auth'],
    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],
    'allowed_origins' => $origins,
    'allowed_origins_patterns' => [],
    'allowed_headers' => ['Accept', 'Accept-Language', 'Authorization', 'Content-Type', 'X-Organization-Id', 'X-Requested-With', 'If-None-Match', 'X-Socket-Id'],
    'exposed_headers' => ['ETag', 'X-Server-Time', 'Retry-After', 'Content-Disposition'],
    'max_age' => 3600,
    'supports_credentials' => false,
];
