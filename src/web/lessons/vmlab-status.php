<?php
/**
 * JSON status of the learner's own VM practice lab, polled by the workspace.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Acl;
use Lms\CourseService;
use Lms\LessonService;
use Lms\RhelExamService;
use Lms\Security;

header('Content-Type: application/json');
$user = Acl::requireAuth();
$uid  = (int) $user['id'];
// A POST with console=1 also opens a console for the caller's own session.
$wantConsole = $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['console'] ?? '') === '1';
if ($wantConsole) {
    Security::requireCsrf(false);
}

$lesson = LessonService::getByPublicId((string) ($_POST['c'] ?? $_GET['c'] ?? ''));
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

// Nothing below writes the session.
session_write_close();
$status = RhelExamService::status($uid, (int) $lesson['id']);
if ($wantConsole) {
    $status['ws'] = RhelExamService::consoleTicket($uid, (int) $lesson['id']);
}
// Practice labs never grade; drop the exam-only fields.
unset($status['grading'], $status['scorecard']);
echo json_encode($status);
