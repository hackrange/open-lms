<?php
/**
 * "Tell me when this course reopens" requests and the mail that answers them.
 *
 * Author: Tim Rice
 *
 * A request lives only until the course reopens; sending the mail deletes it.
 */

declare(strict_types=1);

namespace Lms;

final class EnrollmentAlertService
{
    public static function add(int $userId, int $courseId): void
    {
        Database::run(
            'INSERT IGNORE INTO course_enrollment_alerts (user_id, course_id) VALUES (?, ?)',
            [$userId, $courseId]
        );
    }

    public static function remove(int $userId, int $courseId): void
    {
        Database::run(
            'DELETE FROM course_enrollment_alerts WHERE user_id = ? AND course_id = ?',
            [$userId, $courseId]
        );
    }

    public static function isWaiting(int $userId, int $courseId): bool
    {
        return (bool) Database::run(
            'SELECT 1 FROM course_enrollment_alerts WHERE user_id = ? AND course_id = ?',
            [$userId, $courseId]
        )->fetchColumn();
    }

    /**
     * Every course this learner is waiting on, in one query for the catalog.
     *
     * @return array<int, true> keyed by course id
     */
    public static function waitingMap(int $userId): array
    {
        $out = [];
        foreach (Database::run(
            'SELECT course_id FROM course_enrollment_alerts WHERE user_id = ?',
            [$userId]
        )->fetchAll() as $row) {
            $out[(int) $row['course_id']] = true;
        }
        return $out;
    }

    /** How many people are waiting on this course. */
    public static function countFor(int $courseId): int
    {
        return (int) Database::run(
            'SELECT COUNT(*) FROM course_enrollment_alerts WHERE course_id = ?',
            [$courseId]
        )->fetchColumn();
    }

    /**
     * Tell everyone waiting that enrollment has reopened, then delete their
     * requests. Rows go even if a mail fails, so nobody is mailed twice.
     */
    public static function notifyOpened(array $course): int
    {
        $courseId = (int) $course['id'];
        $waiting  = Database::run(
            'SELECT user_id FROM course_enrollment_alerts WHERE course_id = ?',
            [$courseId]
        )->fetchAll();
        if ($waiting === []) {
            return 0;
        }

        $sent = 0;
        foreach ($waiting as $row) {
            $userId = (int) $row['user_id'];
            // Skip anyone already enrolled by another route.
            if (!EnrollmentService::isEnrolled($userId, $courseId)) {
                NotificationService::enrollmentReopened($userId, $course);
                $sent++;
            }
        }
        Database::run('DELETE FROM course_enrollment_alerts WHERE course_id = ?', [$courseId]);
        AuditLog::record('enrollment_reopened_notice', null, 'course', $courseId, (string) $sent);
        return $sent;
    }
}
