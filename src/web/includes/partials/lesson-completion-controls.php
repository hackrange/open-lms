<?php
/**
 * Complete / un-complete controls for a manual (non-assessment) lesson.
 * Expects: $lessonId (int), $lessonCompleted (bool), $nav (array with 'next'),
 * and optionally $offerNext (bool) to show a Next button / "and continue" label.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);
if (!defined('APP_ROOT')) { return; }

$offerNext = $offerNext ?? false;
?>
<?php if ($lessonCompleted): ?>
    <span class="muted" style="display:inline-flex; align-items:center; gap:6px;">
        <i class="bi bi-check2-circle" style="color:#1a7f37;"></i> Completed
    </span>
    <form method="post" action="<?= e(lessonUrl($lessonId)) ?>" style="display:inline;">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="uncomplete">
        <button class="btn btn-secondary" type="submit">
            <i class="bi bi-arrow-counterclockwise"></i> Mark as incomplete
        </button>
    </form>
    <?php if ($offerNext && $nav['next'] !== null): ?>
        <a class="btn" href="<?= e(lessonUrl($nav['next'])) ?>">
            Next <i class="bi bi-arrow-right"></i>
        </a>
    <?php endif; ?>
<?php else: ?>
    <form method="post" action="<?= e(lessonUrl($lessonId)) ?>" style="display:inline;">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="complete">
        <button class="btn" type="submit">
            <i class="bi bi-check2-circle"></i>
            <?= ($offerNext && $nav['next'] !== null) ? 'Complete and continue' : 'Complete lesson' ?>
        </button>
    </form>
<?php endif; ?>
