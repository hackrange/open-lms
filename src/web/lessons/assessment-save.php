<?php
/**
 * Autosave endpoint for an in-progress (timed) assessment attempt. Stores the
 * answers as a draft without grading. Responds 204 with no body.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Acl;
use Lms\Security;
use Lms\CourseService;
use Lms\LessonService;
use Lms\AssessmentService;

$user = Acl::requireAuth();
$uid  = (int) $user['id'];

$noContent = static function (): void {
    http_response_code(204);
    exit;
};

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $noContent();
}

$lesson = LessonService::getByPublicId((string) ($_GET['c'] ?? ''));
if ($lesson === null) {
    $noContent();
}
$course = CourseService::getById((int) $lesson['course_id']);
if ($course === null || !CourseService::canViewContent($uid, $course) || CourseService::canManage($uid, $course)) {
    $noContent();
}

// Autosave repeats on one page load, so the token is checked but kept.
Security::requireCsrf(false);

// The draft must target the learner's own open attempt on this lesson.
$submissionId = (int) ($_POST['submission_id'] ?? 0);
$sub = $submissionId > 0 ? AssessmentService::getSubmission($submissionId) : null;
if ($sub === null
    || (int) $sub['lesson_id'] !== (int) $lesson['id']
    || (int) $sub['user_id'] !== $uid
    || (string) $sub['status'] !== 'in_progress') {
    $noContent();
}
// No saves after the deadline (plus a minute of grace).
$deadline = AssessmentService::attemptDeadline($lesson, $sub);
if ($deadline !== null && time() > $deadline + 60) {
    $noContent();
}

$answers = [];
foreach ((array) ($_POST['q'] ?? []) as $qid => $val) {
    $answers[(int) $qid] = $val;
}
AssessmentService::saveDraft($lesson, $submissionId, $answers);

$noContent();
