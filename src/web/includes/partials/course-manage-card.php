<?php
/**
 * One course card on Manage Courses.
 *
 * Author: Tim Rice
 *
 * Expects: $course (row), $canOrder (bool), $isFeatured (bool), $isFirst,
 * $isLast (bool, ends of the visible list so the arrows can be disabled).
 */

declare(strict_types=1);

use Lms\CourseService;
?>
<div class="card" id="course-<?= e(CourseService::publicId($course)) ?>">
    <?php if (!empty($course['cover_media_id'])): ?>
        <img class="course-cover" src="<?= e(mediaUrl((int) $course['cover_media_id'])) ?>"
             alt="<?= e($course['title']) ?> cover">
    <?php else: ?>
        <div class="course-cover course-cover-placeholder"><i class="bi bi-mortarboard"></i></div>
    <?php endif; ?>
    <h3><?= e($course['title']) ?></h3>
    <p class="muted">
        Status: <?= e($course['status']) ?>
        <?php if ($isFeatured): ?>
            &middot; <i class="bi bi-star-fill"></i> Showcased on the dashboard
        <?php endif; ?>
    </p>

    <?php if ($canOrder): ?>
        <div style="display:flex; gap:8px; flex-wrap:wrap; margin-bottom:8px;">
            <form method="post" action="/courses/manage.php">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="move_course">
                <input type="hidden" name="course_id" value="<?= e((string) $course['id']) ?>">
                <input type="hidden" name="direction" value="up">
                <button class="btn btn-secondary btn-sm" type="submit" title="Move up"
                        aria-label="Move <?= e($course['title']) ?> up"<?= $isFirst ? ' disabled' : '' ?>>
                    <i class="bi bi-arrow-up"></i>
                </button>
            </form>
            <form method="post" action="/courses/manage.php">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="move_course">
                <input type="hidden" name="course_id" value="<?= e((string) $course['id']) ?>">
                <input type="hidden" name="direction" value="down">
                <button class="btn btn-secondary btn-sm" type="submit" title="Move down"
                        aria-label="Move <?= e($course['title']) ?> down"<?= $isLast ? ' disabled' : '' ?>>
                    <i class="bi bi-arrow-down"></i>
                </button>
            </form>
            <form method="post" action="/courses/manage.php">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="showcase_course">
                <input type="hidden" name="course_id" value="<?= e((string) $course['id']) ?>">
                <button class="btn <?= $isFeatured ? '' : 'btn-secondary' ?> btn-sm" type="submit"
                        title="<?= $isFeatured ? 'Remove this course from the dashboard' : 'Feature this course on the dashboard' ?>">
                    <i class="bi bi-star<?= $isFeatured ? '-fill' : '' ?>"></i>
                    <?= $isFeatured ? 'Showcased' : 'Showcase' ?>
                </button>
            </form>
        </div>
    <?php endif; ?>

    <div style="display:flex; gap:8px; flex-wrap:wrap;">
        <a class="btn btn-secondary" href="/courses/edit.php?c=<?= e(CourseService::publicId($course)) ?>">
            <i class="bi bi-pencil"></i> Edit
        </a>
        <?php if (\Lms\Acl::isAdmin((int) $uid) || \Lms\Acl::hasPermission((int) $uid, 'course.create')): ?>
        <form method="post" action="/courses/manage.php"
              data-confirm="Duplicate &quot;<?= e($course['title']) ?>&quot;, including a copy of all its media? The copy is created as a draft."
              data-confirm-title="Duplicate course" data-confirm-button="Duplicate">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="duplicate_course">
            <input type="hidden" name="course_id" value="<?= e((string) $course['id']) ?>">
            <button class="btn btn-secondary" type="submit"><i class="bi bi-files"></i> Duplicate</button>
        </form>
        <?php endif; ?>
        <?php if (\Lms\Acl::isAdmin((int) $uid) || \Lms\Acl::hasPermission((int) $uid, 'course.delete')): ?>
        <form method="post" action="/courses/manage.php"
              data-confirm="Delete &quot;<?= e($course['title']) ?>&quot;? This permanently destroys the course, its lessons, and all media associated with it. This cannot be undone."
              data-confirm-title="Delete course and media" data-confirm-button="Delete everything" data-confirm-danger
              data-confirm-phrase="<?= e(\Lms\Security::CONFIRM_PHRASE) ?>">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="delete_course">
            <input type="hidden" name="course_id" value="<?= e((string) $course['id']) ?>">
            <button class="btn btn-danger" type="submit"><i class="bi bi-trash"></i> Delete</button>
        </form>
        <?php endif; ?>
    </div>

    <?php require __DIR__ . '/course-signup-link.php'; ?>
</div>
