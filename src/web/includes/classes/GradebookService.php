<?php
/**
 * A learner's gradebook: every graded assessment across their courses.
 *
 * Author: Tim Rice
 *
 * The caller supplies the user id and must be entitled to view that learner.
 */

declare(strict_types=1);

namespace Lms;

final class GradebookService
{
    /** Lesson types that carry a numeric grade. */
    private const GRADED_TYPES = ['quiz', 'exam', 'assignment', 'rhel_exam'];

    /**
     * One entry per course that has at least one graded assessment.
     *
     * Each course entry:
     *   course, progress, items[], earned, possible, percent, certificate
     *
     * Each item:
     *   lesson, chapter, state (graded|awaiting|attempted|locked|not_started),
     *   score, max, percent, passed, pass_mark, attempts, attempts_allowed,
     *   submitted_at, unlock_at
     *
     * @return array<int, array<string, mixed>>
     */
    public static function forUser(int $userId): array
    {
        $out  = [];
        $seen = [];
        foreach (EnrollmentService::listUserCourses($userId) as $course) {
            $seen[(int) $course['id']] = true;
            $entry = self::forCourse($userId, $course);
            if ($entry !== null) {
                $out[] = $entry + ['enrolled' => true];
            }
        }
        // Completed courses the learner has left still show while the certificate
        // stands; enrolled=false tells the page not to link into them.
        foreach (CertificateService::listForUser($userId) as $done) {
            $courseId = (int) $done['course_id'];
            $course   = isset($seen[$courseId]) ? null : CourseService::getById($courseId);
            if ($course === null || !CertificateService::available($userId, $course)) {
                continue;
            }
            $entry = self::forCourse($userId, $course);
            if ($entry !== null) {
                $out[] = $entry + ['enrolled' => false];
            }
        }
        return $out;
    }

    /**
     * Unweighted average of the graded items in a forCourse() entry; null when
     * nothing is graded.
     *
     * @param array<string, mixed>|null $entry
     */
    public static function averagePercent(?array $entry): ?int
    {
        $pcts = [];
        foreach ((array) ($entry['items'] ?? []) as $item) {
            if (($item['state'] ?? '') === 'graded' && (float) ($item['max'] ?? 0) > 0.0) {
                $pcts[] = (float) $item['score'] / (float) $item['max'] * 100;
            }
        }
        return $pcts === [] ? null : (int) round(array_sum($pcts) / count($pcts));
    }

    /**
     * Null when the course has no graded assessment.
     *
     * @param array<string, mixed> $course
     * @return array<string, mixed>|null
     */
    public static function forCourse(int $userId, array $course): ?array
    {
        $courseId = (int) $course['id'];

        // Published assessments, in course order.
        $lessons = array_values(array_filter(
            LessonService::orderedForCourse($courseId, true),
            static fn (array $l): bool => in_array((string) $l['lesson_type'], self::GRADED_TYPES, true)
        ));
        if ($lessons === []) {
            return null;
        }

        $chapterLock = DripService::chapterStatus($userId, $courseId);

        $items    = [];
        $earned   = 0.0;
        $possible = 0.0;
        foreach ($lessons as $lesson) {
            $item      = self::item($userId, $lesson, $chapterLock[(int) $lesson['chapter_id']] ?? null);
            $items[]   = $item;
            // Ungraded work is left out of the total, not counted as zero.
            if ($item['state'] === 'graded' && $item['max'] > 0.0) {
                $earned   += $item['score'];
                $possible += $item['max'];
            }
        }

        return [
            'course'      => $course,
            'progress'    => LessonService::courseProgress($userId, $courseId),
            'items'       => $items,
            'earned'      => $earned,
            'possible'    => $possible,
            'percent'     => $possible > 0.0 ? (int) round($earned / $possible * 100) : null,
            'certificate' => CertificateService::available($userId, $course),
        ];
    }

    /**
     * @param array<string, mixed>      $lesson
     * @param array{unlocked: bool, unlock_at: ?string, held?: bool}|null $lock
     * @return array<string, mixed>
     */
    private static function item(int $userId, array $lesson, ?array $lock): array
    {
        $lessonId = (int) $lesson['id'];
        $cfg      = LessonService::content($lesson);
        $passMark = (int) ($cfg['pass_score'] ?? 0);

        $row = [
            'lesson'           => $lesson,
            'chapter'          => (string) ($lesson['chapter_title'] ?? ''),
            'state'            => 'not_started',
            'score'            => 0.0,
            'max'              => 0.0,
            'percent'          => null,
            'passed'           => null,
            'pass_mark'        => $passMark,
            'attempts'         => AssessmentService::attemptsUsed($lessonId, $userId),
            'attempts_allowed' => AssessmentService::attemptsAllowed($lesson),
            'submitted_at'     => null,
            'unlock_at'        => $lock['unlock_at'] ?? null,
            // Empty when the chapter is open.
            'lock_label'       => DripService::lockedLabel($lock),
        ];

        // Hands-on exams keep their grades with the VM attempts, as a percentage.
        if ((string) $lesson['lesson_type'] === 'rhel_exam') {
            $row['attempts']         = RhelExamService::attemptCount($userId, $lessonId);
            $row['attempts_allowed'] = 0;
            $result = RhelExamService::bestResult($userId, $lessonId);
            if ($result !== null) {
                $card = json_decode((string) ($result['scorecard_json'] ?? ''), true);
                $row['state']        = 'graded';
                $row['score']        = (float) $result['score_percent'];
                $row['max']          = 100.0;
                $row['percent']      = (int) $result['score_percent'];
                $row['passed']       = (int) $result['passed'] === 1;
                $row['pass_mark']    = is_array($card) ? max(0, min(100, (int) ($card['pass_percent'] ?? 0))) : 0;
                $row['submitted_at'] = (string) $result['graded_at'];
            } elseif (RhelExamService::currentAssignment($userId, $lessonId) !== null) {
                $row['state'] = 'attempted';
            } elseif ($lock !== null && !$lock['unlocked']) {
                $row['state'] = 'locked';
            }
            return $row;
        }

        $best = AssessmentService::bestSubmission($lessonId, $userId);
        if ($best !== null) {
            $score = (float) $best['score'];
            $max   = (float) $best['max_score'];
            $row['state']        = 'graded';
            $row['score']        = $score;
            $row['max']          = $max;
            $row['percent']      = $max > 0.0 ? (int) round($score / $max * 100) : null;
            $row['passed']       = AssessmentService::passesThreshold($lesson, $score, $max);
            $row['submitted_at'] = (string) ($best['submitted_at'] ?? $best['created_at']);
            return $row;
        }

        // Submitted but not graded yet.
        $latest = AssessmentService::latestSubmission($lessonId, $userId);
        if ($latest !== null) {
            $row['state']        = (string) $latest['status'] === 'in_progress' ? 'attempted' : 'awaiting';
            $row['submitted_at'] = $latest['submitted_at'] !== null ? (string) $latest['submitted_at'] : null;
            return $row;
        }

        if ($lock !== null && !$lock['unlocked']) {
            $row['state'] = 'locked';
        }
        return $row;
    }

    /** Overall percentage across graded work, or null when nothing is graded. */
    public static function overallPercent(int $userId): ?int
    {
        $earned = 0.0;
        $possible = 0.0;
        foreach (self::forUser($userId) as $entry) {
            $earned   += (float) $entry['earned'];
            $possible += (float) $entry['possible'];
        }
        return $possible > 0.0 ? (int) round($earned / $possible * 100) : null;
    }

    public static function stateLabel(string $state): string
    {
        return [
            'graded'      => 'Graded',
            'awaiting'    => 'Awaiting grading',
            'attempted'   => 'In progress',
            'locked'      => 'Not open yet',
            'not_started' => 'Not started',
        ][$state] ?? $state;
    }
}
