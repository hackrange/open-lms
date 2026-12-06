<?php
/**
 * Register or drop this browser's push subscription.
 *
 * Author: Tim Rice
 *
 * Called by assets/js/push.js; action=unsubscribe drops the subscription.
 * The endpoint is stored as given; WebPush refuses to POST to one that does
 * not resolve to a public https host.
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/init.php';

use Lms\Acl;
use Lms\PushService;
use Lms\Security;

$user = Acl::requireAuth();
$uid  = (int) $user['id'];

// A device registered during view-as would keep getting that person's notifications.
if (\Lms\Impersonation::isActive()) {
    http_response_code(403);
    exit;
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

// Token not consumed: the page calls this more than once.
$csrfOk = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
    && Security::validateCsrf($_POST['csrf_token'] ?? null, false);
Security::sendCsrfHeader();
if (!$csrfOk) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Invalid request token.']);
    exit;
}

if (!PushService::availableFor($user)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Notifications are not available for this account.']);
    exit;
}

$endpoint = trim((string) ($_POST['endpoint'] ?? ''));
if ($endpoint === '' || !filter_var($endpoint, FILTER_VALIDATE_URL)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'A push endpoint is required.']);
    exit;
}

if ((string) ($_POST['action'] ?? '') === 'unsubscribe') {
    PushService::unsubscribe($uid, $endpoint);
    echo json_encode(['ok' => true, 'subscribed' => false]);
    exit;
}

PushService::subscribe(
    $uid,
    $endpoint,
    (string) ($_POST['p256dh'] ?? ''),
    (string) ($_POST['auth'] ?? ''),
    (string) ($_SERVER['HTTP_USER_AGENT'] ?? '')
);

echo json_encode(['ok' => true, 'subscribed' => true]);
