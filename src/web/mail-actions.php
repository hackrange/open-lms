<?php
/**
 * Bulk operations on the signed-in user's messages: delete, read state, flag,
 * move, archive. Runs through Graph's $batch endpoint.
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

$op  = (string) ($_POST['op'] ?? '');
$ids = (array) ($_POST['ids'] ?? []);
$ids = array_values(array_filter(array_map('strval', $ids), static fn (string $s): bool => trim($s) !== ''));

if ($ids === []) {
    http_response_code(400);
    echo json_encode(['error' => 'Nothing selected.']);
    exit;
}
// Cap the number of Graph calls one request can cause.
if (count($ids) > 200) {
    $ids = array_slice($ids, 0, 200);
}

/**
 * Graph sub-request for one message, or null for an unknown operation. Only
 * the id comes from the caller, URL-encoded.
 *
 * @return array{method: string, url: string, body: ?array}|null
 */
$stepFor = static function (string $op, string $id) {
    $msg = '/me/messages/' . rawurlencode($id);
    switch ($op) {
        case 'delete':
            return ['method' => 'POST', 'url' => $msg . '/move', 'body' => ['destinationId' => 'deleteditems']];
        case 'archive':
            return ['method' => 'POST', 'url' => $msg . '/move', 'body' => ['destinationId' => 'archive']];
        case 'read':
            return ['method' => 'PATCH', 'url' => $msg, 'body' => ['isRead' => true]];
        case 'unread':
            return ['method' => 'PATCH', 'url' => $msg, 'body' => ['isRead' => false]];
        case 'flag':
            return ['method' => 'PATCH', 'url' => $msg, 'body' => ['flag' => ['flagStatus' => 'flagged']]];
        case 'unflag':
            return ['method' => 'PATCH', 'url' => $msg, 'body' => ['flag' => ['flagStatus' => 'notFlagged']]];
        default:
            return null;
    }
};

// Move needs a destination folder id, which Graph validates.
if ($op === 'move') {
    $dest = trim((string) ($_POST['folder'] ?? ''));
    if ($dest === '') {
        http_response_code(400);
        echo json_encode(['error' => 'Choose a folder to move to.']);
        exit;
    }
    $stepFor = static function (string $op, string $id) use ($dest) {
        return [
            'method' => 'POST',
            'url'    => '/me/messages/' . rawurlencode($id) . '/move',
            'body'   => ['destinationId' => $dest],
        ];
    };
}

if ($stepFor($op, 'probe') === null) {
    http_response_code(400);
    echo json_encode(['error' => 'Unknown operation.']);
    exit;
}

$done   = 0;
$failed = 0;
try {
    // Graph accepts 20 sub-requests per $batch call.
    foreach (array_chunk($ids, 20) as $chunk) {
        $requests = [];
        foreach ($chunk as $i => $id) {
            $step = $stepFor($op, $id);
            $req  = [
                'id'     => (string) $i,
                'method' => $step['method'],
                'url'    => $step['url'],
            ];
            if ($step['body'] !== null) {
                $req['body']    = $step['body'];
                $req['headers'] = ['Content-Type' => 'application/json'];
            }
            $requests[] = $req;
        }
        $resp = GraphService::postAs($uid, '$batch', ['requests' => $requests]);
        foreach (($resp['responses'] ?? []) as $r) {
            ((int) ($r['status'] ?? 500) < 300) ? $done++ : $failed++;
        }
    }
} catch (\Throwable $e) {
    http_response_code(502);
    echo json_encode(['error' => \Lms\Security::publicError($e, 'The mail service could not complete that.')]);
    exit;
}

echo json_encode(['ok' => $failed === 0, 'done' => $done, 'failed' => $failed]);
