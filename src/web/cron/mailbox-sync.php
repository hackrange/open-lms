<?php
/**
 * Create student mailboxes on the school mail domain and keep their passwords
 * equal to the LMS password. Run four times a minute by cron as www-data.
 * Does nothing until an administrator enables it.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

ob_start();
require __DIR__ . '/../includes/init.php';
ob_end_clean();

$r = \Lms\MailboxService::sync();
// The sidebar's Email bubble; independent of the sync's outcome.
\Lms\MailboxService::refreshUnread();
if ($r['assigned'] > 0 || $r['pushed'] > 0 || $r['failed'] > 0 || $r['error'] !== null) {
    printf("%s mailbox-sync assigned=%d pushed=%d failed=%d%s\n", gmdate('Y-m-d\TH:i:s\Z'),
        $r['assigned'], $r['pushed'], $r['failed'], $r['error'] !== null ? ' error=' . $r['error'] : '');
}
