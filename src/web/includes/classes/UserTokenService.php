<?php
/**
 * Personal access tokens: a token that acts as one user, used by the MCP
 * authoring endpoint.
 *
 * A token can never do more than its owner can, and its scopes can narrow that
 * further. Only a SHA-256 of the token is stored; the token is shown once.
 * Every token expires (30 days by default, 90 at most).
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

namespace Lms;

final class UserTokenService
{
    public const SCOPES = [
        'course.read'  => 'Read the courses you manage',
        'course.write' => 'Create and change draft courses, lessons, quizzes and glossaries',
    ];
    public const DEFAULT_DAYS = 30;
    public const MAX_DAYS     = 90;
    public const MAX_PER_USER = 10;

    public static function enabled(): bool
    {
        return Settings::get('mcp_enabled', '0') === '1';
    }

    /** Who may hold a token: instructors and administrators with mcp.use. */
    public static function userMayUse(int $userId): bool
    {
        if (Acl::isAdmin($userId)) {
            return true;
        }
        return Acl::hasPermission($userId, 'mcp.use')
            && (Acl::hasPermission($userId, 'course.edit') || Acl::hasPermission($userId, 'course.create'));
    }

    /**
     * Create a token and return it once.
     *
     * @param string[] $scopes
     * @return array{status:string, message:string, token:string}
     */
    public static function create(int $userId, string $label, array $scopes, int $days, string $allowedIps): array
    {
        if (!self::enabled() || !self::userMayUse($userId)) {
            return ['status' => 'error', 'message' => 'Assistant access is not available for your account.', 'token' => ''];
        }
        $label = trim(mb_substr($label, 0, 120));
        if ($label === '') {
            return ['status' => 'error', 'message' => 'Give the token a label so you can tell it apart later.', 'token' => ''];
        }
        $scopes = array_values(array_intersect(array_keys(self::SCOPES), array_map('strval', $scopes)));
        if ($scopes === []) {
            return ['status' => 'error', 'message' => 'Choose at least one thing the token may do.', 'token' => ''];
        }
        $days = max(1, min(self::MAX_DAYS, $days > 0 ? $days : self::DEFAULT_DAYS));
        $ips  = self::normalizeIps($allowedIps);
        if ($ips === null) {
            return ['status' => 'error', 'message' => 'The address list must hold IP addresses or IPv4 ranges such as 203.0.113.0/24, separated by commas.', 'token' => ''];
        }
        $active = (int) Database::run(
            'SELECT COUNT(*) FROM user_api_tokens WHERE user_id = ? AND is_revoked = 0 AND expires_at > UTC_TIMESTAMP()',
            [$userId]
        )->fetchColumn();
        if ($active >= self::MAX_PER_USER) {
            return ['status' => 'error', 'message' => 'You have the most tokens allowed. Revoke one first.', 'token' => ''];
        }
        $plain = 'lmsu_' . bin2hex(random_bytes(32));
        Database::run(
            'INSERT INTO user_api_tokens (user_id, token_hash, label, scopes, allowed_ips, expires_at)
             VALUES (?, ?, ?, ?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? DAY))',
            [$userId, hash('sha256', $plain), $label, implode(',', $scopes), $ips, $days]
        );
        AuditLog::record('user_token_create', $userId, 'user_token', (int) Database::pdo()->lastInsertId(), $label);
        return ['status' => 'ok', 'message' => 'Token created.', 'token' => $plain];
    }

    /** Revoke one of the user's own tokens. */
    public static function revoke(int $userId, int $tokenId): bool
    {
        $done = Database::run(
            'UPDATE user_api_tokens SET is_revoked = 1 WHERE id = ? AND user_id = ? AND is_revoked = 0',
            [$tokenId, $userId]
        )->rowCount() > 0;
        if ($done) {
            AuditLog::record('user_token_revoke', $userId, 'user_token', $tokenId);
        }
        return $done;
    }

    /** Revoke every token a user holds (password change, reset, sign out everywhere). */
    public static function revokeAll(int $userId): void
    {
        try {
            $n = Database::run('UPDATE user_api_tokens SET is_revoked = 1 WHERE user_id = ? AND is_revoked = 0', [$userId])->rowCount();
            if ($n > 0) {
                AuditLog::record('user_token_revoke_all', $userId, 'user', $userId, (string) $n);
            }
        } catch (\Throwable $e) {
            // table not migrated yet: nothing to revoke
        }
    }

    /** Revoke any token. For administrators, from the API page. */
    public static function revokeAsAdmin(int $actorId, int $tokenId): bool
    {
        if (!Acl::isAdmin($actorId)) {
            return false;
        }
        $done = Database::run('UPDATE user_api_tokens SET is_revoked = 1 WHERE id = ? AND is_revoked = 0', [$tokenId])->rowCount() > 0;
        if ($done) {
            AuditLog::record('user_token_revoke_admin', $actorId, 'user_token', $tokenId);
        }
        return $done;
    }

    /** @return array<int, array<string, mixed>> every live token with its owner, for administrators (never the secret) */
    public static function listActive(): array
    {
        return Database::run(
            'SELECT t.id, t.label, t.scopes, t.allowed_ips, t.expires_at, t.last_used_at, t.last_used_ip, t.request_count,
                    u.username, u.first_name, u.last_name
               FROM user_api_tokens t JOIN users u ON u.id = t.user_id
              WHERE t.is_revoked = 0 AND t.expires_at > UTC_TIMESTAMP()
              ORDER BY t.last_used_at DESC, t.id DESC LIMIT 200'
        )->fetchAll();
    }

    /** Spend one unit of a per-user daily budget; false when it is used up. */
    public static function spend(int $userId, string $what, int $perDay): bool
    {
        $key = 'mcp:' . $what . ':' . $userId;
        if (RateLimiter::isLocked($key)) {
            return false;
        }
        RateLimiter::recordFailure($key, $perDay, 86400);
        return true;
    }

    /** @return array<int, array<string, mixed>> the user's tokens, newest first (never the secret) */
    public static function listFor(int $userId): array
    {
        return Database::run(
            'SELECT id, label, scopes, allowed_ips, expires_at, is_revoked, last_used_at, request_count, created_at
               FROM user_api_tokens WHERE user_id = ? ORDER BY id DESC LIMIT 50',
            [$userId]
        )->fetchAll();
    }

    /**
     * Authenticate the current request by its bearer token.
     *
     * @return array<string, mixed> ['user_id', 'token_id', 'scopes'=>string[]] or ['error', 'status']
     */
    public static function authenticate(): array
    {
        $ipKey = 'mcp:auth:' . Security::clientIp();
        if (RateLimiter::isLocked($ipKey)) {
            return ['error' => 'too_many_failures', 'status' => 429];
        }
        $plain = self::presentedToken();
        $row = $plain === '' ? false : Database::run(
            'SELECT t.id, t.user_id, t.scopes, t.allowed_ips
               FROM user_api_tokens t JOIN users u ON u.id = t.user_id
              WHERE t.token_hash = ? AND t.is_revoked = 0 AND t.expires_at > UTC_TIMESTAMP() AND u.is_active = 1',
            [hash('sha256', $plain)]
        )->fetch();
        // Owner must still be allowed, and the IP on the list. Same refusal for all.
        if (!$row
            || !self::userMayUse((int) $row['user_id'])
            || !self::ipAllowed((string) $row['allowed_ips'], Security::clientIp())) {
            RateLimiter::recordFailure($ipKey, 10, 900);
            return ['error' => 'unauthorized', 'status' => 401];
        }
        RateLimiter::clear($ipKey);

        $rateKey = 'mcp:rate:' . (int) $row['id'];
        if (RateLimiter::isLocked($rateKey)) {
            return ['error' => 'rate_limited', 'status' => 429];
        }
        RateLimiter::recordFailure($rateKey, max(1, (int) Settings::get('mcp_rate_per_minute', '60')) + 1, 60);

        Database::run(
            'UPDATE user_api_tokens SET last_used_at = UTC_TIMESTAMP(), last_used_ip = ?, request_count = request_count + 1 WHERE id = ?',
            [Security::clientIp(), (int) $row['id']]
        );
        return [
            'user_id'  => (int) $row['user_id'],
            'token_id' => (int) $row['id'],
            'scopes'   => array_values(array_filter(explode(',', (string) $row['scopes']))),
        ];
    }

    /** The token from "Authorization: Bearer ...". Never from the address. */
    private static function presentedToken(): string
    {
        foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION'] as $k) {
            $h = (string) ($_SERVER[$k] ?? '');
            if (preg_match('/^Bearer\s+(lmsu_[a-f0-9]{64})$/i', trim($h), $m) === 1) {
                return $m[1];
            }
        }
        return '';
    }

    /** Tidy a comma list of addresses and IPv4 ranges; null when one is not valid. */
    public static function normalizeIps(string $list): ?string
    {
        $out = [];
        foreach (preg_split('/[\s,]+/', trim($list)) ?: [] as $item) {
            if ($item === '') {
                continue;
            }
            if (filter_var($item, FILTER_VALIDATE_IP) !== false) {
                $out[] = $item;
            } elseif (preg_match('#^(\d{1,3}(?:\.\d{1,3}){3})/(\d{1,2})$#', $item, $m) === 1
                && filter_var($m[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false && (int) $m[2] >= 8 && (int) $m[2] <= 32) {
                $out[] = $item;
            } else {
                return null;
            }
        }
        $joined = implode(',', array_unique($out));
        return strlen($joined) <= 500 ? $joined : null;
    }

    public static function ipAllowed(string $list, string $ip): bool
    {
        if ($list === '') {
            return true;
        }
        foreach (explode(',', $list) as $item) {
            if (!str_contains($item, '/')) {
                if (@inet_pton($item) !== false && @inet_pton($item) === @inet_pton($ip)) {
                    return true;
                }
                continue;
            }
            [$net, $bits] = explode('/', $item, 2);
            $a = ip2long($net);
            $b = ip2long($ip);
            if ($a !== false && $b !== false) {
                $mask = -1 << (32 - (int) $bits);
                if (($a & $mask) === ($b & $mask)) {
                    return true;
                }
            }
        }
        return false;
    }
}
