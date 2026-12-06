<?php
/**
 * The learner's own gradebook: every graded assessment in their courses, with
 * the score, the pass mark, and what is still outstanding.
 *
 * Author: Tim Rice
 *
 * Always the session user's own grades; a manager sees a learner's gradebook
 * through impersonation, which is audited.
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Acl;
use Lms\CertificateService;
use Lms\CourseService;
use Lms\GradebookService;

$user = Acl::requireAuth();
$uid  = (int) $user['id'];

// Includes completed courses the learner has since left.
$gradebook = GradebookService::forUser($uid);

$pageTitle   = 'My Grades';
$currentPage = 'my-grades';
require __DIR__ . '/../includes/layout/header.php';

/** Colour a percentage by whether it cleared the pass mark. */
$scoreColor = static function (?bool $passed): string {
    if ($passed === null) {
        return 'var(--muted)';
    }
    return $passed ? 'var(--success)' : '#8b0500';
};
?>

<h2><i class="bi bi-clipboard-data"></i> My Grades</h2>

<?php if ($gradebook === []): ?>
    <div class="alert alert-info">
        <i class="bi bi-info-circle"></i> Nothing to grade yet. Your quizzes, exams, and assignments will
        appear here as soon as your courses include them.
    </div>
    <p><a class="btn btn-secondary" href="/courses/my-courses.php">Go to My Courses</a></p>
<?php else: ?>
    <p class="muted">Your score on every graded quiz, exam, and assignment. Work that has not been graded
        yet does not count toward a course total.</p>

    <?php foreach ($gradebook as $entry): ?>
        <?php
        $course   = $entry['course'];
        $progress = $entry['progress'];
        $average  = GradebookService::averagePercent($entry);
        ?>
        <div class="card" style="margin-bottom:18px;">
            <div style="display:flex; align-items:baseline; justify-content:space-between; gap:12px; flex-wrap:wrap;">
                <h3 style="margin:0;">
                    <?php if ($entry['enrolled']): ?>
                        <a href="<?= e(courseUrl($course)) ?>"><?= e($course['title']) ?></a>
                    <?php else: ?>
                        <?= e($course['title']) ?>
                        <span class="muted" style="font-size:0.8rem; font-weight:normal;">(completed, no longer enrolled)</span>
                    <?php endif; ?>
                </h3>
                <div style="display:flex; gap:14px; align-items:baseline; flex-wrap:wrap;">
                    <span class="muted"><?= e((string) $progress['completed']) ?> / <?= e((string) $progress['total']) ?> lessons</span>
                    <?php if ($average !== null): ?>
                        <strong style="font-size:1.1rem;" title="The average of your score on each graded assessment">
                            Average grade <?= e((string) $average) ?>%
                            <span class="muted" style="font-weight:normal; font-size:0.85rem;">
                                (<?= e(rtrim(rtrim(number_format($entry['earned'], 1), '0'), '.')) ?>
                                of <?= e(rtrim(rtrim(number_format($entry['possible'], 1), '0'), '.')) ?> points)
                            </span>
                        </strong>
                    <?php else: ?>
                        <span class="muted">No graded work yet</span>
                    <?php endif; ?>
                    <?php if ($entry['certificate']): ?>
                        <a class="btn btn-secondary" href="/courses/certificate.php?c=<?= e(CourseService::publicId($course)) ?>">
                            <i class="bi bi-award"></i> Certificate</a>
                        <?php
                        $shareCourse     = $course;
                        $shareCompletion = CertificateService::getCompletion($uid, (int) $course['id']) ?? [];
                        require __DIR__ . '/../includes/partials/certificate-share.php';
                        ?>
                    <?php endif; ?>
                </div>
            </div>

            <div style="overflow-x:auto;">
            <table style="width:100%; margin-top:14px; border-collapse:collapse;">
                <tr style="text-align:left; border-bottom:2px solid var(--border);">
                    <th style="padding:6px 0;">Assessment</th>
                    <th style="padding:6px 8px;">Chapter</th>
                    <th style="padding:6px 8px;">Score</th>
                    <th style="padding:6px 8px;">Pass mark</th>
                    <th style="padding:6px 8px;">Attempts</th>
                    <th style="padding:6px 0;">Status</th>
                </tr>
                <?php foreach ($entry['items'] as $item): ?>
                    <?php $lesson = $item['lesson']; ?>
                    <tr style="border-bottom:1px solid #eee;">
                        <td style="padding:8px 0;">
                            <?php if ($item['state'] === 'locked'): ?>
                                <span class="muted"><i class="bi bi-lock"></i> <?= e($lesson['title']) ?></span>
                            <?php else: ?>
                                <?php if ($entry['enrolled']): ?>
                                    <a href="<?= e(lessonUrl($lesson)) ?>"><?= e($lesson['title']) ?></a>
                                <?php else: ?>
                                    <?= e($lesson['title']) ?>
                                <?php endif; ?>
                            <?php endif; ?>
                            <span class="muted" style="font-size:0.8rem;">
                                (<?= e(Lms\LessonService::TYPES[$lesson['lesson_type']] ?? $lesson['lesson_type']) ?>)
                            </span>
                        </td>
                        <td class="muted" style="padding:8px;"><?= e($item['chapter']) ?></td>
                        <td style="padding:8px; color:<?= e($scoreColor($item['passed'])) ?>; font-weight:600;">
                            <?php if ($item['state'] === 'graded'): ?>
                                <?= e((string) $item['percent']) ?>%
                                <span class="muted" style="font-weight:normal; font-size:0.85rem;">
                                    (<?= e(rtrim(rtrim(number_format($item['score'], 1), '0'), '.')) ?>
                                    / <?= e(rtrim(rtrim(number_format($item['max'], 1), '0'), '.')) ?>)
                                </span>
                            <?php else: ?>
                                <span class="muted">&mdash;</span>
                            <?php endif; ?>
                        </td>
                        <td class="muted" style="padding:8px;">
                            <?= $item['pass_mark'] > 0 ? e((string) $item['pass_mark']) . '%' : 'None' ?>
                        </td>
                        <td class="muted" style="padding:8px;">
                            <?= e((string) $item['attempts']) ?><?= $item['attempts_allowed'] > 0 ? ' / ' . e((string) $item['attempts_allowed']) : '' ?>
                        </td>
                        <td style="padding:8px 0;">
                            <?php if ($item['state'] === 'graded'): ?>
                                <?php if ($item['passed']): ?>
                                    <span style="color:var(--success);"><i class="bi bi-check-circle-fill"></i> Passed</span>
                                <?php else: ?>
                                    <span style="color:#8b0500;"><i class="bi bi-x-circle-fill"></i> Not passed</span>
                                <?php endif; ?>
                                <?php if ($item['submitted_at'] !== null): ?>
                                    <br><span class="muted" style="font-size:0.8rem;"><?= e(fmtDateTime($item['submitted_at'], 'M j, Y')) ?></span>
                                <?php endif; ?>
                            <?php elseif ($item['state'] === 'locked' && $item['lock_label'] !== ''): ?>
                                <span class="muted"><?= e((string) $item['lock_label']) ?></span>
                            <?php else: ?>
                                <span class="muted"><?= e(GradebookService::stateLabel($item['state'])) ?></span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </table>
            </div>
        </div>
    <?php endforeach; ?>
<?php endif; ?>

<?php require __DIR__ . '/../includes/layout/footer.php'; ?>
