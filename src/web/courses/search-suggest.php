<?php
/**
 * In-course search suggestions, as JSON, for live refinement on
 * courses/search.php. That page also renders server-side, so this is optional.
 *
 * Scoped to one course like the results page: public token plus a
 * CourseService::canViewContent() check.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Acl;
use Lms\CourseService;
use Lms\SearchService;

header('Content-Type: application/json');

$user = Acl::requireAuth();
$uid  = (int) $user['id'];

$course = CourseService::getByPublicId((string) ($_GET['c'] ?? ''));
if ($course === null) {
    http_response_code(404);
    echo json_encode(['error' => 'not_found', 'results' => []]);
    return;
}
if (!CourseService::canViewContent($uid, $course)) {
    http_response_code(403);
    echo json_encode(['error' => 'forbidden', 'results' => []]);
    return;
}

$found = SearchService::inCourse($course, $uid, (string) ($_GET['q'] ?? ''));

echo json_encode($found, JSON_UNESCAPED_SLASHES);
