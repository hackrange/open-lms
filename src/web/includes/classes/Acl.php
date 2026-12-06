<?php
/**
 * Role-based access control and the page guards (requireAuth, requireRole,
 * requirePermission). The admin group passes every permission check.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

namespace Lms;

final class Acl
{
    /** @var array<int, array{roles: string[], perms: string[]}> */
    private static array $cache = [];

    /**
     * Load the role names and permission codes for a user (cached per request).
     *
     * @return array{roles: string[], perms: string[]}
     */
    public static function forUser(int $userId): array
    {
        if (isset(self::$cache[$userId])) {
            return self::$cache[$userId];
        }

        $roles = Database::run(
            'SELECT g.name FROM acl_groups g
             JOIN user_acl_groups ug ON ug.group_id = g.id
             WHERE ug.user_id = ?',
            [$userId]
        )->fetchAll(\PDO::FETCH_COLUMN);

        $perms = Database::run(
            'SELECT DISTINCT p.code FROM acl_permissions p
             JOIN acl_group_permissions gp ON gp.permission_id = p.id
             JOIN user_acl_groups ug ON ug.group_id = gp.group_id
             WHERE ug.user_id = ?',
            [$userId]
        )->fetchAll(\PDO::FETCH_COLUMN);

        return self::$cache[$userId] = [
            'roles' => array_map('strval', $roles),
            'perms' => array_map('strval', $perms),
        ];
    }

    public static function hasRole(int $userId, string $role): bool
    {
        return in_array($role, self::forUser($userId)['roles'], true);
    }

    public static function isAdmin(int $userId): bool
    {
        return self::hasRole($userId, 'admin');
    }

    /**
     * May $actorId act on $targetId's account? An administrator may act on
     * anyone; a delegate only on accounts that hold nothing the actor lacks.
     */
    public static function outranks(int $actorId, int $targetId): bool
    {
        if (self::isAdmin($actorId)) {
            return true;
        }
        if (self::isAdmin($targetId)) {
            return false;
        }
        return array_diff(self::forUser($targetId)['perms'], self::forUser($actorId)['perms']) === [];
    }

    /** True when every permission role $groupId carries is one $actorId holds. */
    public static function roleWithin(int $actorId, int $groupId): bool
    {
        if (self::isAdmin($actorId)) {
            return true;
        }
        $codes = Database::run(
            'SELECT p.code FROM acl_permissions p
             JOIN acl_group_permissions gp ON gp.permission_id = p.id
             WHERE gp.group_id = ?',
            [$groupId]
        )->fetchAll(\PDO::FETCH_COLUMN);
        return array_diff(array_map('strval', $codes), self::forUser($actorId)['perms']) === [];
    }

    public static function hasPermission(int $userId, string $code): bool
    {
        if (self::isAdmin($userId)) {
            return true;   // admin has everything
        }
        return in_array($code, self::forUser($userId)['perms'], true);
    }

    /**
     * The roles that carry a permission, by their human labels. Administrator
     * is always included.
     *
     * @return array<int, string>
     */
    public static function rolesGranting(string $code): array
    {
        $rows = Database::run(
            'SELECT g.label, g.name FROM acl_groups g
               JOIN acl_group_permissions gp ON gp.group_id = g.id
               JOIN acl_permissions p ON p.id = gp.permission_id
              WHERE p.code = ?
              ORDER BY g.name',
            [$code]
        )->fetchAll();

        $out = [];
        foreach ($rows as $r) {
            $label = trim((string) ($r['label'] ?? '')) ?: (string) $r['name'];
            $out[$label] = true;
        }
        return array_keys($out);
    }

    /**
     * The roles a user holds, by their human labels.
     *
     * @return array<int, string>
     */
    public static function roleLabels(int $userId): array
    {
        $rows = Database::run(
            'SELECT g.label, g.name FROM acl_groups g
               JOIN user_acl_groups ug ON ug.group_id = g.id
              WHERE ug.user_id = ?
              ORDER BY g.name',
            [$userId]
        )->fetchAll();

        $out = [];
        foreach ($rows as $r) {
            $out[] = trim((string) ($r['label'] ?? '')) ?: (string) $r['name'];
        }
        return $out;
    }

    // --------------------------------------------------------------- guards
    public static function requireAuth(): array
    {
        $user = Auth::currentUser();
        if ($user === null) {
            // Remember the destination for after login, but only for a
            // top-level same-origin page navigation.
            if (self::isNavigationRequest()) {
                $uri = (string) ($_SERVER['REQUEST_URI'] ?? '');
                if ($uri !== '' && $uri[0] === '/' && ($uri[1] ?? '') !== '/'
                    && !str_starts_with($uri, '/auth/')) {
                    $_SESSION['intended_url'] = $uri;
                }
            }
            header('Location: /auth/login.php');
            exit;
        }
        self::enforcePasswordChange($user);
        return $user;
    }

    /**
     * An account still on a generated password may only change it. Called
     * from init.php for every signed-in request and again from requireAuth.
     *
     * @param array<string, mixed>|null $user
     */
    public static function enforcePasswordChange(?array $user): void
    {
        if ($user === null || (int) ($user['must_change_password'] ?? 0) !== 1 || Impersonation::isActive()) {
            return;
        }
        $script = (string) ($_SERVER['SCRIPT_NAME'] ?? '');
        // Allowed: the profile page, signing out, the logo, and the page's own background polls.
        if (in_array($script, ['/profile.php', '/auth/logout.php', '/saml/sls.php', '/branding.php',
                '/heartbeat.php', '/nav-unread.php', '/push-pending.php'], true)) {
            return;
        }
        if (self::isNavigationRequest()) {
            header('Location: /profile.php?must_change=1');
        } else {
            http_response_code(403);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Change your password first.';
        }
        exit;
    }

    /** True only for a top-level document GET (a real page navigation). */
    private static function isNavigationRequest(): bool
    {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
            return false;
        }
        if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest') {
            return false;
        }
        // No Sec-Fetch-Dest header also counts as a navigation.
        $dest = (string) ($_SERVER['HTTP_SEC_FETCH_DEST'] ?? '');
        return $dest === '' || $dest === 'document';
    }

    /**
     * Pop the remembered post-login destination, or a default. Same-origin
     * relative paths only (no open redirect).
     */
    public static function intendedUrl(string $default = '/index.php'): string
    {
        $url = (string) ($_SESSION['intended_url'] ?? '');
        unset($_SESSION['intended_url']);
        if ($url !== '' && $url[0] === '/' && ($url[1] ?? '') !== '/'
            && !str_starts_with($url, '/auth/')) {
            return $url;
        }
        return $default;
    }

    public static function requireRole(string ...$roles): array
    {
        $user = self::requireAuth();
        foreach ($roles as $role) {
            if (self::hasRole((int) $user['id'], $role)) {
                return $user;
            }
        }
        self::forbid();
    }

    public static function requirePermission(string $code): array
    {
        $user = self::requireAuth();
        if (self::hasPermission((int) $user['id'], $code)) {
            return $user;
        }
        self::forbid();
    }

    private static function forbid(): never
    {
        http_response_code(403);
        exit('You do not have permission to access this resource.');
    }

    /** Drop the cached entry (call after changing a user's group membership). */
    public static function invalidate(int $userId): void
    {
        unset(self::$cache[$userId]);
    }
}
