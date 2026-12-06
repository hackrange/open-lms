<?php
/**
 * AJAX: end the learner's own VM practice lab: reset the VM, release it to the
 * pool, mark the attempt ended.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Acl;
use Lms\Security;
use Lms\CourseService;
use Lms\LessonService;
use Lms\RhelExamService;

header('Content-Type: application/json');
$user = Acl::requireAuth();
$uid  = (int) $user['id'];
Security::requireCsrf(false);

$lesson = LessonService::getByPublicId((string) ($_POST['c'] ?? ''));
if ($lesson === null) {
    http_response_code(404);
    echo json_encode(['ok' => false, 'error' => 'Lesson not found.']);
    exit;
}
$content = LessonService::content($lesson);
if (empty($content['lab']['enabled']) || (string) ($content['lab']['type'] ?? '') !== 'vm') {
    http_response_code(404);
    echo json_encode(['ok' => false, 'error' => 'No VM lab here.']);
    exit;
}
$course = CourseService::getById((int) $lesson['course_id']);
if ($course === null || !CourseService::canViewContent($uid, $course)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Forbidden.']);
    exit;
}

// Release the session lock: the reset can take a minute.
session_write_close();
echo json_encode(RhelExamService::end($uid, (int) $lesson['id']));
