<?php
/**
 * AJAX: reboot-and-grade the learner's active RHEL exam attempt and return the
 * scorecard as JSON.  Synchronous (~3 min) and survives a client abort; the
 * workspace can re-fetch via exam-status.php.  Owner-scoped by the assignment.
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
Security::requireCsrf(false); // non-consuming: the workspace posts repeatedly

$lesson = LessonService::getByPublicId((string) ($_POST['c'] ?? ''));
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

ignore_user_abort(true);
set_time_limit(0);
// Release the session lock so the learner's other tabs work while the grader runs.
session_write_close();
echo json_encode(RhelExamService::grade($uid, (int) $lesson['id']));
