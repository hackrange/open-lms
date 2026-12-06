<?php
/**
 * JSON feed of a course channel's recent messages, read as the signed-in user
 * and polled by the course page. Same-origin only.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Acl;
use Lms\CourseService;
use Lms\TeamsService;
use Lms\GraphService;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$user = Acl::requireAuth();
$uid  = (int) $user['id'];

// Addressed by opaque token (preferred) or course id.
$tok = (string) ($_GET['c'] ?? '');
if ($tok !== '') {
    $ch = TeamsService::channelByToken($tok);
    $course = $ch !== null ? CourseService::getById((int) $ch['course_id']) : null;
} else {
    $course = CourseService::getById((int) ($_GET['id'] ?? 0));
}
if ($course === null || !CourseService::canViewContent($uid, $course)) {
    http_response_code(403);
    echo json_encode(['messages' => [], 'error' => 'no access']);
    exit;
}
$courseId = (int) $course['id'];

if (!TeamsService::isEnabled() || TeamsService::channelFor($courseId) === null) {
    echo json_encode(['messages' => []]);
    exit;
}
if (!GraphService::hasUserToken($uid)) {
    echo json_encode(['messages' => [], 'error' => 'not_connected']);
    exit;
}

try {
    // Threads carry their replies, so the panel can file a new answer under
    // its conversation.
    $threads = TeamsService::threads($uid, $courseId, 20);
} catch (\Throwable $e) {
    // Never the raw Graph text; the detail goes to the error log.
    echo json_encode(['messages' => [], 'error' => TeamsService::friendlyError($e)]);
    exit;
}

echo json_encode([
    'messages' => $threads,
    'unread'   => TeamsService::unreadCount($uid, $courseId, $threads),
]);
