<?php
/**
 * User editor: force a course complete for this learner on a chosen date.
 * Expects $editId. Administrators only; users.php enforces that.
 *
 * Author: Tim Rice
 *
 * Lists every course the learner can reach, directly or through a group.
 */

declare(strict_types=1);
if (!defined('APP_ROOT')) { return; }

use Lms\CertificateService;
use Lms\Database;
use Lms\EnrollmentService;
use Lms\LessonService;

$forceCourses = EnrollmentService::listUserCourses($editId);
$today        = date('Y-m-d');
?>

<?php if ($forceCourses !== []): ?>
    <hr style="margin:16px 0; border:0; border-top:1px solid var(--border);">
    <h4 style="margin:0 0 6px;"><i class="bi bi-check2-all"></i> Force completion</h4>
    <p class="muted" style="margin-top:0;">Marks every published lesson complete on the chosen date, records a 100% graded attempt on every quiz,
        exam, and assignment, and issues the certificate dated that day. Earlier attempts are kept. No email is sent; use Email certificate to send the learner theirs.</p>
    <?php foreach ($forceCourses as $fc): ?>
        <?php
        $fp = LessonService::courseProgress($editId, (int) $fc['id']);
        // Default to the completion date already on record.
        $fcDone = CertificateService::getCompletion($editId, (int) $fc['id']);
        $fcAt   = $fcDone !== null ? Database::epoch((string) $fcDone['completed_at']) : null;
        $fcDay  = $fcAt !== null ? date('Y-m-d', $fcAt) : $today;
        ?>
        <div style="display:flex; gap:8px; align-items:center; padding:6px 0; border-bottom:1px solid #eee; flex-wrap:wrap;">
            <span style="flex:1; min-width:160px;">
                <?= e($fc['title']) ?>
                <span class="muted" style="font-size:0.8rem;">(<?= e((string) $fp['percent']) ?>% complete)</span>
            </span>
            <form method="post" action="/admin/users.php?edit=<?= e((string) $editId) ?>"
                  style="display:flex; gap:6px; align-items:center; margin:0;"
                  data-confirm="Mark every lesson in &quot;<?= e($fc['title']) ?>&quot; complete and every quiz and exam at 100% for this learner?"
                  data-confirm-title="Force completion" data-confirm-button="Mark completed" data-confirm-danger>
                <?= csrfField() ?>
                <input type="hidden" name="action" value="force_complete">
                <input type="hidden" name="user_id" value="<?= e((string) $editId) ?>">
                <input type="hidden" name="course_id" value="<?= e((string) $fc['id']) ?>">
                <input class="form-control" type="date" name="completed_on" style="max-width:180px;"
                       value="<?= e($fcDay) ?>" max="<?= e($today) ?>" required>
                <button class="btn btn-secondary" type="submit" title="Mark this course completed on this date">
                    <i class="bi bi-check2-all"></i> Mark Force Completed
                </button>
            </form>
            <?php if ($fcDone !== null && CertificateService::available($editId, $fc)): ?>
                <form method="post" action="/admin/users.php?edit=<?= e((string) $editId) ?>" style="margin:0;"
                      data-confirm="Email this learner their certificate for &quot;<?= e($fc['title']) ?>&quot;?"
                      data-confirm-title="Email certificate" data-confirm-button="Send">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="email_certificate">
                    <input type="hidden" name="user_id" value="<?= e((string) $editId) ?>">
                    <input type="hidden" name="course_id" value="<?= e((string) $fc['id']) ?>">
                    <button class="btn btn-secondary" type="submit" title="Email the learner their certificate as a PDF">
                        <i class="bi bi-envelope"></i> Email certificate
                    </button>
                </form>
                <a class="btn btn-secondary" title="Download this learner's certificate as a PDF"
                   href="/admin/users.php?export=certificate&amp;user_id=<?= e((string) $editId) ?>&amp;course_id=<?= e((string) $fc['id']) ?>">
                    <i class="bi bi-download"></i> Download
                </a>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>
<?php endif; ?>
