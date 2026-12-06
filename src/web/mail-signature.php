<?php
/**
 * Read and save the signed-in user's mail signature. GET returns it for the
 * editor; POST stores it.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/init.php';

use Lms\Acl;
use Lms\GraphService;
use Lms\MailPrefsService;
use Lms\OidcService;
use Lms\Security;

header('Content-Type: application/json');
header('Cache-Control: no-store');

$user = Acl::requireAuth();
$uid  = (int) $user['id'];

if (!OidcService::mailEnabled() || !GraphService::hasUserToken($uid)) {
    http_response_code(404);
    echo json_encode(['error' => 'Email is not available.']);
    exit;
}

// A read also hands the window the live CSRF token.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Security::sendCsrfHeader();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfOk = Security::validateCsrf($_POST['csrf_token'] ?? null, false);
    Security::sendCsrfHeader();
    if (!$csrfOk) {
        http_response_code(403);
        echo json_encode(['error' => 'The security token had expired. Try that again.']);
        exit;
    }
    MailPrefsService::save(
        $uid,
        (string) ($_POST['signature'] ?? ''),
        !empty($_POST['sign_new']),
        !empty($_POST['sign_reply'])
    );
}

// A save answers with what was stored, i.e. the sanitized version.
echo json_encode(MailPrefsService::get($uid));
