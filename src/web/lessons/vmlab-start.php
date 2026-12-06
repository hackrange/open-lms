<?php
/**
 * Entry point for a "Try It Now" VM practice lab: allocates a pooled VM (the
 * pool is shared with the graded exams) and hands off to the workspace.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

// Acts on a plain GET, so it must not be reachable from an image or frame tag.
\Lms\Security::refuseEmbeddedRequest();

use Lms\Acl;
use Lms\CourseService;
use Lms\LessonService;
use Lms\GuacamoleService;
use Lms\PveBrokerClient;
use Lms\RhelExamService;

$user = Acl::requireAuth();

if (\Lms\Device::isPhone()) {
    require APP_ROOT . '/includes/partials/lab-phone-refusal.php';
    exit;
}
$uid  = (int) $user['id'];

$lesson = LessonService::getById((int) ($_GET['id'] ?? 0));
if ($lesson === null) {
    http_response_code(404);
    exit('Lesson not found.');
}
$content = LessonService::content($lesson);
if (empty($content['lab']['enabled']) || (string) ($content['lab']['type'] ?? '') !== 'vm') {
    http_response_code(404);
    exit('This lesson has no VM lab.');
}
$course = CourseService::getById((int) $lesson['course_id']);
if ($course === null || !LessonService::canOpen($uid, $lesson, $course)) {
    http_response_code(403);
    exit('You do not have access to this lab.');
}
// A visit another site started lands on the lesson, not in a VM allocation.
if (\Lms\Security::isCrossSiteRequest()) {
    redirect(lessonUrl($lesson));
}
if (!GuacamoleService::launchable($content, $uid)) {
    http_response_code(404);
    exit('This lab is not available for your account yet.');
}
if (!PveBrokerClient::isConfigured()) {
    http_response_code(503);
    exit('The VM lab service is not configured on this server.');
}

$ttl   = (int) ($content['lab']['ttl_minutes'] ?? 60);
$label = trim((string) ($content['lab']['pool'] ?? '')) ?: RhelExamService::DEFAULT_POOL;
// Release the session lock: starting the VM can take a minute.
session_write_close();
// One allocation at a time per person, so parallel requests cannot each claim a VM.
\Lms\Database::lock('lms-vm-alloc-' . $uid, 60);
try {
    $res = RhelExamService::startPractice($uid, (int) $lesson['id'], $ttl, $label);
} finally {
    \Lms\Database::unlock('lms-vm-alloc-' . $uid);
}
if (!empty($res['ok'])) {
    redirect('/lessons/vmlab-workspace.php?c=' . rawurlencode(LessonService::publicId($lesson)));
}

http_response_code(503);
$msg = (string) ($res['error'] ?? 'The practice VM could not be started. Please try again.');
header('Content-Type: text/html; charset=utf-8');
echo '<!doctype html><meta charset="utf-8"><title>Lab unavailable</title>'
   . '<div style="font-family:system-ui;max-width:38rem;margin:4rem auto;padding:0 1rem">'
   . '<h1 style="font-size:1.3rem">Practice lab unavailable</h1><p>' . e($msg) . '</p>'
   . '<p><a href="' . e(lessonUrl($lesson)) . '">Back to the lesson</a></p></div>';
