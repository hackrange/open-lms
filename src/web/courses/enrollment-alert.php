<?php
/**
 * Ask to be told when a full course reopens, or withdraw the request. Returns
 * to wherever the button was pressed.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Acl;
use Lms\Security;
use Lms\CourseService;
use Lms\EnrollmentService;
use Lms\EnrollmentAlertService;

$user = Acl::requireAuth();
$uid  = (int) $user['id'];

$back = Security::localPath($_POST['return'] ?? null, '/courses/catalog.php');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect($back);
}
Security::requireCsrf();

// Addressed by the opaque public id, never the sequential course id.
$course = CourseService::getByPublicId((string) ($_POST['course_token'] ?? ''));
if ($course === null || ($course['status'] ?? '') !== 'published') {
    http_response_code(404);
    exit('Course not found.');
}
$courseId = (int) $course['id'];

// Nothing to wait for if enrollment is open or they are already enrolled.
if (CourseService::enrollmentOpen($course) || EnrollmentService::isEnrolled($uid, $courseId)) {
    redirect($back);
}

// The redrawn page is the confirmation; no flash message.
if (($_POST['action'] ?? '') === 'stop') {
    EnrollmentAlertService::remove($uid, $courseId);
} else {
    EnrollmentAlertService::add($uid, $courseId);
}

redirect($back);
