<?php
/**
 * Instance settings stored in the app_config key/value table.
 *
 * Encrypted values are decrypted on read. Rows are cached per request.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

namespace Lms;

final class Settings
{
    /** @var array<string, array{value: ?string, encrypted: bool}>|null */
    private static ?array $cache = null;

    private static function loadAll(): void
    {
        if (self::$cache !== null) {
            return;
        }
        self::$cache = [];
        $rows = Database::run('SELECT config_key, config_value, is_encrypted FROM app_config')->fetchAll();
        foreach ($rows as $row) {
            self::$cache[$row['config_key']] = [
                'value'     => $row['config_value'],
                'encrypted' => (bool) (int) $row['is_encrypted'],
            ];
        }
    }

    public static function get(string $key, ?string $default = null): ?string
    {
        self::loadAll();
        if (!isset(self::$cache[$key])) {
            return $default;
        }
        $entry = self::$cache[$key];
        if ($entry['value'] === null) {
            return $default;
        }
        if ($entry['encrypted']) {
            return Encryption::decrypt($entry['value']) ?? $default;
        }
        return $entry['value'];
    }

    public static function set(string $key, ?string $value, bool $encrypted = false): void
    {
        $stored = ($encrypted && $value !== null) ? Encryption::encrypt($value) : $value;
        Database::run(
            'INSERT INTO app_config (config_key, config_value, is_encrypted)
             VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE config_value = VALUES(config_value), is_encrypted = VALUES(is_encrypted)',
            [$key, $stored, $encrypted ? 1 : 0]
        );
        if (self::$cache !== null) {
            self::$cache[$key] = ['value' => $stored, 'encrypted' => $encrypted];
        }
    }
}
