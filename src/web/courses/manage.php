<?php
/**
 * Manage Courses: list the courses a user may edit and create new ones.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Acl;
use Lms\Security;
use Lms\CourseService;
use Lms\SignupLinkService;

$user = Acl::requireAuth();
$uid  = (int) $user['id'];

if (!Acl::hasPermission($uid, 'course.edit') && !Acl::hasPermission($uid, 'course.create')) {
    http_response_code(403);
    exit('You do not have permission to manage courses.');
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Security::requireCsrf();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'create') {
        if (!Acl::hasPermission($uid, 'course.create')) {
            http_response_code(403);
            exit('You do not have permission to create courses.');
        }
        $title   = is_string($_POST['title'] ?? null) ? trim($_POST['title']) : '';
        $summary = is_string($_POST['summary'] ?? null) ? trim($_POST['summary']) : '';
        $error   = (string) CourseService::fieldsError(['title' => $title, 'summary' => $summary]);
        if ($error === '') {
            $id = CourseService::create($uid, $title, $summary);
            redirect('/courses/edit.php?c=' . CourseService::publicId($id));
        }
    }

    // Display order and the dashboard banner are instance-wide: admin only.
    if ($action === 'move_course' || $action === 'showcase_course') {
        if (!Acl::isAdmin($uid)) {
            http_response_code(403);
            exit('You do not have permission to change the course order.');
        }
        $target = CourseService::getById((int) ($_POST['course_id'] ?? 0));
        if ($target === null) {
            http_response_code(404);
            exit('Course not found.');
        }
        if ($action === 'move_course') {
            CourseService::move($uid, (int) $target['id'], (string) ($_POST['direction'] ?? ''));
        } else {
            // The button toggles: showcasing the current banner course clears it.
            $current = CourseService::featuredId();
            CourseService::setFeatured($current === (int) $target['id'] ? 0 : (int) $target['id']);
        }
        redirect('/courses/manage.php');
    }

    // The shareable signup link, for a course the user manages.
    if (in_array($action, ['signup_link_enable', 'signup_link_disable', 'signup_link_regenerate'], true)) {
        $target = CourseService::getById((int) ($_POST['course_id'] ?? 0));
        if ($target === null || !CourseService::canManage($uid, $target)) {
            http_response_code(403);
            exit('You do not have permission to modify this course.');
        }
        match ($action) {
            'signup_link_enable'     => SignupLinkService::enable($uid, (int) $target['id']),
            'signup_link_disable'    => SignupLinkService::disable($uid, (int) $target['id']),
            'signup_link_regenerate' => SignupLinkService::regenerate($uid, (int) $target['id']),
        };
        redirect('/courses/manage.php#course-' . CourseService::publicId($target), 303);
    }

    // Only on a course the user actually manages.
    if ($action === 'delete_course' || $action === 'duplicate_course') {
        $target = CourseService::getById((int) ($_POST['course_id'] ?? 0));
        if ($target === null || !CourseService::canManage($uid, $target)) {
            http_response_code(403);
            exit('You do not have permission to modify this course.');
        }
        // Managing is not enough: deleting needs course.delete, copying needs
        // course.create.
        $needs = $action === 'delete_course' ? 'course.delete' : 'course.create';
        if (!Acl::isAdmin($uid) && !Acl::hasPermission($uid, $needs)) {
            http_response_code(403);
            exit('You do not have permission to do that.');
        }
        if ($action === 'delete_course') {
            // Not recoverable, so the typed phrase is required server-side.
            if (!Security::confirmedByPhrase()) {
                $error = 'The course was not deleted: type ' . Security::CONFIRM_PHRASE . ' in the confirmation box to delete a course.';
            } else {
                CourseService::deleteWithMedia($uid, (int) $target['id']);
                redirect('/courses/manage.php');
            }
        } else {
            $newId = CourseService::duplicateWithMedia($uid, (int) $target['id']);
            redirect('/courses/edit.php?c=' . CourseService::publicId($newId));
        }
    }
}

$courses    = CourseService::listManageable($uid);
$canCreate  = Acl::hasPermission($uid, 'course.create');
$canOrder   = Acl::isAdmin($uid);
$featuredId = CourseService::featuredId();
$lastIndex  = count($courses) - 1;

$pageTitle   = 'Manage Courses';
$currentPage = 'manage-courses';
require __DIR__ . '/../includes/layout/header.php';
?>

<?php if ($error !== ''): ?>
    <div class="alert alert-error"><?= e($error) ?></div>
<?php endif; ?>

<?php if ($canCreate): ?>
<div class="card" style="margin-bottom:18px;">
    <h3><i class="bi bi-plus-lg"></i> New course</h3>
    <form method="post" action="/courses/manage.php">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="create">
        <div class="form-group">
            <label for="title">Title</label>
            <input class="form-control" type="text" id="title" name="title" required>
        </div>
        <div class="form-group">
            <label for="summary">Short summary</label>
            <input class="form-control" type="text" id="summary" name="summary" maxlength="500">
        </div>
        <button class="btn" type="submit">Create</button>
    </form>
</div>
<?php endif; ?>

<?php if ($courses === []): ?>
    <div class="alert alert-info">You have no courses to manage yet.</div>
<?php else: ?>
    <?php if ($canOrder): ?>
        <p class="muted" style="margin:0 0 12px;">
            Cards show in this order everywhere, including the catalog. Use the arrows to move a
            course, and Showcase to put one on the dashboard banner.
        </p>
    <?php endif; ?>
    <div class="card-grid">
        <?php foreach ($courses as $i => $course): ?>
            <?php
            $isFeatured = $featuredId === (int) $course['id'];
            $isFirst    = $i === 0;
            $isLast     = $i === $lastIndex;
            require __DIR__ . '/../includes/partials/course-manage-card.php';
            ?>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<script nonce="<?= e(cspNonce()) ?>" src="<?= e(asset('/assets/js/copy-link.js')) ?>"></script>
<?php require __DIR__ . '/../includes/layout/footer.php'; ?>
