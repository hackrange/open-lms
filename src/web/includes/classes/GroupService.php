<?php
/**
 * Student groups (cohorts): named sets of users assigned to courses as a unit.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

namespace Lms;

final class GroupService
{
    /** Day codes in week order. */
    public const MEETING_DAYS = [
        'mon' => 'Monday',
        'tue' => 'Tuesday',
        'wed' => 'Wednesday',
        'thu' => 'Thursday',
        'fri' => 'Friday',
        'sat' => 'Saturday',
        'sun' => 'Sunday',
    ];

    // --------------------------------------------------------------- meetings
    /**
     * Set (or clear) a group's scheduled instructor-led meeting.
     *
     * @param string[] $days day codes from MEETING_DAYS; others are ignored
     * @return array{status:string, message:string}
     */
    public static function setMeeting(int $actorId, int $id, string $url, array $days, string $time): array
    {
        $url = trim($url);
        if ($url !== '') {
            if (mb_strlen($url) > 1024 || !preg_match('#^https?://#i', $url) || !filter_var($url, FILTER_VALIDATE_URL)) {
                return ['status' => 'error', 'message' => 'Enter a valid http(s) meeting link, or leave it blank to remove the meeting.'];
            }
        }

        // Known day codes only, in week order.
        $clean = array_values(array_filter(
            array_keys(self::MEETING_DAYS),
            static fn ($code) => in_array($code, $days, true)
        ));
        $daysCsv = $clean === [] ? null : implode(',', $clean);

        $time = trim($time);
        $timeVal = null;
        if ($time !== '' && preg_match('/^([01]?\d|2[0-3]):([0-5]\d)/', $time, $mm)) {
            $timeVal = sprintf('%02d:%02d:00', (int) $mm[1], (int) $mm[2]);
        }

        // A blank link clears the whole meeting.
        if ($url === '') {
            $daysCsv = null;
            $timeVal = null;
        }

        Database::run(
            'UPDATE student_groups SET meeting_url = ?, meeting_days = ?, meeting_time = ? WHERE id = ?',
            [$url !== '' ? $url : null, $daysCsv, $timeVal, $id]
        );
        AuditLog::record('group_meeting_update', $actorId, 'group', $id, $url !== '' ? $url : 'cleared');
        return ['status' => 'ok', 'message' => 'Scheduled meeting saved.'];
    }

    /**
     * The user's groups that have a meeting link set.
     *
     * @return array<int, array> each with name, meeting_url, meeting_days, meeting_time
     */
    public static function listUserMeetings(int $userId): array
    {
        return Database::run(
            "SELECT g.id, g.name, g.meeting_url, g.meeting_days, g.meeting_time
             FROM student_groups g
             JOIN student_group_members m ON m.group_id = g.id
             WHERE m.user_id = ? AND g.meeting_url IS NOT NULL AND g.meeting_url <> ''
             ORDER BY g.name",
            [$userId]
        )->fetchAll();
    }

    public static function hasMeetings(int $userId): bool
    {
        return (bool) Database::run(
            "SELECT 1 FROM student_groups g
             JOIN student_group_members m ON m.group_id = g.id
             WHERE m.user_id = ? AND g.meeting_url IS NOT NULL AND g.meeting_url <> '' LIMIT 1",
            [$userId]
        )->fetchColumn();
    }

    // --------------------------------------------------------------- groups
    /**
     * @return array<int, array> each group with a member_count
     */
    public static function listGroups(): array
    {
        return Database::run(
            'SELECT g.*,
                    (SELECT COUNT(*) FROM student_group_members m WHERE m.group_id = g.id) AS member_count,
                    (SELECT COUNT(*) FROM course_group_assignments a WHERE a.group_id = g.id) AS course_count
             FROM student_groups g ORDER BY g.name'
        )->fetchAll();
    }

    public static function getById(int $id): ?array
    {
        $g = Database::run('SELECT * FROM student_groups WHERE id = ?', [$id])->fetch();
        return $g ?: null;
    }

    public const NAME_MAX = 160;
    public const DESCRIPTION_MAX = 500;

    /** The problem with a group's name or description, or null when both are valid. */
    private static function fieldsError(string $name, string $description): ?string
    {
        if ($name === '') {
            return 'A group name is required.';
        }
        if (mb_strlen($name) > self::NAME_MAX) {
            return 'The group name is too long (' . self::NAME_MAX . ' characters at most).';
        }
        if (mb_strlen(trim($description)) > self::DESCRIPTION_MAX) {
            return 'The description is too long (' . self::DESCRIPTION_MAX . ' characters at most).';
        }
        return null;
    }

    public static function create(int $actorId, string $name, string $description): array
    {
        $name    = trim($name);
        $problem = self::fieldsError($name, $description);
        if ($problem !== null) {
            return ['status' => 'error', 'message' => $problem];
        }
        $exists = Database::run('SELECT 1 FROM student_groups WHERE name = ?', [$name])->fetchColumn();
        if ($exists) {
            return ['status' => 'error', 'message' => 'A group with that name already exists.'];
        }
        Database::run(
            'INSERT INTO student_groups (name, description, created_by) VALUES (?, ?, ?)',
            [$name, trim($description) ?: null, $actorId]
        );
        $id = (int) Database::pdo()->lastInsertId();
        AuditLog::record('group_create', $actorId, 'group', $id, $name);
        return ['status' => 'ok', 'message' => 'Group created.', 'id' => $id];
    }

    public static function update(int $actorId, int $id, string $name, string $description): array
    {
        $name    = trim($name);
        $problem = self::fieldsError($name, $description);
        if ($problem !== null) {
            return ['status' => 'error', 'message' => $problem];
        }
        $clash = Database::run('SELECT 1 FROM student_groups WHERE name = ? AND id <> ?', [$name, $id])->fetchColumn();
        if ($clash) {
            return ['status' => 'error', 'message' => 'A group with that name already exists.'];
        }
        Database::run(
            'UPDATE student_groups SET name = ?, description = ? WHERE id = ?',
            [$name, trim($description) ?: null, $id]
        );
        AuditLog::record('group_update', $actorId, 'group', $id, $name);
        return ['status' => 'ok', 'message' => 'Group updated.'];
    }

    public static function delete(int $actorId, int $id): void
    {
        Database::run('DELETE FROM student_groups WHERE id = ?', [$id]);
        AuditLog::record('group_delete', $actorId, 'group', $id);
    }

    // -------------------------------------------------------------- members
    /**
     * @return array<int, array>
     */
    public static function listMembers(int $groupId): array
    {
        return Database::run(
            'SELECT m.user_id, u.username, u.full_name, u.email, u.personal_email
             FROM student_group_members m JOIN users u ON u.id = m.user_id
             WHERE m.group_id = ? ORDER BY u.username',
            [$groupId]
        )->fetchAll();
    }

    public static function addMember(int $actorId, int $groupId, int $userId): void
    {
        Database::run(
            'INSERT IGNORE INTO student_group_members (group_id, user_id, added_by) VALUES (?, ?, ?)',
            [$groupId, $userId, $actorId]
        );
        AuditLog::record('group_member_add', $actorId, 'group', $groupId, 'user=' . $userId);
    }

    public static function removeMember(int $actorId, int $groupId, int $userId): void
    {
        Database::run(
            'DELETE FROM student_group_members WHERE group_id = ? AND user_id = ?',
            [$groupId, $userId]
        );
        AuditLog::record('group_member_remove', $actorId, 'group', $groupId, 'user=' . $userId);
    }

    /**
     * @return array<int, array>
     */
    public static function listUserGroups(int $userId): array
    {
        return Database::run(
            'SELECT g.* FROM student_groups g
             JOIN student_group_members m ON m.group_id = g.id
             WHERE m.user_id = ? ORDER BY g.name',
            [$userId]
        )->fetchAll();
    }

    // ---------------------------------------------------- class instructors
    /**
     * @return array<int, array>
     */
    public static function listInstructors(int $groupId): array
    {
        return Database::run(
            'SELECT i.user_id, u.username, u.full_name, u.email
             FROM student_group_instructors i JOIN users u ON u.id = i.user_id
             WHERE i.group_id = ? ORDER BY u.username',
            [$groupId]
        )->fetchAll();
    }

    public static function addInstructor(int $actorId, int $groupId, int $userId): void
    {
        Database::run(
            'INSERT IGNORE INTO student_group_instructors (group_id, user_id, assigned_by) VALUES (?, ?, ?)',
            [$groupId, $userId, $actorId]
        );
        AuditLog::record('group_instructor_assign', $actorId, 'group', $groupId, 'user=' . $userId);
    }

    public static function removeInstructor(int $actorId, int $groupId, int $userId): void
    {
        Database::run(
            'DELETE FROM student_group_instructors WHERE group_id = ? AND user_id = ?',
            [$groupId, $userId]
        );
        AuditLog::record('group_instructor_unassign', $actorId, 'group', $groupId, 'user=' . $userId);
    }

    public static function isInstructor(int $userId, int $groupId): bool
    {
        return (bool) Database::run(
            'SELECT 1 FROM student_group_instructors WHERE group_id = ? AND user_id = ? LIMIT 1',
            [$groupId, $userId]
        )->fetchColumn();
    }

    /**
     * True when the student is a member of a group this instructor is assigned
     * to. Enrollment must not count: instructors control it themselves.
     */
    public static function isStudentOf(int $instructorId, int $studentId): bool
    {
        return (bool) Database::run(
            'SELECT 1 FROM student_group_members m
               JOIN student_group_instructors i ON i.group_id = m.group_id
              WHERE m.user_id = ? AND i.user_id = ? LIMIT 1',
            [$studentId, $instructorId]
        )->fetchColumn();
    }

    /**
     * Groups this user instructs, with the same counts listGroups() returns.
     *
     * @return array<int, array>
     */
    public static function listInstructorGroups(int $userId): array
    {
        return Database::run(
            'SELECT g.*,
                    (SELECT COUNT(*) FROM student_group_members m WHERE m.group_id = g.id) AS member_count,
                    (SELECT COUNT(*) FROM course_group_assignments a WHERE a.group_id = g.id) AS course_count
             FROM student_groups g
             JOIN student_group_instructors i ON i.group_id = g.id AND i.user_id = ?
             ORDER BY g.name',
            [$userId]
        )->fetchAll();
    }

    /**
     * user.manage always may; anyone else needs group.instruct AND an assignment
     * to this group.
     */
    public static function canInstruct(int $userId, int $groupId): bool
    {
        if (Acl::hasPermission($userId, 'user.manage')) {
            return true;
        }
        return Acl::hasPermission($userId, 'group.instruct') && self::isInstructor($userId, $groupId);
    }

    public const MESSAGE_LIMIT_ERROR = 'You have sent several group messages in the last hour. Please wait before sending another.';

    /**
     * Counts one group message for this sender and says whether it may go out.
     * Anyone but an administrator gets 6 an hour, across every page that sends
     * them, so the school address cannot be used for bulk mail.
     */
    public static function allowMessage(int $userId): bool
    {
        if (Acl::isAdmin($userId)) {
            return true;
        }
        $key = 'groupmsg:' . $userId;
        if (RateLimiter::isLocked($key)) {
            return false;
        }
        RateLimiter::recordFailure($key, 6, 3600);
        return true;
    }

    /**
     * Returns [0] for an empty group, so an IN () matches nobody.
     *
     * @return int[]
     */
    public static function memberIds(int $groupId): array
    {
        $ids = array_map('intval', Database::run(
            'SELECT user_id FROM student_group_members WHERE group_id = ?',
            [$groupId]
        )->fetchAll(\PDO::FETCH_COLUMN));
        return $ids === [] ? [0] : $ids;
    }

    /**
     * Returns [0] when the group has no course.
     *
     * @return int[]
     */
    public static function courseIds(int $groupId): array
    {
        $ids = array_map('intval', Database::run(
            'SELECT course_id FROM course_group_assignments WHERE group_id = ?',
            [$groupId]
        )->fetchAll(\PDO::FETCH_COLUMN));
        return $ids === [] ? [0] : $ids;
    }

    // ------------------------------------------------------ course assignment
    public static function assignToCourse(int $actorId, int $courseId, int $groupId): void
    {
        Database::run(
            'INSERT IGNORE INTO course_group_assignments (course_id, group_id, assigned_by) VALUES (?, ?, ?)',
            [$courseId, $groupId, $actorId]
        );
        AuditLog::record('group_course_assign', $actorId, 'course', $courseId, 'group=' . $groupId);
    }

    public static function unassignFromCourse(int $actorId, int $courseId, int $groupId): void
    {
        Database::run(
            'DELETE FROM course_group_assignments WHERE course_id = ? AND group_id = ?',
            [$courseId, $groupId]
        );
        AuditLog::record('group_course_unassign', $actorId, 'course', $courseId, 'group=' . $groupId);
    }

    /**
     * @return array<int, array>
     */
    public static function listCourseGroups(int $courseId): array
    {
        return Database::run(
            'SELECT g.*, a.assigned_at, a.drip_start_at,
                    (SELECT COUNT(*) FROM student_group_members m WHERE m.group_id = g.id) AS member_count
             FROM course_group_assignments a JOIN student_groups g ON g.id = a.group_id
             WHERE a.course_id = ? ORDER BY g.name',
            [$courseId]
        )->fetchAll();
    }

    /**
     * @return array<int, array>
     */
    public static function listGroupCourses(int $groupId): array
    {
        return Database::run(
            'SELECT c.*, a.assigned_at, a.drip_start_at
             FROM course_group_assignments a JOIN courses c ON c.id = a.course_id
             WHERE a.group_id = ? ORDER BY c.title',
            [$groupId]
        )->fetchAll();
    }

    // ------------------------------------------------- cohort drip scheduling

    /** Null when members each follow their own access date. */
    public static function courseDripStart(int $courseId, int $groupId): ?string
    {
        $at = Database::run(
            'SELECT drip_start_at FROM course_group_assignments WHERE course_id = ? AND group_id = ?',
            [$courseId, $groupId]
        )->fetchColumn();
        return $at ?: null;
    }

    /** Set the cohort's drip start for a course (UTC datetime), or clear it with null. */
    public static function setCourseDripStart(int $actorId, int $courseId, int $groupId, ?string $utcDatetime): void
    {
        Database::run(
            'UPDATE course_group_assignments SET drip_start_at = ? WHERE course_id = ? AND group_id = ?',
            [$utcDatetime, $courseId, $groupId]
        );
        AuditLog::record(
            $utcDatetime === null ? 'group_drip_clear' : 'group_drip_set',
            $actorId,
            'course',
            $courseId,
            'group=' . $groupId . ($utcDatetime !== null ? ' at=' . $utcDatetime : '')
        );
    }

    /** Manual chapter overrides: unlock opens ahead of schedule, lock holds shut. */
    private const CHAPTER_OVERRIDES = [
        'unlock' => ['table' => 'group_chapter_unlocks', 'actor' => 'unlocked_by'],
        'lock'   => ['table' => 'group_chapter_locks',   'actor' => 'locked_by'],
    ];

    /**
     * Chapters opened for this group regardless of the schedule.
     *
     * @return array<int, int>
     */
    public static function unlockedChapters(int $groupId, int $courseId): array
    {
        return self::overriddenChapters('unlock', $groupId, $courseId);
    }

    /**
     * Chapters held shut for this group; a lock beats an unlock.
     *
     * @return array<int, int>
     */
    public static function lockedChapters(int $groupId, int $courseId): array
    {
        return self::overriddenChapters('lock', $groupId, $courseId);
    }

    /**
     * Across all the learner's groups.
     *
     * @return array<int, int>
     */
    public static function unlockedChaptersForUser(int $userId, int $courseId): array
    {
        return self::overriddenChaptersForUser('unlock', $userId, $courseId);
    }

    /**
     * Across all the learner's groups; one group holding a chapter keeps it shut.
     *
     * @return array<int, int>
     */
    public static function lockedChaptersForUser(int $userId, int $courseId): array
    {
        return self::overriddenChaptersForUser('lock', $userId, $courseId);
    }

    /**
     * Replace the group's unlocked chapters for one course.
     *
     * @param array<int, int> $chapterIds
     */
    public static function setUnlockedChapters(int $actorId, int $groupId, int $courseId, array $chapterIds): void
    {
        self::setOverriddenChapters('unlock', $actorId, $groupId, $courseId, $chapterIds);
    }

    /**
     * Replace the group's held chapters for one course.
     *
     * @param array<int, int> $chapterIds
     */
    public static function setLockedChapters(int $actorId, int $groupId, int $courseId, array $chapterIds): void
    {
        self::setOverriddenChapters('lock', $actorId, $groupId, $courseId, $chapterIds);
    }

    /**
     * @param string $kind a key of CHAPTER_OVERRIDES
     * @return array<int, int>
     */
    private static function overriddenChapters(string $kind, int $groupId, int $courseId): array
    {
        $table = self::CHAPTER_OVERRIDES[$kind]['table'];
        return array_map('intval', Database::run(
            'SELECT o.chapter_id FROM ' . $table . ' o
             JOIN course_chapters c ON c.id = o.chapter_id
             WHERE o.group_id = ? AND c.course_id = ?',
            [$groupId, $courseId]
        )->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * @param string $kind a key of CHAPTER_OVERRIDES
     * @return array<int, int>
     */
    private static function overriddenChaptersForUser(string $kind, int $userId, int $courseId): array
    {
        $table = self::CHAPTER_OVERRIDES[$kind]['table'];
        return array_map('intval', Database::run(
            'SELECT DISTINCT o.chapter_id
             FROM ' . $table . ' o
             JOIN student_group_members m ON m.group_id = o.group_id
             JOIN course_chapters c ON c.id = o.chapter_id
             WHERE m.user_id = ? AND c.course_id = ?',
            [$userId, $courseId]
        )->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * Chapter ids outside the course are ignored, and only this course's rows
     * are cleared.
     *
     * @param string          $kind a key of CHAPTER_OVERRIDES
     * @param array<int, int> $chapterIds
     */
    private static function setOverriddenChapters(
        string $kind,
        int $actorId,
        int $groupId,
        int $courseId,
        array $chapterIds
    ): void {
        $table = self::CHAPTER_OVERRIDES[$kind]['table'];
        $actor = self::CHAPTER_OVERRIDES[$kind]['actor'];

        $valid = array_map('intval', Database::run(
            'SELECT id FROM course_chapters WHERE course_id = ?',
            [$courseId]
        )->fetchAll(\PDO::FETCH_COLUMN));
        $wanted = array_values(array_intersect(array_map('intval', $chapterIds), $valid));

        if ($valid !== []) {
            $in = implode(',', array_fill(0, count($valid), '?'));
            Database::run(
                'DELETE FROM ' . $table . ' WHERE group_id = ? AND chapter_id IN (' . $in . ')',
                array_merge([$groupId], $valid)
            );
        }
        foreach ($wanted as $chapterId) {
            Database::run(
                'INSERT IGNORE INTO ' . $table . ' (group_id, chapter_id, ' . $actor . ') VALUES (?, ?, ?)',
                [$groupId, $chapterId, $actorId]
            );
        }
        AuditLog::record(
            $table,
            $actorId,
            'course',
            $courseId,
            'group=' . $groupId . ' chapters=' . (count($wanted) > 0 ? implode(',', $wanted) : 'none')
        );
    }

    /**
     * Move the cohort's schedule by whole days (negative opens chapters sooner).
     * With no start set, the shift is taken from the assignment date.
     * Returns the new UTC start datetime.
     */
    public static function shiftCourseDripStart(int $actorId, int $courseId, int $groupId, int $days): ?string
    {
        $row = Database::run(
            'SELECT assigned_at, drip_start_at FROM course_group_assignments WHERE course_id = ? AND group_id = ?',
            [$courseId, $groupId]
        )->fetch();
        if (!$row) {
            return null;
        }
        $base = Database::epoch((string) ($row['drip_start_at'] ?? '')) ?? Database::epoch((string) $row['assigned_at']);
        if ($base === null) {
            return null;
        }
        // Stored datetimes are UTC.
        $next = gmdate('Y-m-d H:i:s', $base + $days * 86400);
        self::setCourseDripStart($actorId, $courseId, $groupId, $next);
        return $next;
    }

    /** Admins may message any group; others only a group on a course they manage. */
    public static function canMessage(int $userId, int $groupId): bool
    {
        if (Acl::isAdmin($userId)) {
            return true;
        }
        foreach (self::listGroupCourses($groupId) as $course) {
            if (CourseService::canManage($userId, $course)) {
                return true;
            }
        }
        return false;
    }

    // ------------------------------------------------------------- access
    /** Whether a user reaches a course through one of their groups. */
    public static function userInCourse(int $userId, int $courseId): bool
    {
        return (bool) Database::run(
            'SELECT 1 FROM course_group_assignments a
             JOIN student_group_members m ON m.group_id = a.group_id
             WHERE a.course_id = ? AND m.user_id = ? LIMIT 1',
            [$courseId, $userId]
        )->fetchColumn();
    }
}
