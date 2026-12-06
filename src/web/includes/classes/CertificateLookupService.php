<?php
/**
 * Certificate lookup and validation for the RESTful API.
 *
 * Author: Tim Rice
 *
 * Matches are exact and case-insensitive, combined with AND. No wildcards
 * and no "list all", so the API cannot enumerate learners.
 */

declare(strict_types=1);

namespace Lms;

final class CertificateLookupService
{
    /** Hard cap on results per lookup. */
    private const MAX_RESULTS = 100;

    public const CRITERIA = ['certificate', 'email', 'first_name', 'last_name'];

    /**
     * Normalize and validate the criteria. Returns [criteria, error message].
     *
     * @param array<string, mixed> $input
     * @return array{0: array<string, string>, 1: ?string}
     */
    public static function criteria(array $input): array
    {
        $c = [];
        foreach (self::CRITERIA as $k) {
            $v = isset($input[$k]) && is_scalar($input[$k]) ? trim((string) $input[$k]) : '';
            if ($v !== '') {
                $c[$k] = mb_substr($v, 0, 255);
            }
        }
        if ($c === []) {
            return [[], 'Provide at least one of: certificate, email, or first_name with last_name.'];
        }
        if (isset($c['first_name']) !== isset($c['last_name'])) {
            return [[], 'first_name and last_name must be given together.'];
        }
        if (isset($c['email']) && filter_var($c['email'], FILTER_VALIDATE_EMAIL) === false) {
            return [[], 'email is not a valid email address.'];
        }
        if (isset($c['certificate']) && preg_match('/^[A-Za-z0-9-]{4,40}$/', $c['certificate']) !== 1) {
            return [[], 'certificate is not a valid certificate number.'];
        }
        return [$c, null];
    }

    /**
     * Run a lookup with criteria already checked by criteria().
     *
     * @param array<string, string> $c
     * @return array<int, array<string, mixed>>
     */
    public static function search(array $c): array
    {
        $where  = [];
        $params = [];
        if (isset($c['certificate'])) {
            $where[]  = 'UPPER(cc.serial) = ?';
            $params[] = strtoupper($c['certificate']);
        }
        if (isset($c['email'])) {
            $where[]  = '(LOWER(u.email) = ? OR LOWER(u.personal_email) = ?)';
            $params[] = mb_strtolower($c['email']);
            $params[] = mb_strtolower($c['email']);
        }
        if (isset($c['first_name'])) {
            // SSO accounts often carry only a full name.
            $first = mb_strtolower($c['first_name']);
            $last  = mb_strtolower($c['last_name']);
            $where[]  = '((LOWER(TRIM(u.first_name)) = ? AND LOWER(TRIM(u.last_name)) = ?) OR LOWER(TRIM(u.full_name)) = ?)';
            array_push($params, $first, $last, $first . ' ' . $last);
        }

        $rows = Database::run(
            'SELECT cc.serial, cc.completed_at, cc.user_id, cc.course_id,
                    u.first_name, u.last_name, u.full_name, u.username, u.email
             FROM course_completions cc
             JOIN users u ON u.id = cc.user_id
             WHERE ' . implode(' AND ', $where) . '
             ORDER BY cc.completed_at DESC
             LIMIT ' . self::MAX_RESULTS,
            $params
        )->fetchAll();

        return array_map([self::class, 'format'], $rows);
    }

    /**
     * @param array<string, mixed> $r
     * @return array<string, mixed>
     */
    private static function format(array $r): array
    {
        $userId   = (int) $r['user_id'];
        $courseId = (int) $r['course_id'];
        $course   = CourseService::getById($courseId) ?? [];
        $issued   = Database::epoch((string) $r['completed_at']);
        $reason   = self::invalidReason($userId, $course);
        $grade    = self::grade($userId, $courseId);
        $hours    = $course['certificate_hours'] ?? null;

        $full  = trim((string) ($r['full_name'] ?? ''));
        $first = trim((string) ($r['first_name'] ?? ''));
        $last  = trim((string) ($r['last_name'] ?? ''));
        if ($full === '') {
            $full = trim($first . ' ' . $last);
        }

        return [
            'certificate_number' => (string) $r['serial'],
            'valid'              => $reason === null,
            'status'             => $reason === null ? 'valid' : 'invalid',
            'invalid_reason'     => $reason,
            'issued_at'          => $issued !== null ? gmdate('Y-m-d\TH:i:s\Z', $issued) : null,
            'issued_on'          => $issued !== null ? date('Y-m-d', $issued) : null,
            'student'            => [
                // The name printed on the certificate.
                'name'       => $full !== '' ? $full : (string) $r['username'],
                'first_name' => $first !== '' ? $first : null,
                'last_name'  => $last !== '' ? $last : null,
                'email'      => (string) $r['email'],
            ],
            'course'             => [
                'id'           => (string) ($course['public_id'] ?? ''),
                'title'        => (string) ($course['title'] ?? ''),
                'credit_hours' => $hours !== null ? (float) $hours : null,
            ],
            'grade'              => $grade,
        ];
    }

    /** Null when valid. Keep in step with CertificateService::available(). */
    private static function invalidReason(int $userId, array $course): ?string
    {
        if ($course === []) {
            return 'course_deleted';
        }
        if ((int) ($course['issues_certificate'] ?? 1) !== 1) {
            return 'course_no_longer_issues_certificates';
        }
        $progress = LessonService::courseProgress($userId, (int) $course['id']);
        if ($progress['total'] === 0 || $progress['percent'] < 100) {
            return 'course_incomplete';
        }
        if ((int) ($course['require_assessment_pass'] ?? 0) === 1
            && !AssessmentService::courseAssessmentsPassed($userId, (int) $course['id'])) {
            return 'assessments_not_passed';
        }
        return null;
    }

    /**
     * Mean of the best percentage on each attempted assessment, as on My Grades.
     *
     * @return array<string, mixed>
     */
    private static function grade(int $userId, int $courseId): array
    {
        $lessons = Database::run(
            "SELECT * FROM lessons
             WHERE course_id = ? AND status = 'published' AND lesson_type IN ('quiz', 'exam', 'assignment', 'rhel_exam')
             ORDER BY id",
            [$courseId]
        )->fetchAll();

        $items = [];
        $pcts  = [];
        $sum = 0.0;
        $max = 0.0;
        foreach ($lessons as $lesson) {
            if ((string) $lesson['lesson_type'] === 'rhel_exam') {
                // Hands-on exams: best finished attempt, as a percentage out of 100.
                $result = RhelExamService::bestResult($userId, (int) $lesson['id']);
                $pct    = $result !== null ? (float) $result['score_percent'] : null;
                if ($pct !== null) {
                    $sum += $pct;
                    $max += 100.0;
                    $pcts[] = $pct;
                }
                $items[] = [
                    'title'     => (string) $lesson['title'],
                    'type'      => 'rhel_exam',
                    'score'     => $pct,
                    'max_score' => $pct !== null ? 100.0 : null,
                    'percent'   => $pct !== null ? round($pct, 1) : null,
                    'passed'    => $result !== null && (int) $result['passed'] === 1,
                ];
                continue;
            }
            $best = Database::run(
                "SELECT score, max_score FROM assessment_submissions
                 WHERE lesson_id = ? AND user_id = ? AND status = 'graded' AND score IS NOT NULL
                 ORDER BY (score / NULLIF(max_score, 0)) DESC, id DESC
                 LIMIT 1",
                [(int) $lesson['id'], $userId]
            )->fetch();
            $score = $best !== false ? (float) $best['score'] : null;
            $out   = $best !== false ? (float) $best['max_score'] : null;
            if ($score !== null && $out !== null && $out > 0) {
                $sum += $score;
                $max += $out;
                $pcts[] = $score / $out * 100;
            }
            $items[] = [
                'title'     => (string) $lesson['title'],
                'type'      => (string) $lesson['lesson_type'],
                'score'     => $score,
                'max_score' => $out,
                'percent'   => ($score !== null && $out !== null && $out > 0) ? round($score / $out * 100, 1) : null,
                'passed'    => $best !== false && AssessmentService::passesThreshold($lesson, $score, $out),
            ];
        }

        return [
            'percent'     => $pcts !== [] ? round(array_sum($pcts) / count($pcts), 1) : null,
            'score'       => $sum,
            'max_score'   => $max,
            'assessments' => $items,
        ];
    }
}
