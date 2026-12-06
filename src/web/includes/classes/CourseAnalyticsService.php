<?php
/**
 * Learning-outcome analytics: completion funnels, time to complete, assessment
 * score distributions, question difficulty, and at-risk learners.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

namespace Lms;

final class CourseAnalyticsService
{
    /**
     * Enrolled -> started -> completed funnel for every published course.
     *
     * @param int[]|null $courseScope null = all courses; [] = none; else a filter.
     * @return array<int, array>
     */
    public static function courseFunnel(?array $courseScope = null, ?array $userIds = null): array
    {
        if ($courseScope === []) {
            return [];
        }
        $filter = $courseScope === null ? '' : ' AND c.id IN (' . self::inList($courseScope) . ')';
        $uEnr = self::userClause($userIds, 'e.user_id');
        $uLp  = self::userClause($userIds, 'lp.user_id');
        $uCc  = self::userClause($userIds, 'cc.user_id');
        return Database::run(
            "SELECT c.id, c.title,
                (SELECT COUNT(*) FROM lessons l WHERE l.course_id = c.id AND l.status = 'published') AS lessons,
                (SELECT COUNT(*) FROM enrollments e WHERE e.course_id = c.id AND e.status = 'active'{$uEnr}) AS enrolled,
                (SELECT COUNT(DISTINCT lp.user_id) FROM lesson_progress lp
                    JOIN enrollments e2 ON e2.user_id = lp.user_id AND e2.course_id = c.id AND e2.status = 'active'
                    WHERE lp.course_id = c.id AND lp.status IN ('in_progress','completed'){$uLp}) AS started,
                (SELECT COUNT(*) FROM course_completions cc WHERE cc.course_id = c.id{$uCc}) AS completed
             FROM courses c
             WHERE c.status = 'published'" . $filter . "
             ORDER BY c.title"
        )->fetchAll();
    }

    /**
     * Unfinished active enrollments for a chosen audience, active or not.
     * The caller fills in progress percent and the at-risk flag.
     *
     * @param int[]|null $courseScope null = all; [] = none; else allowed course ids
     * @param int[]      $userIds     the resolved audience (never null here)
     * @return array<int, array>
     */
    public static function audienceRoster(?array $courseScope, array $userIds, int $limit = 300): array
    {
        if ($courseScope === [] || $userIds === []) {
            return [];
        }
        $limit  = max(1, min(1000, $limit));
        $filter = $courseScope === null ? '' : ' AND e.course_id IN (' . self::inList($courseScope) . ')';
        $filter .= self::userClause($userIds, 'e.user_id');
        return Database::run(
            "SELECT u.id AS user_id, u.username, u.full_name, u.last_login_at,
                    c.id AS course_id, c.title
             FROM enrollments e
             JOIN users u   ON u.id = e.user_id AND u.is_active = 1
             JOIN courses c ON c.id = e.course_id AND c.status = 'published'
             WHERE e.status = 'active'" . $filter . "
               AND NOT EXISTS (
                   SELECT 1 FROM course_completions cc
                   WHERE cc.user_id = e.user_id AND cc.course_id = e.course_id
               )
             ORDER BY u.full_name, u.username, c.title
             LIMIT " . $limit
        )->fetchAll();
    }

    /** Safe comma list of integer course ids for an IN () clause. */
    private static function inList(array $ids): string
    {
        $ids = array_map('intval', $ids);
        return $ids === [] ? '0' : implode(',', $ids);
    }

    /**
     * SQL fragment limiting a query to these users. Null = no filter; [] matches nobody.
     *
     * @param int[]|null $userIds
     */
    private static function userClause(?array $userIds, string $col): string
    {
        if ($userIds === null) {
            return '';
        }
        $ids = array_map('intval', $userIds);
        $in  = $ids === [] ? '0' : implode(',', $ids);
        return " AND {$col} IN ({$in})";
    }

    /** Average hours from enrolment to completion for a course, or null. */
    public static function avgHoursToComplete(int $courseId, ?array $userIds = null): ?float
    {
        $v = Database::run(
            'SELECT AVG(TIMESTAMPDIFF(SECOND, e.enrolled_at, cc.completed_at)) / 3600
             FROM course_completions cc
             JOIN enrollments e ON e.user_id = cc.user_id AND e.course_id = cc.course_id
             WHERE cc.course_id = ? AND cc.completed_at >= e.enrolled_at'
                . self::userClause($userIds, 'cc.user_id'),
            [$courseId]
        )->fetchColumn();
        return $v !== null && $v !== false ? (float) $v : null;
    }

    /**
     * Per assessment lesson in a course: attempts and average score percentage.
     *
     * @return array<int, array>
     */
    public static function quizStats(int $courseId, ?array $userIds = null): array
    {
        return Database::run(
            "SELECT l.id, l.title, l.lesson_type,
                COUNT(DISTINCT s.id) AS attempts,
                AVG(s.score / s.max_score * 100) AS avg_pct
             FROM lessons l
             JOIN assessment_submissions s ON s.lesson_id = l.id
                 AND s.status IN ('submitted','graded') AND s.max_score > 0"
                 . self::userClause($userIds, 's.user_id') . "
             WHERE l.course_id = ? AND l.lesson_type IN ('quiz','exam','survey')
             GROUP BY l.id, l.title, l.lesson_type
             ORDER BY l.title",
            [$courseId]
        )->fetchAll();
    }

    /**
     * Score histogram for one assessment lesson: five percentage bands.
     *
     * @return array{b0:int, b60:int, b70:int, b80:int, b90:int}
     */
    public static function scoreBuckets(int $lessonId, ?array $userIds = null): array
    {
        $row = Database::run(
            "SELECT
                SUM(pct < 60)               AS b0,
                SUM(pct >= 60 AND pct < 70) AS b60,
                SUM(pct >= 70 AND pct < 80) AS b70,
                SUM(pct >= 80 AND pct < 90) AS b80,
                SUM(pct >= 90)              AS b90
             FROM (
                SELECT (s.score / s.max_score * 100) AS pct
                FROM assessment_submissions s
                WHERE s.lesson_id = ? AND s.max_score > 0 AND s.status IN ('submitted','graded')"
                . self::userClause($userIds, 's.user_id') . "
             ) t",
            [$lessonId]
        )->fetch();
        return [
            'b0'  => (int) ($row['b0'] ?? 0),
            'b60' => (int) ($row['b60'] ?? 0),
            'b70' => (int) ($row['b70'] ?? 0),
            'b80' => (int) ($row['b80'] ?? 0),
            'b90' => (int) ($row['b90'] ?? 0),
        ];
    }

    /**
     * Per-question answer count and correct rate (null for manually graded).
     *
     * @return array<int, array>
     */
    public static function questionDifficulty(int $lessonId, ?array $userIds = null): array
    {
        return Database::run(
            "SELECT q.id, q.prompt, q.qtype,
                COUNT(a.id) AS answered,
                AVG(a.is_correct) AS correct_rate
             FROM assessment_questions q
             LEFT JOIN assessment_answers a ON a.question_id = q.id
             LEFT JOIN assessment_submissions s ON s.id = a.submission_id
                 AND s.status IN ('submitted','graded')" . self::userClause($userIds, 's.user_id') . "
             WHERE q.lesson_id = ?
             GROUP BY q.id, q.prompt, q.qtype, q.position
             ORDER BY q.position, q.id",
            [$lessonId]
        )->fetchAll();
    }

    /**
     * Learners with an unfinished active enrollment who have been inactive for
     * at least $days. The caller fills in progress percent.
     *
     * @param int[]|null $courseScope null = all courses; [] = none; else a filter.
     * @return array<int, array>
     */
    public static function atRisk(int $days, int $limit = 100, ?array $courseScope = null, ?array $userIds = null): array
    {
        if ($courseScope === []) {
            return [];
        }
        $days  = max(1, min(3650, $days));
        $limit = max(1, min(500, $limit));
        $filter = $courseScope === null ? '' : ' AND e.course_id IN (' . self::inList($courseScope) . ')';
        $filter .= self::userClause($userIds, 'e.user_id');
        return Database::run(
            "SELECT u.id AS user_id, u.username, u.full_name, u.last_login_at,
                    c.id AS course_id, c.title
             FROM enrollments e
             JOIN users u   ON u.id = e.user_id AND u.is_active = 1
             JOIN courses c ON c.id = e.course_id AND c.status = 'published'
             WHERE e.status = 'active'" . $filter . "
               AND NOT EXISTS (
                   SELECT 1 FROM course_completions cc
                   WHERE cc.user_id = e.user_id AND cc.course_id = e.course_id
               )
               AND (u.last_login_at IS NULL OR u.last_login_at < (NOW() - INTERVAL ? DAY))
             ORDER BY (u.last_login_at IS NULL) DESC, u.last_login_at ASC
             LIMIT " . $limit,
            [$days]
        )->fetchAll();
    }
}
