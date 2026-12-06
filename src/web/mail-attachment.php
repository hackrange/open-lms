<?php
/**
 * Streams one mail attachment as a download, through Microsoft Graph with the
 * signed-in user's token. Scoped to me/messages, so only the user's own mail.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/init.php';

use Lms\Acl;
use Lms\GraphService;
use Lms\OidcService;

$user = Acl::requireAuth();
$uid  = (int) $user['id'];

if (!OidcService::mailEnabled() || !GraphService::hasUserToken($uid)) {
    http_response_code(404);
    exit('Not found.');
}

$msgId = trim((string) ($_GET['m'] ?? ''));
$attId = trim((string) ($_GET['a'] ?? ''));
if ($msgId === '' || $attId === '') {
    http_response_code(400);
    exit('Missing parameters.');
}

try {
    $att = GraphService::getAs(
        $uid,
        'me/messages/' . rawurlencode($msgId) . '/attachments/' . rawurlencode($attId)
    );
} catch (\Throwable $e) {
    http_response_code(502);
    exit('Could not load the attachment.');
}

// Only file attachments carry raw bytes; item/reference attachments do not.
$bytes = isset($att['contentBytes']) ? base64_decode((string) $att['contentBytes'], true) : false;
if ($bytes === false) {
    http_response_code(415);
    exit('This attachment cannot be downloaded here. Open the message in Outlook.');
}

$name = (string) ($att['name'] ?? 'attachment');
$type = (string) ($att['contentType'] ?? 'application/octet-stream');

// Content-Disposition: ASCII fallback plus an RFC 5987 UTF-8 form.
$name  = str_replace(["\r", "\n", '"', '\\'], '', $name);
$ascii = preg_replace('/[^\x20-\x7E]/', '_', $name);
if ($ascii === '' || $ascii === null) {
    $ascii = 'attachment';
}

header('Content-Type: ' . $type);
header('Content-Length: ' . strlen($bytes));
header('X-Content-Type-Options: nosniff');
header(
    'Content-Disposition: attachment; filename="' . str_replace('"', '', $ascii) . '"; '
    . "filename*=UTF-8''" . rawurlencode($name)
);
echo $bytes;
