<?php
/**
 * "Tell me when this reopens" for a course whose enrollment window is shut,
 * or the standing request and a way to withdraw it.
 *
 * Expects: $course (array), $uid (int), $eaReturn (string) the path to come
 * back to after the post.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);
if (!defined('APP_ROOT')) { return; }

use Lms\CourseService;
use Lms\EnrollmentAlertService;

// A caller may preset $eaWaiting from a batch lookup.
$eaWaiting = $eaWaiting ?? EnrollmentAlertService::isWaiting($uid, (int) $course['id']);
?>
<form method="post" action="/courses/enrollment-alert.php" style="margin-top:8px;">
    <?= csrfField() ?>
    <input type="hidden" name="course_token" value="<?= e(CourseService::publicId($course)) ?>">
    <input type="hidden" name="return" value="<?= e($eaReturn) ?>">
    <?php if ($eaWaiting): ?>
        <input type="hidden" name="action" value="stop">
        <p class="muted" style="margin:0 0 6px;"><i class="bi bi-bell-fill"></i>
            We will email you when enrollment opens.</p>
        <button class="btn btn-secondary btn-sm" type="submit">No longer interested</button>
    <?php else: ?>
        <input type="hidden" name="action" value="watch">
        <button class="btn btn-secondary btn-sm" type="submit">
            <i class="bi bi-bell"></i> Email me when enrollment opens
        </button>
    <?php endif; ?>
</form>
