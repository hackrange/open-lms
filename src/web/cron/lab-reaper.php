<?php
/**
 * Reap expired disposable lab containers. Run every minute by cron as
 * www-data. Idempotent.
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

\Lms\GuacamoleService::pruneTickets();

// Backstop: stop containers that no ticket points at any more.
\Lms\GuacamoleService::sweepOrphanedLabs();
