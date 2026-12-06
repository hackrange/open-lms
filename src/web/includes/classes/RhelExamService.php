<?php
/**
 * RHEL/RHCSA performance-exam orchestration: gives each learner a pooled
 * Proxmox VM for an attempt and drives it through the pve-broker.
 *
 * Every broker call is gated on the caller owning an active
 * exam_vm_assignments row; the VMID comes from that row, never the request.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

namespace Lms;

final class RhelExamService
{
    /** Console login shown to the learner. Keep in sync with the baseline provisioning. */
    public const CONSOLE_USER = 'student';

    /** Console password of the pooled VMs, as the administrator entered it. No built-in default. */
    public static function consolePass(): string
    {
        return trim((string) Settings::get('vm_console_password', ''));
    }

    /** What to show a learner when nothing has been entered. */
    public const CONSOLE_PASS_UNSET = '(ask your instructor)';

    /** Default pool label (the Rocky RHCSA VMs) when a caller does not specify one. */
    public const DEFAULT_POOL = 'rocky-rhcsa';

    /** exam id configured on the lesson (content JSON key). */
    public static function examId(array $content): string
    {
        return trim((string) ($content['exam_id'] ?? ''));
    }

    /** Student-safe exam definition from the broker (no grading checks). */
    public static function examDef(string $examId): ?array
    {
        if ($examId === '') {
            return null;
        }
        return PveBrokerClient::exam($examId);
    }

    public static function byId(int $aid): ?array
    {
        $r = Database::run('SELECT * FROM exam_vm_assignments WHERE id = ?', [$aid])->fetch();
        return $r ?: null;
    }

    /** The Proxmox server an attempt's VM lives on (null if the server is gone). */
    private static function nodeFor(array $a): ?array
    {
        $nid = (int) ($a['pve_node_id'] ?? 0);
        return $nid > 0 ? PveNodeService::getNode($nid) : PveNodeService::primary();
    }

    /** Seconds after the deadline in which the page's own final grade is still accepted. */
    public const GRADE_GRACE_SECONDS = 120;

    /** A final run that failed may be tried again until this long after the deadline. */
    public const GRADE_RETRY_SECONDS = 600;

    /** A grade run older than this is taken as dead. Longer than the broker's 600 second limit. */
    private const GRADE_STALE_MINUTES = 11;

    /** A start that never finished is closed after this long. Far above the 60 second start limit. */
    private const PENDING_STALE_MINUTES = 15;

    /** Wait before the reaper asks a broker again after a failed reset. */
    private const REAP_RETRY_MINUTES = 10;

    /** Time limit when the exam file gives none. */
    public const DEFAULT_LIMIT_MINUTES = 180;

    /** Minutes an attempt gets. The broker sends 0 when the exam file gives no limit. */
    public static function limitMinutes(?array $def): int
    {
        $limit = (int) ($def['time_limit_minutes'] ?? 0);
        return $limit > 0 ? min($limit, 1440) : self::DEFAULT_LIMIT_MINUTES;
    }

    private const SQL_GRADE_IN_FLIGHT =
        '(grade_running = 1 AND grade_started_at IS NOT NULL
          AND grade_started_at > (UTC_TIMESTAMP() - INTERVAL ' . self::GRADE_STALE_MINUTES . ' MINUTE))';

    // A failed run leaves its end time in grade_started_at; after the deadline that opens the retry window.
    private const SQL_RETRY_OPEN =
        '(grade_running = 0 AND grade_started_at IS NOT NULL AND grade_started_at >= deadline_at
          AND UTC_TIMESTAMP() <= deadline_at + INTERVAL ' . self::GRADE_RETRY_SECONDS . ' SECOND)';

    // Past the deadline, past the final-grade grace (exams only), no grade run going and no retry open.
    private const SQL_EXPIRED =
        "(state = 'active' AND deadline_at IS NOT NULL
          AND deadline_at < (UTC_TIMESTAMP() - INTERVAL IF(mode = 'exam', " . self::GRADE_GRACE_SECONDS . ', 0) SECOND)
          AND NOT ' . self::SQL_GRADE_IN_FLIGHT . ' AND NOT ' . self::SQL_RETRY_OPEN . ')';

    // The result of an attempt is its last grade; passed stays NULL until the attempt closes.
    private const SQL_FINAL_PASSED =
        "IF(graded_at IS NOT NULL AND JSON_VALID(scorecard_json),
            JSON_EXTRACT(scorecard_json, '$.passed') IN ('true', '1'), NULL)";

    // A pool VM whose holder is closed or gone. An attempt being ended is left to that request for two minutes.
    private const SQL_HOLDER_CLOSED =
        "(a.id IS NULL OR a.state = 'expired'
          OR (a.state = 'ended' AND a.updated_at < (UTC_TIMESTAMP() - INTERVAL 2 MINUTE)))";

    private const SQL_PENDING_STALE =
        "(state = 'pending' AND created_at < (UTC_TIMESTAMP() - INTERVAL " . self::PENDING_STALE_MINUTES . ' MINUTE))';

    /** Whether the scheduled reaper stops and resets the VMs of closed attempts. Off unless switched on. */
    public static function reaperEnabled(): bool
    {
        return Settings::get('exam_vm_reaper', '0') === '1';
    }

    /**
     * Close attempts past their deadline and starts that never finished.
     * Database only: each VM stays held by its closed attempt. Returns the ids
     * this call closed.
     *
     * @return int[]
     */
    private static function closeExpired(): array
    {
        $cond = self::SQL_EXPIRED . ' OR ' . self::SQL_PENDING_STALE;
        $rows = Database::run(
            "SELECT id, user_id, vmid FROM exam_vm_assignments WHERE {$cond} ORDER BY id LIMIT 200"
        )->fetchAll();
        $closed = [];
        foreach ($rows as $r) {
            $aid = (int) $r['id'];
            // Conditions repeated: only one closer wins, and a grade that just began keeps the attempt.
            $won = Database::run(
                "UPDATE exam_vm_assignments
                    SET state = 'expired', grade_running = 0, passed = " . self::SQL_FINAL_PASSED . "
                  WHERE id = ? AND ({$cond})",
                [$aid]
            )->rowCount() === 1;
            if (!$won) {
                continue;
            }
            self::afterExpire($aid, (int) $r['user_id'], (int) ($r['vmid'] ?? 0));
            $closed[] = $aid;
        }
        return $closed;
    }

    /** For the one caller that moved the attempt to expired. */
    private static function afterExpire(int $aid, int $uid, int $vmid): void
    {
        if (self::reaperEnabled()) {
            // No hold time: the reaper may reset this VM at once.
            Database::run('UPDATE exam_vm_pool SET held_at = NULL WHERE assignment_id = ?', [$aid]);
        }
        AuditLog::record('rhel_exam_expire', null, 'exam_vm_assignment', $aid, "user={$uid} vmid={$vmid}");
        self::afterClose($aid);
    }

    /** For the one caller that closed the attempt: a final result that passed completes the lesson. */
    private static function afterClose(int $aid): void
    {
        $a = self::byId($aid);
        if ($a !== null && (string) $a['mode'] === 'exam' && (int) ($a['passed'] ?? 0) === 1) {
            self::recordPass((int) $a['user_id'], (int) $a['lesson_id']);
        }
    }

    /** With the reaper off: close expired attempts and free their VMs in the database only. Returns the count. */
    public static function reapExpired(): int
    {
        $closed = count(self::closeExpired());
        self::releaseStranded();
        return $closed;
    }

    /** Free, in the database only, every VM whose holder is closed or gone. Never one with an open holder. */
    private static function releaseStranded(): void
    {
        $where = 'p.assignment_id IS NOT NULL AND ' . self::SQL_HOLDER_CLOSED;
        $rows  = Database::run(
            "SELECT p.pve_node_id, p.vmid, p.assignment_id
               FROM exam_vm_pool p LEFT JOIN exam_vm_assignments a ON a.id = p.assignment_id
              WHERE {$where}"
        )->fetchAll();
        foreach ($rows as $r) {
            try {
                // Conditions repeated on the one row: a VM handed on meanwhile is left alone.
                Database::run(
                    "UPDATE exam_vm_pool p LEFT JOIN exam_vm_assignments a ON a.id = p.assignment_id
                        SET p.assignment_id = NULL, p.held_at = NULL
                      WHERE p.pve_node_id = ? AND p.vmid = ? AND p.assignment_id = ? AND {$where}",
                    [(int) $r['pve_node_id'], (int) $r['vmid'], (int) $r['assignment_id']]
                );
            } catch (\PDOException $e) {
                // A lock conflict with another cleaner: the next sweep frees it.
                if ((string) $e->getCode() !== '40001') {
                    throw $e;
                }
            }
        }
    }

    /** True when a broker's answer to /reset says the VM is stopped at its baseline. */
    private static function resetOk(?array $res): bool
    {
        return is_array($res) && empty($res['error']) && !empty($res['stopped']);
    }

    /**
     * Scheduled reaper: close expired attempts, then stop and reset the VM of
     * each closed attempt (or of one that no longer exists) and free it. A VM
     * whose reset fails stays held, so it is never handed out dirty, and is
     * tried again later. Does nothing unless switched on.
     *
     * @return array{closed: int, reset: int, failed: int}
     */
    public static function reap(int $maxResets = 3, int $budgetSeconds = 40): array
    {
        $out = ['closed' => 0, 'reset' => 0, 'failed' => 0];
        if (!self::reaperEnabled()) {
            return $out;
        }
        $began = time();
        $out['closed'] = count(self::closeExpired());

        $closedHold = self::SQL_HOLDER_CLOSED;
        $due = '(p.held_at IS NULL OR p.held_at < (UTC_TIMESTAMP() - INTERVAL ' . self::REAP_RETRY_MINUTES . ' MINUTE))';
        $held = Database::run(
            "SELECT p.pve_node_id, p.vmid, p.assignment_id, a.user_id
               FROM exam_vm_pool p
               LEFT JOIN exam_vm_assignments a ON a.id = p.assignment_id
               JOIN pve_nodes n ON n.id = p.pve_node_id AND n.enabled = 1
              WHERE p.assignment_id IS NOT NULL AND {$closedHold} AND {$due}
              ORDER BY p.held_at, p.pve_node_id, p.vmid
              LIMIT " . max(1, min(20, $maxResets))
        )->fetchAll();

        foreach ($held as $h) {
            if (time() - $began >= $budgetSeconds) {
                break;
            }
            $nid  = (int) $h['pve_node_id'];
            $vmid = (int) $h['vmid'];
            $aid  = (int) $h['assignment_id'];
            // The claim: this VM is still held by this closed or missing attempt, and no other run is on it.
            $mine = Database::run(
                "UPDATE exam_vm_pool p SET p.held_at = UTC_TIMESTAMP()
                  WHERE p.pve_node_id = ? AND p.vmid = ? AND p.assignment_id = ? AND {$due}
                    AND (NOT EXISTS (SELECT 1 FROM exam_vm_assignments a WHERE a.id = p.assignment_id)
                         OR EXISTS (SELECT 1 FROM exam_vm_assignments a
                                     WHERE a.id = p.assignment_id AND {$closedHold}
                                       AND (a.vmid IS NULL OR a.vmid = p.vmid)))",
                [$nid, $vmid, $aid]
            )->rowCount() === 1;
            if (!$mine) {
                continue;
            }
            $node = PveNodeService::getNode($nid);
            $ok   = $node !== null && (int) $node['enabled'] === 1
                 && self::resetOk(PveBrokerClient::reset($node, $vmid, 45));
            $detail = "vmid={$vmid} node={$nid} "
                    . ($h['user_id'] === null ? 'attempt gone' : 'user=' . (int) $h['user_id']);
            if ($ok) {
                Database::run(
                    'UPDATE exam_vm_pool SET assignment_id = NULL, held_at = NULL
                      WHERE pve_node_id = ? AND vmid = ? AND assignment_id = ?',
                    [$nid, $vmid, $aid]
                );
                AuditLog::record('rhel_exam_vm_reset', null, 'exam_vm_assignment', $aid, $detail);
                $out['reset']++;
                continue;
            }
            // Give the whole server a rest, so a broker that is down costs one call per interval.
            Database::run(
                "UPDATE exam_vm_pool p LEFT JOIN exam_vm_assignments a ON a.id = p.assignment_id
                    SET p.held_at = UTC_TIMESTAMP()
                  WHERE p.pve_node_id = ? AND p.assignment_id IS NOT NULL
                    AND (a.id IS NULL OR a.state IN ('expired', 'ended'))",
                [$nid]
            );
            AuditLog::record('rhel_exam_vm_reset_failed', null, 'exam_vm_assignment', $aid,
                $detail . ' kept out of the pool; retry in ' . self::REAP_RETRY_MINUTES . ' min');
            $out['failed']++;
        }
        return $out;
    }

    /** The learner's in-progress attempt for this lesson (pending/active), or null. */
    public static function currentAssignment(int $uid, int $lessonId): ?array
    {
        $r = Database::run(
            "SELECT * FROM exam_vm_assignments
              WHERE user_id = ? AND lesson_id = ? AND state IN ('pending','active')
              ORDER BY id DESC LIMIT 1",
            [$uid, $lessonId]
        )->fetch();
        return $r ?: null;
    }

    /** The learner's most recent finished attempt (for showing the last result). */
    public static function lastFinished(int $uid, int $lessonId): ?array
    {
        $r = Database::run(
            "SELECT * FROM exam_vm_assignments
              WHERE user_id = ? AND lesson_id = ? AND graded_at IS NOT NULL
              ORDER BY graded_at DESC LIMIT 1",
            [$uid, $lessonId]
        )->fetch();
        return $r ?: null;
    }

    /** Seconds remaining until the deadline (>=0), or null if not timed/active. */
    public static function secondsLeft(array $assignment): ?int
    {
        if (empty($assignment['deadline_at'])) {
            return null;
        }
        $r = Database::run(
            'SELECT GREATEST(0, TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), ?)) AS s',
            [$assignment['deadline_at']]
        )->fetch();
        return $r ? (int) $r['s'] : null;
    }

    /** True once the attempt's time is over. */
    public static function timeUp(array $assignment): bool
    {
        return self::secondsLeft($assignment) === 0;
    }

    /** Close attempts that have run out, the way the current mode does it. Database only. Returns the count. */
    public static function sweep(): int
    {
        if (self::reaperEnabled()) {
            // The reaper resets and frees the VMs; here only the attempts are closed.
            return count(self::closeExpired());
        }
        return self::reapExpired();
    }

    /**
     * Claim one free VM of this label on an enabled server for the attempt.
     *
     * @return array{vmid: int, pve_node_id: int}|null
     */
    private static function claimVm(int $aid, string $label): ?array
    {
        Database::run(
            'UPDATE exam_vm_pool SET assignment_id = ?, held_at = UTC_TIMESTAMP()
              WHERE assignment_id IS NULL AND label = ?
                AND pve_node_id IN (SELECT id FROM pve_nodes WHERE enabled = 1)
              ORDER BY vmid LIMIT 1',
            [$aid, $label]
        );
        $claim = Database::run('SELECT vmid, pve_node_id FROM exam_vm_pool WHERE assignment_id = ?', [$aid])->fetch();
        return $claim === false ? null : ['vmid' => (int) $claim['vmid'], 'pve_node_id' => (int) $claim['pve_node_id']];
    }

    /**
     * Claim a VM for a new attempt, roll it back to its baseline, start it and
     * open the attempt. Null when no VM is free; false when it could not start.
     *
     * @return array{vmid: int, pve_node_id: int}|false|null
     */
    private static function allocate(int $aid, string $label, int $limitMinutes): array|false|null
    {
        $claim = self::claimVm($aid, $label);
        if ($claim === null) {
            Database::run("UPDATE exam_vm_assignments SET state = 'ended' WHERE id = ? AND state = 'pending'", [$aid]);
            return null;
        }
        $vmid = $claim['vmid'];
        $nid  = $claim['pve_node_id'];

        // /start always rolls the VM back first, so no earlier work is handed on.
        $res = PveBrokerClient::start(PveNodeService::getNode($nid), $vmid);
        if (!is_array($res) || !empty($res['error']) || empty($res['ready'])) {
            self::release($aid);
            Database::run("UPDATE exam_vm_assignments SET state = 'ended' WHERE id = ? AND state = 'pending'", [$aid]);
            return false;
        }
        $opened = Database::run(
            "UPDATE exam_vm_assignments
                SET vmid = ?, pve_node_id = ?, state = 'active', started_at = UTC_TIMESTAMP(),
                    deadline_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? MINUTE)
              WHERE id = ? AND state = 'pending'",
            [$vmid, $nid, $limitMinutes, $aid]
        )->rowCount() === 1;
        // Closed meanwhile: whoever closed it owns the VM now.
        return $opened ? $claim : false;
    }

    /**
     * Start (or resume) an attempt.  Returns
     * ['ok'=>bool, 'assignment'=>row, 'resumed'=>bool] or ['ok'=>false,'error'=>msg].
     */
    public static function start(int $uid, int $lessonId, string $examId, string $label = self::DEFAULT_POOL): array
    {
        self::sweep();
        $existing = self::currentAssignment($uid, $lessonId);
        if ($existing !== null) {
            return ['ok' => true, 'assignment' => $existing, 'resumed' => true];
        }
        $def = self::examDef($examId);
        if ($def === null) {
            return ['ok' => false, 'error' => 'The exam is not available right now.'];
        }
        $limit = self::limitMinutes($def);

        Database::run(
            "INSERT INTO exam_vm_assignments (user_id, lesson_id, exam_id, mode, state)
             VALUES (?, ?, ?, 'exam', 'pending')",
            [$uid, $lessonId, $examId]
        );
        $aid = (int) Database::pdo()->lastInsertId();

        $claim = self::allocate($aid, $label, $limit);
        if ($claim === null) {
            return ['ok' => false, 'error' => 'All exam stations are in use right now. Please try again shortly.'];
        }
        if ($claim === false) {
            return ['ok' => false, 'error' => 'The exam VM could not be started. Please try again.'];
        }
        AuditLog::record('rhel_exam_start', $uid, 'exam_vm_assignment', $aid, "vmid={$claim['vmid']} exam={$examId}");
        return ['ok' => true, 'assignment' => self::byId($aid), 'resumed' => false];
    }

    /**
     * Start (or resume) an ungraded practice VM session, allocated the same
     * way as an exam. Returns the same shape as start().
     */
    public static function startPractice(int $uid, int $lessonId, int $ttlMinutes, string $label = self::DEFAULT_POOL): array
    {
        self::sweep();
        $existing = self::currentAssignment($uid, $lessonId);
        if ($existing !== null) {
            return ['ok' => true, 'assignment' => $existing, 'resumed' => true];
        }
        $limit = max(5, min(240, $ttlMinutes));

        Database::run(
            "INSERT INTO exam_vm_assignments (user_id, lesson_id, exam_id, mode, state)
             VALUES (?, ?, '', 'practice', 'pending')",
            [$uid, $lessonId]
        );
        $aid = (int) Database::pdo()->lastInsertId();

        $claim = self::allocate($aid, $label, $limit);
        if ($claim === null) {
            return ['ok' => false, 'error' => 'All practice stations are in use right now. Please try again shortly.'];
        }
        if ($claim === false) {
            return ['ok' => false, 'error' => 'The practice VM could not be started. Please try again.'];
        }
        AuditLog::record('rhel_practice_start', $uid, 'exam_vm_assignment', $aid, "vmid={$claim['vmid']} lesson={$lessonId}");
        return ['ok' => true, 'assignment' => self::byId($aid), 'resumed' => false];
    }

    /** Open a console for the learner's active attempt (authorized by ownership). None once time is up. */
    public static function console(int $uid, int $lessonId): ?array
    {
        $a = self::currentAssignment($uid, $lessonId);
        if ($a === null || $a['state'] !== 'active' || empty($a['vmid']) || self::timeUp($a)) {
            return null;
        }
        return PveConsole::open(self::nodeFor($a), (int) $a['vmid'], $uid);
    }

    /**
     * Console fields for the workspace script, or null when no console can be opened.
     *
     * @return array{ticket: string, port: string, vncticket: string}|null
     */
    public static function consoleTicket(int $uid, int $lessonId): ?array
    {
        $c = self::console($uid, $lessonId);
        return $c === null ? null : [
            'ticket'    => (string) $c['ticket'],
            'port'      => (string) $c['port'],
            'vncticket' => (string) $c['vncticket'],
        ];
    }

    /** True if a grade run is in progress for this attempt (and not stale). */
    private static function gradeInFlight(array $a): bool
    {
        if ((int) ($a['grade_running'] ?? 0) !== 1) {
            return false;
        }
        $r = Database::run(
            'SELECT ' . self::SQL_GRADE_IN_FLIGHT . ' AS f FROM exam_vm_assignments WHERE id = ?',
            [(int) $a['id']]
        )->fetch();
        return $r && (int) $r['f'] === 1;
    }

    /**
     * Reboot-and-grade the active attempt; stores and returns the scorecard.
     * Synchronous (~3 min), so callers should ignore_user_abort.
     *
     * Until the deadline a learner may grade as often as they like, and the
     * last grade is the result. After it, one final run is accepted inside the
     * grace; a final run that failed may be repeated inside the retry window.
     * A grade stored after the deadline closes the attempt.
     */
    public static function grade(int $uid, int $lessonId): array
    {
        $a = self::currentAssignment($uid, $lessonId);
        if ($a === null || $a['state'] !== 'active' || empty($a['vmid']) || (string) ($a['mode'] ?? 'exam') !== 'exam') {
            return ['ok' => false, 'error' => 'You do not have an active exam to grade.'];
        }
        $aid = (int) $a['id'];
        $claimed = Database::run(
            "UPDATE exam_vm_assignments
                SET grade_running = 1, grade_started_at = UTC_TIMESTAMP()
              WHERE id = ? AND user_id = ? AND state = 'active'
                AND NOT " . self::SQL_GRADE_IN_FLIGHT . '
                AND (deadline_at IS NULL OR UTC_TIMESTAMP() <= deadline_at
                     OR ((graded_at IS NULL OR graded_at < deadline_at)
                         AND (UTC_TIMESTAMP() <= deadline_at + INTERVAL ' . self::GRADE_GRACE_SECONDS . ' SECOND
                              OR ' . self::SQL_RETRY_OPEN . ')))',
            [$aid, $uid]
        )->rowCount() === 1;
        if (!$claimed) {
            $now = self::byId($aid) ?? $a;
            if (self::gradeInFlight($now)) {
                return ['ok' => false, 'grading' => true,
                        'error' => 'Grading is already running. It reboots the VM and takes a few minutes.'];
            }
            if ((string) $now['state'] === 'active' && self::timeUp($now)) {
                return ['ok' => false, 'expired' => true,
                        'error' => 'The exam time is over, so nothing more can be graded. Your last recorded result stands.'];
            }
            return ['ok' => false, 'error' => 'You do not have an active exam to grade.'];
        }
        $card = PveBrokerClient::grade(self::nodeFor($a), (int) $a['vmid'], (string) $a['exam_id']);
        if (!is_array($card) || !isset($card['percent'])) {
            Database::run(
                'UPDATE exam_vm_assignments SET grade_running = 0, grade_started_at = UTC_TIMESTAMP()
                  WHERE id = ? AND grade_running = 1',
                [$aid]
            );
            return ['ok' => false, 'error' => 'Grading could not complete. Please try again in a moment.'];
        }
        $percent = max(0, min(100, (int) $card['percent']));
        $passed  = !empty($card['passed']);
        $card['passed'] = $passed;
        $json    = json_encode($card);
        // An attempt ended while the grader ran has had its VM reset: that run does not count.
        // Stored after the deadline it is the final result and closes the attempt; the
        // third try covers the deadline passing between the first two.
        $stored = false;
        $final  = false;
        foreach ([true, false, true] as $final) {
            $stored = Database::run(
                "UPDATE exam_vm_assignments
                    SET graded_at = UTC_TIMESTAMP(), score_percent = ?, scorecard_json = ?, grade_running = 0,
                        passed = ?, state = ?
                  WHERE id = ? AND state = 'active'
                    AND " . ($final ? '' : 'NOT ') . '(deadline_at IS NOT NULL AND UTC_TIMESTAMP() >= deadline_at)',
                [$percent, $json, $final ? ($passed ? 1 : 0) : null, $final ? 'expired' : 'active', $aid]
            )->rowCount() === 1;
            if ($stored) {
                break;
            }
        }
        if (!$stored) {
            return ['ok' => false, 'error' => 'This attempt was ended before grading finished.'];
        }
        AuditLog::record('rhel_exam_grade', $uid, 'exam_vm_assignment', $aid,
            'score=' . $percent . '% passed=' . ($passed ? '1' : '0') . ($final ? ' final' : ''));
        if ($final) {
            self::afterExpire($aid, $uid, (int) $a['vmid']);
            if (!self::reaperEnabled()) {
                self::releaseStranded();
            }
        }
        return ['ok' => true, 'scorecard' => $card];
    }

    /** A pass at the close of an attempt completes the lesson and may complete the course. */
    private static function recordPass(int $uid, int $lessonId): void
    {
        try {
            $lesson = LessonService::getById($lessonId);
            if ($lesson === null) {
                return;
            }
            LessonService::markProgress($uid, $lesson, 'completed');
            $course = CourseService::getById((int) $lesson['course_id']);
            if ($course !== null) {
                CertificateService::recordIfComplete($uid, $course);
            }
        } catch (\Throwable $e) {
            error_log('RhelExamService: recording the pass failed: ' . get_class($e));
        }
    }

    /**
     * The learner's best finished exam attempt on a lesson (a pass first, then
     * the higher score); null when none is graded. An open attempt has no result yet.
     */
    public static function bestResult(int $uid, int $lessonId): ?array
    {
        $r = Database::run(
            "SELECT score_percent, passed, graded_at, scorecard_json
               FROM exam_vm_assignments a
              WHERE a.user_id = ? AND a.lesson_id = ? AND a.mode = 'exam' AND a.graded_at IS NOT NULL
                AND a.state IN ('ended', 'expired')
              ORDER BY a.passed DESC, a.score_percent DESC, a.id DESC LIMIT 1",
            [$uid, $lessonId]
        )->fetch();
        return $r ?: null;
    }

    /** Started exam attempts by this learner on this lesson. */
    public static function attemptCount(int $uid, int $lessonId): int
    {
        return (int) Database::run(
            "SELECT COUNT(*) FROM exam_vm_assignments
              WHERE user_id = ? AND lesson_id = ? AND mode = 'exam' AND started_at IS NOT NULL",
            [$uid, $lessonId]
        )->fetchColumn();
    }

    /**
     * Every exam attempt on one lesson, newest first, for staff. The caller
     * must already be allowed to manage the lesson's course.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function resultsForLesson(int $lessonId, int $limit = 500): array
    {
        return Database::run(
            "SELECT a.id, a.user_id, u.username, u.full_name, a.state, a.started_at, a.deadline_at,
                    a.graded_at, a.score_percent, a.passed,
                    (a.state = 'active' AND a.deadline_at IS NOT NULL AND a.deadline_at < UTC_TIMESTAMP()) AS time_up
               FROM exam_vm_assignments a
               JOIN users u ON u.id = a.user_id
              WHERE a.lesson_id = ? AND a.mode = 'exam' AND a.started_at IS NOT NULL
              ORDER BY a.id DESC
              LIMIT " . max(1, min(2000, $limit)),
            [$lessonId]
        )->fetchAll();
    }

    /** Lightweight status for polling: state, time left, grading flag, last scorecard. */
    public static function status(int $uid, int $lessonId): array
    {
        $a = self::currentAssignment($uid, $lessonId);
        if ($a === null) {
            return ['ok' => true, 'active' => false];
        }
        $card = null;
        if (!empty($a['scorecard_json'])) {
            $decoded = json_decode((string) $a['scorecard_json'], true);
            if (is_array($decoded)) {
                $card = $decoded;
            }
        }
        $timeUp = self::timeUp($a);
        return [
            'ok'          => true,
            // Not active once time is up: there is no console to wait for.
            'active'      => $a['state'] === 'active' && !$timeUp,
            'expired'     => $timeUp,
            'grading'     => self::gradeInFlight($a),
            'secondsLeft' => self::secondsLeft($a),
            'scorecard'   => $card,
        ];
    }

    /** End the attempt: reset the VM, release it to the pool, mark ended. */
    public static function end(int $uid, int $lessonId): array
    {
        $a = self::currentAssignment($uid, $lessonId);
        if ($a === null) {
            return ['ok' => true];
        }
        $aid = (int) $a['id'];
        // One closer only; the VM of an attempt closed elsewhere may already be someone else's.
        $mine = Database::run(
            "UPDATE exam_vm_assignments
                SET state = 'ended', grade_running = 0, passed = " . self::SQL_FINAL_PASSED . "
              WHERE id = ? AND user_id = ? AND state IN ('pending', 'active')",
            [$aid, $uid]
        )->rowCount() === 1;
        if (!$mine) {
            return ['ok' => true];
        }
        self::afterClose($aid);
        $clean = true;
        if (!empty($a['vmid'])) {
            $clean = self::resetOk(PveBrokerClient::reset(self::nodeFor($a), (int) $a['vmid']));
        }
        if ($clean || !self::reaperEnabled()) {
            self::release($aid);
        } else {
            // Left held for the reaper, which resets it before anyone else gets it.
            Database::run('UPDATE exam_vm_pool SET held_at = UTC_TIMESTAMP() WHERE assignment_id = ?', [$aid]);
        }
        AuditLog::record('rhel_exam_end', $uid, 'exam_vm_assignment', $aid, $clean ? null : 'vm reset failed');
        return ['ok' => true];
    }

    private static function release(int $aid): void
    {
        Database::run('UPDATE exam_vm_pool SET assignment_id = NULL, held_at = NULL WHERE assignment_id = ?', [$aid]);
    }
}
