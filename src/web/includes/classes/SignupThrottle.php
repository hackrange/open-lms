<?php
/**
 * Signup email-enumeration throttle.
 *
 * Counts the distinct emails an IP tries in a rolling window, not raw
 * attempts, and blocks with a doubling backoff.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

namespace Lms;

final class SignupThrottle
{
    /** Rolling window over which distinct emails are counted. */
    private const WINDOW = 3600;      // 1 hour
    /** Upper bound on any single block. */
    private const MAX_BLOCK = 3600;   // 1 hour

    public static function enabled(): bool
    {
        return Settings::get('signup_enum_protection', '1') === '1';
    }

    private static function key(string $ip): string
    {
        return 'signup:' . $ip;
    }

    public static function isBlocked(string $ip): bool
    {
        return RateLimiter::isLocked(self::key($ip));
    }

    public static function record(string $ip, string $email): void
    {
        Database::run(
            'INSERT INTO signup_attempts (ip, email) VALUES (?, ?)',
            [$ip, strtolower(trim($email))]
        );
    }

    /** Distinct email addresses this IP has tried within the window. */
    public static function distinctEmails(string $ip): int
    {
        return (int) Database::run(
            'SELECT COUNT(DISTINCT email) FROM signup_attempts
             WHERE ip = ? AND created_at > (NOW() - INTERVAL ? SECOND)',
            [$ip, self::WINDOW]
        )->fetchColumn();
    }

    /** Block the IP, doubling per repeat offense (count in auth_throttle.attempts). */
    public static function penalize(string $ip, int $baseSeconds): void
    {
        $key = self::key($ip);
        $row = Database::run(
            'SELECT attempts FROM auth_throttle WHERE throttle_key = ?',
            [$key]
        )->fetch();
        $offense = ($row ? (int) $row['attempts'] : 0) + 1;
        $seconds = (int) min(self::MAX_BLOCK, $baseSeconds * (2 ** ($offense - 1)));

        Database::run(
            'INSERT INTO auth_throttle (throttle_key, attempts, window_started_at, locked_until)
             VALUES (?, ?, NOW(), DATE_ADD(NOW(), INTERVAL ? SECOND))
             ON DUPLICATE KEY UPDATE attempts = VALUES(attempts),
                 window_started_at = NOW(), locked_until = VALUES(locked_until)',
            [$key, $offense, $seconds]
        );
        AuditLog::record('signup_throttled', null, null, null, 'ip=' . $ip . ' offense=' . $offense . ' secs=' . $seconds);
    }

    /** Record the attempt; true when the caller should refuse this signup. */
    public static function shouldBlock(string $ip, string $email, int $maxEmails, int $baseSeconds): bool
    {
        self::record($ip, $email);
        if (self::distinctEmails($ip) > $maxEmails) {
            self::penalize($ip, $baseSeconds);
            return true;
        }
        return false;
    }
}
