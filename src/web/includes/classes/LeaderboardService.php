<?php
/**
 * Cohort leaderboard: one 0 to 1000 score per learner, ranked inside a student
 * group.
 *
 * Author: Tim Rice
 *
 * Callers pass only groups the viewer may see; nothing here checks access.
 */

declare(strict_types=1);

namespace Lms;

final class LeaderboardService
{
    /** Instance settings and their shipped values. */
    public const DEFAULTS = [
        'leaderboard.enabled'      => '1',
        'leaderboard.window_days'  => '90',   // how far back the score looks
        'leaderboard.weight_tests' => '500',
        'leaderboard.weight_labs'  => '250',
        'leaderboard.weight_time'  => '250',
        'leaderboard.target_tests' => '5',    // graded assessments for full credit
        'leaderboard.target_labs'  => '20',   // counted lab launches for full credit
        'leaderboard.target_hours' => '30',   // hours signed in for full credit
        'leaderboard.leaders'      => '3',    // names shown on a learner's board
    ];

    /** The highest score anybody can reach. */
    public const MAX_SCORE = 1000;

    /** Lab launches counted from one learner in one day. Stops click farming. */
    private const LAB_DAILY_CAP = 3;

    /** Longest single login session counted, in seconds. A forgotten tab is not study. */
    private const SESSION_CAP = 43200;   // 12 hours

    /** Audit actions that mean "a lab was started". */
    private const LAB_ACTIONS = ['guac_lab_launch', 'rhel_practice_start', 'rhel_exam_start'];

    /** Score bands, highest first: minimum score, name, and icon. */
    private const TIERS = [
        [900, 'Platinum', 'bi-gem'],
        [700, 'Gold',     'bi-trophy-fill'],
        [450, 'Silver',   'bi-award-fill'],
        [0,   'Bronze',   'bi-shield-fill'],
    ];

    /**
     * Settings as integers; bad values fall back to the defaults.
     *
     * @return array<string, int>
     */
    public static function config(): array
    {
        $out = [];
        foreach (self::DEFAULTS as $key => $default) {
            $value = (int) Settings::get($key, $default);
            $short = substr($key, strlen('leaderboard.'));
            // Targets and weights are divisors, so never zero.
            $out[$short] = $short === 'enabled' ? $value : max(1, $value);
        }
        return $out;
    }

    public static function enabled(): bool
    {
        return (int) Settings::get('leaderboard.enabled', self::DEFAULTS['leaderboard.enabled']) === 1;
    }

    /** The highest score reachable from the configured weights. */
    public static function maxScore(?array $config = null): int
    {
        $c = $config ?? self::config();
        return max(1, $c['weight_tests'] + $c['weight_labs'] + $c['weight_time']);
    }

    /**
     * The groups a learner is scored in.
     *
     * @return array<int, array>
     */
    public static function groupsForUser(int $userId): array
    {
        return self::enabled() ? GroupService::listUserGroups($userId) : [];
    }

    /**
     * One group's ranking, best first. Group instructors are left out.
     *
     * @return array<int, array>
     */
    public static function forGroup(int $groupId): array
    {
        $members = GroupService::listMembers($groupId);
        if ($members === []) {
            return [];
        }

        $instructors = [];
        foreach (GroupService::listInstructors($groupId) as $i) {
            $instructors[(int) $i['user_id']] = true;
        }

        $userIds = [];
        foreach ($members as $m) {
            $id = (int) $m['user_id'];
            if (!isset($instructors[$id])) {
                $userIds[] = $id;
            }
        }
        if ($userIds === []) {
            return [];
        }

        $config    = self::config();
        $courseIds = GroupService::courseIds($groupId);
        $tests     = self::testStats($userIds, $courseIds, $config['window_days']);
        $labs      = self::labStats($userIds, $config['window_days']);
        $time      = self::timeStats($userIds, $config['window_days']);

        $rows = [];
        foreach ($members as $m) {
            $id = (int) $m['user_id'];
            if (isset($instructors[$id])) {
                continue;
            }
            $rows[] = self::scoreRow($m, $config, $tests[$id] ?? [], $labs[$id] ?? 0, $time[$id] ?? 0);
        }

        // Ties: test points, then name, so the order is stable.
        usort($rows, static function (array $a, array $b): int {
            return $b['score'] <=> $a['score']
                ?: $b['tests']['points'] <=> $a['tests']['points']
                ?: strcasecmp($a['name'], $b['name']);
        });

        $rank = 0;
        $seen = 0;
        $last = null;
        foreach ($rows as $i => $row) {
            $seen++;
            // Equal scores share a rank, and the next one skips ahead.
            if ($last === null || $row['score'] !== $last) {
                $rank = $seen;
                $last = $row['score'];
            }
            $rows[$i]['rank'] = $rank;
        }
        return $rows;
    }

    /** One learner's row in one group, or null when they are not scored there. */
    public static function forUserInGroup(int $userId, int $groupId): ?array
    {
        foreach (self::forGroup($groupId) as $row) {
            if ((int) $row['user_id'] === $userId) {
                return $row;
            }
        }
        return null;
    }

    /** The band a score falls in: name and icon. */
    public static function tier(int $score): array
    {
        foreach (self::TIERS as [$min, $name, $icon]) {
            if ($score >= $min) {
                return ['name' => $name, 'icon' => $icon, 'min' => $min];
            }
        }
        return ['name' => 'Bronze', 'icon' => 'bi-shield-fill', 'min' => 0];
    }

    /** First name and last initial, so the board never shows full names. */
    public static function shortName(array $user): string
    {
        $full = trim((string) ($user['full_name'] ?? ''));
        if ($full === '') {
            return (string) ($user['username'] ?? 'Learner');
        }
        $parts = preg_split('/\s+/', $full) ?: [];
        $first = (string) array_shift($parts);
        $last  = $parts === [] ? '' : (string) end($parts);
        return $last === '' ? $first : $first . ' ' . mb_strtoupper(mb_substr($last, 0, 1)) . '.';
    }

    // ------------------------------------------------------------- scoring

    /**
     * @param array<string, int> $config
     * @param array{count:int, average:float} $test
     */
    private static function scoreRow(array $member, array $config, array $test, int $labs, int $seconds): array
    {
        $testCount = (int) ($test['count'] ?? 0);
        $testAvg   = (float) ($test['average'] ?? 0.0);   // 0.0 to 1.0
        $hours     = $seconds / 3600;

        // Scale the average by the share of the expected load graded, so one
        // perfect quiz does not outscore a term of solid results.
        $testShare = min(1.0, $testCount / $config['target_tests']);
        $testPts   = (int) round($config['weight_tests'] * $testAvg * $testShare);
        $labPts    = (int) round($config['weight_labs'] * min(1.0, $labs / $config['target_labs']));
        $timePts   = (int) round($config['weight_time'] * min(1.0, $hours / $config['target_hours']));

        $score = min(self::maxScore($config), $testPts + $labPts + $timePts);

        return [
            'user_id' => (int) $member['user_id'],
            'name'    => trim((string) ($member['full_name'] ?? '')) !== ''
                ? (string) $member['full_name']
                : (string) $member['username'],
            'short_name' => self::shortName($member),
            'score'   => $score,
            'tier'    => self::tier($score),
            'rank'    => 0,
            'tests'   => [
                'points'  => $testPts,
                'max'     => $config['weight_tests'],
                'count'   => $testCount,
                'average' => (int) round($testAvg * 100),
            ],
            'labs'    => [
                'points' => $labPts,
                'max'    => $config['weight_labs'],
                'count'  => $labs,
            ],
            'time'    => [
                'points'  => $timePts,
                'max'     => $config['weight_time'],
                'seconds' => $seconds,
                'hours'   => round($hours, 1),
            ],
        ];
    }

    /**
     * Best graded attempt per assessment, averaged per learner, scoped to the
     * group's courses when it has any.
     *
     * @param int[] $userIds
     * @param int[] $courseIds
     * @return array<int, array{count:int, average:float}>
     */
    private static function testStats(array $userIds, array $courseIds, int $windowDays): array
    {
        $users = self::idList($userIds);
        // courseIds() returns [0] for a group with no course: score every course.
        $courseFilter = ($courseIds === [] || $courseIds === [0])
            ? ''
            : ' AND s.course_id IN (' . self::idList($courseIds) . ')';

        $rows = Database::run(
            "SELECT user_id, COUNT(*) AS graded, AVG(best) AS average
             FROM (
                 SELECT s.user_id, s.lesson_id, MAX(s.score / s.max_score) AS best
                 FROM assessment_submissions s
                 WHERE s.user_id IN ({$users})
                   AND s.status = 'graded'
                   AND s.max_score > 0
                   AND s.submitted_at >= (UTC_TIMESTAMP() - INTERVAL ? DAY)
                   {$courseFilter}
                 GROUP BY s.user_id, s.lesson_id
             ) AS best_attempts
             GROUP BY user_id",
            [$windowDays]
        )->fetchAll();

        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row['user_id']] = [
                'count'   => (int) $row['graded'],
                // Extra credit can push a best attempt past its maximum.
                'average' => min(1.0, (float) $row['average']),
            ];
        }
        return $out;
    }

    /**
     * Lab launches per learner, at most LAB_DAILY_CAP a day.
     *
     * @param int[] $userIds
     * @return array<int, int>
     */
    private static function labStats(array $userIds, int $windowDays): array
    {
        $users   = self::idList($userIds);
        $actions = "'" . implode("','", self::LAB_ACTIONS) . "'";

        $rows = Database::run(
            "SELECT user_id, SUM(per_day) AS launches
             FROM (
                 SELECT user_id, LEAST(COUNT(*), ?) AS per_day
                 FROM audit_log
                 WHERE user_id IN ({$users})
                   AND action IN ({$actions})
                   AND created_at >= (UTC_TIMESTAMP() - INTERVAL ? DAY)
                 GROUP BY user_id, DATE(created_at)
             ) AS capped
             GROUP BY user_id",
            [self::LAB_DAILY_CAP, $windowDays]
        )->fetchAll();

        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row['user_id']] = (int) $row['launches'];
        }
        return $out;
    }

    /**
     * Seconds signed in per learner, each session capped at SESSION_CAP.
     *
     * @param int[] $userIds
     * @return array<int, int>
     */
    private static function timeStats(array $userIds, int $windowDays): array
    {
        $users = self::idList($userIds);

        $rows = Database::run(
            "SELECT user_id,
                    SUM(LEAST(active_seconds, ?)) AS secs
             FROM login_sessions
             WHERE user_id IN ({$users})
               AND started_at >= (UTC_TIMESTAMP() - INTERVAL ? DAY)
             GROUP BY user_id",
            [self::SESSION_CAP, $windowDays]
        )->fetchAll();

        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row['user_id']] = max(0, (int) $row['secs']);
        }
        return $out;
    }

    /**
     * Integers for an IN clause, cast here so no request text reaches the SQL.
     *
     * @param int[] $ids
     */
    private static function idList(array $ids): string
    {
        $clean = array_map('intval', $ids);
        return $clean === [] ? '0' : implode(',', $clean);
    }
}
