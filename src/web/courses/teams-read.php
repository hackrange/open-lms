<?php
/**
 * Record that the signed-in learner has just looked at a course discussion,
 * so the unread bubble counts only what came after. Same-origin POST only.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Acl;
use Lms\Security;
use Lms\CourseService;
use Lms\TeamsService;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$user = Acl::requireAuth();
$uid  = (int) $user['id'];

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false]);
    exit;
}
// Not consumed: rotating the token would invalidate the forms already on
// the page this ping came from.
Security::requireCsrf(false);

// Addressed by opaque token, not a course id.
$channel = TeamsService::channelByToken((string) ($_POST['course_token'] ?? ''));
$course  = $channel !== null ? CourseService::getById((int) $channel['course_id']) : null;
if ($course === null || !CourseService::canViewContent($uid, $course)) {
    http_response_code(403);
    echo json_encode(['ok' => false]);
    exit;
}

TeamsService::markRead($uid, (int) $course['id']);
echo json_encode(['ok' => true]);
