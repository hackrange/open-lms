<?php
/**
 * Issues a signed cast link for one video, for the signed-in learner.
 *
 * Author: Tim Rice
 *
 * POST c=<video public id>, optionally t=<caption public id> and tl=<its
 * language>, with a CSRF token. Answers JSON {url, expires, captions?, hls?}.
 * The learner must already be allowed to watch the video.
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/init.php';

use Lms\AuditLog;
use Lms\Auth;
use Lms\MediaCastService;
use Lms\MediaHlsService;
use Lms\MediaService;
use Lms\Security;

header('Content-Type: application/json');
header('Cache-Control: no-store');

$user = Auth::currentUser();
if (!$user) {
    http_response_code(401);
    echo json_encode(['error' => 'Signed out.']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed.']);
    exit;
}

// Token not consumed: a learner may cast again from the same page.
if (!Security::validateCsrf($_POST['csrf_token'] ?? null, false)) {
    http_response_code(403);
    Security::sendCsrfHeader();
    echo json_encode(['error' => 'Invalid request.']);
    exit;
}
Security::sendCsrfHeader();

$media = MediaService::getByPublicId((string) ($_POST['c'] ?? ''));
// One answer for "no such video" and "not yours", so ids cannot be probed.
if ($media === null || ($media['kind'] ?? '') !== 'video'
    || !MediaService::canAccess((int) $user['id'], $media)) {
    http_response_code(404);
    echo json_encode(['error' => 'Not found.']);
    exit;
}

$link = MediaCastService::issue($media, (int) $user['id']);
AuditLog::record('media.cast_link', (int) $user['id'], 'media_asset', (int) $media['id']);
$reply = ['url' => $link['url'], 'expires' => $link['expires']];

// Caption track: same access test as the video, left out quietly on failure.
$caption = MediaService::getByPublicId((string) ($_POST['t'] ?? ''));
if ($caption !== null && ($caption['kind'] ?? '') === 'caption'
    && MediaService::canAccess((int) $user['id'], $caption)) {
    $reply['captions'] = MediaCastService::issue($caption, (int) $user['id'])['url'];
    if (MediaHlsService::ready($media) !== null) {
        $reply['hls'] = MediaCastService::issue($media, (int) $user['id'], [
            'p' => 'hls',
            't' => (string) $caption['public_id'],
            'l' => MediaService::captionLanguage((string) ($_POST['tl'] ?? 'en')),
        ])['url'];
    }
}

echo json_encode($reply, JSON_UNESCAPED_SLASHES);
