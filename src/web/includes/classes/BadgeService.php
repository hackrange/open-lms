<?php
/**
 * Badges: the milestones a learner passes, recognized automatically.
 *
 * Author: Tim Rice
 *
 * Each badge is a threshold on a figure the platform already keeps. Callers
 * must pass a user id taken from the session, never from the request.
 */

declare(strict_types=1);

namespace Lms;

final class BadgeService
{
    /** Seconds between evaluations for one signed-in learner. */
    private const THROTTLE = 120;

    /**
     * Every badge the platform can award. A badge is earned when the metrics()
     * figure named by 'metric' reaches 'target'; 'tier' is cosmetic.
     */
    public const CATALOG = [
        // ------------------------------------------------------- getting going
        'first_lesson' => [
            'name' => 'First Steps', 'icon' => 'bi-flag-fill', 'tier' => 'bronze',
            'group' => 'Progress', 'metric' => 'lessons', 'target' => 1, 'unit' => 'lesson',
            'blurb' => 'Complete your first lesson.',
        ],
        'lessons_10' => [
            'name' => 'Getting Traction', 'icon' => 'bi-journal-check', 'tier' => 'bronze',
            'group' => 'Progress', 'metric' => 'lessons', 'target' => 10, 'unit' => 'lessons',
            'blurb' => 'Complete 10 lessons.',
        ],
        'lessons_50' => [
            'name' => 'Halfway Hero', 'icon' => 'bi-journals', 'tier' => 'silver',
            'group' => 'Progress', 'metric' => 'lessons', 'target' => 50, 'unit' => 'lessons',
            'blurb' => 'Complete 50 lessons.',
        ],
        'lessons_100' => [
            'name' => 'Century', 'icon' => 'bi-mortarboard-fill', 'tier' => 'gold',
            'group' => 'Progress', 'metric' => 'lessons', 'target' => 100, 'unit' => 'lessons',
            'blurb' => 'Complete 100 lessons.',
        ],
        'course_1' => [
            'name' => 'Course Complete', 'icon' => 'bi-award-fill', 'tier' => 'silver',
            'group' => 'Progress', 'metric' => 'courses', 'target' => 1, 'unit' => 'course',
            'blurb' => 'Finish a whole course.',
        ],
        'course_3' => [
            'name' => 'Collector', 'icon' => 'bi-trophy-fill', 'tier' => 'gold',
            'group' => 'Progress', 'metric' => 'courses', 'target' => 3, 'unit' => 'courses',
            'blurb' => 'Finish three courses.',
        ],

        // ------------------------------------------------------------ the labs
        'first_lab' => [
            'name' => 'Hands On', 'icon' => 'bi-pc-display', 'tier' => 'bronze',
            'group' => 'Labs', 'metric' => 'labs', 'target' => 1, 'unit' => 'lab',
            'blurb' => 'Start your first live lab.',
        ],
        'labs_10' => [
            'name' => 'Lab Regular', 'icon' => 'bi-terminal-fill', 'tier' => 'silver',
            'group' => 'Labs', 'metric' => 'labs', 'target' => 10, 'unit' => 'labs',
            'blurb' => 'Start 10 lab sessions.',
        ],
        'labs_25' => [
            'name' => 'Lab Rat', 'icon' => 'bi-cpu-fill', 'tier' => 'gold',
            'group' => 'Labs', 'metric' => 'labs', 'target' => 25, 'unit' => 'labs',
            'blurb' => 'Start 25 lab sessions.',
        ],
        'lab_days_10' => [
            'name' => 'Keeps Turning Up', 'icon' => 'bi-calendar-check-fill', 'tier' => 'silver',
            'group' => 'Labs', 'metric' => 'lab_days', 'target' => 10, 'unit' => 'days with a lab',
            'blurb' => 'Work in a lab on 10 different days.',
        ],

        // ------------------------------------------------------ the assessments
        'first_assessment' => [
            'name' => 'Graded', 'icon' => 'bi-clipboard-check', 'tier' => 'bronze',
            'group' => 'Assessments', 'metric' => 'graded', 'target' => 1, 'unit' => 'assessment',
            'blurb' => 'Get your first assessment graded.',
        ],
        'perfect_score' => [
            'name' => 'Flawless', 'icon' => 'bi-star-fill', 'tier' => 'gold',
            'group' => 'Assessments', 'metric' => 'perfect', 'target' => 1, 'unit' => 'perfect scores',
            'blurb' => 'Score 100 percent on an assessment.',
        ],
        'honor_roll' => [
            'name' => 'Honor Roll', 'icon' => 'bi-patch-check-fill', 'tier' => 'gold',
            'group' => 'Assessments', 'metric' => 'high_scores', 'target' => 5, 'unit' => 'scores of 90 or better',
            'blurb' => 'Score 90 percent or better on five assessments.',
        ],
        'assessments_10' => [
            'name' => 'Well Tested', 'icon' => 'bi-ui-checks', 'tier' => 'silver',
            'group' => 'Assessments', 'metric' => 'graded', 'target' => 10, 'unit' => 'assessments',
            'blurb' => 'Have 10 assessments graded.',
        ],

        // ---------------------------------------------------------- the habit
        'streak_7' => [
            'name' => 'Week Streak', 'icon' => 'bi-fire', 'tier' => 'silver',
            'group' => 'Consistency', 'metric' => 'streak', 'target' => 7, 'unit' => 'days in a row',
            'blurb' => 'Sign in seven days in a row.',
        ],
        'streak_30' => [
            'name' => 'Month Streak', 'icon' => 'bi-lightning-charge-fill', 'tier' => 'gold',
            'group' => 'Consistency', 'metric' => 'streak', 'target' => 30, 'unit' => 'days in a row',
            'blurb' => 'Sign in thirty days in a row.',
        ],
        'hours_10' => [
            'name' => 'Ten Hours In', 'icon' => 'bi-hourglass-split', 'tier' => 'bronze',
            'group' => 'Consistency', 'metric' => 'hours', 'target' => 10, 'unit' => 'hours',
            'blurb' => 'Spend 10 hours signed in.',
        ],
        'hours_50' => [
            'name' => 'Committed', 'icon' => 'bi-hourglass-bottom', 'tier' => 'gold',
            'group' => 'Consistency', 'metric' => 'hours', 'target' => 50, 'unit' => 'hours',
            'blurb' => 'Spend 50 hours signed in.',
        ],
        'night_owl' => [
            'name' => 'Night Owl', 'icon' => 'bi-moon-stars-fill', 'tier' => 'bronze',
            'group' => 'Consistency', 'metric' => 'night_sessions', 'target' => 3, 'unit' => 'late sessions',
            'blurb' => 'Study after midnight three times. We are not judging.',
        ],

        // ------------------------------------------------------------- study
        'first_flashcard' => [
            'name' => 'Note Taker', 'icon' => 'bi-bookmark-star-fill', 'tier' => 'bronze',
            'group' => 'Study', 'metric' => 'flashcards', 'target' => 1, 'unit' => 'flashcard',
            'blurb' => 'Save your first glossary term as a flashcard.',
        ],
        'flashcards_25' => [
            'name' => 'Word Nerd', 'icon' => 'bi-card-list', 'tier' => 'silver',
            'group' => 'Study', 'metric' => 'flashcards', 'target' => 25, 'unit' => 'flashcards',
            'blurb' => 'Keep 25 flashcards.',
        ],
        'flashcard_notes_10' => [
            'name' => 'In Your Own Words', 'icon' => 'bi-pencil-square', 'tier' => 'gold',
            'group' => 'Study', 'metric' => 'flashcard_notes', 'target' => 10, 'unit' => 'cards with notes',
            'blurb' => 'Write your own note on 10 flashcards.',
        ],
    ];

    /** How a tier looks. */
    public const TIERS = [
        'bronze' => ['label' => 'Bronze', 'color' => '#a1663a'],
        'silver' => ['label' => 'Silver', 'color' => '#7d8896'],
        'gold'   => ['label' => 'Gold',   'color' => '#c9a227'],
    ];

    /**
     * Award newly earned badges. Throttled per session unless $force is set.
     *
     * @return array<int, array> newly awarded badges, catalog entry plus key
     */
    public static function evaluate(int $userId, bool $force = false): array
    {
        if ($userId <= 0) {
            return [];
        }
        if (!$force) {
            $last = (int) ($_SESSION['badges_checked_at'] ?? 0);
            if ($last > 0 && (time() - $last) < self::THROTTLE) {
                return [];
            }
            $_SESSION['badges_checked_at'] = time();
        }

        $metrics = self::metrics($userId);
        $earned  = self::earnedKeys($userId);
        $new     = [];

        foreach (self::CATALOG as $key => $badge) {
            if (isset($earned[$key])) {
                continue;
            }
            $value = (int) ($metrics[$badge['metric']] ?? 0);
            if ($value < (int) $badge['target']) {
                continue;
            }
            $detail = $value . ' ' . self::unitFor((string) $badge['unit'], $value);
            Database::run(
                'INSERT IGNORE INTO user_badges (user_id, badge_key, detail) VALUES (?, ?, ?)',
                [$userId, $key, mb_substr($detail, 0, 120)]
            );
            $new[] = ['key' => $key, 'detail' => $detail] + $badge;
        }
        return $new;
    }

    /**
     * Every catalog badge with this learner's progress: earned first, then closest.
     *
     * @return array<int, array>
     */
    public static function forUser(int $userId): array
    {
        $metrics = self::metrics($userId);
        $earned  = self::earnedRows($userId);

        $out = [];
        foreach (self::CATALOG as $key => $badge) {
            $target = max(1, (int) $badge['target']);
            $value  = (int) ($metrics[$badge['metric']] ?? 0);
            $row    = $earned[$key] ?? null;
            $out[] = $badge + [
                'key'        => $key,
                'earned'     => $row !== null,
                'awarded_at' => $row['awarded_at'] ?? null,
                'detail'     => (string) ($row['detail'] ?? ''),
                'value'      => min($value, $target),
                'percent'    => (int) round(min(1.0, $value / $target) * 100),
            ];
        }

        usort($out, static function (array $a, array $b): int {
            return ($b['earned'] <=> $a['earned'])
                ?: ($b['percent'] <=> $a['percent'])
                ?: strcmp($a['name'], $b['name']);
        });
        return $out;
    }

    /**
     * Earned badges, newest first.
     *
     * @return array<int, array>
     */
    public static function recentFor(int $userId, int $limit = 6): array
    {
        $rows = Database::run(
            'SELECT badge_key, detail, awarded_at FROM user_badges
             WHERE user_id = ? ORDER BY awarded_at DESC, id DESC LIMIT ' . max(1, $limit),
            [$userId]
        )->fetchAll();

        $out = [];
        foreach ($rows as $row) {
            $key = (string) $row['badge_key'];
            if (isset(self::CATALOG[$key])) {
                $out[] = self::CATALOG[$key] + [
                    'key'        => $key,
                    'detail'     => (string) $row['detail'],
                    'awarded_at' => (string) $row['awarded_at'],
                    'earned'     => true,
                ];
            }
        }
        return $out;
    }

    public static function countFor(int $userId): int
    {
        return (int) Database::run(
            'SELECT COUNT(*) FROM user_badges WHERE user_id = ?',
            [$userId]
        )->fetchColumn();
    }

    /**
     * Badge counts for several learners at once, for a class ranking.
     *
     * @param int[] $userIds
     * @return array<int, int>
     */
    public static function countsFor(array $userIds): array
    {
        $ids = array_values(array_filter(array_map('intval', $userIds)));
        if ($ids === []) {
            return [];
        }
        $in   = implode(',', $ids);
        $rows = Database::run(
            "SELECT user_id, COUNT(*) AS badges FROM user_badges
             WHERE user_id IN ({$in}) GROUP BY user_id"
        )->fetchAll();

        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row['user_id']] = (int) $row['badges'];
        }
        return $out;
    }

    public static function total(): int
    {
        return count(self::CATALOG);
    }

    /** Pluralize a single-word unit; phrases are left as written. */
    private static function unitFor(string $unit, int $value): string
    {
        if ($value === 1 || str_contains($unit, ' ') || str_ends_with($unit, 's')) {
            return $unit;
        }
        return $unit . 's';
    }

    // -------------------------------------------------------------- metrics

    /**
     * Every figure the catalog measures, over the learner's whole history.
     *
     * @return array<string, int>
     */
    public static function metrics(int $userId): array
    {
        $lessons = (int) Database::run(
            "SELECT COUNT(DISTINCT lesson_id) FROM lesson_progress
             WHERE user_id = ? AND status = 'completed'",
            [$userId]
        )->fetchColumn();

        $courses = (int) Database::run(
            'SELECT COUNT(*) FROM course_completions WHERE user_id = ?',
            [$userId]
        )->fetchColumn();

        // Best graded attempt per assessment.
        $scores = Database::run(
            "SELECT MAX(score / max_score) AS best
             FROM assessment_submissions
             WHERE user_id = ? AND status = 'graded' AND max_score > 0
             GROUP BY lesson_id",
            [$userId]
        )->fetchAll(\PDO::FETCH_COLUMN);

        $graded  = count($scores);
        $perfect = 0;
        $high    = 0;
        foreach ($scores as $best) {
            $pct = (float) $best;
            if ($pct >= 1.0) {
                $perfect++;
            }
            if ($pct >= 0.9) {
                $high++;
            }
        }

        $labs = (int) Database::run(
            "SELECT COUNT(*) FROM audit_log
             WHERE user_id = ? AND action IN ('guac_lab_launch', 'rhel_practice_start', 'rhel_exam_start')",
            [$userId]
        )->fetchColumn();

        $labDays = (int) Database::run(
            "SELECT COUNT(DISTINCT DATE(created_at)) FROM audit_log
             WHERE user_id = ? AND action IN ('guac_lab_launch', 'rhel_practice_start', 'rhel_exam_start')",
            [$userId]
        )->fetchColumn();

        // Active time only, capped at 12 hours per session, as in the
        // engagement report and the leaderboard.
        $seconds = (int) Database::run(
            'SELECT COALESCE(SUM(LEAST(active_seconds, 43200)), 0)
             FROM login_sessions WHERE user_id = ?',
            [$userId]
        )->fetchColumn();

        // Sessions started between midnight and 5 AM, display timezone.
        $night = (int) Database::run(
            'SELECT COUNT(*) FROM login_sessions
             WHERE user_id = ? AND HOUR(CONVERT_TZ(started_at, \'+00:00\', ?)) < 5',
            [$userId, self::displayOffset()]
        )->fetchColumn();

        $flashcards = (int) Database::run(
            'SELECT COUNT(*) FROM user_flashcards WHERE user_id = ?',
            [$userId]
        )->fetchColumn();

        $flashcardNotes = (int) Database::run(
            "SELECT COUNT(*) FROM user_flashcards WHERE user_id = ? AND TRIM(notes) <> ''",
            [$userId]
        )->fetchColumn();

        return [
            'lessons'         => $lessons,
            'courses'         => $courses,
            'graded'          => $graded,
            'perfect'         => $perfect,
            'high_scores'     => $high,
            'labs'            => $labs,
            'lab_days'        => $labDays,
            'hours'           => (int) floor($seconds / 3600),
            'streak'          => self::longestStreak($userId),
            'night_sessions'  => $night,
            'flashcards'      => $flashcards,
            'flashcard_notes' => $flashcardNotes,
        ];
    }

    /** Consecutive sign-in days, counted back from today or yesterday. */
    public static function currentStreak(int $userId): int
    {
        $days = self::signInDays($userId);
        if ($days === []) {
            return 0;
        }
        $today     = new \DateTimeImmutable('today');
        $yesterday = $today->modify('-1 day')->format('Y-m-d');
        $cursor    = in_array($today->format('Y-m-d'), $days, true)
            ? $today
            : (in_array($yesterday, $days, true) ? $today->modify('-1 day') : null);
        if ($cursor === null) {
            return 0;
        }

        $set    = array_flip($days);
        $streak = 0;
        while (isset($set[$cursor->format('Y-m-d')])) {
            $streak++;
            $cursor = $cursor->modify('-1 day');
        }
        return $streak;
    }

    private static function longestStreak(int $userId): int
    {
        $days = self::signInDays($userId);
        if ($days === []) {
            return 0;
        }
        $best = 1;
        $run  = 1;
        for ($i = 1, $n = count($days); $i < $n; $i++) {
            $prev = new \DateTimeImmutable($days[$i - 1]);
            $curr = new \DateTimeImmutable($days[$i]);
            $run  = $prev->modify('+1 day')->format('Y-m-d') === $curr->format('Y-m-d') ? $run + 1 : 1;
            $best = max($best, $run);
        }
        return $best;
    }

    /**
     * Distinct sign-in days in the display timezone, oldest first.
     *
     * @return array<int, string> Y-m-d
     */
    private static function signInDays(int $userId): array
    {
        static $cache = [];
        if (isset($cache[$userId])) {
            return $cache[$userId];
        }
        $rows = Database::run(
            'SELECT DISTINCT DATE(CONVERT_TZ(started_at, \'+00:00\', ?)) AS day
             FROM login_sessions WHERE user_id = ? ORDER BY day',
            [self::displayOffset(), $userId]
        )->fetchAll(\PDO::FETCH_COLUMN);

        return $cache[$userId] = array_values(array_filter(array_map('strval', $rows)));
    }

    /**
     * Display timezone as a fixed offset such as "-04:00". CONVERT_TZ gets an
     * offset because MariaDB's named zone tables are often not loaded.
     */
    private static function displayOffset(): string
    {
        $tz  = new \DateTimeZone(date_default_timezone_get());
        $now = new \DateTimeImmutable('now', $tz);
        return $now->format('P');
    }

    /**
     * @return array<string, true>
     */
    private static function earnedKeys(int $userId): array
    {
        $rows = Database::run(
            'SELECT badge_key FROM user_badges WHERE user_id = ?',
            [$userId]
        )->fetchAll(\PDO::FETCH_COLUMN);

        $out = [];
        foreach ($rows as $key) {
            $out[(string) $key] = true;
        }
        return $out;
    }

    /**
     * @return array<string, array>
     */
    private static function earnedRows(int $userId): array
    {
        $rows = Database::run(
            'SELECT badge_key, detail, awarded_at FROM user_badges WHERE user_id = ?',
            [$userId]
        )->fetchAll();

        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row['badge_key']] = $row;
        }
        return $out;
    }
}
