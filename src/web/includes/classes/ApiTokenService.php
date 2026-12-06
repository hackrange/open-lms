<?php
/**
 * API keys for the RESTful API (certificate lookup). Keys are stored only
 * as SHA-256 hashes; the plaintext is shown once, at creation.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

namespace Lms;

final class ApiTokenService
{
    /** Default per-key request budget per minute; overridable in settings. */
    public const DEFAULT_RATE_PER_MINUTE = 60;

    /** Create a key, returning the plaintext once. */
    public static function createToken(int $actorId, string $label, string $allowedIps = '', int $days = 0): string
    {
        $plain = 'lms_' . bin2hex(random_bytes(32));
        // Optional allowed addresses and lifetime in days (0 = no expiry).
        // The caller validates the list.
        $ips  = UserTokenService::normalizeIps($allowedIps);
        $days = max(0, min(3650, $days));
        Database::run(
            'INSERT INTO api_tokens (token_hash, label, created_by, allowed_ips, expires_at)
             VALUES (?, ?, ?, ?, IF(? > 0, DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? DAY), NULL))',
            [hash('sha256', $plain), substr($label, 0, 120), $actorId, $ips !== null && $ips !== '' ? $ips : null, $days, $days]
        );
        AuditLog::record('api_token_create', $actorId, 'api_token', (int) Database::pdo()->lastInsertId(), $label);
        return $plain;
    }

    public static function revokeToken(int $actorId, int $tokenId): bool
    {
        $n = Database::run('UPDATE api_tokens SET is_revoked = 1 WHERE id = ? AND is_revoked = 0', [$tokenId])->rowCount();
        if ($n > 0) {
            AuditLog::record('api_token_revoke', $actorId, 'api_token', $tokenId);
        }
        return $n > 0;
    }

    /**
     * @return array<int, array>
     */
    public static function listTokens(): array
    {
        return Database::run(
            'SELECT id, label, is_revoked, last_used_at, last_used_ip, request_count, created_at, allowed_ips, expires_at
             FROM api_tokens ORDER BY is_revoked, id DESC'
        )->fetchAll();
    }

    public static function ratePerMinute(): int
    {
        $n = (int) Settings::get('api_rate_per_minute', (string) self::DEFAULT_RATE_PER_MINUTE);
        return max(1, min(6000, $n));
    }

    /**
     * Authenticate the current request. Returns the token row, or
     * ['error' => code, 'status' => http status].
     *
     * @return array<string, mixed>
     */
    public static function authenticate(): array
    {
        $ipKey = 'api:auth:' . Security::clientIp();
        if (RateLimiter::isLocked($ipKey)) {
            return ['error' => 'too_many_failures', 'status' => 429];
        }

        $plain = self::presentedKey();
        $row = $plain === '' ? false : Database::run(
            'SELECT id, label, allowed_ips FROM api_tokens
              WHERE token_hash = ? AND is_revoked = 0
                AND (expires_at IS NULL OR expires_at > UTC_TIMESTAMP())',
            [hash('sha256', $plain)]
        )->fetch();
        // Wrong source address is answered like a wrong key and counts
        // toward the lockout.
        if ($row && !UserTokenService::ipAllowed((string) ($row['allowed_ips'] ?? ''), Security::clientIp())) {
            AuditLog::record('api_token_wrong_address', null, 'api_token', (int) $row['id'], Security::clientIp());
            $row = false;
        }
        if (!$row) {
            RateLimiter::recordFailure(
                $ipKey,
                (int) Config::get('api.max_auth_failures', 10),
                (int) Config::get('api.lockout_window', 900)
            );
            return ['error' => 'unauthorized', 'status' => 401];
        }
        RateLimiter::clear($ipKey);

        $rateKey = 'api:rate:' . (int) $row['id'];
        if (RateLimiter::isLocked($rateKey)) {
            return ['error' => 'rate_limited', 'status' => 429];
        }
        RateLimiter::recordFailure($rateKey, self::ratePerMinute() + 1, 60);

        Database::run(
            'UPDATE api_tokens SET last_used_at = NOW(), last_used_ip = ?, request_count = request_count + 1 WHERE id = ?',
            [Security::clientIp(), (int) $row['id']]
        );
        return $row;
    }

    /** Key from the Authorization or X-API-Key header, never the query string. */
    private static function presentedKey(): string
    {
        foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION'] as $k) {
            if (!empty($_SERVER[$k]) && preg_match('/^Bearer\s+(\S+)$/i', trim((string) $_SERVER[$k]), $m)) {
                return $m[1];
            }
        }
        return trim((string) ($_SERVER['HTTP_X_API_KEY'] ?? ''));
    }
}
