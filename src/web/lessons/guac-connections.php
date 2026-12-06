<?php
/**
 * JSON: connection names from the signed-in manager's own Guacamole account,
 * for the lesson editor's dropdown. Caller must be able to manage the lesson.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Acl;
use Lms\CourseService;
use Lms\LessonService;
use Lms\GuacamoleService;

$user = Acl::requireAuth();
$uid  = (int) $user['id'];

header('Content-Type: application/json; charset=utf-8');

$lesson = LessonService::getByPublicId((string) ($_GET['c'] ?? ''));
if ($lesson === null || (string) $lesson['lesson_type'] !== 'guacamole') {
    http_response_code(404);
    echo json_encode(['ok' => false, 'reason' => 'not_found', 'connections' => []]);
    return;
}
$course = CourseService::getById((int) $lesson['course_id']);
if ($course === null || !CourseService::canManage($uid, $course)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'reason' => 'forbidden', 'connections' => []]);
    return;
}

if (!GuacamoleService::hasAccount($uid)) {
    echo json_encode(['ok' => false, 'reason' => 'no_account', 'connections' => []]);
    return;
}

$names = GuacamoleService::connectionNames($uid);
echo json_encode([
    'ok'          => $names !== [],
    'reason'      => $names === [] ? 'unreachable' : 'ok',
    'connections' => $names,
]);
