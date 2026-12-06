<?php
/**
 * Tabletop exercise (TTX) runtime.
 *
 * A run is one scenario played by one cohort. The ttx_runs row holds the
 * pacing state (current question, phase); student browsers poll it.
 * Answers are recorded per team, not per learner.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

namespace Lms;

final class TtxService
{
    /** Tiers in display order. */
    public const TIERS = ['best', 'decent', 'poor', 'harmful'];

    // -- catalog -----------------------------------------------------------

    /**
     * Published scenarios an instructor may pick from.
     *
     * @param array{difficulty?:string,max_week?:int,format?:string} $filter
     */
    public static function catalog(array $filter = []): array
    {
        $sql    = 'SELECT * FROM ttx_scenarios WHERE status = ?';
        $params = ['published'];

        if (!empty($filter['difficulty'])) {
            $sql .= ' AND difficulty = ?';
            $params[] = $filter['difficulty'];
        }
        // min_week is the knowledge floor a cohort must have reached.
        if (!empty($filter['max_week'])) {
            $sql .= ' AND min_week <= ?';
            $params[] = (int) $filter['max_week'];
        }
        if (!empty($filter['format'])) {
            $sql .= ' AND format = ?';
            $params[] = $filter['format'];
        }

        $sql .= ' ORDER BY min_week, difficulty, title';

        return Database::run($sql, $params)->fetchAll();
    }

    public static function scenario(int $id): ?array
    {
        $row = Database::run('SELECT * FROM ttx_scenarios WHERE id = ? LIMIT 1', [$id])->fetch();
        return $row ?: null;
    }

    public static function scenarioBySlug(string $slug): ?array
    {
        $row = Database::run('SELECT * FROM ttx_scenarios WHERE slug = ? LIMIT 1', [$slug])->fetch();
        return $row ?: null;
    }

    /** Every question of a scenario in play order, with its inject and options. */
    public static function questions(int $scenarioId): array
    {
        $rows = Database::run(
            'SELECT q.*, i.position AS inject_position, i.title AS inject_title,
                    i.body_html AS inject_body, i.hint_ladder
               FROM ttx_questions q
               JOIN ttx_injects i ON i.id = q.inject_id
              WHERE i.scenario_id = ?
              ORDER BY i.position, q.position',
            [$scenarioId]
        )->fetchAll();

        if ($rows === []) {
            return [];
        }

        $ids = array_map(static fn ($r) => (int) $r['id'], $rows);
        $in  = implode(',', array_fill(0, count($ids), '?'));

        $options = Database::run(
            'SELECT * FROM ttx_options WHERE question_id IN (' . $in . ') ORDER BY question_id, position',
            $ids
        )->fetchAll();

        $byQuestion = [];
        foreach ($options as $o) {
            $byQuestion[(int) $o['question_id']][] = $o;
        }

        foreach ($rows as &$r) {
            $r['options'] = $byQuestion[(int) $r['id']] ?? [];
        }

        return $rows;
    }

    // -- run lifecycle -----------------------------------------------------

    /** The run a cohort is currently playing, if any. */
    public static function liveRunForGroup(int $groupId): ?array
    {
        $row = Database::run(
            'SELECT * FROM ttx_runs WHERE group_id = ? AND status = ? ORDER BY id DESC LIMIT 1',
            [$groupId, 'live']
        )->fetch();

        return $row ?: null;
    }

    public static function run(int $runId): ?array
    {
        $row = Database::run('SELECT * FROM ttx_runs WHERE id = ? LIMIT 1', [$runId])->fetch();
        return $row ?: null;
    }

    /**
     * Start a scenario with a cohort, opening the first question. Closes any
     * earlier live run: only one per group may be live.
     */
    public static function startRun(int $scenarioId, int $groupId, int $instructorId, ?int $lessonId = null): int
    {
        Database::run(
            'UPDATE ttx_runs SET status = ?, ended_at = NOW() WHERE group_id = ? AND status = ?',
            ['closed', $groupId, 'live']
        );

        $first = self::questions($scenarioId)[0] ?? null;

        Database::run(
            'INSERT INTO ttx_runs
                (scenario_id, group_id, lesson_id, instructor_id, status,
                 current_question_id, phase, started_at)
             VALUES (?,?,?,?,?,?,?,NOW())',
            [
                $scenarioId,
                $groupId,
                $lessonId,
                $instructorId,
                'live',
                $first ? (int) $first['id'] : null,
                'answering',
            ]
        );

        return (int) Database::pdo()->lastInsertId();
    }

    /** Lock the current question and show the answers. Separate from advance() on purpose. */
    public static function reveal(int $runId): void
    {
        Database::run('UPDATE ttx_runs SET phase = ? WHERE id = ?', ['revealed', $runId]);
    }

    /** Move to the next question, or close the run when there is none. */
    public static function advance(int $runId): void
    {
        $run = self::run($runId);
        if ($run === null) {
            return;
        }

        $questions = self::questions((int) $run['scenario_id']);
        $ids       = array_map(static fn ($q) => (int) $q['id'], $questions);
        $current   = (int) ($run['current_question_id'] ?? 0);
        $at        = array_search($current, $ids, true);

        $next = ($at === false) ? ($ids[0] ?? null) : ($ids[$at + 1] ?? null);

        if ($next === null) {
            Database::run(
                'UPDATE ttx_runs SET status = ?, phase = ?, ended_at = NOW(), review_open = 1 WHERE id = ?',
                ['closed', 'revealed', $runId]
            );
            return;
        }

        Database::run(
            'UPDATE ttx_runs SET current_question_id = ?, phase = ? WHERE id = ?',
            [$next, 'answering', $runId]
        );
    }

    /** Step back one question. */
    public static function back(int $runId): void
    {
        $run = self::run($runId);
        if ($run === null) {
            return;
        }

        $ids = array_map(static fn ($q) => (int) $q['id'], self::questions((int) $run['scenario_id']));
        $at  = array_search((int) ($run['current_question_id'] ?? 0), $ids, true);

        if ($at === false || $at === 0) {
            return;
        }

        Database::run(
            'UPDATE ttx_runs SET current_question_id = ?, phase = ? WHERE id = ?',
            [$ids[$at - 1], 'revealed', $runId]
        );
    }

    public static function close(int $runId): void
    {
        Database::run(
            'UPDATE ttx_runs SET status = ?, ended_at = NOW(), review_open = 1 WHERE id = ?',
            ['closed', $runId]
        );
    }

    // -- teams and answers -------------------------------------------------

    /** @return array<int,array> teams of a run, keyed by id */
    public static function teams(int $runId): array
    {
        $rows = Database::run(
            'SELECT * FROM ttx_run_teams WHERE run_id = ? ORDER BY label',
            [$runId]
        )->fetchAll();

        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r['id']] = $r;
        }

        return $out;
    }

    /** Find or create the learner's team; labels match case-insensitively. */
    public static function joinTeam(int $runId, string $label, int $userId): ?int
    {
        $label = trim(preg_replace('/\s+/', ' ', $label) ?? '');
        if ($label === '' || mb_strlen($label) > 80) {
            return null;
        }

        $existing = Database::run(
            'SELECT id FROM ttx_run_teams WHERE run_id = ? AND LOWER(label) = LOWER(?) LIMIT 1',
            [$runId, $label]
        )->fetch();

        if ($existing) {
            return (int) $existing['id'];
        }

        Database::run(
            'INSERT INTO ttx_run_teams (run_id, label, scribe_id) VALUES (?,?,?)',
            [$runId, $label, $userId]
        );

        return (int) Database::pdo()->lastInsertId();
    }

    /** Record a team's answer. Ignored once the question has been revealed. */
    public static function answer(int $runId, int $teamId, int $questionId, array $optionIds, ?string $text): bool
    {
        $run = self::run($runId);
        if ($run === null || $run['status'] !== 'live') {
            return false;
        }
        if ((int) $run['current_question_id'] !== $questionId || $run['phase'] !== 'answering') {
            return false;
        }
        if (!self::questionBelongsToRun($questionId, (int) $run['scenario_id'])) {
            return false;
        }

        $valid = self::validOptionIds($questionId);
        $clean = array_values(array_intersect(array_map('intval', $optionIds), $valid));

        Database::run(
            'INSERT INTO ttx_answers (run_id, team_id, question_id, selected_option_ids, answer_text)
             VALUES (?,?,?,?,?)
             ON DUPLICATE KEY UPDATE selected_option_ids = VALUES(selected_option_ids),
                                     answer_text        = VALUES(answer_text)',
            [
                $runId,
                $teamId,
                $questionId,
                $clean === [] ? null : implode(',', $clean),
                ($text === null || trim($text) === '') ? null : mb_substr(trim($text), 0, 2000),
            ]
        );

        return true;
    }

    /** Guard against a crafted question id from another scenario. */
    public static function questionBelongsToRun(int $questionId, int $scenarioId): bool
    {
        $row = Database::run(
            'SELECT 1 FROM ttx_questions q JOIN ttx_injects i ON i.id = q.inject_id
              WHERE q.id = ? AND i.scenario_id = ? LIMIT 1',
            [$questionId, $scenarioId]
        )->fetch();

        return (bool) $row;
    }

    /** @return int[] */
    public static function validOptionIds(int $questionId): array
    {
        return array_map(
            'intval',
            Database::run('SELECT id FROM ttx_options WHERE question_id = ?', [$questionId])
                ->fetchAll(\PDO::FETCH_COLUMN)
        );
    }

    public static function teamAnswer(int $runId, int $teamId, int $questionId): ?array
    {
        $row = Database::run(
            'SELECT * FROM ttx_answers WHERE run_id = ? AND team_id = ? AND question_id = ? LIMIT 1',
            [$runId, $teamId, $questionId]
        )->fetch();

        return $row ?: null;
    }

    // -- the tally ---------------------------------------------------------

    /** How the room answered one question: a count and the team names per option. */
    public static function tally(int $runId, int $questionId): array
    {
        $teams   = self::teams($runId);
        $answers = Database::run(
            'SELECT * FROM ttx_answers WHERE run_id = ? AND question_id = ?',
            [$runId, $questionId]
        )->fetchAll();

        $options = Database::run(
            'SELECT * FROM ttx_options WHERE question_id = ? ORDER BY position',
            [$questionId]
        )->fetchAll();

        $counts = [];
        $texts  = [];
        foreach ($options as $o) {
            $counts[(int) $o['id']] = ['option' => $o, 'count' => 0, 'teams' => []];
        }

        foreach ($answers as $a) {
            $label = $teams[(int) $a['team_id']]['label'] ?? 'Unknown';

            if (($a['answer_text'] ?? null) !== null) {
                $texts[] = ['team' => $label, 'text' => (string) $a['answer_text']];
            }
            if (($a['selected_option_ids'] ?? null) === null) {
                continue;
            }
            foreach (explode(',', (string) $a['selected_option_ids']) as $oid) {
                $oid = (int) $oid;
                if (isset($counts[$oid])) {
                    $counts[$oid]['count']++;
                    $counts[$oid]['teams'][] = $label;
                }
            }
        }

        return [
            'options'   => array_values($counts),
            'texts'     => $texts,
            'answered'  => count($answers),
            'teamCount' => count($teams),
        ];
    }

    /** Each team's answers across the run, counted by tier. */
    public static function tierProfile(int $runId): array
    {
        $rows = Database::run(
            'SELECT a.team_id, t.label, o.tier
               FROM ttx_answers a
               JOIN ttx_run_teams t ON t.id = a.team_id
               JOIN ttx_options o   ON FIND_IN_SET(o.id, a.selected_option_ids)
              WHERE a.run_id = ?',
            [$runId]
        )->fetchAll();

        $out = [];
        foreach ($rows as $r) {
            $label = (string) $r['label'];
            if (!isset($out[$label])) {
                $out[$label] = array_fill_keys(self::TIERS, 0);
            }
            $out[$label][(string) $r['tier']]++;
        }

        ksort($out);

        return $out;
    }

    // -- access ------------------------------------------------------------

    /**
     * May this user drive a run for this group? Admins: any cohort.
     * Instructors: only cohorts they are assigned to.
     */
    public static function canControl(int $userId, int $groupId): bool
    {
        if (Acl::hasPermission($userId, 'user.manage')) {
            return true;
        }
        if (!Acl::hasPermission($userId, 'group.instruct')) {
            return false;
        }

        return (bool) Database::run(
            'SELECT 1 FROM student_group_instructors WHERE group_id = ? AND user_id = ? LIMIT 1',
            [$groupId, $userId]
        )->fetch();
    }

    /** Is a tabletop live for any cohort this learner is in? Runs on every page, keep it cheap. */
    public static function hasLiveRun(int $userId): bool
    {
        return (bool) Database::run(
            'SELECT 1
               FROM ttx_runs r
               JOIN student_group_members m ON m.group_id = r.group_id
              WHERE m.user_id = ? AND r.status = ?
              LIMIT 1',
            [$userId, 'live']
        )->fetch();
    }

    public static function groupIdsForUser(int $userId): array
    {
        return array_map(
            'intval',
            Database::run(
                'SELECT group_id FROM student_group_members WHERE user_id = ?',
                [$userId]
            )->fetchAll(\PDO::FETCH_COLUMN)
        );
    }
}
