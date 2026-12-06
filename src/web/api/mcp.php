<?php
/**
 * MCP authoring endpoint.
 *
 * Speaks the Model Context Protocol over HTTP POST with a personal token in
 * the Authorization header. Off until an administrator turns it on.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

// Called by machines: no session, so no browser cookie can drive it.
define('LMS_NO_SESSION', true);

require_once __DIR__ . '/../includes/init.php';

use Lms\McpServer;
use Lms\UserTokenService;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

$fail = static function (int $status, string $message): never {
    http_response_code($status);
    echo json_encode(McpServer::error(null, -32000, $message));
    exit;
};

if (!UserTokenService::enabled()) {
    $fail(404, 'Not found.');
}
// Everything travels in the JSON body.
if ((string) ($_SERVER['QUERY_STRING'] ?? '') !== '') {
    $fail(400, 'No query string is accepted.');
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    $fail(405, 'Use POST.');
}
// Refuse browser callers: a cross-site POST always carries an Origin.
$origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
if ($origin !== '' && parse_url($origin, PHP_URL_HOST) !== parse_url('http://' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST)) {
    $fail(403, 'Forbidden.');
}
if (stripos((string) ($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json') !== 0) {
    $fail(415, 'Send application/json.');
}

$auth = UserTokenService::authenticate();
if (isset($auth['error'])) {
    if ((int) $auth['status'] === 401) {
        header('WWW-Authenticate: Bearer');
    }
    $fail((int) $auth['status'], $auth['error'] === 'unauthorized' ? 'A valid personal token is required.' : 'Too many requests. Try again shortly.');
}

$raw = (string) file_get_contents('php://input', false, null, 0, 2097153);
if (strlen($raw) > 2097152) {
    $fail(413, 'Request too large.');
}
$msg = json_decode($raw, true, 32);
if ($msg === null && json_last_error() !== JSON_ERROR_NONE) {
    http_response_code(400);
    echo json_encode(McpServer::error(null, -32700, 'Parse error.'));
    exit;
}

$server = new McpServer((int) $auth['user_id'], (int) $auth['token_id'], $auth['scopes']);

// One message, or a batch of up to 20.
if (is_array($msg) && array_is_list($msg) && $msg !== []) {
    if (count($msg) > 20) {
        $fail(400, 'Batch too large.');
    }
    $replies = array_values(array_filter(array_map([$server, 'handle'], $msg)));
    if ($replies === []) {
        http_response_code(202);
        exit;
    }
    echo json_encode($replies, JSON_UNESCAPED_SLASHES);
    exit;
}

$reply = $server->handle($msg);
if ($reply === null) {
    http_response_code(202);
    exit;
}
echo json_encode($reply, JSON_UNESCAPED_SLASHES);
