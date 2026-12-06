<?php
/**
 * Receives an assessment submission, uploads any attached files, grades what
 * can be auto-graded, and returns to the lesson.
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
use Lms\MediaService;

$user = Acl::requireAuth();
$uid  = (int) $user['id'];

$lesson = LessonService::getByPublicId((string) ($_GET['c'] ?? ''));
if ($lesson === null) {
    http_response_code(404);
    exit('Lesson not found.');
}
$course = CourseService::getById((int) $lesson['course_id']);
if ($course === null || !CourseService::canViewContent($uid, $course)) {
    http_response_code(403);
    exit('You do not have access to this lesson.');
}

$backTo = lessonUrl($lesson);

// Managers do not submit as students.
if (CourseService::canManage($uid, $course)) {
    redirect($backTo);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect($backTo);
}
Security::requireCsrf();

// Same gates as the lesson page: assessment type, published, drip-unlocked.
if (!in_array((string) $lesson['lesson_type'], ['quiz', 'exam', 'survey', 'assignment'], true)
    || (string) $lesson['status'] !== 'published'
    || !\Lms\DripService::lessonUnlocked($uid, $lesson)) {
    redirect($backTo);
}

// Start a timed exam: the clock is anchored server-side.
if (($_POST['action'] ?? '') === 'start_timed') {
    AssessmentService::ensureAttempt($lesson, $uid);
    redirect($backTo);
}

// Resuming the learner's own open attempt is allowed even with no attempts left.
$submissionId = (int) ($_POST['submission_id'] ?? 0);
$resuming = false;
if ($submissionId > 0) {
    $s = AssessmentService::getSubmission($submissionId);
    $resuming = $s !== null
        && (int) $s['lesson_id'] === (int) $lesson['id']
        && (int) $s['user_id'] === $uid
        && (string) $s['status'] === 'in_progress';
}
// Serialize per learner so concurrent posts cannot exceed the attempt limit.
AssessmentService::lockAttempts((int) $lesson['id'], $uid);
if (!$resuming && !AssessmentService::canAttempt($lesson, $uid)) {
    redirect($backTo);
}

// A timed assessment must post into its started attempt, before the deadline.
if (AssessmentService::timeLimitMinutes($lesson) > 0) {
    if (!$resuming) {
        $s = AssessmentService::currentInProgress((int) $lesson['id'], $uid);
        if ($s === null) {
            redirect($backTo);
        }
        $submissionId = (int) $s['id'];
        $resuming     = true;
    }
    $deadline = AssessmentService::attemptDeadline($lesson, $s);
    // One minute of grace for the page's own submit-at-zero.
    if ($deadline !== null && time() > $deadline + 60) {
        AssessmentService::finalizeFromDraft($lesson, $uid, (int) $course['id'], $submissionId);
        \Lms\CertificateService::recordIfComplete($uid, $course);
        redirect($backTo);
    }
}

$answers = [];
foreach ((array) ($_POST['q'] ?? []) as $qid => $val) {
    $answers[(int) $qid] = $val;
}

// Assignment file uploads, keyed by question id.
$fileMedia = [];
$takesFiles = (string) $lesson['lesson_type'] === 'assignment'
    && !empty(LessonService::content($lesson)['allow_file']);
if ($takesFiles && !empty($_FILES['file']) && is_array($_FILES['file']['name'] ?? null)) {
    foreach ($_FILES['file']['name'] as $qid => $name) {
        if ($name === '' || ($_FILES['file']['error'][$qid] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            continue;
        }
        $file = [
            'name'     => $_FILES['file']['name'][$qid],
            'type'     => $_FILES['file']['type'][$qid],
            'tmp_name' => $_FILES['file']['tmp_name'][$qid],
            'error'    => $_FILES['file']['error'][$qid],
            'size'     => $_FILES['file']['size'][$qid],
        ];
        // Capped at 25 MB; documents and images only.
        $r = MediaService::upload($uid, $file, 25 * 1024 * 1024, ['pdf', 'image', 'file']);
        if ($r['status'] === 'ok') {
            $fileMedia[(int) $qid] = $r['id'];
        }
    }
}

AssessmentService::submit($lesson, $uid, (int) $course['id'], $answers, $fileMedia, $resuming ? $submissionId : null);
\Lms\CertificateService::recordIfComplete($uid, $course);
redirect($backTo);
