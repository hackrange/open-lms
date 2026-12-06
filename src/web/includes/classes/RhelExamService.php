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

    /** Free VMs from attempts past their deadline and mark them expired. DB-only; returns the count freed. */
    public static function reapExpired(): int
    {
        $rows = Database::run(
            "SELECT id FROM exam_vm_assignments
              WHERE state IN ('pending','active') AND deadline_at IS NOT NULL AND deadline_at < NOW()"
        )->fetchAll();
        foreach ($rows as $r) {
            self::release((int) $r['id']);
            Database::run("UPDATE exam_vm_assignments SET state = 'expired' WHERE id = ?", [(int) $r['id']]);
        }
        return count($rows);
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
            'SELECT GREATEST(0, TIMESTAMPDIFF(SECOND, NOW(), ?)) AS s',
            [$assignment['deadline_at']]
        )->fetch();
        return $r ? (int) $r['s'] : null;
    }

    /**
     * Start (or resume) an attempt.  Returns
     * ['ok'=>bool, 'assignment'=>row, 'resumed'=>bool] or ['ok'=>false,'error'=>msg].
     */
    public static function start(int $uid, int $lessonId, string $examId, string $label = self::DEFAULT_POOL): array
    {
        self::reapExpired();
        $existing = self::currentAssignment($uid, $lessonId);
        if ($existing !== null) {
            return ['ok' => true, 'assignment' => $existing, 'resumed' => true];
        }
        $def = self::examDef($examId);
        if ($def === null) {
            return ['ok' => false, 'error' => 'The exam is not available right now.'];
        }
        $limit = max(1, (int) ($def['time_limit_minutes'] ?? 180));

        // Create the attempt, then atomically claim a free pool VM for it.
        Database::run(
            "INSERT INTO exam_vm_assignments (user_id, lesson_id, exam_id, mode, state)
             VALUES (?, ?, ?, 'exam', 'pending')",
            [$uid, $lessonId, $examId]
        );
        $aid = (int) Database::pdo()->lastInsertId();

        Database::run(
            'UPDATE exam_vm_pool SET assignment_id = ?, held_at = NOW()
              WHERE assignment_id IS NULL AND label = ? ORDER BY vmid LIMIT 1',
            [$aid, $label]
        );
        $claim = Database::run('SELECT vmid, pve_node_id FROM exam_vm_pool WHERE assignment_id = ?', [$aid])->fetch();
        if ($claim === false) {
            Database::run("UPDATE exam_vm_assignments SET state = 'ended' WHERE id = ?", [$aid]);
            return ['ok' => false, 'error' => 'All exam stations are in use right now. Please try again shortly.'];
        }
        $vmid = (int) $claim['vmid'];
        $nid  = (int) $claim['pve_node_id'];
        $node = PveNodeService::getNode($nid);

        $res = PveBrokerClient::start($node, $vmid);
        if (!is_array($res) || !empty($res['error']) || empty($res['ready'])) {
            self::release($aid);
            Database::run("UPDATE exam_vm_assignments SET state = 'ended' WHERE id = ?", [$aid]);
            return ['ok' => false, 'error' => 'The exam VM could not be started. Please try again.'];
        }

        Database::run(
            "UPDATE exam_vm_assignments
                SET vmid = ?, pve_node_id = ?, state = 'active', started_at = NOW(),
                    deadline_at = DATE_ADD(NOW(), INTERVAL ? MINUTE)
              WHERE id = ?",
            [$vmid, $nid, $limit, $aid]
        );
        AuditLog::record('rhel_exam_start', $uid, 'exam_vm_assignment', $aid, "vmid={$vmid} exam={$examId}");
        return ['ok' => true, 'assignment' => self::byId($aid), 'resumed' => false];
    }

    /**
     * Start (or resume) an ungraded practice VM session, allocated the same
     * way as an exam. Returns the same shape as start().
     */
    public static function startPractice(int $uid, int $lessonId, int $ttlMinutes, string $label = self::DEFAULT_POOL): array
    {
        self::reapExpired();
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

        Database::run(
            'UPDATE exam_vm_pool SET assignment_id = ?, held_at = NOW()
              WHERE assignment_id IS NULL AND label = ? ORDER BY vmid LIMIT 1',
            [$aid, $label]
        );
        $claim = Database::run('SELECT vmid, pve_node_id FROM exam_vm_pool WHERE assignment_id = ?', [$aid])->fetch();
        if ($claim === false) {
            Database::run("UPDATE exam_vm_assignments SET state = 'ended' WHERE id = ?", [$aid]);
            return ['ok' => false, 'error' => 'All practice stations are in use right now. Please try again shortly.'];
        }
        $vmid = (int) $claim['vmid'];
        $nid  = (int) $claim['pve_node_id'];
        $node = PveNodeService::getNode($nid);

        $res = PveBrokerClient::start($node, $vmid);
        if (!is_array($res) || !empty($res['error']) || empty($res['ready'])) {
            self::release($aid);
            Database::run("UPDATE exam_vm_assignments SET state = 'ended' WHERE id = ?", [$aid]);
            return ['ok' => false, 'error' => 'The practice VM could not be started. Please try again.'];
        }

        Database::run(
            "UPDATE exam_vm_assignments
                SET vmid = ?, pve_node_id = ?, state = 'active', started_at = NOW(),
                    deadline_at = DATE_ADD(NOW(), INTERVAL ? MINUTE)
              WHERE id = ?",
            [$vmid, $nid, $limit, $aid]
        );
        AuditLog::record('rhel_practice_start', $uid, 'exam_vm_assignment', $aid, "vmid={$vmid} lesson={$lessonId}");
        return ['ok' => true, 'assignment' => self::byId($aid), 'resumed' => false];
    }

    /** Open a console for the learner's active attempt (authorized by ownership). */
    public static function console(int $uid, int $lessonId): ?array
    {
        $a = self::currentAssignment($uid, $lessonId);
        if ($a === null || $a['state'] !== 'active' || empty($a['vmid'])) {
            return null;
        }
        return PveConsole::open(self::nodeFor($a), (int) $a['vmid'], $uid);
    }

    /** True if a grade run is in progress for this attempt (and not stale). */
    private static function gradeInFlight(array $a): bool
    {
        if ((int) ($a['grade_running'] ?? 0) !== 1) {
            return false;
        }
        $r = Database::run(
            'SELECT (grade_started_at IS NOT NULL
                     AND grade_started_at > DATE_SUB(NOW(), INTERVAL 8 MINUTE)) AS f
               FROM exam_vm_assignments WHERE id = ?',
            [(int) $a['id']]
        )->fetch();
        return $r && (int) $r['f'] === 1;
    }

    /**
     * Reboot-and-grade the active attempt; stores and returns the scorecard.
     * Synchronous (~3 min), so callers should ignore_user_abort.
     */
    public static function grade(int $uid, int $lessonId): array
    {
        $a = self::currentAssignment($uid, $lessonId);
        if ($a === null || $a['state'] !== 'active' || empty($a['vmid'])) {
            return ['ok' => false, 'error' => 'You do not have an active exam to grade.'];
        }
        if (self::gradeInFlight($a)) {
            return ['ok' => false, 'grading' => true,
                    'error' => 'Grading is already running. It reboots the VM and takes a few minutes.'];
        }
        Database::run(
            'UPDATE exam_vm_assignments SET grade_running = 1, grade_started_at = NOW() WHERE id = ?',
            [(int) $a['id']]
        );
        $card = PveBrokerClient::grade(self::nodeFor($a), (int) $a['vmid'], (string) $a['exam_id']);
        if (!is_array($card) || !isset($card['percent'])) {
            Database::run('UPDATE exam_vm_assignments SET grade_running = 0 WHERE id = ?', [(int) $a['id']]);
            return ['ok' => false, 'error' => 'Grading could not complete. Please try again in a moment.'];
        }
        Database::run(
            'UPDATE exam_vm_assignments
                SET graded_at = NOW(), score_percent = ?, passed = ?, scorecard_json = ?, grade_running = 0
              WHERE id = ?',
            [(int) $card['percent'], !empty($card['passed']) ? 1 : 0, json_encode($card), (int) $a['id']]
        );
        AuditLog::record('rhel_exam_grade', $uid, 'exam_vm_assignment', (int) $a['id'],
            'score=' . (int) $card['percent'] . '% passed=' . (!empty($card['passed']) ? '1' : '0'));
        return ['ok' => true, 'scorecard' => $card];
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
        return [
            'ok'          => true,
            'active'      => $a['state'] === 'active',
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
        if (!empty($a['vmid'])) {
            PveBrokerClient::reset(self::nodeFor($a), (int) $a['vmid']);
        }
        self::release((int) $a['id']);
        Database::run("UPDATE exam_vm_assignments SET state = 'ended' WHERE id = ?", [(int) $a['id']]);
        AuditLog::record('rhel_exam_end', $uid, 'exam_vm_assignment', (int) $a['id']);
        return ['ok' => true];
    }

    private static function release(int $aid): void
    {
        Database::run('UPDATE exam_vm_pool SET assignment_id = NULL, held_at = NULL WHERE assignment_id = ?', [$aid]);
    }
}
