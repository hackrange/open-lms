<?php
/**
 * Secure session lifecycle.
 *
 * Cookie flags are set in php-hardening.ini. Timings are instance settings
 * (Lockdown -> Sign-in sessions); the constants are first-boot fallbacks.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

namespace Lms;

final class Session
{
    private const IDLE_MINUTES = 120;
    private const ABSOLUTE_HOURS = 12;

    /** How often the session id is replaced. */
    private const ROTATE_MINUTES = 30;

    public static function start(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        // The __Host- prefix requires Secure; strip it on plain HTTP (dev only).
        if (!Security::isHttps()) {
            $name = (string) Config::get('session.name', '__Host-lms_session');
            $name = preg_replace('/^__(Host|Secure)-/', '', $name) ?? 'lms_session';
            session_name($name);
            ini_set('session.cookie_secure', '0');
        } else {
            session_name((string) Config::get('session.name', '__Host-lms_session'));
        }

        session_start();
        self::validate();
    }

    private static function validate(): void
    {
        $now = time();
        $ip  = Security::clientIp();

        if (!isset($_SESSION['__created'])) {
            self::stamp($now, $ip);
            return;
        }

        // Bound to the starting network, not the exact address: phones and
        // NAT pools change address mid-session.
        if (Security::ipBindKey((string) ($_SESSION['__ip'] ?? '')) !== Security::ipBindKey($ip)) {
            self::expire($now, $ip);
            return;
        }

        $idle = self::seconds('session_idle_minutes', self::IDLE_MINUTES, 5, 720) * 60;
        if ($now - (int) $_SESSION['__last_activity'] > $idle) {
            self::expire($now, $ip);
            return;
        }

        // Absolute ceiling, however busy the session.
        $absolute = self::seconds('session_absolute_hours', self::ABSOLUTE_HOURS, 1, 24) * 3600;
        if ($now - (int) $_SESSION['__created'] > $absolute) {
            self::expire($now, $ip);
            return;
        }

        // Background polls must not hold the session open.
        if (defined('LMS_PASSIVE_REQUEST')) {
            return;
        }

        $_SESSION['__last_activity'] = $now;

        // Rotate the id only on a page load: doing it mid-flight strands
        // background requests on the deleted id and signs the person out.
        $rotate = self::seconds('session_rotate_minutes', self::ROTATE_MINUTES, 1, 120) * 60;
        if ($now - (int) ($_SESSION['__regenerated'] ?? 0) > $rotate && self::isNavigation()) {
            session_regenerate_id(true);
            $_SESSION['__regenerated'] = $now;
        }
    }

    private static function stamp(int $now, string $ip): void
    {
        $_SESSION['__created']       = $now;
        $_SESSION['__last_activity'] = $now;
        $_SESSION['__ip']            = $ip;
        $_SESSION['__regenerated']   = $now;
    }

    /** End the session and start an empty one in its place. */
    private static function expire(int $now, string $ip): void
    {
        self::closeHistory();
        self::destroy();
        session_start();
        self::stamp($now, $ip);
    }

    /** Close the login history row at the last activity seen, not at now. */
    private static function closeHistory(): void
    {
        $lsId = (int) ($_SESSION['login_session_id'] ?? 0);
        if ($lsId <= 0) {
            return;
        }
        try {
            Database::run(
                'UPDATE login_sessions SET ended_at = last_seen_at WHERE id = ? AND ended_at IS NULL',
                [$lsId]
            );
        } catch (\Throwable $e) {
            // history is best effort
        }
    }

    /** True for a top-level page load; also when the browser does not say. */
    private static function isNavigation(): bool
    {
        if (strcasecmp((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? ''), 'XMLHttpRequest') === 0) {
            return false;
        }
        $dest = strtolower((string) ($_SERVER['HTTP_SEC_FETCH_DEST'] ?? ''));
        return $dest === '' || $dest === 'document';
    }

    /** An instance setting as a bounded integer; the fallback when unreadable. */
    private static function seconds(string $key, int $fallback, int $min, int $max): int
    {
        try {
            $value = (int) Settings::get($key, (string) $fallback);
        } catch (\Throwable $e) {
            return $fallback;
        }
        if ($value <= 0) {
            $value = $fallback;
        }
        return max($min, min($max, $value));
    }

    /** Call right after a successful login. */
    public static function regenerate(): void
    {
        session_regenerate_id(true);
        $_SESSION['__regenerated'] = time();
    }

    public static function destroy(): void
    {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', [
                'expires'  => time() - 42000,
                'path'     => $params['path'],
                'domain'   => $params['domain'],
                'secure'   => $params['secure'],
                'httponly' => $params['httponly'],
                'samesite' => $params['samesite'] ?? 'Strict',
            ]);
        }
        session_destroy();
    }
}
