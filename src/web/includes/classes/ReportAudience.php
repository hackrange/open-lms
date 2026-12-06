<?php
/**
 * Report audience filter: resolves a "user or student group" selection into
 * user ids and powers its typeahead. Used by reports.php and analytics.php.
 *
 * Author: Tim Rice
 *
 * Course scope (CourseService::reportScope): null = everyone, [] = nobody,
 * otherwise the allowed course ids.
 */

declare(strict_types=1);

namespace Lms;

final class ReportAudience
{
    /**
     * Search active users and student groups matching $q, for the typeahead.
     *
     * @param int[]|null $courseScope null = all; [] = none; else allowed course ids
     * @return array<int, array{type:string, id:int, label:string}>
     */
    public static function search(string $q, ?array $courseScope, int $limit = 8): array
    {
        $q = trim($q);
        if (mb_strlen($q) < 2 || $courseScope === []) {
            return [];
        }
        $like = '%' . str_replace(['%', '_'], ['\%', '\_'], $q) . '%';
        $out  = [];

        // --- Users -----------------------------------------------------------
        if ($courseScope === null) {
            $users = Database::run(
                'SELECT id, username, full_name FROM users
                 WHERE is_active = 1 AND (username LIKE ? OR full_name LIKE ? OR email LIKE ?)
                 ORDER BY full_name, username LIMIT ?',
                [$like, $like, $like, $limit]
            )->fetchAll();
        } else {
            $in = self::inList($courseScope);
            $users = Database::run(
                "SELECT DISTINCT u.id, u.username, u.full_name FROM users u
                 JOIN enrollments e ON e.user_id = u.id AND e.course_id IN ({$in})
                 WHERE u.is_active = 1 AND (u.username LIKE ? OR u.full_name LIKE ? OR u.email LIKE ?)
                 ORDER BY u.full_name, u.username LIMIT ?",
                [$like, $like, $like, $limit]
            )->fetchAll();
        }
        foreach ($users as $u) {
            $name = trim((string) $u['full_name']) !== '' ? (string) $u['full_name'] : (string) $u['username'];
            $out[] = ['type' => 'user', 'id' => (int) $u['id'], 'label' => $name . ' (' . $u['username'] . ')'];
        }

        // --- Student groups --------------------------------------------------
        if ($courseScope === null) {
            $groups = Database::run(
                'SELECT g.id, g.name,
                        (SELECT COUNT(*) FROM student_group_members m WHERE m.group_id = g.id) AS members
                 FROM student_groups g
                 WHERE g.name LIKE ? ORDER BY g.name LIMIT ?',
                [$like, $limit]
            )->fetchAll();
        } else {
            $in = self::inList($courseScope);
            $groups = Database::run(
                "SELECT DISTINCT g.id, g.name,
                        (SELECT COUNT(*) FROM student_group_members m WHERE m.group_id = g.id) AS members
                 FROM student_groups g
                 JOIN course_group_assignments a ON a.group_id = g.id AND a.course_id IN ({$in})
                 WHERE g.name LIKE ? ORDER BY g.name LIMIT ?",
                [$like, $limit]
            )->fetchAll();
        }
        foreach ($groups as $g) {
            $out[] = ['type' => 'group', 'id' => (int) $g['id'],
                      'label' => $g['name'] . ' (' . (int) $g['members'] . ' member' . ((int) $g['members'] === 1 ? '' : 's') . ')'];
        }

        return $out;
    }

    /**
     * Resolve a selection to user ids, or null for no filter. An empty group
     * returns [0] so the report matches nobody.
     *
     * @return int[]|null
     */
    public static function resolve(?string $type, int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        if ($type === 'user') {
            return [$id];
        }
        if ($type === 'group') {
            $ids = Database::run(
                'SELECT user_id FROM student_group_members WHERE group_id = ?',
                [$id]
            )->fetchAll(\PDO::FETCH_COLUMN);
            $ids = array_map('intval', $ids);
            return $ids === [] ? [0] : $ids;
        }
        return null;
    }

    /**
     * Label for the active filter chip, or null if the selection is outside
     * the caller's scope.
     *
     * @param int[]|null $courseScope
     */
    public static function describe(?string $type, int $id, ?array $courseScope): ?string
    {
        if ($id <= 0) {
            return null;
        }
        if ($type === 'user') {
            if ($courseScope !== null) {
                if ($courseScope === []) {
                    return null;
                }
                $in = self::inList($courseScope);
                $ok = Database::run(
                    "SELECT 1 FROM enrollments WHERE user_id = ? AND course_id IN ({$in}) LIMIT 1",
                    [$id]
                )->fetchColumn();
                if (!$ok) {
                    return null;
                }
            }
            $u = Database::run('SELECT username, full_name FROM users WHERE id = ? AND is_active = 1', [$id])->fetch();
            if (!$u) {
                return null;
            }
            $name = trim((string) $u['full_name']) !== '' ? (string) $u['full_name'] : (string) $u['username'];
            return 'User: ' . $name . ' (' . $u['username'] . ')';
        }
        if ($type === 'group') {
            if ($courseScope !== null) {
                if ($courseScope === []) {
                    return null;
                }
                $in = self::inList($courseScope);
                $ok = Database::run(
                    "SELECT 1 FROM course_group_assignments WHERE group_id = ? AND course_id IN ({$in}) LIMIT 1",
                    [$id]
                )->fetchColumn();
                if (!$ok) {
                    return null;
                }
            }
            $g = Database::run('SELECT name FROM student_groups WHERE id = ?', [$id])->fetch();
            return $g ? 'Group: ' . $g['name'] : null;
        }
        return null;
    }

    /** Safe comma list of integer ids for an IN () clause. */
    private static function inList(array $ids): string
    {
        $ids = array_map('intval', $ids);
        return $ids === [] ? '0' : implode(',', $ids);
    }
}
