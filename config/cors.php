<?php

/*
|--------------------------------------------------------------------------
| Cross-Origin Resource Sharing (CORS)
|--------------------------------------------------------------------------
|
| Every deployment replaces this file, so nothing server-specific lives here.
| The defaults are the production values; to change the allowed origins on a
| server, set CORS_ALLOWED_ORIGINS in its .env (comma separated) instead of
| editing this file.
|
*/

return [

    'paths' => ['api/*', 'sanctum/csrf-cookie', 'login', 'logout'],

    'allowed_methods' => ['*'],

    'allowed_origins' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env(
            'CORS_ALLOWED_ORIGINS',
            'https://iconicwealth.tfnsolutions.us,http://localhost:3000,http://localhost:5173,http://localhost:5174,http://localhost:5175'
        ))
    ))),

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 0,

    'supports_credentials' => true,

];
