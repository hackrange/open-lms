<?php
/**
 * The signed-in person's unread counts for the sidebar bubbles, as JSON.
 *
 * Author: Tim Rice
 *
 * Polled by assets/js/nav-unread.js. The user comes from the session only.
 * A passive request (LMS_PASSIVE_REQUEST): it must not reset the idle timeout,
 * or an open tab would keep its session alive forever.
 */

declare(strict_types=1);

define('LMS_PASSIVE_REQUEST', true);

require_once __DIR__ . '/includes/init.php';

use Lms\Auth;
use Lms\NavUnreadService;

header('Content-Type: application/json');
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'GET' && $_SERVER['REQUEST_METHOD'] !== 'HEAD') {
    http_response_code(405);
    exit;
}

$user = Auth::currentUser();
// Free the session lock so this poll never holds up a page load.
session_write_close();

if (!$user) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'Signed out.']);
    exit;
}

echo json_encode([
    'ok'     => true,
    'counts' => NavUnreadService::counts(NavUnreadService::state($user)),
]);
