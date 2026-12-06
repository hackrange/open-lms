<?php
/**
 * Course catalog: published courses a student can browse and self-enroll in.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Acl;
use Lms\Security;
use Lms\CourseService;
use Lms\EnrollmentService;
use Lms\AccessRequestService;

$user = Acl::requireAuth();
$uid  = (int) $user['id'];

$notice = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Security::requireCsrf();
    $course   = CourseService::getByPublicId((string) ($_POST['course_token'] ?? ''));
    $courseId = $course ? (int) $course['id'] : 0;
    // Server enforced: published courses that allow self-enrollment only.
    if ($course && $course['status'] === 'published' && (int) $course['allow_self_enroll'] === 1) {
        // Checked here too: a page held open from before the window closed
        // still has the form.
        if (!CourseService::enrollmentOpen($course)) {
            $notice = CourseService::enrollmentClosedMessage($course);
        } else {
            EnrollmentService::enroll($uid, $courseId, null);
            $notice = 'You are enrolled in ' . $course['title'] . '.';
        }
    } else {
        $notice = 'This course is not open for self-enrollment.';
    }
}

$courses = CourseService::listCatalog();
// Lets an invitation-only card show where the learner's application stands.
$requests = AccessRequestService::statusMap($uid);
// Closed courses this learner is waiting on, in one query.
$alertMap = \Lms\EnrollmentAlertService::waitingMap($uid);

$pageTitle   = 'Course Catalog';
$currentPage = 'catalog';
require __DIR__ . '/../includes/layout/header.php';
?>

<?php if ($notice !== ''): ?>
    <div class="alert alert-info"><?= e($notice) ?></div>
<?php endif; ?>

<?php if ($courses === []): ?>
    <div class="alert alert-info">No published courses yet.</div>
<?php else: ?>
    <div class="card-grid">
        <?php foreach ($courses as $course): ?>
            <?php $enrolled = CourseService::canViewContent($uid, $course); ?>
            <div class="card">
                <?php if (!empty($course['cover_media_id'])): ?>
                    <img class="course-cover" src="<?= e(mediaUrl((int) $course['cover_media_id'])) ?>"
                         alt="<?= e($course['title']) ?> cover">
                <?php else: ?>
                    <div class="course-cover course-cover-placeholder"><i class="bi bi-mortarboard"></i></div>
                <?php endif; ?>
                <h3><i class="bi bi-mortarboard"></i> <?= e($course['title']) ?></h3>
                <p class="muted"><?= e($course['summary'] ?? '') ?></p>
                <?php if ($enrolled): ?>
                    <a class="btn" href="/courses/view.php?c=<?= e(CourseService::publicId($course)) ?>">Open course</a>
                <?php elseif (!CourseService::enrollmentOpen($course)): ?>
                    <p class="muted"><i class="bi bi-hourglass-split"></i>
                        <?= nl2br(e(CourseService::enrollmentClosedMessage($course))) ?></p>
                    <?php
                    $eaReturn  = '/courses/catalog.php';
                    $eaWaiting = isset($alertMap[(int) $course['id']]);
                    require __DIR__ . '/../includes/partials/enrollment-alert-button.php';
                    ?>
                <?php elseif ((int) $course['allow_self_enroll'] === 1): ?>
                    <form method="post" action="/courses/catalog.php">
                        <?= csrfField() ?>
                        <input type="hidden" name="course_token" value="<?= e(CourseService::publicId($course)) ?>">
                        <button class="btn" type="submit"><i class="bi bi-plus-lg"></i> Enroll</button>
                    </form>
                <?php elseif (AccessRequestService::openFor($course)): ?>
                    <?php $state = $requests[(int) $course['id']] ?? ''; ?>
                    <?php if ($state === 'pending'): ?>
                        <p class="muted"><i class="bi bi-hourglass-split"></i> We are reviewing your application</p>
                    <?php else: ?>
                        <a class="btn" href="/courses/request-access.php?c=<?= e(CourseService::publicId($course)) ?>">
                            <i class="bi bi-envelope-paper"></i> Request access</a>
                    <?php endif; ?>
                <?php else: ?>
                    <p class="muted"><i class="bi bi-lock"></i> Enrollment by invitation</p>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<?php require __DIR__ . '/../includes/layout/footer.php'; ?>
