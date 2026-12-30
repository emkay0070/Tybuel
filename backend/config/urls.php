<?php

use App\Support\UrlOrigins;

$environment = (string) env('APP_ENV', 'production');

return [
    'backend' => UrlOrigins::backend(env('APP_URL'), $environment),
    'frontend' => UrlOrigins::frontend(env('FRONTEND_URL'), $environment),
];
