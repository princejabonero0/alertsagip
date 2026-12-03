<?php

declare(strict_types=1);

return [
    'env' => env('APP_ENV', 'production'),
    'url' => rtrim((string) env('APP_URL', ''), '/'),
    'key' => (string) env('APP_KEY', ''),
    'session_name' => (string) env('SESSION_NAME', 'sagipalert_session'),
    'session_ttl_minutes' => (int) env('SESSION_TTL_MINUTES', '480'),
    'sms_provider' => (string) env('SMS_PROVIDER', 'console'),
];
