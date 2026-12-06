<?php
/**
 * Configuration accessor.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

namespace Lms;

final class Config
{
    private static ?array $data = null;

    public static function load(string $path): void
    {
        if (!is_file($path)) {
            throw new \RuntimeException('Configuration file not found.');
        }
        self::$data = require $path;
    }

    /** Fetch a value by dot path, for example Config::get('database.host'). */
    public static function get(string $key, mixed $default = null): mixed
    {
        if (self::$data === null) {
            throw new \RuntimeException('Configuration not loaded.');
        }
        $value = self::$data;
        foreach (explode('.', $key) as $segment) {
            if (!is_array($value) || !array_key_exists($segment, $value)) {
                return $default;
            }
            $value = $value[$segment];
        }
        return $value;
    }
}
