<?php
/**
 * Reporting for one student group: gradebook, course progress, inactive members.
 *
 * Author: Tim Rice
 *
 * The population is always the group's own membership, never a caller-supplied
 * list of user ids.
 */

declare(strict_types=1);

namespace Lms;

final class GroupReportService
{
    /** Keep in step with GradebookService. */
    private const GRADED_TYPES = ['quiz', 'exam', 'assignment', 'rhel_exam'];

    /**
     * Every member against every published graded assessment, best attempt each.
     * Drip locking is not reported here.
     *
     * @return array{lessons: array<int, array>, rows: array<int, array<string, mixed>>}
     */
    public static function gradebook(int $groupId, int $courseId): array
    {
        $members = GroupService::listMembers($groupId);
        $lessons = array_values(array_filter(
            LessonService::orderedForCourse($courseId, true),
            static fn (array $l): bool => in_array((string) $l['lesson_type'], self::GRADED_TYPES, true)
        ));
        if ($members === [] || $lessons === []) {
            return ['lessons' => $lessons, 'rows' => []];
        }

        $userIds   = array_map(static fn ($m) => (int) $m['user_id'], $members);
        $lessonIds = array_map(static fn ($l) => (int) $l['id'], $lessons);
        $uIn = self::inList($userIds);
        $lIn = self::inList($lessonIds);

        // Ordered so the first row seen for a (lesson, member) pair is the best one.
        $best = [];
        foreach (Database::run(
            "SELECT lesson_id, user_id, score, max_score, submitted_at
             FROM assessment_submissions
             WHERE lesson_id IN ({$lIn}) AND user_id IN ({$uIn})
               AND status = 'graded' AND score IS NOT NULL
             ORDER BY lesson_id, user_id, (score / NULLIF(max_score, 0)) DESC, id DESC"
        )->fetchAll() as $s) {
            $key = $s['lesson_id'] . ':' . $s['user_id'];
            if (!isset($best[$key])) {
                $best[$key] = $s;
            }
        }

        // Latest attempt of any status, for the awaiting and in-progress states.
        $latest = [];
        foreach (Database::run(
            "SELECT lesson_id, user_id, status, submitted_at
             FROM assessment_submissions
             WHERE lesson_id IN ({$lIn}) AND user_id IN ({$uIn})
             ORDER BY lesson_id, user_id, id DESC"
        )->fetchAll() as $s) {
            $key = $s['lesson_id'] . ':' . $s['user_id'];
            if (!isset($latest[$key])) {
                $latest[$key] = $s;
            }
        }

        $rows = [];
        foreach ($members as $m) {
            $uid      = (int) $m['user_id'];
            $items    = [];
            $earned   = 0.0;
            $possible = 0.0;
            foreach ($lessons as $lesson) {
                $lid  = (int) $lesson['id'];
                $key  = $lid . ':' . $uid;
                $item = ['state' => 'not_started', 'score' => null, 'max' => null,
                         'percent' => null, 'passed' => null, 'submitted_at' => null];

                if ((string) $lesson['lesson_type'] === 'rhel_exam') {
                    // Hands-on exams: best finished attempt, as a percentage out of 100.
                    $result = RhelExamService::bestResult($uid, $lid);
                    if ($result !== null) {
                        $item['state']        = 'graded';
                        $item['score']        = (float) $result['score_percent'];
                        $item['max']          = 100.0;
                        $item['percent']      = (int) $result['score_percent'];
                        $item['passed']       = (int) $result['passed'] === 1;
                        $item['submitted_at'] = $result['graded_at'];
                        $earned   += $item['score'];
                        $possible += 100.0;
                    } elseif (RhelExamService::currentAssignment($uid, $lid) !== null) {
                        $item['state'] = 'attempted';
                    }
                } elseif (isset($best[$key])) {
                    $score = (float) $best[$key]['score'];
                    $max   = (float) $best[$key]['max_score'];
                    $item['state']        = 'graded';
                    $item['score']        = $score;
                    $item['max']          = $max;
                    $item['percent']      = $max > 0.0 ? (int) round($score / $max * 100) : null;
                    $item['passed']       = AssessmentService::passesThreshold($lesson, $score, $max);
                    $item['submitted_at'] = $best[$key]['submitted_at'];
                    if ($max > 0.0) {
                        $earned   += $score;
                        $possible += $max;
                    }
                } elseif (isset($latest[$key])) {
                    $item['state'] = (string) $latest[$key]['status'] === 'in_progress' ? 'attempted' : 'awaiting';
                    $item['submitted_at'] = $latest[$key]['submitted_at'];
                }
                $items[$lid] = $item;
            }

            $rows[] = [
                'user_id'   => $uid,
                'name'      => trim((string) ($m['full_name'] ?? '')) !== ''
                    ? (string) $m['full_name'] : (string) $m['username'],
                'username'  => (string) $m['username'],
                'items'     => $items,
                'earned'    => $earned,
                'possible'  => $possible,
                'percent'   => $possible > 0.0 ? (int) round($earned / $possible * 100) : null,
            ];
        }

        return ['lessons' => $lessons, 'rows' => $rows];
    }

    /**
     * Per course: members started, members finished, average lessons completed.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function courseProgress(int $groupId): array
    {
        $courses = GroupService::listGroupCourses($groupId);
        $members = GroupService::memberIds($groupId);
        $total   = count(GroupService::listMembers($groupId));
        if ($courses === []) {
            return [];
        }
        $uIn = self::inList($members);

        $out = [];
        foreach ($courses as $course) {
            $courseId = (int) $course['id'];
            $lessons  = (int) Database::run(
                "SELECT COUNT(*) FROM lessons WHERE course_id = ? AND status = 'published'",
                [$courseId]
            )->fetchColumn();

            $started = (int) Database::run(
                "SELECT COUNT(DISTINCT lp.user_id) FROM lesson_progress lp
                 WHERE lp.course_id = ? AND lp.user_id IN ({$uIn})
                   AND lp.status IN ('in_progress', 'completed')",
                [$courseId]
            )->fetchColumn();

            $completed = (int) Database::run(
                "SELECT COUNT(DISTINCT cc.user_id) FROM course_completions cc
                 WHERE cc.course_id = ? AND cc.user_id IN ({$uIn})",
                [$courseId]
            )->fetchColumn();

            // Summed across the group, to avoid a query per member.
            $doneLessons = (int) Database::run(
                "SELECT COUNT(*) FROM lesson_progress lp
                 JOIN lessons l ON l.id = lp.lesson_id AND l.status = 'published'
                 WHERE lp.course_id = ? AND lp.user_id IN ({$uIn}) AND lp.status = 'completed'",
                [$courseId]
            )->fetchColumn();

            $out[] = [
                'course'    => $course,
                'members'   => $total,
                'lessons'   => $lessons,
                'started'   => $started,
                'completed' => $completed,
                'avg_percent' => ($lessons > 0 && $total > 0)
                    ? (int) round($doneLessons / ($lessons * $total) * 100) : 0,
            ];
        }
        return $out;
    }

    /**
     * Members with no sign-in for $days days; never signed in comes first.
     *
     * @return array<int, array>
     */
    public static function inactiveMembers(int $groupId, int $days): array
    {
        $days = max(1, min(365, $days));
        $uIn  = self::inList(GroupService::memberIds($groupId));
        return Database::run(
            "SELECT u.id AS user_id, u.username, u.full_name, u.last_login_at
             FROM users u
             WHERE u.id IN ({$uIn}) AND u.is_active = 1
               AND (u.last_login_at IS NULL OR u.last_login_at < (NOW() - INTERVAL ? DAY))
             ORDER BY (u.last_login_at IS NULL) DESC, u.last_login_at ASC",
            [$days]
        )->fetchAll();
    }

    /** Integer-cast comma list for an IN () clause. */
    private static function inList(array $ids): string
    {
        $ids = array_map('intval', $ids);
        return $ids === [] ? '0' : implode(',', $ids);
    }
}
