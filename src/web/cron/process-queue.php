<?php
/**
 * Scheduled maintenance worker, run every minute by cron as www-data:
 * delivers queued mail, finalizes expired timed exam attempts, closes exam and
 * practice VM attempts whose time ran out, removes expired tokens and abandoned
 * signups, and once a day queues reminders for learners with unfinished courses.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// Buffer the bootstrap so no request-time headers or session output escape.
ob_start();
require __DIR__ . '/../includes/init.php';
ob_end_clean();

use Lms\Database;
use Lms\MailQueue;
use Lms\Settings;
use Lms\LessonService;
use Lms\NotificationService;

function cron_log(string $msg): void
{
    fwrite(STDOUT, '[' . date('Y-m-d H:i:s') . '] ' . $msg . "\n");
}

// 1. Deliver queued email.
$result = MailQueue::process(25);
if ($result['sent'] > 0 || $result['retrying'] > 0 || $result['failed'] > 0) {
    cron_log("mail: sent={$result['sent']} retrying={$result['retrying']} failed={$result['failed']}");
}
MailQueue::prune(30);

$freed = Lms\MailAttachmentService::pruneOrphans();
if ($freed > 0) {
    cron_log("mail: removed {$freed} orphaned attachment file(s)");
}

// 1b. Flashcards of learners who left a course by a route other than drop.
$orphans = Lms\FlashcardService::purgeOrphans();
if ($orphans > 0) {
    cron_log("flashcards: removed {$orphans} card(s) for learners no longer in the course");
}

// 1c. Timed exams whose learner never came back: grade what was autosaved.
try {
    $closed = Lms\AssessmentService::finalizeExpired();
    if ($closed > 0) {
        cron_log("exams: finalized {$closed} expired attempt(s)");
    }
} catch (\Throwable $e) {
    cron_log('exams: finalize skipped: ' . get_class($e));
}

// 1d. Exam and practice VM attempts whose time ran out: close them. Database
// only; the VM resets are in exam-vm-reaper.php, which may wait on a broker.
try {
    $closed = Lms\RhelExamService::sweep();
    if ($closed > 0) {
        cron_log("exam VMs: closed={$closed}");
    }
} catch (\Throwable $e) {
    cron_log('exam VMs: close skipped: ' . get_class($e));
}

// 2. Expire old tokens (used, or past expiry for more than a day).
$deleted = Database::run(
    'DELETE FROM user_tokens WHERE used_at IS NOT NULL OR expires_at < (NOW() - INTERVAL 1 DAY)'
)->rowCount();
if ($deleted > 0) {
    cron_log("tokens: removed {$deleted}");
}

// 2b. Abandoned signups hold an email address its real owner may need.
// Only unconfirmed, never-signed-in signup accounts with no enrollment or
// group are removed (signup_purge_days, 0 turns this off).
$purgeDays = (int) Settings::get('signup_purge_days', '1');
if ($purgeDays > 0) {
    try {
        $purged = Database::run(
            'DELETE u FROM users u
              WHERE u.email_verified = 0 AND u.auth_source = "local" AND u.last_login_at IS NULL
                AND u.created_at < (NOW() - INTERVAL ? DAY)
                AND EXISTS (SELECT 1 FROM audit_log a
                             WHERE a.action = "signup" AND a.entity_type = "user" AND a.entity_id = u.id)
                AND NOT EXISTS (SELECT 1 FROM enrollments e WHERE e.user_id = u.id)
                AND NOT EXISTS (SELECT 1 FROM student_group_members m WHERE m.user_id = u.id)
                AND NOT EXISTS (SELECT 1 FROM user_acl_groups g JOIN acl_groups ag ON ag.id = g.group_id
                                 WHERE g.user_id = u.id AND ag.name <> "student")',
            [$purgeDays]
        )->rowCount();
        if ($purged > 0) {
            cron_log("signups: removed {$purged} unconfirmed account(s) older than {$purgeDays} day(s)");
        }
    } catch (\Throwable $e) {
        cron_log('signups: purge skipped: ' . get_class($e));
    }
}

// 3. Daily learner reminders (opt-in).
if (Settings::get('reminders_enabled', '0') === '1' && NotificationService::enabled()) {
    $hour    = (int) Settings::get('reminder_hour', '13');
    $today   = date('Y-m-d');
    $lastRun = (string) Settings::get('reminder_last_run', '');

    if ((int) date('G') === $hour && $lastRun !== $today) {
        $inactiveDays = max(1, (int) Settings::get('reminder_inactive_days', '3'));

        $candidates = Database::run(
            "SELECT u.id AS user_id, u.username, u.full_name, u.email, e.course_id
             FROM enrollments e
             JOIN courses c ON c.id = e.course_id AND c.status = 'published'
             JOIN users u  ON u.id = e.user_id AND u.is_active = 1 AND u.email <> ''
             WHERE e.status = 'active'
               AND e.enrolled_at < (NOW() - INTERVAL ? DAY)
               AND (u.last_login_at IS NULL OR u.last_login_at < (NOW() - INTERVAL ? DAY))
               AND NOT EXISTS (
                   SELECT 1 FROM course_completions cc
                   WHERE cc.user_id = e.user_id AND cc.course_id = e.course_id
               )
             LIMIT 500",
            [$inactiveDays, $inactiveDays]
        )->fetchAll();

        $queued = 0;
        foreach ($candidates as $row) {
            $progress = LessonService::courseProgress((int) $row['user_id'], (int) $row['course_id']);
            if ($progress['total'] === 0 || $progress['percent'] >= 100) {
                continue; // nothing to nudge about
            }
            $course = \Lms\CourseService::getById((int) $row['course_id']);
            if ($course === null) {
                continue;
            }
            NotificationService::courseReminder(
                $row,
                $course,
                $progress['percent'],
                'reminder:' . (int) $row['user_id'] . ':' . (int) $row['course_id'] . ':' . $today
            );
            $queued++;
        }
        Settings::set('reminder_last_run', $today);
        cron_log("reminders: queued {$queued}");
    }
}
