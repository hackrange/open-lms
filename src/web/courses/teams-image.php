<?php
/**
 * Proxy an image that was pasted into a course discussion message.
 *
 * Read from Graph with the learner's own delegated token, so Graph enforces
 * team membership, and cached on disk because a hosted image never changes.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Acl;
use Lms\CourseService;
use Lms\GraphService;
use Lms\TeamsService;

$user = Acl::requireAuth();
$uid  = (int) $user['id'];

$token  = (string) ($_GET['c'] ?? '');
$msgId  = (string) ($_GET['m'] ?? '');
$parent = (string) ($_GET['p'] ?? '');
$hosted = (string) ($_GET['h'] ?? '');

$gone = static function (): void {
    http_response_code(404);
    exit;
};

// Message ids are digit strings; a hosted content id is base64url.
if (preg_match('/^[0-9]{5,32}$/', $msgId) !== 1
    || ($parent !== '' && preg_match('/^[0-9]{5,32}$/', $parent) !== 1)
    || preg_match('/^[A-Za-z0-9_=-]{8,2048}$/', $hosted) !== 1
    || !TeamsService::isEnabled()) {
    $gone();
}

// Same access as reading the discussion's messages.
$channel = TeamsService::channelByToken($token);
$course  = $channel !== null ? CourseService::getById((int) $channel['course_id']) : null;
if ($course === null || !CourseService::canViewContent($uid, $course) || !GraphService::hasUserToken($uid)) {
    $gone();
}

$serve = static function (string $type, string $body): void {
    header('Content-Type: ' . $type);
    header('Content-Length: ' . strlen($body));
    header('Content-Disposition: inline');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, max-age=604800');
    echo $body;
};

$cacheDir = '/persistent/cache/teams-images';
@mkdir($cacheDir, 0775, true);
$key  = sha1((string) $channel['channel_id'] . '|' . $parent . '|' . $msgId . '|' . $hosted);
$file = $cacheDir . '/' . $key . '.img';

if (is_file($file) && (time() - filemtime($file)) < 604800) {
    $type = (string) @file_get_contents($file . '.type');
    $serve($type !== '' ? $type : 'image/png', (string) file_get_contents($file));
    exit;
}

try {
    $img = TeamsService::hostedImage($uid, (int) $course['id'], $msgId, $parent, $hosted);
} catch (\Throwable $e) {
    error_log('Teams image read failed: ' . $e->getMessage());
    $img = null;
}
if ($img === null) {
    $gone();
}

// Best-effort cache; always serve from memory.
@file_put_contents($file, $img['body']);
@file_put_contents($file . '.type', $img['type']);
$serve($img['type'], $img['body']);
