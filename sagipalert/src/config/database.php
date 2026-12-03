<?php

declare(strict_types=1);

return [
    'dsn' => sprintf(
        'pgsql:host=%s;port=%s;dbname=%s',
        env('DB_HOST', '127.0.0.1'),
        env('DB_PORT', '5432'),
        env('DB_NAME', 'sagipalert')
    ),
    'username' => env('DB_USER', 'sagip_app'),
    'password' => env('DB_PASSWORD', ''),
];
