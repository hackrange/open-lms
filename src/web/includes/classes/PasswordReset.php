<?php
/**
 * Self-service password reset: enumeration-safe, throttled, single-use hashed tokens.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

namespace Lms;

final class PasswordReset
{
    private const WINDOW = 900; // 15 minutes

    /** Reset-link lifetime in minutes, clamped. */
    public static function ttlMinutes(): int
    {
        return max(5, min(4320, (int) Settings::get('pwreset_ttl_minutes', '60')));
    }

    /** The same response for every request, to prevent enumeration. */
    private static function generic(): array
    {
        return [
            'status'  => 'ok',
            'message' => 'If an account with that email exists, a password reset link has been sent.',
        ];
    }

    public static function enabled(): bool
    {
        return Settings::get('pwreset_enabled', '1') === '1' && Auth::localLoginEnabled();
    }

    /**
     * Begin a reset: throttle, then issue a token and email the link for a
     * local, active account. Always returns the generic response.
     *
     * @return array{status:string, message:string}
     */
    public static function requestReset(string $email, string $ip): array
    {
        if (!self::enabled()) {
            return self::generic();
        }
        $email = strtolower(trim($email));

        $ipKey = 'pwreset_ip:' . $ip;
        $emKey = 'pwreset_email:' . hash('sha256', $email);
        if (RateLimiter::isLocked($ipKey) || RateLimiter::isLocked($emKey)) {
            return self::generic(); // do not reveal the throttle
        }
        RateLimiter::recordFailure($ipKey, max(1, (int) Settings::get('pwreset_ip_max', '5')), self::WINDOW);
        RateLimiter::recordFailure($emKey, max(1, (int) Settings::get('pwreset_email_max', '3')), self::WINDOW);

        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return self::generic();
        }

        $user = Database::run('SELECT * FROM users WHERE email = ? LIMIT 1', [$email])->fetch();
        $resettable = $user
            && ($user['auth_source'] ?? 'local') === 'local'
            && (int) $user['is_active'] === 1
            && Auth::localLoginAllowedFor((string) $user['username']);

        if ($resettable) {
            // One live reset token per user.
            Database::run(
                'UPDATE user_tokens SET used_at = NOW()
                 WHERE user_id = ? AND type = "password_reset" AND used_at IS NULL',
                [(int) $user['id']]
            );
            $raw = bin2hex(random_bytes(32));
            Database::run(
                'INSERT INTO user_tokens (user_id, token_hash, type, expires_at)
                 VALUES (?, ?, "password_reset", DATE_ADD(NOW(), INTERVAL ? MINUTE))',
                [(int) $user['id'], hash('sha256', $raw), self::ttlMinutes()]
            );
            AuditLog::record('password_reset_request', null, 'user', (int) $user['id']);
            NotificationService::passwordResetLink($user, $raw);
        }

        return self::generic();
    }

    /**
     * Resolve a raw token to its still-valid user row, or null.
     *
     * @return array<string,mixed>|null the user row plus token_id
     */
    public static function validateToken(string $rawToken): ?array
    {
        $rawToken = trim($rawToken);
        if ($rawToken === '' || !ctype_xdigit($rawToken)) {
            return null;
        }
        $row = Database::run(
            'SELECT u.*, ut.id AS token_id
             FROM user_tokens ut JOIN users u ON u.id = ut.user_id
             WHERE ut.token_hash = ? AND ut.type = "password_reset"
               AND ut.used_at IS NULL AND ut.expires_at > NOW()
             LIMIT 1',
            [hash('sha256', $rawToken)]
        )->fetch();
        return $row ?: null;
    }

    /**
     * Complete a reset: set the password, burn all reset tokens, end sessions.
     *
     * @return array{status:string, message:string}
     */
    public static function complete(string $rawToken, string $newPassword): array
    {
        $row = self::validateToken($rawToken);
        if ($row === null) {
            return ['status' => 'error', 'message' => 'This reset link is invalid or has expired. Request a new one.'];
        }
        [$ok, $errors] = Auth::passwordMeetsPolicy($newPassword);
        if (!$ok) {
            return ['status' => 'error', 'message' => implode(' ', $errors)];
        }

        $uid = (int) $row['id']; // u.* -> the user's own id column
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            // Claim the token in one conditional UPDATE that rechecks expiry,
            // so concurrent requests cannot all pass. Only rowCount 1 goes on.
            $claimed = Database::run(
                'UPDATE user_tokens SET used_at = NOW()
                  WHERE id = ? AND type = "password_reset" AND used_at IS NULL AND expires_at > NOW()',
                [(int) $row['token_id']]
            )->rowCount();
            if ($claimed !== 1) {
                $pdo->rollBack();
                return ['status' => 'error', 'message' => 'This reset link is invalid or has expired. Request a new one.'];
            }
            Database::run(
                'UPDATE users SET password_hash = ?, must_change_password = 0, failed_login_attempts = 0, account_locked_until = NULL WHERE id = ?',
                [Encryption::hashPassword($newPassword), $uid]
            );
            Database::run(
                'UPDATE user_tokens SET used_at = NOW()
                 WHERE user_id = ? AND type = "password_reset" AND used_at IS NULL',
                [$uid]
            );
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['status' => 'error', 'message' => 'Could not reset the password. Please try again.'];
        }

        // Revoke every existing session; an attacker may hold one. The password
        // is already changed, so a failure here must not fail the reset.
        for ($try = 0; $try < 2; $try++) {
            try {
                Auth::revokeSessions($uid);
                break;
            } catch (\Throwable $e) {
                if ($try === 1) {
                    error_log('password reset: session cleanup failed for user ' . $uid . ': ' . $e->getMessage());
                }
            }
        }

        AuditLog::record('password_reset_complete', $uid, 'user', $uid);
        NotificationService::passwordChanged($row);
        return ['status' => 'ok', 'message' => 'Your password has been reset. You can now sign in.'];
    }
}
