<?php
/**
 * Role (group) and permission administration. The admin group is never
 * edited here, and system groups cannot be deleted.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

namespace Lms;

final class RoleService
{
    /**
     * @return array<int, array>
     */
    public static function listGroups(): array
    {
        return Database::run('SELECT * FROM acl_groups ORDER BY is_system DESC, name')->fetchAll();
    }

    public static function getGroup(int $id): ?array
    {
        $row = Database::run('SELECT * FROM acl_groups WHERE id = ?', [$id])->fetch();
        return $row ?: null;
    }

    /**
     * @return array<int, array>
     */
    public static function listPermissions(): array
    {
        return Database::run('SELECT * FROM acl_permissions ORDER BY module, code')->fetchAll();
    }

    /**
     * @return int[]
     */
    public static function groupPermissionIds(int $groupId): array
    {
        return array_map('intval', Database::run(
            'SELECT permission_id FROM acl_group_permissions WHERE group_id = ?',
            [$groupId]
        )->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * @param int[] $permIds
     * @return array{status:string, message:string}
     */
    public static function setGroupPermissions(int $actorId, int $groupId, array $permIds): array
    {
        $group = self::getGroup($groupId);
        if ($group === null) {
            return ['status' => 'error', 'message' => 'Group not found.'];
        }
        if ($group['name'] === 'admin') {
            return ['status' => 'error', 'message' => 'The admin role always has every permission and cannot be edited.'];
        }
        if (!Acl::isAdmin($actorId)) {
            // A delegated role manager may not edit a role they hold or grant
            // a permission they lack: either would be self-promotion.
            if (in_array((string) $group['name'], Acl::forUser($actorId)['roles'], true)) {
                return ['status' => 'error', 'message' => 'Only an administrator can change a role you hold yourself.'];
            }
            $held = Acl::forUser($actorId)['perms'];
            $asked = array_values(array_unique(array_filter(array_map('intval', $permIds))));
            if ($asked !== []) {
                $in    = implode(',', array_fill(0, count($asked), '?'));
                $codes = Database::run("SELECT code FROM acl_permissions WHERE id IN ($in)", $asked)->fetchAll(\PDO::FETCH_COLUMN);
                if (array_diff(array_map('strval', $codes), $held) !== []) {
                    return ['status' => 'error', 'message' => 'You can only grant permissions you hold yourself.'];
                }
            }
        }

        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            Database::run('DELETE FROM acl_group_permissions WHERE group_id = ?', [$groupId]);
            foreach (array_unique(array_map('intval', $permIds)) as $pid) {
                if ($pid > 0) {
                    Database::run('INSERT IGNORE INTO acl_group_permissions (group_id, permission_id) VALUES (?, ?)',
                        [$groupId, $pid]);
                }
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            return ['status' => 'error', 'message' => 'Could not save permissions.'];
        }
        AuditLog::record('role_permissions_update', $actorId, 'acl_group', $groupId, $group['name']);
        return ['status' => 'ok', 'message' => 'Permissions saved for ' . $group['label'] . '.'];
    }

    /**
     * @return array{status:string, message:string}
     */
    public static function createGroup(int $actorId, string $name, string $label): array
    {
        $name = strtolower(trim($name));
        if (!preg_match('/^[a-z][a-z0-9_]{2,63}$/', $name)) {
            return ['status' => 'error', 'message' => 'Use a machine name of lowercase letters, numbers, and underscores.'];
        }
        if (in_array($name, ['admin', 'instructor', 'student', 'class_instructors', 'course_authors', 'super_admin', 'root'], true)) {
            return ['status' => 'error', 'message' => 'That name is reserved.'];
        }
        if (Database::run('SELECT 1 FROM acl_groups WHERE name = ?', [$name])->fetchColumn()) {
            return ['status' => 'error', 'message' => 'A group with that name already exists.'];
        }
        Database::run('INSERT INTO acl_groups (name, label, is_system) VALUES (?, ?, 0)',
            [$name, $label !== '' ? $label : ucfirst($name)]);
        AuditLog::record('role_create', $actorId, 'acl_group', (int) Database::pdo()->lastInsertId(), $name);
        return ['status' => 'ok', 'message' => 'Group created.'];
    }

    public static function deleteGroup(int $actorId, int $groupId): array
    {
        $group = self::getGroup($groupId);
        if ($group === null) {
            return ['status' => 'error', 'message' => 'Group not found.'];
        }
        if ((int) $group['is_system'] === 1) {
            return ['status' => 'error', 'message' => 'System groups cannot be deleted.'];
        }
        Database::run('DELETE FROM acl_groups WHERE id = ?', [$groupId]);
        AuditLog::record('role_delete', $actorId, 'acl_group', $groupId, $group['name']);
        return ['status' => 'ok', 'message' => 'Group deleted.'];
    }
}
