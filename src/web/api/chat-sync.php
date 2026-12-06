<?php
/**
 * Machine endpoint for the chat bridge inside the Zulip container.
 *
 *   GET  -> the desired chat state (accounts, channels, memberships)
 *   POST -> the bridge's report of what it applied (JSON body)
 *
 * Auth: X-Chat-Bridge-Token header, constant-time compare against the stored
 * hash. The GET answer can carry password hashes: bridge only, over TLS.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

// Polled every few seconds by a machine: no session file per request.
define('LMS_NO_SESSION', true);

require_once __DIR__ . '/../includes/init.php';

use Lms\ChatService;

header('Content-Type: application/json');
header('Cache-Control: no-store');

if (!ChatService::verifyBridgeToken((string) ($_SERVER['HTTP_X_CHAT_BRIDGE_TOKEN'] ?? ''))) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'unauthorized']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $body = json_decode((string) file_get_contents('php://input', false, null, 0, 4 * 1024 * 1024), true);
    if (!is_array($body)) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'bad report']);
        exit;
    }
    ChatService::applyReport($body);
    echo json_encode(['ok' => true]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    exit;
}

echo json_encode(['ok' => true] + ChatService::bridgeState());
