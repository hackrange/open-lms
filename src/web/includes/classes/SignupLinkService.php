<?php
/**
 * Shareable signup / enrollment links, one public address per course.
 *
 * The link is the grant: it admits anyone holding it to a published course,
 * and becomes a waiting list while the enrollment window is closed.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

namespace Lms;

final class SignupLinkService
{
    public const PATH = '/courses/enroll.php';

    /** The course behind a link token, or null when the link does not work. */
    public static function courseForToken(string $token): ?array
    {
        if (!preg_match('/^[0-9a-f]{32}$/', $token)) {
            return null;
        }
        $row = Database::run(
            "SELECT * FROM courses
             WHERE signup_link_token = ? AND signup_link_enabled = 1 AND status = 'published'",
            [$token]
        )->fetch();
        return $row ?: null;
    }

    public static function isActive(array $course): bool
    {
        return (int) ($course['signup_link_enabled'] ?? 0) === 1
            && preg_match('/^[0-9a-f]{32}$/', (string) ($course['signup_link_token'] ?? '')) === 1
            && ($course['status'] ?? '') === 'published';
    }

    /** Site-relative address of the link, or '' when none was ever made. */
    public static function path(array $course): string
    {
        $token = (string) ($course['signup_link_token'] ?? '');
        return preg_match('/^[0-9a-f]{32}$/', $token) ? self::PATH . '?t=' . $token : '';
    }

    /** Absolute address of the link. */
    public static function url(array $course): string
    {
        $path = self::path($course);
        if ($path === '') {
            return '';
        }
        $base = NotificationService::baseUrl();
        return $base !== '' ? $base . $path : $path;
    }

    /** Make the course's first link, or switch an existing one back on. */
    public static function enable(int $actorId, int $courseId): void
    {
        $course = CourseService::getById($courseId);
        if ($course === null) {
            return;
        }
        if (self::path($course) === '') {
            self::writeToken($courseId, true);
        } else {
            Database::run('UPDATE courses SET signup_link_enabled = 1, updated_at = updated_at WHERE id = ?', [$courseId]);
        }
        AuditLog::record('signup_link_enable', $actorId, 'course', $courseId);
    }

    /** Pause the link; the address is kept. */
    public static function disable(int $actorId, int $courseId): void
    {
        Database::run('UPDATE courses SET signup_link_enabled = 0, updated_at = updated_at WHERE id = ?', [$courseId]);
        AuditLog::record('signup_link_disable', $actorId, 'course', $courseId);
    }

    /** Replace the address; the old one stops at once. */
    public static function regenerate(int $actorId, int $courseId): void
    {
        self::writeToken($courseId, true);
        AuditLog::record('signup_link_regenerate', $actorId, 'course', $courseId);
    }

    // Writes keep updated_at as it is: a link change is not a course edit.
    private static function writeToken(int $courseId, bool $enabled): void
    {
        Database::run(
            'UPDATE courses SET signup_link_token = ?, signup_link_enabled = ?, updated_at = updated_at WHERE id = ?',
            [bin2hex(random_bytes(16)), $enabled ? 1 : 0, $courseId]
        );
    }

    /**
     * Enroll a signed-in user through the link, or add them to the waiting list.
     *
     * @return string 'enrolled', 'waiting', or 'already' when they had access
     */
    public static function admit(int $userId, array $course): string
    {
        $courseId = (int) $course['id'];
        if (CourseService::canViewContent($userId, $course)) {
            return 'already';
        }
        if (!CourseService::enrollmentOpen($course)) {
            EnrollmentAlertService::add($userId, $courseId);
            return 'waiting';
        }
        EnrollmentService::enroll($userId, $courseId, null);
        Database::run(
            'UPDATE courses SET signup_link_enrollments = signup_link_enrollments + 1, updated_at = updated_at WHERE id = ?',
            [$courseId]
        );
        AuditLog::record('signup_link_enroll', $userId, 'course', $courseId);
        return 'enrolled';
    }

    /** Remember which course a new account came for; it enrolls once verified. */
    public static function rememberSignup(int $userId, int $courseId): void
    {
        Database::run(
            'INSERT INTO course_signup_intents (user_id, course_id) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE course_id = VALUES(course_id), created_at = NOW()',
            [$userId, $courseId]
        );
        Database::run(
            'UPDATE courses SET signup_link_signups = signup_link_signups + 1, updated_at = updated_at WHERE id = ?',
            [$courseId]
        );
    }

    /**
     * Enroll a just-verified account in the course it signed up for. The link
     * is checked again here, not trusted from signup time.
     *
     * @return array{course: array, outcome: string}|null
     */
    public static function fulfillSignup(int $userId): ?array
    {
        $courseId = (int) Database::run(
            'SELECT course_id FROM course_signup_intents WHERE user_id = ?',
            [$userId]
        )->fetchColumn();
        if ($courseId <= 0) {
            return null;
        }
        Database::run('DELETE FROM course_signup_intents WHERE user_id = ?', [$userId]);

        $course = CourseService::getById($courseId);
        if ($course === null || !self::isActive($course)) {
            return null;
        }
        return ['course' => $course, 'outcome' => self::admit($userId, $course)];
    }
}
