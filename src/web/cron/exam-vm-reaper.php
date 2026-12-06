<?php
/**
 * Stop and reset the Proxmox VMs of closed exam and practice attempts, then
 * free them. Run every minute by cron as www-data, under its own lock because
 * it waits on the brokers. Does nothing until switched on (Live Labs >
 * Proxmox servers).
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

try {
    $vms = \Lms\RhelExamService::reap();
    if ($vms['closed'] > 0 || $vms['reset'] > 0 || $vms['failed'] > 0) {
        fwrite(STDOUT, '[' . date('Y-m-d H:i:s') . "] exam VMs: closed={$vms['closed']} reset={$vms['reset']} failed={$vms['failed']}\n");
    }
} catch (\Throwable $e) {
    fwrite(STDOUT, '[' . date('Y-m-d H:i:s') . '] exam VMs: reap skipped: ' . get_class($e) . "\n");
}
