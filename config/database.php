<?php

declare(strict_types=1);

return [
    'host' => env('DB_HOST', '127.0.0.1'),
    'port' => env('DB_PORT', '3306'),
    'database' => env('DB_DATABASE', 'aulasender'),
    'username' => env('DB_USERNAME', 'aulasender'),
    'password' => env('DB_PASSWORD', ''),
    'charset' => 'utf8mb4',
];
