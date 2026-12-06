<?php
/**
 * "Keep me signed in on this device": a long-lived cookie that signs the same
 * person back in when a request arrives with no session.
 *
 * Author: Tim Rice
 *
 * The cookie is "selector:validator". Only a hash of the validator is stored
 * and it rotates on every use; a validator matching neither the current nor the
 * just-replaced hash is treated as stolen and the row is dropped.
 * SameSite=Lax, so a link from mail or chat still signs the person in.
 */

declare(strict_types=1);

namespace Lms;

final class RememberDevice
{
    /** How long the previous validator is still honored after a rotation. */
    private const GRACE_SECONDS = 60;

    /** Days a remembered device lasts, or 0 when the option is turned off. */
    public static function days(): int
    {
        try {
            $days = (int) Settings::get('remember_device_days', '30');
        } catch (\Throwable $e) {
            return 0;
        }
        return max(0, min(90, $days));
    }

    public static function enabled(): bool
    {
        return self::days() > 0;
    }

    /** Remember the device the current request came from, for this user. */
    public static function issue(int $userId): void
    {
        $days = self::days();
        if ($days <= 0 || $userId <= 0) {
            return;
        }
        $selector  = bin2hex(random_bytes(12));
        $validator = bin2hex(random_bytes(32));
        $expires   = time() + $days * 86400;

        Database::run(
            'INSERT INTO remember_tokens (user_id, selector, validator_hash, ip_address, user_agent, expires_at)
             VALUES (?, ?, ?, ?, ?, ?)',
            [
                $userId,
                $selector,
                hash('sha256', $validator),
                Security::clientIp(),
                mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
                gmdate('Y-m-d H:i:s', $expires),
            ]
        );
        AuditLog::record('remember_device_issued', $userId, 'user', $userId);
        self::setCookie($selector . ':' . $validator, $expires);
    }

    /**
     * Sign the person back in from the cookie. Returns the user id, or null.
     * Call only when the request has no signed-in session.
     */
    public static function restore(): ?int
    {
        [$selector, $validator] = self::readCookie();
        if ($selector === null || !self::enabled()) {
            return null;
        }

        $row = Database::run(
            'SELECT t.*, u.is_active, u.email_verified, u.sessions_valid_after
             FROM remember_tokens t JOIN users u ON u.id = t.user_id
             WHERE t.selector = ?',
            [$selector]
        )->fetch();
        if (!$row) {
            self::clearCookie();
            return null;
        }

        $now     = time();
        $hash    = hash('sha256', $validator);
        $current = hash_equals((string) $row['validator_hash'], $hash);
        $recent  = !$current && $row['prev_hash'] !== null
            && hash_equals((string) $row['prev_hash'], $hash)
            && $now - (Database::epoch((string) $row['rotated_at']) ?? 0) <= self::GRACE_SECONDS;

        if (!$current && !$recent) {
            // Right selector, wrong validator: a replayed copy. End the series.
            Database::run('DELETE FROM remember_tokens WHERE id = ?', [(int) $row['id']]);
            AuditLog::record('remember_device_mismatch', (int) $row['user_id'], 'user', (int) $row['user_id']);
            self::clearCookie();
            return null;
        }

        $cutoff = $row['sessions_valid_after'] !== null
            ? (Database::epoch((string) $row['sessions_valid_after']) ?? 0) : 0;
        if ((Database::epoch((string) $row['expires_at']) ?? 0) < $now
            || !(int) $row['is_active'] || !(int) $row['email_verified']
            || (Database::epoch((string) $row['created_at']) ?? 0) < $cutoff) {
            Database::run('DELETE FROM remember_tokens WHERE id = ?', [(int) $row['id']]);
            self::clearCookie();
            return null;
        }

        // A request racing the rotation keeps its session but leaves the cookie
        // alone: the winner already sent the new one.
        if ($current) {
            $next = bin2hex(random_bytes(32));
            Database::run(
                'UPDATE remember_tokens
                    SET prev_hash = validator_hash, validator_hash = ?, rotated_at = UTC_TIMESTAMP(),
                        last_used_at = UTC_TIMESTAMP(), ip_address = ?
                  WHERE id = ?',
                [hash('sha256', $next), Security::clientIp(), (int) $row['id']]
            );
            self::setCookie($selector . ':' . $next, Database::epoch((string) $row['expires_at']) ?? $now);
        }

        $user = Database::run('SELECT * FROM users WHERE id = ?', [(int) $row['user_id']])->fetch();
        if (!$user) {
            return null;
        }
        Auth::establishSession($user, true);
        $_SESSION['remember_selector'] = $selector;
        return (int) $user['id'];
    }

    /** Forget the device this request came from (sign-out). */
    public static function forgetThisDevice(): void
    {
        [$selector] = self::readCookie();
        $selector ??= (string) ($_SESSION['remember_selector'] ?? '');
        if ($selector !== '') {
            Database::run('DELETE FROM remember_tokens WHERE selector = ?', [$selector]);
        }
        self::clearCookie();
    }

    /** Forget every device for a user, optionally keeping the one this request came from. */
    public static function forgetAll(int $userId, bool $keepThisDevice = false): int
    {
        [$selector] = self::readCookie();
        if ($keepThisDevice && $selector !== null) {
            return Database::run(
                'DELETE FROM remember_tokens WHERE user_id = ? AND selector <> ?',
                [$userId, $selector]
            )->rowCount();
        }
        return Database::run('DELETE FROM remember_tokens WHERE user_id = ?', [$userId])->rowCount();
    }

    /** Devices currently remembered for a user, for the user editor. */
    public static function countFor(int $userId): int
    {
        return (int) Database::run(
            'SELECT COUNT(*) FROM remember_tokens WHERE user_id = ? AND expires_at > UTC_TIMESTAMP()',
            [$userId]
        )->fetchColumn();
    }

    /** Drop expired rows; called from the maintenance cron. */
    public static function prune(): void
    {
        Database::run('DELETE FROM remember_tokens WHERE expires_at < UTC_TIMESTAMP()');
    }

    // ------------------------------------------------------------- cookie

    private static function cookieName(): string
    {
        return Security::isHttps() ? '__Host-lms_remember' : 'lms_remember';
    }

    /** @return array{0: ?string, 1: ?string} selector and validator */
    private static function readCookie(): array
    {
        $raw = (string) ($_COOKIE[self::cookieName()] ?? '');
        if (!preg_match('/^([a-f0-9]{24}):([a-f0-9]{64})$/', $raw, $m)) {
            return [null, null];
        }
        return [$m[1], $m[2]];
    }

    private static function setCookie(string $value, int $expires): void
    {
        setcookie(self::cookieName(), $value, [
            'expires'  => $expires,
            'path'     => '/',
            'secure'   => Security::isHttps(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        $_COOKIE[self::cookieName()] = $value;
    }

    private static function clearCookie(): void
    {
        if (!isset($_COOKIE[self::cookieName()])) {
            return;
        }
        setcookie(self::cookieName(), '', [
            'expires'  => time() - 42000,
            'path'     => '/',
            'secure'   => Security::isHttps(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        unset($_COOKIE[self::cookieName()]);
    }
}
