<?php
/**
 * Impersonation ("view as / sign in as") for support and troubleshooting.
 *
 * Author: Tim Rice
 *
 * The session's effective user id is swapped to the target while the real
 * actor's id is kept alongside. Authority is always checked against the actor:
 *
 *   - admin       -> any active user
 *   - instructor  -> an active student-only user in a group they instruct;
 *                    read-only.
 *
 * Every start and stop is written to the audit log.
 */

declare(strict_types=1);

namespace Lms;

final class Impersonation
{
    /** Session key holding the real (acting) user's id while impersonating. */
    private const KEY = 'impersonator_id';

    /** The acting user's own auth_at, parked while impersonating. */
    private const AUTH_AT_KEY = 'impersonator_auth_at';

    public static function isActive(): bool
    {
        return isset($_SESSION[self::KEY]);
    }

    /** True while a non-administrator is viewing as a student. */
    public static function isReadOnly(): bool
    {
        $actorId = self::originalUserId();
        return $actorId !== null && !Acl::isAdmin($actorId);
    }

    /** The real acting user's id, or null when not impersonating. */
    public static function originalUserId(): ?int
    {
        return self::isActive() ? (int) $_SESSION[self::KEY] : null;
    }

    public static function originalUser(): ?array
    {
        $id = self::originalUserId();
        return $id !== null ? UserService::getById($id) : null;
    }

    /** Checked against the actor's real roles. */
    public static function canImpersonate(int $actorId, int $targetId): bool
    {
        if ($actorId === $targetId) {
            return false;
        }
        $target = UserService::getById($targetId);
        if ($target === null || (int) ($target['is_active'] ?? 0) !== 1) {
            return false;
        }

        if (Acl::isAdmin($actorId)) {
            return true;
        }

        // Instructors: only a target whose ONLY role is student (an allowlist,
        // so custom roles are refused too), and only one of their own students.
        if (Acl::hasRole($actorId, 'instructor')) {
            if (Acl::forUser($targetId)['roles'] !== ['student']) {
                return false;
            }
            return GroupService::isStudentOf($actorId, $targetId);
        }

        return false;
    }

    /** Pages that start something in the viewed user's name on a plain GET. */
    private const ACTING_GETS = [
        '/lessons/vmlab-start.php', '/lessons/guac-launch.php', '/lessons/env-launch.php',
        '/lessons/exam-workspace.php', '/lessons/vmlab-workspace.php', '/media-cast-link.php',
        // Marks the student's notifications delivered.
        '/push-pending.php',
    ];

    /**
     * Keep a non-administrator's view-as read-only: GET and HEAD only, minus
     * ACTING_GETS. Call once per request, after the session is validated.
     */
    public static function enforceReadOnly(): void
    {
        static $checked = false;
        if ($checked || !self::isActive()) {
            return;
        }
        $checked = true;
        $actorId = self::originalUserId();
        if ($actorId === null || Acl::isAdmin($actorId)) {
            return;
        }
        // SCRIPT_NAME, not the typed path: /lessons//x.php and /lessons/x.php/y
        // run the same script.
        $path   = (string) ($_SERVER['SCRIPT_NAME'] ?? '');
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        if ($path === '/impersonate.php') {
            return; // stopping the view must always work
        }
        $readOnlyMethod = in_array($method, ['GET', 'HEAD'], true);
        if ($readOnlyMethod && !in_array($path, self::ACTING_GETS, true)) {
            return;
        }
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        exit('View as is read-only. Stop viewing as this user to make changes.');
    }

    /**
     * Whether the actor is still active, their own sign-in has not been
     * revoked, and they may still view as this user.
     */
    public static function actorStillValid(int $targetId): bool
    {
        $actorId = self::originalUserId();
        if ($actorId === null) {
            return false;
        }
        $actor = Database::run(
            'SELECT sessions_valid_after FROM users WHERE id = ? AND is_active = 1',
            [$actorId]
        )->fetch();
        if (!$actor) {
            return false;
        }
        if ($actor['sessions_valid_after'] !== null) {
            $cutoff = Database::epoch((string) $actor['sessions_valid_after']) ?? 0;
            if ((int) ($_SESSION[self::AUTH_AT_KEY] ?? 0) < $cutoff) {
                return false;
            }
        }
        return self::canImpersonate($actorId, $targetId);
    }

    /** Returns false if already impersonating or not allowed. */
    public static function start(int $actorId, int $targetId): bool
    {
        // No nesting: the stored original id must always be the real person.
        if (self::isActive()) {
            return false;
        }
        if (!self::canImpersonate($actorId, $targetId)) {
            return false;
        }

        $_SESSION[self::KEY]  = $actorId;
        $_SESSION['user_id']  = $targetId;

        // Park the actor's auth_at and stamp a fresh one: auth_at is tested
        // against the EFFECTIVE user's sessions_valid_after.
        $_SESSION[self::AUTH_AT_KEY] = $_SESSION['auth_at'] ?? null;
        $_SESSION['auth_at']         = time();

        // Privilege change: rotate the session id and CSRF token.
        Session::regenerate();
        Security::rotateCsrfToken();

        AuditLog::record('impersonation_start', $actorId, 'user', $targetId,
            'acting as user ' . $targetId);
        return true;
    }

    /** Returns the restored user id, or null if no impersonation was active. */
    public static function stop(): ?int
    {
        $originalId = self::originalUserId();
        if ($originalId === null) {
            return null;
        }
        $targetId = (int) ($_SESSION['user_id'] ?? 0);

        // Restore the actor's real login time, so a revocation made meanwhile
        // still signs them out.
        $_SESSION['auth_at'] = $_SESSION[self::AUTH_AT_KEY] ?? time();
        unset($_SESSION[self::KEY], $_SESSION[self::AUTH_AT_KEY]);
        $_SESSION['user_id'] = $originalId;
        Session::regenerate();
        Security::rotateCsrfToken();

        AuditLog::record('impersonation_stop', $originalId, 'user', $targetId,
            'stopped acting as user ' . $targetId);
        return $originalId;
    }
}
