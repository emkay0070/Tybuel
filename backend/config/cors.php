<?php

$urlOrigins = require __DIR__ . '/urls.php';

return [

    /*
    |--------------------------------------------------------------------------
    | Cross-Origin Resource Sharing (CORS) Configuration
    |--------------------------------------------------------------------------
    |
    | Here you may configure your settings for cross-origin resource sharing
    | or "CORS". This determines what cross-origin operations may execute
    | in web browsers. You are free to adjust these settings as needed.
    |
    | To learn more: https://developer.mozilla.org/en-US/docs/Web/HTTP/CORS
    |
    */

    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['*'],

    'allowed_origins' => array_values(array_filter([
        // Local development origins — allowed outside production only.
        ...(env('APP_ENV', 'production') === 'production' ? [] : [
            'http://localhost:3000',
            'http://127.0.0.1:3000',
        ]),
        // Explicitly configured frontend origin, e.g. https://tybuel.vercel.app.
        // Never a wildcard; an unset value simply yields no extra origin.
        $urlOrigins['frontend'],
    ])),

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 0,

    'supports_credentials' => true,

];
