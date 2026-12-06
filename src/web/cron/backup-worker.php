<?php
/**
 * Run the backups and restores queued on the Backup page. Started by cron as
 * www-data, under a lock so only one worker runs at a time.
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

\Lms\BackupJob::work();
