<?php
/**
 * My Courses: the courses the signed-in user is enrolled in, with completion
 * and completed / in-progress filters.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Acl;
use Lms\CourseService;
use Lms\EnrollmentService;
use Lms\LessonService;

$user = Acl::requireAuth();
$uid  = (int) $user['id'];

// A course taken back to draft is hidden until it is published again.
$courses = array_values(array_filter(
    EnrollmentService::listUserCourses($uid),
    static fn (array $c): bool => \Lms\CourseService::canViewContent($uid, $c)
));

// For the badge and the filter buttons.
$courseProgress = [];
foreach ($courses as $course) {
    $courseProgress[(int) $course['id']] = LessonService::courseProgress($uid, (int) $course['id']);
}

$pageTitle   = 'My Courses';
$currentPage = 'my-courses';
require __DIR__ . '/../includes/layout/header.php';
?>

<?php if ($courses === []): ?>
    <div class="alert alert-info">
        You are not enrolled in any courses yet. Visit the
        <a href="/courses/catalog.php">course catalog</a> to get started.
    </div>
<?php else: ?>
    <div class="course-filter" style="display:flex; gap:8px; margin-bottom:16px; flex-wrap:wrap;">
        <button type="button" class="btn btn-secondary is-active" data-filter="all">All</button>
        <button type="button" class="btn btn-secondary" data-filter="incomplete">In progress</button>
        <button type="button" class="btn btn-secondary" data-filter="complete">Completed</button>
    </div>

    <div class="card-grid" id="courseGrid">
        <?php foreach ($courses as $course): ?>
            <?php
            $prog       = $courseProgress[(int) $course['id']];
            $pct        = (int) $prog['percent'];
            $isComplete = $prog['total'] > 0 && $pct >= 100;
            ?>
            <a class="card course-card" data-complete="<?= $isComplete ? '1' : '0' ?>"
               href="/courses/view.php?c=<?= e(CourseService::publicId($course)) ?>" style="color:inherit;">
                <?php if (!empty($course['cover_media_id'])): ?>
                    <img class="course-cover" src="<?= e(mediaUrl((int) $course['cover_media_id'])) ?>"
                         alt="<?= e($course['title']) ?> cover">
                <?php else: ?>
                    <div class="course-cover course-cover-placeholder"><i class="bi bi-mortarboard"></i></div>
                <?php endif; ?>
                <h3><i class="bi bi-journal-text"></i> <?= e($course['title']) ?></h3>
                <?php if ($prog['total'] > 0): ?>
                    <div class="progress-bar" style="margin:2px 0 6px;">
                        <div class="progress-fill" style="width:<?= e((string) $pct) ?>%;"></div>
                    </div>
                    <p class="muted" style="margin:0 0 6px;">
                        <?php if ($isComplete): ?>
                            <i class="bi bi-check2-circle" style="color:var(--success);"></i> Completed
                        <?php else: ?>
                            <?= e((string) $pct) ?>% complete
                        <?php endif; ?>
                    </p>
                <?php endif; ?>
                <p class="muted"><?= e($course['summary'] ?? '') ?></p>
            </a>
        <?php endforeach; ?>
    </div>
    <p class="muted" id="courseEmpty" style="display:none;">No courses match this filter.</p>

    <script nonce="<?= e(cspNonce()) ?>">
        (function () {
            var buttons = document.querySelectorAll('.course-filter [data-filter]');
            var cards   = document.querySelectorAll('#courseGrid .course-card');
            var empty   = document.getElementById('courseEmpty');
            function apply(mode) {
                var shown = 0;
                cards.forEach(function (c) {
                    var done = c.getAttribute('data-complete') === '1';
                    var show = mode === 'all' || (mode === 'complete' && done) || (mode === 'incomplete' && !done);
                    c.style.display = show ? '' : 'none';
                    if (show) { shown++; }
                });
                if (empty) { empty.style.display = shown === 0 ? 'block' : 'none'; }
            }
            buttons.forEach(function (b) {
                b.addEventListener('click', function () {
                    buttons.forEach(function (x) { x.classList.remove('is-active'); });
                    b.classList.add('is-active');
                    apply(b.getAttribute('data-filter'));
                });
            });
        })();
    </script>
<?php endif; ?>

<?php require __DIR__ . '/../includes/partials/my-courses-certificates.php'; ?>

<?php require __DIR__ . '/../includes/layout/footer.php'; ?>
