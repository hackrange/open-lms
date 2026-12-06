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

const ASSIGNMENT_FILE_MAX_MB = 25;

// Managers do not submit as students.
if (CourseService::canManage($uid, $course)) {
    redirect($backTo);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect($backTo);
}

$lessonId = (int) $lesson['id'];
// One message (and the typed answers to restore) for the lesson page to show.
$bounce = static function (string $message, array $keep = [], string $extra = '') use ($lesson, $lessonId): never {
    $_SESSION['assess_notice'][$lessonId] = ['error' => $message, 'q' => $keep];
    redirect(lessonUrl($lesson, $extra));
};

// A body over post_max_size arrives with no fields at all, token included.
if ($_POST === [] && $_FILES === [] && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    $bounce('Your submission was not received because the attached file is too large (limit '
        . ASSIGNMENT_FILE_MAX_MB . ' MB). Nothing was recorded. Please type your answers again and attach a smaller file.');
}
Security::requireCsrf();

// Same gates as the lesson page: assessment type, published, drip-unlocked.
if (!in_array((string) $lesson['lesson_type'], ['quiz', 'exam', 'survey', 'assignment'], true)
    || (string) $lesson['status'] !== 'published'
    || !\Lms\DripService::lessonUnlocked($uid, $lesson)) {
    redirect($backTo);
}

$timed = AssessmentService::timeLimitMinutes($lesson) > 0;

// Start a timed exam: the clock is anchored server-side.
if (($_POST['action'] ?? '') === 'start_timed') {
    if ($timed) {
        AssessmentService::ensureAttempt($lesson, $uid);
    }
    redirect($backTo);
}

$answers = [];
foreach ((array) ($_POST['q'] ?? []) as $qid => $val) {
    if (is_array($val)) {
        $answers[(int) $qid] = array_map('intval', array_filter($val, 'is_scalar'));
    } elseif (is_scalar($val)) {
        $answers[(int) $qid] = (string) $val;
    }
}

// Serialize per learner so concurrent posts cannot exceed the attempt limit.
// Taken before the attempt is read, so its status cannot change underneath.
AssessmentService::lockAttempts($lessonId, $uid);

// Resuming the learner's own open attempt is allowed even with no attempts left.
// Only a timed exam has an attempt to resume.
$submissionId = (int) ($_POST['submission_id'] ?? 0);
$resuming = false;
$s = null;
if ($timed && $submissionId > 0) {
    $s = AssessmentService::getSubmission($submissionId);
    $resuming = $s !== null
        && (int) $s['lesson_id'] === $lessonId
        && (int) $s['user_id'] === $uid
        && (string) $s['status'] === 'in_progress';
}

// A timed exam must post into its started attempt, before the deadline.
if ($timed) {
    if (!$resuming) {
        $s = AssessmentService::currentInProgress($lessonId, $uid);
        if ($s === null) {
            $bounce('These answers were not recorded: this exam has no attempt in progress. If your time ran out, '
                . 'the answers saved before the deadline were graded. Otherwise start the exam first.');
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
} elseif (!AssessmentService::canAttempt($lesson, $uid)) {
    $bounce('These answers were not recorded: you have no attempts remaining on this lesson.');
}

// Assignment file uploads, keyed by question id. A file that cannot be stored
// stops the submission: it must never be recorded without its attachment.
$fileMedia = [];
$takesFiles = (string) $lesson['lesson_type'] === 'assignment'
    && !empty(LessonService::content($lesson)['allow_file']);
if ($takesFiles && !empty($_FILES['file']) && is_array($_FILES['file']['name'] ?? null)) {
    $retryExtra = AssessmentService::attemptsUsed($lessonId, $uid) > 0 ? '&attempt=new' : '';
    $refuse = static function (string $why) use (&$fileMedia, $uid, $bounce, $answers, $retryExtra): never {
        foreach ($fileMedia as $mediaId) {
            MediaService::delete((int) $mediaId, $uid);
        }
        $bounce('Your submission was not recorded. ' . $why . ' Your typed answers are kept below; attach the file again and submit.',
            $answers, $retryExtra);
    };
    $limitText = 'The limit is ' . ASSIGNMENT_FILE_MAX_MB . ' MB.';

    $pending = [];
    foreach ($_FILES['file']['name'] as $qid => $name) {
        $err = (int) ($_FILES['file']['error'][$qid] ?? UPLOAD_ERR_NO_FILE);
        if ($err === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
            $refuse('The attached file is too large. ' . $limitText);
        }
        if ($err !== UPLOAD_ERR_OK) {
            $refuse('The attached file did not upload completely.');
        }
        $pending[(int) $qid] = [
            'name'     => (string) $name,
            'type'     => (string) ($_FILES['file']['type'][$qid] ?? ''),
            'tmp_name' => (string) ($_FILES['file']['tmp_name'][$qid] ?? ''),
            'error'    => $err,
            'size'     => (int) ($_FILES['file']['size'][$qid] ?? 0),
        ];
    }
    foreach ($pending as $qid => $file) {
        // Documents and images only.
        $r = MediaService::upload($uid, $file, ASSIGNMENT_FILE_MAX_MB * 1024 * 1024, ['pdf', 'image', 'file']);
        if (($r['status'] ?? '') !== 'ok' || empty($r['id'])) {
            $refuse('The attached file was not accepted: ' . (string) ($r['message'] ?? 'it could not be stored.'));
        }
        $fileMedia[$qid] = (int) $r['id'];
    }
}

AssessmentService::submit($lesson, $uid, (int) $course['id'], $answers, $fileMedia, $resuming ? $submissionId : null);
\Lms\CertificateService::recordIfComplete($uid, $course);
redirect($backTo);
