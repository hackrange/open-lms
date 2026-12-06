<?php
/**
 * User administration.
 *
 * Callers must check user.manage first; this class enforces the data rules.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

namespace Lms;

final class UserService
{
    /**
     * All users with a comma-separated list of role names.
     *
     * @return array<int, array>
     */
    public static function listAll(): array
    {
        return Database::run(
            "SELECT u.*,
                    COALESCE(GROUP_CONCAT(g.name ORDER BY g.name SEPARATOR ', '), '') AS roles
             FROM users u
             LEFT JOIN user_acl_groups ug ON ug.user_id = u.id
             LEFT JOIN acl_groups g ON g.id = ug.group_id
             GROUP BY u.id
             ORDER BY u.username"
        )->fetchAll();
    }

    public static function getById(int $id): ?array
    {
        $row = Database::run('SELECT * FROM users WHERE id = ?', [$id])->fetch();
        return $row ?: null;
    }

    /**
     * @return int[] group ids the user belongs to
     */
    public static function roleIds(int $userId): array
    {
        return array_map('intval', Database::run(
            'SELECT group_id FROM user_acl_groups WHERE user_id = ?',
            [$userId]
        )->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * @param int[] $roleIds
     * @return array{status:string, message:string, id?:int}
     */
    public static function create(
        int $actorId,
        string $username,
        string $email,
        string $firstName,
        string $lastName,
        string $password,
        bool $active,
        array $roleIds
    ): array {
        $username  = trim($username);
        $email     = strtolower(trim($email));
        $firstName = mb_substr(trim($firstName), 0, 100);
        $lastName  = mb_substr(trim($lastName), 0, 100);
        $fullName  = trim($firstName . ' ' . $lastName);

        if (!preg_match('/^[a-zA-Z0-9_.\-]{3,150}$/', $username)) {
            return ['status' => 'error', 'message' => 'Invalid username.'];
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return ['status' => 'error', 'message' => 'Invalid email address.'];
        }
        if ($firstName === '' || $lastName === '') {
            return ['status' => 'error', 'message' => 'Enter both a first and last name.'];
        }
        [$ok, $errors] = Auth::passwordMeetsPolicy($password);
        if (!$ok) {
            return ['status' => 'error', 'message' => implode(' ', $errors)];
        }
        if (Database::run('SELECT 1 FROM users WHERE username = ? OR email = ?', [$username, $email])->fetchColumn()) {
            return ['status' => 'error', 'message' => 'A user with that username or email already exists.'];
        }

        Database::run(
            'INSERT INTO users (username, email, first_name, last_name, full_name, password_hash, auth_source, is_active, email_verified)
             VALUES (?, ?, ?, ?, ?, ?, "local", ?, 1)',
            [$username, $email, $firstName, $lastName, $fullName, Encryption::hashPassword($password), $active ? 1 : 0]
        );
        $id = (int) Database::pdo()->lastInsertId();
        self::setRoles($actorId, $id, $roleIds);
        AuditLog::record('user_create', $actorId, 'user', $id, $username);
        return ['status' => 'ok', 'message' => 'User created.', 'id' => $id];
    }

    /**
     * Update a user's first and last name, and the derived full name.
     *
     * @return array{status:string, message:string}
     */
    public static function updateName(int $actorId, int $userId, string $firstName, string $lastName): array
    {
        $firstName = trim($firstName);
        $lastName  = trim($lastName);
        if ($firstName === '' || $lastName === '') {
            return ['status' => 'error', 'message' => 'Enter both a first and last name.'];
        }
        if (mb_strlen($firstName) > 100 || mb_strlen($lastName) > 100) {
            return ['status' => 'error', 'message' => 'A name can be at most 100 characters.'];
        }
        if (self::getById($userId) === null) {
            return ['status' => 'error', 'message' => 'User not found.'];
        }
        $fullName = trim($firstName . ' ' . $lastName);
        Database::run(
            'UPDATE users SET first_name = ?, last_name = ?, full_name = ? WHERE id = ?',
            [$firstName, $lastName, $fullName, $userId]
        );
        AuditLog::record('user_name_update', $actorId, 'user', $userId);
        return ['status' => 'ok', 'message' => 'Name updated.'];
    }

    /**
     * @return array{status:string, message:string}
     */
    public static function updateEmail(int $actorId, int $userId, string $email): array
    {
        $email = strtolower(trim($email));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return ['status' => 'error', 'message' => 'Enter a valid email address.'];
        }
        if (self::getById($userId) === null) {
            return ['status' => 'error', 'message' => 'User not found.'];
        }
        $clash = Database::run(
            'SELECT 1 FROM users WHERE email = ? AND id <> ? LIMIT 1',
            [$email, $userId]
        )->fetchColumn();
        if ($clash) {
            return ['status' => 'error', 'message' => 'Another account already uses that email address.'];
        }
        Database::run('UPDATE users SET email = ? WHERE id = ?', [$email, $userId]);
        // Reset links mailed to the old address must stop working.
        Auth::voidResetTokens($userId);
        AuditLog::record('user_email_update', $actorId, 'user', $userId, $email);
        return ['status' => 'ok', 'message' => 'Email address updated.'];
    }

    /** True when any account uses the address as its login or personal email. */
    public static function emailInUse(string $email, ?int $exceptUserId = null): bool
    {
        $email = strtolower(trim($email));
        if ($email === '') {
            return false;
        }
        $sql    = 'SELECT 1 FROM users WHERE (email = ? OR personal_email = ?)';
        $params = [$email, $email];
        if ($exceptUserId !== null) {
            $sql .= ' AND id <> ?';
            $params[] = $exceptUserId;
        }
        return (bool) Database::run($sql . ' LIMIT 1', $params)->fetchColumn();
    }

    /**
     * Set a user's personal (communications-only) email. Empty clears it.
     *
     * @param bool $enforceUnique when true (end-user self-edit) the address may not
     *   collide with any existing login or personal email. Admins pass false to
     *   allow deliberate duplicates.
     * @return array{status:string, message:string}
     */
    public static function updatePersonalEmail(int $actorId, int $userId, string $email, bool $enforceUnique): array
    {
        $email = strtolower(trim($email));
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return ['status' => 'error', 'message' => 'Enter a valid personal email address, or leave it blank.'];
        }
        if (self::getById($userId) === null) {
            return ['status' => 'error', 'message' => 'User not found.'];
        }
        if ($email !== '' && $enforceUnique && self::emailInUse($email, $userId)) {
            return ['status' => 'error', 'message' => 'That email address is already in use by another account.'];
        }
        Database::run('UPDATE users SET personal_email = ? WHERE id = ?', [$email !== '' ? $email : null, $userId]);
        AuditLog::record('user_personal_email_update', $actorId, 'user', $userId, $email !== '' ? $email : 'cleared');
        return ['status' => 'ok', 'message' => 'Personal email updated.'];
    }

    /**
     * Allow or withdraw single sign-on for a password account. Only an
     * administrator's explicit link lets SSO adopt a local account.
     *
     * @param string $provider 'oidc', 'saml', or '' to go back to password only.
     * @return array{status:string, message:string}
     */
    public static function setSsoLink(int $actorId, int $userId, string $provider): array
    {
        $provider = trim($provider);
        if (!in_array($provider, ['', 'oidc', 'saml'], true)) {
            return ['status' => 'error', 'message' => 'Choose a valid sign-in method.'];
        }
        $user = self::getById($userId);
        if ($user === null) {
            return ['status' => 'error', 'message' => 'User not found.'];
        }
        // Directory accounts already sign in through their provider.
        if (($user['auth_source'] ?? 'local') !== 'local') {
            return ['status' => 'error', 'message' => 'This account already signs in with single sign-on.'];
        }

        if ($provider === '') {
            // Clear the bound subject too, so a re-link starts fresh.
            Database::run('UPDATE users SET sso_link = NULL, sso_subject = NULL WHERE id = ?', [$userId]);
            AuditLog::record('user_sso_unlink', $actorId, 'user', $userId, (string) $user['email']);
            return ['status' => 'ok', 'message' => 'Single sign-on disabled for this account; it now signs in with a password only.'];
        }

        // A subject from one provider must never be honored for another.
        $clearSubject = ($user['sso_link'] ?? null) !== $provider;
        Database::run(
            'UPDATE users SET sso_link = ?' . ($clearSubject ? ', sso_subject = NULL' : '') . ' WHERE id = ?',
            [$provider, $userId]
        );
        AuditLog::record('user_sso_link', $actorId, 'user', $userId, $provider . ' ' . (string) $user['email']);
        return [
            'status'  => 'ok',
            'message' => 'Single sign-on enabled for this account. It can now sign in with a password or with '
                . ($provider === 'oidc' ? 'Microsoft' : 'the identity provider') . '.',
        ];
    }

    public static function setActive(int $actorId, int $userId, bool $active): void
    {
        // An admin cannot deactivate their own account.
        if ($userId === $actorId && !$active) {
            return;
        }
        Database::run('UPDATE users SET is_active = ? WHERE id = ?', [$active ? 1 : 0, $userId]);
        if (!$active) {
            RememberDevice::forgetAll($userId);
        }
        AuditLog::record($active ? 'user_activate' : 'user_deactivate', $actorId, 'user', $userId);
    }

    /**
     * Set a user's email verified flag by hand. Verifying burns any pending
     * code and fulfills a pending signup link. Admins cannot unverify themselves.
     */
    public static function setEmailVerified(int $actorId, int $userId, bool $verified): void
    {
        if ($userId <= 0 || ($userId === $actorId && !$verified) || self::getById($userId) === null) {
            return;
        }
        Database::run('UPDATE users SET email_verified = ? WHERE id = ?', [$verified ? 1 : 0, $userId]);
        AuditLog::record($verified ? 'user_email_verify' : 'user_email_unverify', $actorId, 'user', $userId);
        if ($verified) {
            Database::run(
                'UPDATE user_tokens SET used_at = NOW()
                 WHERE user_id = ? AND type = "email_otp" AND used_at IS NULL',
                [$userId]
            );
            SignupLinkService::fulfillSignup($userId);
        }
    }

    /**
     * Permanently delete a user; foreign keys remove or detach related rows.
     * Refuses self-deletion and the last active administrator.
     *
     * @return array{status:string, message:string}
     */
    public static function delete(int $actorId, int $userId): array
    {
        if ($userId === $actorId) {
            return ['status' => 'error', 'message' => 'You cannot delete your own account.'];
        }
        $user = self::getById($userId);
        if ($user === null) {
            return ['status' => 'error', 'message' => 'User not found.'];
        }
        if (Acl::isAdmin($userId)) {
            $otherAdmins = (int) Database::run(
                "SELECT COUNT(DISTINCT u.id)
                 FROM users u
                 JOIN user_acl_groups ug ON ug.user_id = u.id
                 JOIN acl_groups g ON g.id = ug.group_id AND g.name = 'admin'
                 WHERE u.is_active = 1 AND u.id <> ?",
                [$userId]
            )->fetchColumn();
            if ($otherAdmins === 0) {
                return ['status' => 'error', 'message' => 'Cannot delete the last active administrator.'];
            }
        }
        $username = (string) $user['username'];
        Database::run('DELETE FROM users WHERE id = ?', [$userId]);
        AuditLog::record('user_delete', $actorId, 'user', $userId, $username);
        Acl::invalidate($userId);
        return ['status' => 'ok', 'message' => 'User ' . $username . ' deleted.'];
    }

    /**
     * @return array{status:string, message:string}
     */
    public static function setPassword(int $actorId, int $userId, string $password): array
    {
        [$ok, $errors] = Auth::passwordMeetsPolicy($password);
        if (!$ok) {
            return ['status' => 'error', 'message' => implode(' ', $errors)];
        }
        Database::run('UPDATE users SET password_hash = ? WHERE id = ?',
            [Encryption::hashPassword($password), $userId]);
        AuditLog::record('user_password_reset', $actorId, 'user', $userId);
        Auth::revokeSessions($userId);
        $target = self::getById($userId);
        if ($target !== null) {
            NotificationService::passwordChanged($target);
        }
        return ['status' => 'ok', 'message' => 'Password updated.'];
    }

    /**
     * Replace a user's role membership.
     *
     * @param int[] $roleIds
     */
    public static function setRoles(int $actorId, int $userId, array $roleIds): void
    {
        $adminGroupId = (int) Database::run('SELECT id FROM acl_groups WHERE name = "admin"')->fetchColumn();

        $roleIds = array_values(array_unique(array_map('intval', $roleIds)));

        if (!Acl::isAdmin($actorId)) {
            // Only an administrator grants or removes Administrator; otherwise
            // the target keeps the admin membership it had.
            $roleIds = array_values(array_diff($roleIds, [$adminGroupId]));
            if (Acl::isAdmin($userId)) {
                $roleIds[] = $adminGroupId;
            }
            // Non-admins cannot edit their own roles, and can change only
            // roles that carry nothing they lack themselves.
            if ($userId === $actorId) {
                AuditLog::record('user_roles_refused', $actorId, 'user', $userId, 'self');
                return;
            }
            $current = array_map('intval', Database::run(
                'SELECT group_id FROM user_acl_groups WHERE user_id = ?', [$userId]
            )->fetchAll(\PDO::FETCH_COLUMN));
            $final = [];
            foreach (array_unique(array_merge($roleIds, $current)) as $gid) {
                $wanted = in_array($gid, $roleIds, true);
                $had    = in_array($gid, $current, true);
                // Roles beyond the actor's reach stay as they were.
                if (Acl::roleWithin($actorId, (int) $gid) ? $wanted : $had) {
                    $final[] = (int) $gid;
                }
            }
            $roleIds = $final;
        } elseif ($userId === $actorId && !in_array($adminGroupId, $roleIds, true)) {
            // Keep the acting admin an admin.
            $roleIds[] = $adminGroupId;
        }

        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            Database::run('DELETE FROM user_acl_groups WHERE user_id = ?', [$userId]);
            foreach (array_unique(array_map('intval', $roleIds)) as $gid) {
                if ($gid > 0) {
                    Database::run('INSERT IGNORE INTO user_acl_groups (user_id, group_id) VALUES (?, ?)',
                        [$userId, $gid]);
                }
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        Acl::invalidate($userId);
        AuditLog::record('user_roles_update', $actorId, 'user', $userId);
    }
}
