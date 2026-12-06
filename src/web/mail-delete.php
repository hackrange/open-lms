<?php
/**
 * Deletes a mail message (moves it to Deleted Items) as the signed-in user
 * through Microsoft Graph. Scoped to me/messages.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/init.php';

use Lms\Acl;
use Lms\GraphService;
use Lms\OidcService;
use Lms\Security;

header('Content-Type: application/json');

$user = Acl::requireAuth();
$uid  = (int) $user['id'];

if (!OidcService::mailEnabled() || !GraphService::hasUserToken($uid)) {
    http_response_code(404);
    echo json_encode(['error' => 'Email is not available.']);
    exit;
}
// Always send the live token back, so a long-open window can retry with it.
$csrfOk = $_SERVER['REQUEST_METHOD'] === 'POST'
    && Security::validateCsrf($_POST['csrf_token'] ?? null, false);
Security::sendCsrfHeader();
if (!$csrfOk) {
    http_response_code(403);
    echo json_encode(['error' => 'The security token had expired. Try that again.']);
    exit;
}

$id = trim((string) ($_POST['id'] ?? ''));
if ($id === '') {
    http_response_code(400);
    echo json_encode(['error' => 'Missing message id.']);
    exit;
}

// Move, not DELETE: a plain DELETE purges some items (drafts) for good.
try {
    GraphService::postAs($uid, 'me/messages/' . rawurlencode($id) . '/move', ['destinationId' => 'deleteditems']);
} catch (\Throwable $e) {
    http_response_code(502);
    echo json_encode(['error' => \Lms\Security::publicError($e, 'The mail service could not complete that.')]);
    exit;
}

echo json_encode(['ok' => true]);
