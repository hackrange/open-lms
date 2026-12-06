<?php
/**
 * Refresh the Office 365 unread counts behind the sidebar's Email and
 * Discussion bubbles. Run every two minutes by cron as www-data.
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

// The Microsoft gates compare against the visited host; cron has none, so
// use the canonical one.
$canonicalHost = parse_url(\Lms\NotificationService::baseUrl(), PHP_URL_HOST);
if (!is_string($canonicalHost) || $canonicalHost === '') {
    exit(0);
}
$_SERVER['HTTP_HOST'] = $canonicalHost;

$r = \Lms\MsUnreadService::refreshPass();
if ($r['failed'] > 0) {
    printf("%s ms-unread users=%d failed=%d\n", gmdate('Y-m-d\TH:i:s\Z'), $r['users'], $r['failed']);
}
