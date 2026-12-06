<?php
/**
 * Enrollments and instructor assignment.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

namespace Lms;

final class EnrollmentService
{
    public static function isEnrolled(int $userId, int $courseId): bool
    {
        return (bool) Database::run(
            "SELECT 1 FROM enrollments WHERE user_id = ? AND course_id = ? AND status = 'active'",
            [$userId, $courseId]
        )->fetchColumn();
    }

    /**
     * Courses the user can learn from: direct enrollments plus group access.
     *
     * @return array<int, array>
     */
    public static function listUserCourses(int $userId): array
    {
        return Database::run(
            "SELECT c.*, 'active' AS enrollment_status, MAX(src.access_at) AS enrolled_at
             FROM (
                 SELECT e.course_id, MAX(e.enrolled_at) AS access_at
                 FROM enrollments e
                 WHERE e.user_id = ? AND e.status = 'active'
                 GROUP BY e.course_id
                 UNION
                 SELECT a.course_id, MAX(GREATEST(a.assigned_at, m.added_at)) AS access_at
                 FROM course_group_assignments a
                 JOIN student_group_members m ON m.group_id = a.group_id
                 WHERE m.user_id = ?
                 GROUP BY a.course_id
             ) src
             JOIN courses c ON c.id = src.course_id
             GROUP BY c.id
             ORDER BY enrolled_at DESC",
            [$userId, $userId]
        )->fetchAll();
    }

    /**
     * Earliest moment a user gained access to a course, or null. Group access
     * starts at the later of the group's assignment and the learner joining it.
     */
    public static function accessSince(int $userId, int $courseId): ?string
    {
        $ts = Database::run(
            "SELECT MIN(access_at) FROM (
                 SELECT MIN(e.enrolled_at) AS access_at
                 FROM enrollments e
                 WHERE e.user_id = ? AND e.course_id = ? AND e.status = 'active'
                 UNION
                 SELECT MIN(GREATEST(a.assigned_at, m.added_at)) AS access_at
                 FROM course_group_assignments a
                 JOIN student_group_members m ON m.group_id = a.group_id
                 WHERE m.user_id = ? AND a.course_id = ?
             ) src",
            [$userId, $courseId, $userId, $courseId]
        )->fetchColumn();
        return $ts ?: null;
    }

    /**
     * The datetime the drip schedule counts from: the learner's own drip
     * start, else their group's earliest start date, else accessSince().
     */
    public static function dripAnchor(int $userId, int $courseId): ?string
    {
        $own = Database::run(
            "SELECT drip_start_at FROM enrollments
             WHERE user_id = ? AND course_id = ? AND status = 'active' AND drip_start_at IS NOT NULL
             ORDER BY drip_start_at LIMIT 1",
            [$userId, $courseId]
        )->fetchColumn();
        if ($own) {
            return (string) $own;
        }

        $cohort = Database::run(
            'SELECT MIN(a.drip_start_at)
             FROM course_group_assignments a
             JOIN student_group_members m ON m.group_id = a.group_id
             WHERE m.user_id = ? AND a.course_id = ? AND a.drip_start_at IS NOT NULL',
            [$userId, $courseId]
        )->fetchColumn();
        if ($cohort) {
            return (string) $cohort;
        }

        return self::accessSince($userId, $courseId);
    }

    /**
     * The class start date still ahead of a learner, or null. A learner not
     * yet in a group gets the course's earliest future cohort start.
     */
    public static function upcomingStart(int $userId, int $courseId): ?string
    {
        if (self::isDripExempt($userId, $courseId)) {
            return null;
        }

        $anchor = Database::epoch(self::dripAnchor($userId, $courseId) ?? '');
        if ($anchor !== null && $anchor > time()) {
            return gmdate('Y-m-d H:i:s', $anchor);
        }
        if ($anchor !== null) {
            // Already started, unless they have yet to join the cohort.
            $inGroup = (int) Database::run(
                'SELECT COUNT(*) FROM course_group_assignments a
                 JOIN student_group_members m ON m.group_id = a.group_id
                 WHERE m.user_id = ? AND a.course_id = ?',
                [$userId, $courseId]
            )->fetchColumn();
            if ($inGroup > 0) {
                return null;
            }
        }

        $cohort = Database::run(
            'SELECT MIN(drip_start_at) FROM course_group_assignments
             WHERE course_id = ? AND drip_start_at IS NOT NULL AND drip_start_at > UTC_TIMESTAMP()',
            [$courseId]
        )->fetchColumn();
        return $cohort ? (string) $cohort : null;
    }

    /**
     * Set (or, with null, clear) a learner's personal drip start, as a UTC
     * datetime. False when there is no active direct enrollment.
     */
    public static function setDripStart(int $userId, int $courseId, ?string $utcDatetime, ?int $actorId): bool
    {
        $rows = Database::run(
            "UPDATE enrollments SET drip_start_at = ?
             WHERE user_id = ? AND course_id = ? AND status = 'active'",
            [$utcDatetime, $userId, $courseId]
        )->rowCount();
        if ($rows > 0) {
            AuditLog::record(
                $utcDatetime === null ? 'drip_start_clear' : 'drip_start_set',
                $actorId,
                'enrollment',
                $courseId,
                'user=' . $userId . ($utcDatetime !== null ? ' at=' . $utcDatetime : '')
            );
        }
        return $rows > 0;
    }

    /** @return array<int, ?string> course_id => personal drip start, for one learner. */
    public static function dripStartMap(int $userId): array
    {
        $out = [];
        foreach (Database::run(
            "SELECT course_id, drip_start_at FROM enrollments WHERE user_id = ? AND status = 'active'",
            [$userId]
        )->fetchAll() as $r) {
            $out[(int) $r['course_id']] = $r['drip_start_at'] !== null ? (string) $r['drip_start_at'] : null;
        }
        return $out;
    }

    /**
     * Course ids with an active direct enrollment; no group access.
     *
     * @return array<int, int>
     */
    public static function directCourseIds(int $userId): array
    {
        return array_map('intval', Database::run(
            "SELECT course_id FROM enrollments WHERE user_id = ? AND status = 'active'",
            [$userId]
        )->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * The roster for one course. Active only unless $includeDropped is set.
     *
     * @return array<int, array>
     */
    public static function listEnrollments(int $courseId, bool $includeDropped = false): array
    {
        $filter = $includeDropped ? '' : " AND e.status = 'active'";
        return Database::run(
            "SELECT e.*, u.username, u.full_name, u.email
             FROM enrollments e JOIN users u ON u.id = e.user_id
             WHERE e.course_id = ?" . $filter . "
             ORDER BY (e.status = 'active') DESC, u.username",
            [$courseId]
        )->fetchAll();
    }

    /** How many enrollments this course has in each status. @return array<string, int> */
    public static function statusCounts(int $courseId): array
    {
        $out = [];
        foreach (Database::run(
            'SELECT status, COUNT(*) AS n FROM enrollments WHERE course_id = ? GROUP BY status',
            [$courseId]
        )->fetchAll() as $row) {
            $out[(string) $row['status']] = (int) $row['n'];
        }
        return $out;
    }

    /**
     * Enroll a user. $enrolledBy is null for self-enrollment; $notify false
     * skips the email.
     */
    public static function enroll(int $userId, int $courseId, ?int $enrolledBy, bool $notify = true): void
    {
        Database::run(
            "INSERT INTO enrollments (course_id, user_id, status, enrolled_by)
             VALUES (?, ?, 'active', ?)
             ON DUPLICATE KEY UPDATE status = 'active', enrolled_by = VALUES(enrolled_by)",
            [$courseId, $userId, $enrolledBy]
        );
        AuditLog::record('enroll', $enrolledBy ?? $userId, 'course', $courseId, 'user=' . $userId);

        // Close any open access request from this learner.
        $wasApplicant = AccessRequestService::resolveOnEnroll($userId, $courseId, $enrolledBy);

        // An applicant gets the approval email, not the plain enrollment one.
        $course = $notify ? CourseService::getById($courseId) : null;
        if ($course !== null) {
            $wasApplicant
                ? NotificationService::accessRequestApproved($userId, $course)
                : NotificationService::courseEnrolled($userId, $course);
        }
    }

    public static function drop(int $userId, int $courseId, ?int $actorId): void
    {
        Database::run(
            "UPDATE enrollments SET status = 'dropped' WHERE user_id = ? AND course_id = ?",
            [$userId, $courseId]
        );
        AuditLog::record('enroll_drop', $actorId ?? $userId, 'course', $courseId, 'user=' . $userId);

        // Flashcards go only if no other access (group, open course) remains.
        FlashcardService::purgeIfNoAccess($userId, $courseId);
    }

    /**
     * A user's active direct enrollments, newest first.
     *
     * @return array<int, array>
     */
    public static function userEnrollments(int $userId): array
    {
        return Database::run(
            "SELECT e.course_id, e.enrolled_at, e.status, e.drip_exempt, c.title
             FROM enrollments e JOIN courses c ON c.id = e.course_id
             WHERE e.user_id = ? AND e.status = 'active'
             ORDER BY e.enrolled_at DESC, c.title",
            [$userId]
        )->fetchAll();
    }

    /**
     * Whether drip release is off for this learner on this course. Only a
     * direct active enrollment can carry the exemption.
     */
    public static function isDripExempt(int $userId, int $courseId): bool
    {
        return (int) Database::run(
            "SELECT drip_exempt FROM enrollments
             WHERE user_id = ? AND course_id = ? AND status = 'active' LIMIT 1",
            [$userId, $courseId]
        )->fetchColumn() === 1;
    }

    /** Set or clear the drip exemption. False when there is no active direct enrollment. */
    public static function setDripExempt(int $userId, int $courseId, bool $exempt, int $actorId): bool
    {
        $rows = Database::run(
            "UPDATE enrollments SET drip_exempt = ?
             WHERE user_id = ? AND course_id = ? AND status = 'active'",
            [$exempt ? 1 : 0, $userId, $courseId]
        )->rowCount();
        if ($rows > 0) {
            AuditLog::record($exempt ? 'drip_exempt_on' : 'drip_exempt_off',
                $actorId, 'enrollment', $courseId, 'user=' . $userId);
        }
        return $rows > 0;
    }

    /** @return array<int,bool> course_id => exempt, for one learner's active enrollments. */
    public static function dripExemptMap(int $userId): array
    {
        $out = [];
        foreach (Database::run(
            "SELECT course_id, drip_exempt FROM enrollments WHERE user_id = ? AND status = 'active'",
            [$userId]
        )->fetchAll() as $r) {
            $out[(int) $r['course_id']] = (int) $r['drip_exempt'] === 1;
        }
        return $out;
    }

    /**
     * Set the enrollment date of a direct enrollment (null or empty = now),
     * which also moves the drip clock. $datetime is in the display timezone.
     * False if there is no direct enrollment or the date is invalid.
     */
    public static function setEnrolledAt(int $userId, int $courseId, ?string $datetime, ?int $actorId): bool
    {
        $exists = Database::run(
            "SELECT 1 FROM enrollments WHERE user_id = ? AND course_id = ? AND status = 'active'",
            [$userId, $courseId]
        )->fetchColumn();
        if (!$exists) {
            return false;
        }

        if ($datetime === null || trim($datetime) === '') {
            $normalized = gmdate('Y-m-d H:i:s');
        } else {
            // The form value is in the display timezone; the column is UTC.
            $normalized = dbDateTime($datetime);
            if ($normalized === null) {
                return false;
            }
        }

        Database::run(
            "UPDATE enrollments SET enrolled_at = ? WHERE user_id = ? AND course_id = ? AND status = 'active'",
            [$normalized, $userId, $courseId]
        );
        AuditLog::record('enroll_date_set', $actorId, 'course', $courseId, 'user=' . $userId . ' at=' . $normalized);
        return true;
    }

    // ----------------------------------------------------- instructor assignment
    public static function assignInstructor(int $courseId, int $userId, int $assignedBy): void
    {
        Database::run(
            'INSERT IGNORE INTO course_instructors (course_id, user_id, assigned_by) VALUES (?, ?, ?)',
            [$courseId, $userId, $assignedBy]
        );
        AuditLog::record('instructor_assign', $assignedBy, 'course', $courseId, 'user=' . $userId);
    }

    public static function unassignInstructor(int $courseId, int $userId, int $actorId): void
    {
        Database::run(
            'DELETE FROM course_instructors WHERE course_id = ? AND user_id = ?',
            [$courseId, $userId]
        );
        AuditLog::record('instructor_unassign', $actorId, 'course', $courseId, 'user=' . $userId);
    }

    /**
     * @return array<int, array>
     */
    public static function listInstructors(int $courseId): array
    {
        return Database::run(
            'SELECT ci.user_id, u.username, u.full_name
             FROM course_instructors ci JOIN users u ON u.id = ci.user_id
             WHERE ci.course_id = ? ORDER BY u.username',
            [$courseId]
        )->fetchAll();
    }
}
