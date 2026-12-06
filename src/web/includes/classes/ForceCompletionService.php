<?php
/**
 * Administrative force completion of a course for one learner.
 *
 * Author: Tim Rice
 *
 * Silent on purpose: it bypasses AssessmentService::submit() and
 * CertificateService::recordIfComplete(), so no email is queued.
 */

declare(strict_types=1);

namespace Lms;

final class ForceCompletionService
{
    /**
     * @param string $completedAt UTC datetime, 'Y-m-d H:i:s'
     * @return array{status: string, message: string}
     */
    public static function complete(int $userId, int $courseId, string $completedAt, int $actorId): array
    {
        $course = CourseService::getById($courseId);
        if ($course === null || UserService::getById($userId) === null) {
            return ['status' => 'error', 'message' => 'That user or course no longer exists.'];
        }
        // Direct enrollment or group assignment: the learner must have access.
        if (EnrollmentService::accessSince($userId, $courseId) === null) {
            return ['status' => 'error', 'message' => 'The learner has no access to that course.'];
        }

        $lessons = Database::run(
            "SELECT * FROM lessons WHERE course_id = ? AND status = 'published' ORDER BY id",
            [$courseId]
        )->fetchAll();
        if ($lessons === []) {
            return ['status' => 'error', 'message' => 'That course has no published lessons.'];
        }

        $graded = 0;
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            foreach ($lessons as $lesson) {
                if (AssessmentService::isGraded((string) $lesson['lesson_type'])) {
                    self::fullScoreAttempt($lesson, $userId, $courseId, $completedAt, $actorId);
                    $graded++;
                }
                Database::run(
                    "INSERT INTO lesson_progress (user_id, lesson_id, course_id, status, completed_at)
                     VALUES (?, ?, ?, 'completed', ?)
                     ON DUPLICATE KEY UPDATE status = 'completed', completed_at = VALUES(completed_at)",
                    [$userId, (int) $lesson['id'], $courseId, $completedAt]
                );
            }
            if ((int) ($course['issues_certificate'] ?? 1) === 1) {
                CertificateService::recordAt($userId, $courseId, $completedAt);
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }

        AuditLog::record(
            'course_force_completed',
            $actorId,
            'course',
            $courseId,
            'user=' . $userId . ' at=' . $completedAt . ' lessons=' . count($lessons) . ' graded=' . $graded
        );
        return [
            'status'  => 'ok',
            'message' => sprintf(
                'Marked %d lessons complete and %d assessments at 100%%.',
                count($lessons),
                $graded
            ),
        ];
    }

    /** Record a 100% graded attempt; an existing full-score attempt is re-dated instead. */
    private static function fullScoreAttempt(array $lesson, int $userId, int $courseId, string $completedAt, int $actorId): void
    {
        $lessonId = (int) $lesson['id'];
        $perfect = Database::run(
            "SELECT id FROM assessment_submissions
             WHERE lesson_id = ? AND user_id = ? AND status = 'graded'
               AND max_score > 0 AND score >= max_score
             ORDER BY id DESC LIMIT 1",
            [$lessonId, $userId]
        )->fetchColumn();
        if ($perfect !== false) {
            Database::run(
                'UPDATE assessment_submissions SET created_at = ?, submitted_at = ?, graded_at = ?
                 WHERE id = ? AND user_id = ?',
                [$completedAt, $completedAt, $completedAt, (int) $perfect, $userId]
            );
            return;
        }

        // The same question draw the learner would see on this attempt number.
        $attemptNo = AssessmentService::attemptsUsed($lessonId, $userId) + 1;
        $questions = AssessmentService::questionsForAttempt($lesson, $userId, $attemptNo);

        Database::run(
            "INSERT INTO assessment_submissions
                (lesson_id, course_id, user_id, attempt_no, status, created_at, submitted_at, graded_at, graded_by)
             VALUES (?, ?, ?, ?, 'graded', ?, ?, ?, ?)",
            [$lessonId, $courseId, $userId, $attemptNo, $completedAt, $completedAt, $completedAt, $actorId]
        );
        $submissionId = (int) Database::pdo()->lastInsertId();

        $max = 0.0;
        foreach ($questions as $q) {
            $points  = (float) $q['points'];
            $max    += $points;
            $correct = array_values(array_filter($q['options'], static fn ($o) => (int) $o['is_correct'] === 1));
            $selected = null;
            $text     = null;
            if (AssessmentService::isChoice((string) $q['qtype'])) {
                $ids = array_map('intval', array_column($correct, 'id'));
                sort($ids);
                $selected = implode(',', $ids);
            } elseif ($q['qtype'] === 'short_text' && $correct !== []) {
                $text = (string) $correct[0]['label'];
            }
            Database::run(
                'INSERT INTO assessment_answers
                    (submission_id, question_id, selected_option_ids, answer_text, points_awarded, is_correct)
                 VALUES (?, ?, ?, ?, ?, 1)',
                [$submissionId, (int) $q['id'], $selected, $text, $points]
            );
        }
        Database::run(
            'UPDATE assessment_submissions SET score = ?, max_score = ? WHERE id = ?',
            [$max, $max, $submissionId]
        );
    }
}
