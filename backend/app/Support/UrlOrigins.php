<?php

namespace App\Support;

final class UrlOrigins
{
    public static function normalize(?string $value): ?string
    {
        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        $value = preg_replace('~^(https?):https?://~i', '$1://', $value) ?? $value;
        $parts = parse_url($value);

        if (!is_array($parts)
            || !isset($parts['scheme'], $parts['host'])
            || !in_array(strtolower($parts['scheme']), ['http', 'https'], true)
            || isset($parts['user'])
            || isset($parts['pass'])
            || (isset($parts['path']) && !in_array($parts['path'], ['', '/'], true))
            || isset($parts['query'])
            || isset($parts['fragment'])) {
            return null;
        }

        $host = strtolower($parts['host']);
        if (str_contains($host, ':') && !str_starts_with($host, '[')) {
            $host = '[' . $host . ']';
        }

        return strtolower($parts['scheme']) . '://' . $host
            . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }

    public static function backend(?string $value, string $environment): ?string
    {
        return self::normalize($value)
            ?? (strtolower($environment) === 'production' ? null : 'http://localhost');
    }

    public static function frontend(?string $value, string $environment): ?string
    {
        return self::normalize($value)
            ?? (strtolower($environment) === 'production' ? null : 'http://localhost:3000');
    }
}
