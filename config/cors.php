<?php

$defaultOrigin = rtrim((string) env('APP_URL', 'http://localhost'), '/');
$rawOrigins = (string) env('CORS_ALLOWED_ORIGINS', $defaultOrigin);
$allowedOrigins = array_values(array_filter(array_map(
    static fn (string $origin): string => rtrim(trim($origin), '/'),
    explode(',', $rawOrigins)
)));

return [

    /*
    |--------------------------------------------------------------------------
    | Cross-Origin Resource Sharing (CORS) Configuration
    |--------------------------------------------------------------------------
    |
    | Restricts cross-origin API access to explicit first-party / configured
    | origins instead of Laravel's default wildcard (*).
    |
    */

    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['*'],

    'allowed_origins' => $allowedOrigins !== [] ? $allowedOrigins : [$defaultOrigin],

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 0,

    'supports_credentials' => false,

];
