<?php

/*
| In production the frontend and the API are served from the same address
| (every domain and subdomain proxies /api), so no cross-origin access is
| needed. List here only extra origins that really need it, comma separated.
| Authentication uses Bearer tokens (no cookies), so credentials stay off.
*/

return [
    'paths' => ['api/*'],
    'allowed_methods' => ['GET', 'POST', 'PUT', 'DELETE', 'OPTIONS'],
    'allowed_origins' => array_values(array_filter(array_map('trim', explode(',', env('CORS_ALLOWED_ORIGINS', ''))))),
    'allowed_origins_patterns' => [],
    'allowed_headers' => ['Accept', 'Authorization', 'Content-Type', 'X-Requested-With'],
    'exposed_headers' => [],
    'max_age' => 3600,
    'supports_credentials' => false,
];
