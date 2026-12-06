<?php
/**
 * Start (or resume) a RHEL performance-exam attempt: allocate a pooled VM,
 * boot it, and redirect the learner into the exam workspace.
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

$user = Acl::requireAuth();

// Starting on a phone would spend the attempt on a clock nobody can beat.
if (\Lms\Device::isPhone()) {
    require APP_ROOT . '/includes/partials/lab-phone-refusal.php';
    exit;
}
$uid  = (int) $user['id'];
Security::requireCsrf();

$lesson = LessonService::getByPublicId((string) ($_POST['c'] ?? ''));
if ($lesson === null || (string) $lesson['lesson_type'] !== 'rhel_exam') {
    http_response_code(404);
    exit('Exam not found.');
}
$course = CourseService::getById((int) $lesson['course_id']);
if ($course === null || !LessonService::canOpen($uid, $lesson, $course)) {
    http_response_code(403);
    exit('You do not have access to this exam.');
}

$content = LessonService::content($lesson);
$examId  = RhelExamService::examId($content);
// Release the session lock: starting the VM can take a minute.
session_write_close();
// One allocation at a time per person, so parallel requests cannot each claim a VM.
\Lms\Database::lock('lms-vm-alloc-' . $uid, 60);
try {
    $res = RhelExamService::start($uid, (int) $lesson['id'], $examId);
} finally {
    \Lms\Database::unlock('lms-vm-alloc-' . $uid);
}

if (!empty($res['ok'])) {
    redirect('/lessons/exam-workspace.php?c=' . rawurlencode(LessonService::publicId($lesson)));
}

// Allocation or boot failed.
http_response_code(503);
$nonce = cspNonce();
header('Content-Type: text/html; charset=utf-8');
?>
<!doctype html>
<html lang="en"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Exam could not start</title>
<style nonce="<?= e($nonce) ?>">
 body{font-family:system-ui,sans-serif;max-width:640px;margin:4rem auto;padding:0 1rem;line-height:1.5}
 .box{border:1px solid #e2c200;background:#fff9db;border-radius:8px;padding:1.25rem}
 a{color:#0645ad}
</style></head><body>
<div class="box">
  <h2>The exam could not start</h2>
  <p><?= e((string) ($res['error'] ?? 'Something went wrong. Please try again.')) ?></p>
  <p><a href="<?= e(lessonUrl($lesson)) ?>">&larr; Back to the lesson</a></p>
</div>
</body></html>
