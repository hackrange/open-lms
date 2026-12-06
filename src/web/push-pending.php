<?php
/**
 * What this person's service worker should show.
 *
 * Author: Tim Rice
 *
 * A push carries no payload, so the worker fetches it here. The device is
 * identified by its subscription (endpoint and auth secret, in headers), with
 * the session as a fallback; with neither the answer is 401.
 *
 * Rows are marked delivered as they are handed out, so only the first device
 * to wake shows a given notification.
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/init.php';

use Lms\Auth;
use Lms\PushService;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$uid = PushService::userForSubscription(
    (string) ($_SERVER['HTTP_X_PUSH_ENDPOINT'] ?? ''),
    (string) ($_SERVER['HTTP_X_PUSH_AUTH'] ?? '')
);
if ($uid === null) {
    $user = Auth::currentUser();
    $uid  = $user !== null ? (int) $user['id'] : null;
}
if ($uid === null) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'items' => []]);
    exit;
}

$items = PushService::pending($uid);

PushService::markDelivered($uid, array_column($items, 'id'));

echo json_encode([
    'ok'    => true,
    'items' => array_map(static fn (array $r): array => [
        'id'    => (int) $r['id'],
        'kind'  => (string) $r['kind'],
        'title' => (string) $r['title'],
        'body'  => (string) $r['body'],
        'url'   => (string) $r['url'],
    ], $items),
], JSON_UNESCAPED_SLASHES);
