<?php
/**
 * My Courses: certificates earned in courses the learner can no longer open.
 * Expects $uid and $courses (the courses they can reach).
 *
 * Author: Tim Rice
 */

declare(strict_types=1);
if (!defined('APP_ROOT')) { return; }

use Lms\CertificateService;
use Lms\CourseService;
use Lms\Database;
use Lms\GradebookService;

$reachable = array_map(static fn (array $c): int => (int) $c['id'], $courses);
$pastCerts = [];
foreach (CertificateService::listForUser($uid) as $done) {
    $course = in_array((int) $done['course_id'], $reachable, true) ? null : CourseService::getById((int) $done['course_id']);
    if ($course !== null && CertificateService::available($uid, $course)) {
        $pastCerts[] = [
            'course'     => $course,
            'completion' => $done,
            'average'    => GradebookService::averagePercent(GradebookService::forCourse($uid, $course)),
        ];
    }
}
?>

<?php if ($pastCerts !== []): ?>
    <h3 style="margin-top:28px;"><i class="bi bi-award"></i> Your certificates</h3>
    <p class="muted">Courses you completed and are no longer enrolled in. Your certificates are yours to keep.</p>
    <div class="card">
        <?php foreach ($pastCerts as $pc): ?>
            <?php $at = Database::epoch((string) $pc['completion']['completed_at']); ?>
            <div style="display:flex; gap:10px; align-items:center; padding:8px 0; border-bottom:1px solid #eee; flex-wrap:wrap;">
                <span style="flex:1; min-width:180px;">
                    <?= e($pc['course']['title']) ?>
                    <span class="muted" style="font-size:0.85rem;">
                        &middot; completed <?= e($at !== null ? date('F j, Y', $at) : '') ?>
                        &middot; <?= e((string) $pc['completion']['serial']) ?>
                    </span>
                    <?php if ($pc['average'] !== null): ?>
                        <br><span style="font-size:0.9rem;"><i class="bi bi-clipboard-check"></i>
                            Average grade <strong><?= e((string) $pc['average']) ?>%</strong></span>
                    <?php endif; ?>
                </span>
                <a class="btn btn-secondary" href="/courses/certificate.php?c=<?= e(CourseService::publicId($pc['course'])) ?>">
                    <i class="bi bi-download"></i> Download certificate
                </a>
                <?php
                $shareCourse     = $pc['course'];
                $shareCompletion = $pc['completion'];
                require __DIR__ . '/certificate-share.php';
                ?>
            </div>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
