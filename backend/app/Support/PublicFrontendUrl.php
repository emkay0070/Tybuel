<?php

namespace App\Support;

use LogicException;

final class PublicFrontendUrl
{
    public static function to(string $path): string
    {
        $origin = config('app.frontend_url');

        if (!is_string($origin) || $origin === '') {
            throw new LogicException('FRONTEND_URL must be configured before generating public frontend links.');
        }

        return rtrim($origin, '/') . '/' . ltrim($path, '/');
    }
}
