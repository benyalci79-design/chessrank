<?php

declare(strict_types=1);

namespace App;

final class Config
{
    public static function get(string $key, ?string $default = null): string
    {
        $value = getenv($key);
        if ($value === false || $value === '') {
            $value = $_ENV[$key] ?? $_SERVER[$key] ?? null;
        }

        if ($value === null || $value === '') {
            if ($default !== null) {
                return $default;
            }
            throw new \RuntimeException(sprintf('Missing environment variable %s', $key));
        }

        return (string) $value;
    }

    public static function int(string $key, int $default): int
    {
        $value = self::get($key, (string) $default);
        return (int) $value;
    }
}
