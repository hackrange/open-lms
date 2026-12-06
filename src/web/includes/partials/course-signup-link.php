<?php
/**
 * The shareable signup / enrollment link on a Manage Courses card: make it,
 * copy it, pause it, or replace it, with the numbers it has brought in.
 *
 * Author: Tim Rice
 *
 * Expects: $course (row). The caller has already limited the list to courses
 * this user manages, and manage.php checks that again on every post.
 */

declare(strict_types=1);

use Lms\CourseService;
use Lms\EnrollmentAlertService;
use Lms\SignupLinkService;

$slUrl       = SignupLinkService::url($course);
$slEnabled   = (int) ($course['signup_link_enabled'] ?? 0) === 1;
$slPublished = ($course['status'] ?? '') === 'published';
$slFieldId   = 'signup-link-' . CourseService::publicId($course);
?>
<div class="signup-link-box">
    <strong><i class="bi bi-link-45deg"></i> Signup link</strong>

    <?php if ($slUrl === ''): ?>
        <p class="muted" style="margin:4px 0 8px; font-size:0.85rem;">
            One link for flyers, emails and posts. Visitors can create an account and enroll, or sign in and enroll.
        </p>
        <form method="post" action="/courses/manage.php">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="signup_link_enable">
            <input type="hidden" name="course_id" value="<?= e((string) $course['id']) ?>">
            <button class="btn btn-secondary btn-sm" type="submit"><i class="bi bi-plus-lg"></i> Create signup link</button>
        </form>
    <?php else: ?>
        <div class="signup-link-row">
            <input class="form-control" type="text" id="<?= e($slFieldId) ?>" value="<?= e($slUrl) ?>" readonly
                   aria-label="Signup link for <?= e($course['title']) ?>"<?= $slEnabled ? '' : ' disabled' ?>>
            <?php if ($slEnabled): ?>
                <button class="btn btn-secondary btn-sm" type="button" data-copy-target="<?= e($slFieldId) ?>"
                        title="Copy link"><i class="bi bi-clipboard"></i> Copy</button>
            <?php endif; ?>
        </div>

        <p class="muted" style="margin:0 0 6px; font-size:0.85rem;">
            <?php if (!$slEnabled): ?>
                <i class="bi bi-pause-circle"></i> Turned off. Visitors see that the link is no longer active.
            <?php elseif (!$slPublished): ?>
                <i class="bi bi-exclamation-circle"></i> Works once the course is published.
            <?php elseif (!CourseService::enrollmentOpen($course)): ?>
                <i class="bi bi-hourglass-split"></i> Enrollment is closed, so visitors join the list to be emailed when it opens.
            <?php endif; ?>
        </p>
        <p class="muted" style="margin:0 0 8px; font-size:0.85rem;">
            <?= e((string) (int) ($course['signup_link_enrollments'] ?? 0)) ?> enrolled through this link,
            <?= e((string) (int) ($course['signup_link_signups'] ?? 0)) ?> new accounts,
            <?= e((string) EnrollmentAlertService::countFor((int) $course['id'])) ?> waiting for enrollment to open.
        </p>

        <div style="display:flex; gap:8px; flex-wrap:wrap;">
            <form method="post" action="/courses/manage.php">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="<?= $slEnabled ? 'signup_link_disable' : 'signup_link_enable' ?>">
                <input type="hidden" name="course_id" value="<?= e((string) $course['id']) ?>">
                <button class="btn btn-secondary btn-sm" type="submit">
                    <?php if ($slEnabled): ?>
                        <i class="bi bi-pause-circle"></i> Turn off
                    <?php else: ?>
                        <i class="bi bi-play-circle"></i> Turn on
                    <?php endif; ?>
                </button>
            </form>
            <form method="post" action="/courses/manage.php"
                  data-confirm="Replace the signup link for &quot;<?= e($course['title']) ?>&quot;? The current link stops working right away, including on anything already printed or posted."
                  data-confirm-title="Replace signup link" data-confirm-button="Replace link">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="signup_link_regenerate">
                <input type="hidden" name="course_id" value="<?= e((string) $course['id']) ?>">
                <button class="btn btn-secondary btn-sm" type="submit"><i class="bi bi-arrow-repeat"></i> New link</button>
            </form>
        </div>
    <?php endif; ?>
</div>
