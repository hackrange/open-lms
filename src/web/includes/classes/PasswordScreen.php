<?php
/**
 * Weak and breached password screening: a bundled common-password list, plus
 * HaveIBeenPwned's range API (k-anonymity, best-effort).
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

namespace Lms;

final class PasswordScreen
{
    /** @var array<string, true>|null lazily-loaded common-password set */
    private static ?array $common = null;

    /** True when the lowercased password is on the bundled common list. */
    public static function isCommon(string $password): bool
    {
        if (self::$common === null) {
            self::$common = [];
            $file = APP_ROOT . '/includes/data/common-passwords.txt';
            if (is_readable($file)) {
                foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                    self::$common[strtolower(trim($line))] = true;
                }
            }
        }
        return isset(self::$common[strtolower($password)]);
    }

    /** True when HaveIBeenPwned lists the password. Only the SHA-1 prefix is sent; fails open. */
    public static function isBreached(string $password): bool
    {
        $sha1   = strtoupper(sha1($password));
        $prefix = substr($sha1, 0, 5);
        $suffix = substr($sha1, 5);

        $ch = curl_init('https://api.pwnedpasswords.com/range/' . $prefix);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 3,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER     => ['Add-Padding: true', 'User-Agent: LMS-Platform'],
        ]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($body === false || $code !== 200) {
            return false; // fail open: never block on an API problem
        }
        foreach (explode("\n", (string) $body) as $line) {
            $parts = explode(':', trim($line));
            if (strcasecmp($parts[0] ?? '', $suffix) === 0) {
                return ((int) ($parts[1] ?? 0)) > 0;
            }
        }
        return false;
    }

    /** Error string for the password policy, or '' when the password is acceptable. */
    public static function rejectionReason(string $password): string
    {
        if (self::isCommon($password)) {
            return 'That password is too common. Choose something less predictable.';
        }
        if (Settings::get('password_hibp_check', '1') === '1' && self::isBreached($password)) {
            return 'That password has appeared in a known data breach. Please choose a different one.';
        }
        return '';
    }
}
