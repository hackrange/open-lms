<?php
/**
 * Generic attempt throttling backed by the auth_throttle table.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

namespace Lms;

final class RateLimiter
{
    /** True when the key is currently locked out. */
    public static function isLocked(string $key): bool
    {
        $row = Database::run(
            'SELECT locked_until FROM auth_throttle WHERE throttle_key = ?',
            [$key]
        )->fetch();
        if (!$row || $row['locked_until'] === null) {
            return false;
        }
        return (Database::epoch((string) $row['locked_until']) ?? 0) > time();
    }

    /** Record a failed attempt; locks the key for $window seconds once $max land inside the window. */
    public static function recordFailure(string $key, int $max, int $window): void
    {
        // One atomic statement, so parallel requests cannot count from a stale
        // read. MariaDB assigns left to right: attempts is already new when
        // locked_until tests it, window_started_at still old until the last line.
        Database::run(
            'INSERT INTO auth_throttle (throttle_key, attempts, window_started_at, locked_until)
             VALUES (?, 1, NOW(), IF(1 >= ?, DATE_ADD(NOW(), INTERVAL ? SECOND), NULL))
             ON DUPLICATE KEY UPDATE
                attempts = IF(window_started_at < DATE_SUB(NOW(), INTERVAL ? SECOND), 1, attempts + 1),
                locked_until = IF(window_started_at < DATE_SUB(NOW(), INTERVAL ? SECOND),
                                  NULL,
                                  IF(attempts >= ?, DATE_ADD(NOW(), INTERVAL ? SECOND), locked_until)),
                window_started_at = IF(window_started_at < DATE_SUB(NOW(), INTERVAL ? SECOND), NOW(), window_started_at)',
            [$key, $max, $window, $window, $window, $max, $window, $window]
        );
    }

    /** Clear the counter after a success. */
    public static function clear(string $key): void
    {
        Database::run('DELETE FROM auth_throttle WHERE throttle_key = ?', [$key]);
    }
}
