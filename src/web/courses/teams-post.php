<?php
/**
 * Post a message to a course's Teams channel (as the learner), or provision the
 * channel (managers). Returns to the course discussion panel.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Acl;
use Lms\Security;
use Lms\CourseService;
use Lms\TeamsService;

$user = Acl::requireAuth();
$uid  = (int) $user['id'];

// Addressed by opaque token (composer) or course id (manager create/reset).
$tok = (string) ($_POST['course_token'] ?? '');
if ($tok !== '') {
    $ch = TeamsService::channelByToken($tok);
    $course = $ch !== null ? CourseService::getById((int) $ch['course_id']) : null;
} else {
    $course = CourseService::getById((int) ($_POST['course_id'] ?? 0));
}
if ($course === null || !CourseService::canViewContent($uid, $course)) {
    http_response_code(403);
    exit('You do not have access to this course.');
}
$courseId = (int) $course['id'];
$back = '/courses/view.php?c=' . CourseService::publicId($courseId) . '#discussion';
// Managers acting from the course editor return there instead.
$back = \Lms\Security::localPath($_POST['return'] ?? null, $back);

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !TeamsService::isEnabled()) {
    redirect($back);
}
Security::requireCsrf();
$action = (string) ($_POST['action'] ?? '');

if ($action === 'create_channel') {
    if (!CourseService::canManage($uid, $course)) {
        http_response_code(403);
        exit('You do not have permission to manage this course.');
    }
    try {
        TeamsService::ensureChannel($course);
        $_SESSION['teams_flash'] = ['ok' => true, 'msg' => 'Discussion channel created.'];
    } catch (\Throwable $e) {
        $_SESSION['teams_flash'] = ['ok' => false, 'msg' => 'Could not create the channel: ' . \Lms\TeamsService::friendlyError($e, true)];
    }
    redirect($back);
}

if ($action === 'reset_channel') {
    if (!CourseService::canManage($uid, $course)) {
        http_response_code(403);
        exit('You do not have permission to manage this course.');
    }
    // Unlink only; the Teams channel itself is not deleted.
    \Lms\Database::run('DELETE FROM course_teams WHERE course_id = ?', [$courseId]);
    \Lms\AuditLog::record('teams_channel_unlink', $uid, 'course', $courseId);
    $_SESSION['teams_flash'] = ['ok' => true, 'msg' => 'Channel link removed. You can create a new one.'];
    redirect($back);
}

if ($action === 'post_message') {
    try {
        TeamsService::postMessage($uid, $courseId, (string) ($_POST['message'] ?? ''), (string) ($_POST['subject'] ?? ''));
    } catch (\Throwable $e) {
        $_SESSION['teams_flash'] = ['ok' => false, 'msg' => TeamsService::friendlyError($e, true)];
    }
    redirect($back);
}

if ($action === 'edit_message' || $action === 'delete_message') {
    if (!TeamsService::canEditMessages()) {
        $_SESSION['teams_flash'] = ['ok' => false, 'msg' => 'Changing a message is not turned on here.'];
        redirect($back);
    }
    // The service decides whether this learner wrote it, by asking Graph.
    try {
        $messageId = (string) ($_POST['message_id'] ?? '');
        $parentId  = (string) ($_POST['parent_id'] ?? '');
        if ($action === 'edit_message') {
            TeamsService::editMessage($uid, $courseId, $messageId, $parentId, (string) ($_POST['message'] ?? ''));
            $_SESSION['teams_flash'] = ['ok' => true, 'msg' => 'Message updated.'];
        } else {
            TeamsService::deleteMessage($uid, $courseId, $messageId, $parentId);
            $_SESSION['teams_flash'] = ['ok' => true, 'msg' => 'Message deleted.'];
        }
    } catch (\Throwable $e) {
        $_SESSION['teams_flash'] = ['ok' => false, 'msg' => TeamsService::friendlyError($e, true)];
    }
    redirect($back);
}

if ($action === 'post_reply') {
    try {
        TeamsService::postReply($uid, $courseId, (string) ($_POST['parent_id'] ?? ''), (string) ($_POST['message'] ?? ''));
    } catch (\Throwable $e) {
        $_SESSION['teams_flash'] = ['ok' => false, 'msg' => TeamsService::friendlyError($e, true)];
    }
    redirect($back);
}

redirect($back);
