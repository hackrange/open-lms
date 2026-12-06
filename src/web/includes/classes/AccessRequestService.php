<?php
/**
 * Access requests for invitation-only courses: the review record an
 * application creates, its decision, and the alerts it emails.
 *
 * The questions and the check of the answers live in AccessFormService.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

namespace Lms;

final class AccessRequestService
{
    /** How long a learner has to wait before re-applying after a decline. */
    private const REAPPLY_DAYS = 30;

    /** Whether a course accepts access requests right now. */
    public static function openFor(array $course): bool
    {
        return (int) ($course['allow_access_request'] ?? 0) === 1
            && ($course['status'] ?? '') === 'published'
            && (int) ($course['allow_self_enroll'] ?? 0) !== 1
            // A shut enrollment window closes applications too.
            && CourseService::enrollmentOpen($course);
    }

    // ------------------------------------------------------------- persistence

    /** This learner's request for a course, or null. */
    public static function forUser(int $userId, int $courseId): ?array
    {
        $row = Database::run(
            'SELECT * FROM course_access_requests WHERE user_id = ? AND course_id = ?',
            [$userId, $courseId]
        )->fetch();
        return $row ? self::hydrate($row) : null;
    }

    /**
     * course_id => status for every request this learner has made.
     *
     * @return array<int, string>
     */
    public static function statusMap(int $userId): array
    {
        $out = [];
        foreach (Database::run(
            'SELECT course_id, status FROM course_access_requests WHERE user_id = ?',
            [$userId]
        )->fetchAll() as $row) {
            $out[(int) $row['course_id']] = (string) $row['status'];
        }
        return $out;
    }

    /**
     * Requests for one course, newest first. Caller must check the viewer
     * may manage the course.
     *
     * @return array<int, array>
     */
    public static function listForCourse(int $courseId, ?string $status = null): array
    {
        // Joined with the decider, to show who signed it off.
        $sql    = 'SELECT r.*, u.username, u.full_name, u.email,
                          d.username AS decided_by_username
                   FROM course_access_requests r
                   JOIN users u ON u.id = r.user_id
                   LEFT JOIN users d ON d.id = r.decided_by
                   WHERE r.course_id = ?';
        $params = [$courseId];
        if ($status !== null) {
            $sql .= ' AND r.status = ?';
            $params[] = $status;
        }
        $sql .= ' ORDER BY r.submitted_at DESC';

        return array_map([self::class, 'hydrate'], Database::run($sql, $params)->fetchAll());
    }

    /** Decode the stored answers and question snapshot into the row. */
    private static function hydrate(array $row): array
    {
        $decoded = json_decode((string) ($row['answers'] ?? ''), true);
        $row['answers'] = is_array($decoded) ? $decoded : [];

        // Stays null for an application stored before snapshots.
        $snapshot = ($row['form_snapshot'] ?? null) === null
            ? null : json_decode((string) $row['form_snapshot'], true);
        $row['form_snapshot'] = is_array($snapshot) ? $snapshot : null;
        return $row;
    }

    /**
     * Whether this learner may submit a request now. A pending request blocks
     * another; a declined one reopens after a cooling-off period.
     *
     * @return array{allowed: bool, reason: string}
     */
    public static function submissionWindow(?array $existing): array
    {
        if ($existing === null) {
            return ['allowed' => true, 'reason' => ''];
        }
        $status = (string) $existing['status'];
        if ($status === 'pending') {
            return ['allowed' => false, 'reason' => 'Your application is already in review.'];
        }
        if ($status === 'approved') {
            return ['allowed' => false, 'reason' => 'Your application was approved.'];
        }

        $decided = Database::epoch((string) ($existing['decided_at'] ?? ''));
        $reopen  = ($decided ?? 0) + (self::REAPPLY_DAYS * 86400);
        if ($decided !== null && time() < $reopen) {
            return [
                'allowed' => false,
                'reason'  => 'You can apply again after ' . date('M j, Y', $reopen) . '.',
            ];
        }
        return ['allowed' => true, 'reason' => ''];
    }

    /**
     * Record a request and alert the reviewers. Caller validates the answers
     * and the course. Returns false when the learner may not submit now.
     *
     * @param array<string, string|string[]>   $answers  question key => answer
     * @param array<string, mixed>             $course
     * @param array<int, array<string, mixed>> $snapshot the questions as asked
     */
    public static function submit(int $userId, array $course, array $answers, array $snapshot): bool
    {
        $courseId = (int) $course['id'];
        $existing = self::forUser($userId, $courseId);
        if (!self::submissionWindow($existing)['allowed']) {
            return false;
        }

        $flags        = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
        $answersJson  = json_encode((object) $answers, $flags);
        $snapshotJson = json_encode(array_values($snapshot), $flags);
        if ($answersJson === false || $snapshotJson === false) {
            return false;
        }

        Database::run(
            "INSERT INTO course_access_requests (course_id, user_id, status, answers, form_snapshot)
             VALUES (?, ?, 'pending', ?, ?)
             ON DUPLICATE KEY UPDATE status = 'pending', answers = VALUES(answers),
                     form_snapshot = VALUES(form_snapshot),
                     submitted_at = NOW(), decided_at = NULL, decided_by = NULL",
            [$courseId, $userId, $answersJson, $snapshotJson]
        );
        AuditLog::record('course_access_request', $userId, 'course', $courseId);

        NotificationService::accessRequestSubmitted(
            $userId,
            $course,
            AccessFormService::displayRows($answers, array_values($snapshot))
        );
        return true;
    }

    /**
     * Approve or decline a request, scoped to the course the caller manages.
     * Approving enrolls the learner.
     */
    public static function decide(int $requestId, int $courseId, string $decision, int $actorId): bool
    {
        if (!in_array($decision, ['approved', 'declined'], true)) {
            return false;
        }
        $row = Database::run(
            'SELECT * FROM course_access_requests WHERE id = ? AND course_id = ?',
            [$requestId, $courseId]
        )->fetch();
        if (!$row) {
            return false;
        }

        Database::run(
            'UPDATE course_access_requests SET status = ?, decided_at = NOW(), decided_by = ?
             WHERE id = ? AND course_id = ?',
            [$decision, $actorId, $requestId, $courseId]
        );
        AuditLog::record(
            'course_access_' . $decision,
            $actorId,
            'course',
            $courseId,
            'user=' . (int) $row['user_id']
        );

        if ($decision === 'declined' && (string) $row['status'] !== 'declined') {
            $course = CourseService::getById($courseId);
            if ($course !== null) {
                NotificationService::accessRequestDeclined(
                    (int) $row['user_id'],
                    $course,
                    (string) (Database::epoch((string) ($row['submitted_at'] ?? '')) ?? 0)
                );
            }
        }

        if ($decision === 'approved') {
            // enroll() is told not to send its own email; the approval note
            // goes out here instead.
            EnrollmentService::enroll((int) $row['user_id'], $courseId, $actorId, false);
            $course = CourseService::getById($courseId);
            if ($course !== null) {
                NotificationService::accessRequestApproved((int) $row['user_id'], $course);
            }
        }
        return true;
    }

    /**
     * Close a pending request because the learner was enrolled another way
     * (called from EnrollmentService::enroll()). Returns true when one was
     * closed.
     */
    public static function resolveOnEnroll(int $userId, int $courseId, ?int $actorId): bool
    {
        $rows = Database::run(
            "UPDATE course_access_requests
                SET status = 'approved', decided_at = NOW(), decided_by = ?
              WHERE course_id = ? AND user_id = ? AND status = 'pending'",
            [$actorId, $courseId, $userId]
        )->rowCount();
        if ($rows > 0) {
            AuditLog::record('course_access_approved', $actorId, 'course', $courseId, 'user=' . $userId);
        }
        return $rows > 0;
    }
}
