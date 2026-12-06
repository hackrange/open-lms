<?php
/**
 * Launcher for a Guacamole lab lesson: signs the learner in server-side, stores
 * an opaque ticket and hands the browser to the boot page.
 *
 * A plain visit returns a progress page; that page calls ?go=1, which builds
 * the lab and answers in JSON.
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
use Lms\LabIdentityService;

$user = Acl::requireAuth();
$uid  = (int) $user['id'];

// A phone cannot drive a lab; refuse before anything is allocated.
if (\Lms\Device::isPhone()) {
    $refusalJson = (($_GET['go'] ?? '') === '1');
    require APP_ROOT . '/includes/partials/lab-phone-refusal.php';
    exit;
}

$lesson = LessonService::getById((int) ($_GET['id'] ?? 0));
if ($lesson === null) {
    http_response_code(404);
    exit('Lesson not found.');
}
$content = LessonService::content($lesson);

// Valid for a Guacamole lesson, or any lesson with an enabled Live Lab.
$isGuacLesson = (string) $lesson['lesson_type'] === 'guacamole';
$hasDynamicLab = !empty($content['lab']['enabled']);
if (!$isGuacLesson && !$hasDynamicLab) {
    http_response_code(404);
    exit('Lesson not found.');
}

$course = CourseService::getById((int) $lesson['course_id']);
if ($course === null || !LessonService::canOpen($uid, $lesson, $course)) {
    http_response_code(403);
    exit('You do not have access to this lab.');
}

// A launch replaces the person's current lab, so the build call is accepted
// only from our own pages; a cross-site visit lands on the lesson instead.
if (\Lms\Security::isCrossSiteRequest()) {
    if (($_GET['go'] ?? '') === '1') {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'message' => 'Start the lab from its lesson page.']);
        exit;
    }
    redirect(lessonUrl($lesson));
}

if (!GuacamoleService::launchable($content, $uid)) {
    http_response_code(404);
    exit('This lab is not available for your account yet.');
}

// VM labs have their own allocator and workspace.
if ((string) ($content['lab']['type'] ?? '') === 'vm') {
    redirect('/lessons/vmlab-start.php?id=' . (int) $lesson['id']);
}

if (($_GET['go'] ?? '') !== '1') {
    // Rough build time, used only to pace the progress bar.
    $lab = (array) ($content['lab'] ?? []);
    $firstLaunch = $hasDynamicLab && !empty($lab['identity'])
        && LabIdentityService::needsFetch($uid);
    $labKind = !$hasDynamicLab ? 'static' : ((string) ($lab['type'] ?? '') === 'ansible' ? 'group' : 'container');
    $expectSeconds = match (true) {
        $firstLaunch          => 150,
        $labKind === 'group'  => 45,
        $labKind === 'static' => 8,
        default               => 25,
    };
    $goUrl = '/lessons/guac-launch.php?id=' . (int) $lesson['id'] . '&go=1';
    require APP_ROOT . '/includes/partials/lab-progress.php';
    exit;
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
// Release the session lock so the learner's other tabs work during the build.
session_write_close();

// One launch at a time per person, or parallel requests each build a lab.
$launchLock = 'lms-lab-launch-' . $uid;
if (!\Lms\Database::lock($launchLock)) {
    http_response_code(409);
    echo json_encode(['ok' => false, 'message' => 'A lab is already starting for your account. Give it a moment, then try again.']);
    exit;
}
try {
    $launch = GuacamoleService::createLabTicket($content, $user);
} finally {
    \Lms\Database::unlock($launchLock);
}
if ($launch !== null) {
    // Completing a Live Lab lesson requires this record.
    \Lms\AuditLog::record('lab_lesson_launch', $uid, 'lesson', (int) $lesson['id']);
    echo json_encode(['ok' => true, 'next' => '/lessons/guac-boot.php?t=' . rawurlencode($launch['ticket'])]);
    exit;
}

// Fixed sentences only; the reason itself is in the audit log for staff.
$failure = (string) (GuacamoleService::lastLaunchFailure()['code'] ?? '');
http_response_code($failure === 'full' ? 503 : 502);
echo json_encode(['ok' => false, 'message' => match ($failure) {
    'full'          => 'All lab servers are busy right now. Please try again in a few minutes.',
    'image_missing' => 'This lab is not installed on the lab server yet. Please tell your instructor.',
    'needs_sysbox'  => 'This lab needs a feature that is not set up on the lab server yet. Please tell your instructor.',
    'unreachable'   => 'The lab server could not be reached. Please try again shortly, and tell your instructor if it keeps happening.',
    default         => 'The lab could not be started right now. Please try again shortly.',
}]);
