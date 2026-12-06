<?php
/**
 * JSON status of the learner's own RHEL exam attempt, polled by the workspace.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Acl;
use Lms\CourseService;
use Lms\LessonService;
use Lms\RhelExamService;

header('Content-Type: application/json');
$user = Acl::requireAuth();
$uid  = (int) $user['id'];

$lesson = LessonService::getByPublicId((string) ($_GET['c'] ?? ''));
if ($lesson === null || (string) $lesson['lesson_type'] !== 'rhel_exam') {
    http_response_code(404);
    echo json_encode(['ok' => false, 'error' => 'Exam not found.']);
    exit;
}
$course = CourseService::getById((int) $lesson['course_id']);
if ($course === null || !CourseService::canViewContent($uid, $course)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Forbidden.']);
    exit;
}

echo json_encode(RhelExamService::status($uid, (int) $lesson['id']));
