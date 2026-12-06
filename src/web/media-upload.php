<?php
/**
 * Resumable media upload: the wire end of ChunkedUploadService.
 *
 * Author: Tim Rice
 *
 * Four actions, all POST, all answered in JSON:
 *   begin   name, size, fingerprint  -> upload id, and how much the server
 *                                       already holds for that file
 *   chunk   upload, offset, chunk    -> how much the server holds now
 *   status  upload                   -> how much the server holds now
 *   finish  upload                   -> the media asset id
 *   abort   upload                   -> nothing kept
 *
 * Open to anyone who can manage the media library or lessons. The CSRF token
 * is validated without being consumed, since one file is many requests; each
 * reply carries the live token.
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/init.php';

use Lms\Acl;
use Lms\ChunkedUploadService;
use Lms\MediaService;
use Lms\Security;

header('Content-Type: application/json');

/** Answer and stop. */
$reply = static function (array $body, int $code = 200): never {
    http_response_code($code);
    echo json_encode($body);
    exit;
};

$user = Acl::requireAuth();
$uid  = (int) $user['id'];

if (!Acl::hasPermission($uid, 'media.manage') && !Acl::hasPermission($uid, 'lesson.manage')) {
    $reply(['status' => 'error', 'message' => 'You may not upload files.'], 403);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $reply(['status' => 'error', 'message' => 'POST only.'], 405);
}

// A chunk larger than post_max_size arrives with $_POST empty; say so
// instead of failing on the token.
if ($_POST === [] && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    $reply(['status' => 'error', 'message' => 'That piece of the file was too large to accept.'], 413);
}

if (!Security::validateCsrf($_POST['csrf_token'] ?? null, false)) {
    Security::sendCsrfHeader();
    $reply(['status' => 'error', 'message' => 'Your session token expired. Try again.'], 403);
}
Security::sendCsrfHeader(); // after validating, never before

/**
 * Media kinds the caller wants to restrict the upload to. It can only narrow
 * what MediaService allows; not a security boundary.
 *
 * @return array<int,string>|null
 */
$kinds = static function (): ?array {
    $raw = trim((string) ($_POST['kinds'] ?? ''));
    if ($raw === '') {
        return null;
    }
    $wanted = array_values(array_filter(array_map('trim', explode(',', $raw))));
    return $wanted === [] ? null : $wanted;
};

/** The session named by this request, or stop with a clear answer. */
$session = static function () use ($uid, $reply): array {
    $row = ChunkedUploadService::find($uid, (string) ($_POST['upload'] ?? ''));
    if ($row === null) {
        $reply(['status' => 'error', 'message' => 'That upload is no longer open.', 'restart' => true], 410);
    }
    return $row;
};

switch ((string) ($_POST['action'] ?? '')) {
    case 'begin':
        $r = ChunkedUploadService::begin(
            $uid,
            (string) ($_POST['name'] ?? ''),
            (int) ($_POST['size'] ?? 0),
            (string) ($_POST['fingerprint'] ?? ''),
            MediaService::MAX_UPLOAD_BYTES
        );
        if ($r['status'] !== 'ok') {
            $reply(['status' => 'error', 'message' => $r['message']], 400);
        }
        $reply([
            'status'      => 'ok',
            'upload'      => (string) $r['session']['public_id'],
            'received'    => (int) $r['received'],
            'chunk_bytes' => (int) $r['chunk_bytes'],
        ]);
        // no break: $reply never returns

    case 'chunk':
        $row = $session();
        if (empty($_FILES['chunk']['tmp_name']) || ($_FILES['chunk']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $reply([
                'status'   => 'error',
                'message'  => 'That piece did not arrive.',
                'received' => ChunkedUploadService::received($row),
            ], 400);
        }
        $r = ChunkedUploadService::append(
            $row,
            (string) $_FILES['chunk']['tmp_name'],
            (int) ($_POST['offset'] ?? -1)
        );
        if ($r['status'] !== 'ok') {
            // 409, not 400: the client resumes from the reported offset.
            $reply([
                'status'   => 'error',
                'message'  => $r['message'],
                'received' => (int) ($r['received'] ?? 0),
            ], 409);
        }
        $reply(['status' => 'ok', 'received' => (int) $r['received']]);

    case 'status':
        // Lets a client that lost a reply ask where to resume.
        $reply(['status' => 'ok', 'received' => ChunkedUploadService::received($session())]);

    case 'finish':
        $row = $session();
        $r   = ChunkedUploadService::finish($row, $kinds(), MediaService::MAX_UPLOAD_BYTES);
        if ($r['status'] !== 'ok') {
            // 409 with a byte count means "send the rest"; a refused file is final.
            if (isset($r['received'])) {
                $reply(['status' => 'error', 'message' => $r['message'], 'received' => (int) $r['received']], 409);
            }
            $reply(['status' => 'error', 'message' => $r['message']], 422);
        }
        $reply(['status' => 'ok', 'id' => (int) $r['id']]);

    case 'abort':
        ChunkedUploadService::abort($session());
        $reply(['status' => 'ok']);

    default:
        $reply(['status' => 'error', 'message' => 'Unknown action.'], 400);
}
