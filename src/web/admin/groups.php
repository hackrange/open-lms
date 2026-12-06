<?php
/**
 * Student group (cohort) administration: create groups, manage their members,
 * and assign groups to courses.
 *
 * Group administrators (user.manage) see every group and tab. A class
 * instructor (group.instruct plus an assignment to the group) sees only their
 * groups, and only the Message, Scheduled Meeting, and Reports tabs.
 *
 * POST handling is in groups-handle.php, the list in groups-list.php, and each
 * section of a group in a groups-tab-*.php partial.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Acl;
use Lms\GroupService;

$actor   = Acl::requireAuth();
$actorId = (int) $actor['id'];

$canAdminGroups = Acl::hasPermission($actorId, 'user.manage');
$isClassInstructor = !$canAdminGroups && Acl::hasPermission($actorId, 'group.instruct');
if (!$canAdminGroups && !$isClassInstructor) {
    http_response_code(403);
    exit('You do not have permission to manage student groups.');
}

// The partial handles its own POST, re-checks rights per action, and sets
// $error / $notice.
$error  = '';
$notice = '';
require __DIR__ . '/../includes/partials/admin/groups-handle.php';

$editId  = (int) ($_GET['edit'] ?? 0);
$editing = $editId > 0 ? GroupService::getById($editId) : null;

// Instructors may only open their own groups; anything else is not found,
// so group ids cannot be enumerated.
if ($editing !== null && !$canAdminGroups && !GroupService::isInstructor($actorId, $editId)) {
    http_response_code(403);
    exit('You do not have permission to view that student group.');
}

$pageTitle   = $canAdminGroups ? 'Student Groups' : 'My Classes';
$currentPage = 'groups';
require __DIR__ . '/../includes/layout/header.php';
?>

<?php if ($error !== ''): ?><div class="alert alert-error"><?= e($error) ?></div><?php endif; ?>
<?php if ($notice !== ''): ?><div class="alert alert-success"><?= e($notice) ?></div><?php endif; ?>

<?php if ($editing !== null): ?>
    <?php require __DIR__ . '/../includes/partials/admin/groups-edit.php'; ?>
<?php else: ?>
    <?php require __DIR__ . '/../includes/partials/admin/groups-list.php'; ?>
<?php endif; ?>

<?php require __DIR__ . '/../includes/layout/footer.php'; ?>
