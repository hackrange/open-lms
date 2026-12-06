<?php
/**
 * Gradebook for an assessment lesson: review submissions and grade essay and
 * assignment answers manually.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Acl;
use Lms\Security;
use Lms\Database;
use Lms\CourseService;
use Lms\LessonService;
use Lms\AssessmentService;
use Lms\CertificateService;
use Lms\AuditLog;

$user = Acl::requireAuth();
$uid  = (int) $user['id'];

$lesson = LessonService::getByPublicId((string) ($_GET['c'] ?? ''));
if ($lesson === null) {
    http_response_code(404);
    exit('Lesson not found.');
}
$course = CourseService::getById((int) $lesson['course_id']);
if ($course === null || !CourseService::canManage($uid, $course)) {
    http_response_code(403);
    exit('You do not have permission to grade this lesson.');
}
$lessonId = (int) $lesson['id'];
$lessonToken = LessonService::publicId($lesson);
$type     = (string) $lesson['lesson_type'];

$notice = '';
$error  = '';
$openMessage = 'This attempt is still in progress. It can be graded once the learner submits it or its time runs out.';
// The word for this lesson in messages: quiz, exam, survey or assignment.
$typeWord = in_array($type, ['quiz', 'exam', 'survey', 'assignment'], true) ? $type : 'lesson';

// Hands-on exam results are read-only here.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $type !== 'rhel_exam') {
    Security::requireCsrf();
    if (($_POST['action'] ?? '') === 'grade') {
        $subId = (int) ($_POST['submission_id'] ?? 0);
        $sub   = AssessmentService::getSubmission($subId);
        // The submission must belong to this lesson.
        if ($sub && (int) $sub['lesson_id'] === $lessonId && AssessmentService::isOpen($sub)) {
            $error = $openMessage;
        } elseif ($sub && (int) $sub['lesson_id'] === $lessonId) {
            foreach ((array) ($_POST['points'] ?? []) as $answerId => $pts) {
                $fb = (string) ($_POST['feedback'][$answerId] ?? '');
                AssessmentService::gradeAnswer($subId, (int) $answerId, (float) $pts, $fb);
            }
            AssessmentService::finalizeGrade($subId, $uid);
            // Grading can be the learner's last step.
            CertificateService::recordIfComplete((int) $sub['user_id'], $course);
            $notice = 'Grade saved.';
        }
    }
    // Manual overall score; same lesson check.
    if (($_POST['action'] ?? '') === 'set_score') {
        $subId = (int) ($_POST['submission_id'] ?? 0);
        $sub   = AssessmentService::getSubmission($subId);
        if ($sub && (int) $sub['lesson_id'] === $lessonId && AssessmentService::isOpen($sub)) {
            $error = $openMessage;
        } elseif ($sub && (int) $sub['lesson_id'] === $lessonId) {
            $set = AssessmentService::setScore($subId, (float) ($_POST['score'] ?? 0), $uid);
            CertificateService::revokeIfIncomplete((int) $sub['user_id'], $course);
            CertificateService::recordIfComplete((int) $sub['user_id'], $course);
            $notice = 'Grade updated to ' . rtrim(rtrim(number_format($set, 2), '0'), '.') . '.';
        }
    }
    // Scoped to this lesson id, so a forged user id only clears work on this lesson.
    if (($_POST['action'] ?? '') === 'reset_user') {
        $targetUser = (int) ($_POST['user_id'] ?? 0);
        if ($targetUser > 0) {
            $removed = AssessmentService::resetForUser($lessonId, $targetUser);
            CertificateService::revokeIfIncomplete($targetUser, $course);
            AuditLog::record('assessment_reset_user', $uid, 'lesson', $lessonId, 'user:' . $targetUser);
            $notice = 'Reset ' . $removed . ' attempt' . ($removed === 1 ? '' : 's') . ' for this learner.';
        }
    }
}

$viewSubId = (int) ($_GET['submission'] ?? 0);
$viewSub   = $viewSubId > 0 ? AssessmentService::getSubmission($viewSubId) : null;
if ($viewSub && (int) $viewSub['lesson_id'] !== $lessonId) {
    $viewSub = null; // do not leak other lessons' submissions
}

$pageTitle   = 'Gradebook: ' . $lesson['title'];
$currentPage = 'gradebooks';
require __DIR__ . '/../includes/layout/header.php';
?>

<p class="muted">
    <a href="<?= e(lessonUrl($lessonId)) ?>"><i class="bi bi-arrow-left"></i> Back to lesson</a>
</p>
<?php if ($notice !== ''): ?><div class="alert alert-success"><?= e($notice) ?></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="alert alert-error"><?= e($error) ?></div><?php endif; ?>

<?php if ($type === 'rhel_exam'): ?>
    <?php require APP_ROOT . '/includes/partials/exam-results.php'; ?>
<?php elseif ($type === 'survey'): ?>
    <?php $agg = AssessmentService::aggregateResponses($lessonId); ?>
    <div class="card">
        <h3><i class="bi bi-bar-chart"></i> Survey results</h3>
        <p class="muted"><?= e((string) $agg['respondents']) ?> respondent<?= (int) $agg['respondents'] === 1 ? '' : 's' ?>.</p>
        <?php if ($agg['questions'] === []): ?>
            <p class="muted">This survey has no questions yet.</p>
        <?php endif; ?>
        <?php foreach ($agg['questions'] as $i => $q): ?>
            <div style="margin-bottom:18px; padding-bottom:12px; border-bottom:1px solid var(--border);">
                <p><strong>Q<?= e((string) ($i + 1)) ?>.</strong> <?= nl2br(e((string) $q['prompt'])) ?></p>
                <?php if (isset($q['options'])): ?>
                    <?php $total = 0; foreach ($q['options'] as $o) { $total += (int) $o['count']; } ?>
                    <?php foreach ($q['options'] as $o): $count = (int) $o['count']; $pct = $total > 0 ? (int) round($count / $total * 100) : 0; ?>
                        <div style="margin:4px 0;">
                            <div style="display:flex; justify-content:space-between;">
                                <span><?= e((string) $o['label']) ?></span>
                                <span class="muted"><?= e((string) $count) ?> (<?= e((string) $pct) ?>%)</span>
                            </div>
                            <div style="background:var(--box); border-radius:4px; height:10px; overflow:hidden;">
                                <div style="width:<?= e((string) $pct) ?>%; height:100%; background:var(--brand);"></div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php elseif (($q['texts'] ?? []) === []): ?>
                    <p class="muted">No responses.</p>
                <?php else: ?>
                    <?php foreach ($q['texts'] as $t): ?>
                        <div class="card" style="background:var(--box); margin:6px 0;"><?= nl2br(e((string) $t)) ?></div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    </div>
<?php elseif ($viewSub !== null && AssessmentService::isOpen($viewSub)): ?>
    <div class="card">
        <div class="alert alert-info"><?= e($openMessage) ?></div>
        <p><a href="/lessons/gradebook.php?c=<?= e($lessonToken) ?>"><i class="bi bi-arrow-left"></i> Back to submissions</a></p>
    </div>
<?php elseif ($viewSub !== null): ?>
    <?php
    $questions = [];
    foreach (AssessmentService::listQuestions($lessonId) as $q) {
        $questions[(int) $q['id']] = $q;
    }
    $answers = AssessmentService::answers($viewSubId);
    ?>
    <div class="card">
        <h3>Submission by
            <?= e((string) Database::run('SELECT COALESCE(full_name, username) FROM users WHERE id = ?', [(int) $viewSub['user_id']])->fetchColumn()) ?>
        </h3>
        <form method="post" action="/lessons/gradebook.php?c=<?= e($lessonToken) ?>&submission=<?= e((string) $viewSubId) ?>">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="grade">
            <input type="hidden" name="submission_id" value="<?= e((string) $viewSubId) ?>">
            <?php foreach ($answers as $a): ?>
                <?php $q = $questions[(int) $a['question_id']] ?? null; if (!$q) { continue; } ?>
                <div style="margin-bottom:16px; padding-bottom:12px; border-bottom:1px solid var(--border);">
                    <p><strong><?= e((string) $q['prompt']) ?></strong>
                        <span class="muted">(max <?= e((string) $q['points']) ?>)</span></p>

                    <p class="muted">Answer:</p>
                    <?php if (in_array($q['qtype'], ['single_choice', 'multiple_choice', 'true_false'], true)): ?>
                        <?php
                        $selIds = array_filter(array_map('intval', explode(',', (string) $a['selected_option_ids'])));
                        $labels = [];
                        foreach ($q['options'] as $o) { if (in_array((int) $o['id'], $selIds, true)) { $labels[] = $o['label']; } }
                        ?>
                        <p><?= e(implode(', ', $labels)) ?: '<span class="muted">no answer</span>' ?>
                            <?php if ($a['is_correct'] !== null): ?>
                                <?= (int) $a['is_correct'] === 1 ? '<i class="bi bi-check-circle-fill" style="color:var(--success)"></i>' : '<i class="bi bi-x-circle-fill" style="color:var(--brand)"></i>' ?>
                            <?php endif; ?>
                        </p>
                    <?php else: ?>
                        <div class="card" style="background:var(--box);"><?= nl2br(e((string) $a['answer_text'])) ?: '<span class="muted">no text</span>' ?></div>
                        <?php if (!empty($a['answer_media_id'])): ?>
                            <p><a href="<?= e(mediaUrl((int) $a['answer_media_id'], true)) ?>"><i class="bi bi-paperclip"></i> Download attachment</a></p>
                        <?php endif; ?>
                    <?php endif; ?>

                    <div style="display:flex; gap:12px; align-items:end; margin-top:8px;">
                        <div class="form-group" style="margin:0;">
                            <label>Points awarded</label>
                            <input class="form-control" type="number" step="0.5" min="0" max="<?= e((string) $q['points']) ?>"
                                   name="points[<?= e((string) $a['id']) ?>]"
                                   value="<?= e($a['points_awarded'] !== null ? (string) $a['points_awarded'] : '0') ?>" style="max-width:120px;">
                        </div>
                        <div class="form-group" style="flex:1; margin:0;">
                            <label>Feedback</label>
                            <input class="form-control" type="text" name="feedback[<?= e((string) $a['id']) ?>]"
                                   value="<?= e((string) ($a['feedback'] ?? '')) ?>">
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
            <button class="btn" type="submit"><i class="bi bi-check2-circle"></i> Save grade</button>
        </form>
    </div>
<?php else: ?>
    <div class="card">
        <h3><i class="bi bi-table"></i> Submissions</h3>
        <?php $subs = AssessmentService::listSubmissions($lessonId); ?>
        <?php if ($subs === []): ?>
            <p class="muted">No submissions yet.</p>
        <?php else: ?>
            <table style="width:100%; border-collapse:collapse;">
                <tr style="text-align:left; border-bottom:2px solid var(--border);">
                    <th>Student</th><th>Attempt</th><th>Status</th><th>Score</th><th>Submitted</th><th></th>
                </tr>
                <?php foreach ($subs as $s): ?>
                    <tr style="border-bottom:1px solid #eee;">
                        <td style="padding:6px 0;"><?= e($s['full_name'] ?: $s['username']) ?></td>
                        <td><?= e((string) $s['attempt_no']) ?></td>
                        <td><?= e((string) $s['status']) ?></td>
                        <td>
                            <?php if ($s['max_score'] !== null): ?>
                                <form method="post" action="/lessons/gradebook.php?c=<?= e($lessonToken) ?>"
                                      style="display:inline-flex; align-items:center; gap:4px;">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="set_score">
                                    <input type="hidden" name="submission_id" value="<?= e((string) $s['id']) ?>">
                                    <input class="form-control" type="number" step="0.5" min="0" max="<?= e((string) $s['max_score']) ?>"
                                           name="score" value="<?= e((string) (float) $s['score']) ?>"
                                           style="width:74px; padding:2px 6px;" title="Set score manually">
                                    <span class="muted">/ <?= e((string) (float) $s['max_score']) ?></span>
                                    <button class="btn btn-secondary" type="submit" title="Update grade"
                                            style="padding:2px 8px;"><i class="bi bi-check-lg"></i></button>
                                </form>
                            <?php else: ?>
                                <span class="muted">-</span>
                            <?php endif; ?>
                        </td>
                        <td class="muted"><?= e(fmtDateTime($s['submitted_at'] ?? null)) ?></td>
                        <td style="text-align:right; white-space:nowrap;">
                            <?php if (AssessmentService::isOpen($s)): ?>
                                <span class="muted" title="<?= e($openMessage) ?>">In progress</span>
                            <?php else: ?>
                                <a href="/lessons/gradebook.php?c=<?= e($lessonToken) ?>&submission=<?= e((string) $s['id']) ?>">Grade</a>
                            <?php endif; ?>
                            <form method="post" action="/lessons/gradebook.php?c=<?= e($lessonToken) ?>" style="display:inline; margin-left:8px;"
                                  data-confirm="Reset all attempts at this <?= e($typeWord) ?> for <?= e($s['full_name'] ?: $s['username']) ?>? This deletes their submissions and scores and cannot be undone." data-confirm-danger>
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="reset_user">
                                <input type="hidden" name="user_id" value="<?= e((string) $s['user_id']) ?>">
                                <button class="btn btn-secondary" type="submit" title="Reset this learner's attempts"><i class="bi bi-arrow-counterclockwise"></i></button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </table>
        <?php endif; ?>
    </div>
<?php endif; ?>

<?php require __DIR__ . '/../includes/layout/footer.php'; ?>
