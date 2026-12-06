<?php
/**
 * Group course analytics: progress through each assigned course, quiet
 * members, and assessment scores. Progress is measured against group
 * membership, not the enrollments table.
 *
 * Expects $editId, $groupCourses, $groupMemberIds and $viewUrl.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);
if (!defined('APP_ROOT')) { return; }

use Lms\GroupReportService;
use Lms\CourseAnalyticsService;
use Lms\EngagementService;

require_once APP_ROOT . '/includes/partials/charts.php';

$progress = GroupReportService::courseProgress($editId);
$riskDays = (int) ($_GET['risk_days'] ?? 14);
$riskDays = max(1, min(365, $riskDays));
$inactive = GroupReportService::inactiveMembers($editId, $riskDays);

// Optional drill-down into one course; ids not assigned to this group are ignored.
$courseIds = array_map(static fn ($c) => (int) $c['id'], $groupCourses);
$drillId   = (int) ($_GET['course'] ?? 0);
$drill     = in_array($drillId, $courseIds, true)
    ? $groupCourses[array_search($drillId, $courseIds, true)]
    : null;
?>

<div class="card" style="margin-bottom:18px;">
    <h3><i class="bi bi-funnel"></i> Course progress</h3>
    <?php if ($progress === []): ?>
        <p class="muted">No course is assigned to this group yet.</p>
    <?php else: ?>
        <div style="overflow-x:auto;">
        <table class="table" style="width:100%;">
            <thead><tr>
                <th>Course</th><th>Lessons</th><th>Started</th><th>Finished</th>
                <th>Average progress</th><th></th>
            </tr></thead>
            <tbody>
            <?php foreach ($progress as $p): ?>
                <tr>
                    <td><?= e((string) $p['course']['title']) ?></td>
                    <td><?= e((string) $p['lessons']) ?></td>
                    <td><?= e((string) $p['started']) ?> of <?= e((string) $p['members']) ?></td>
                    <td><?= e((string) $p['completed']) ?> of <?= e((string) $p['members']) ?></td>
                    <td>
                        <?= render_mini_bar((float) $p['avg_percent'], 100.0, $p['avg_percent'] . '%') ?>
                        <span style="margin-left:8px;"><?= e((string) $p['avg_percent']) ?>%</span>
                    </td>
                    <td>
                        <a class="btn btn-secondary"
                           href="<?= e($viewUrl('analytics')) ?>&course=<?= e((string) $p['course']['id']) ?>">Details</a>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    <?php endif; ?>
</div>

<?php if ($drill !== null): ?>
    <?php
    $avgHours = CourseAnalyticsService::avgHoursToComplete($drillId, $groupMemberIds);
    $quizzes  = CourseAnalyticsService::quizStats($drillId, $groupMemberIds);
    ?>
    <div class="card" style="margin-bottom:18px;">
        <h3><i class="bi bi-graph-up-arrow"></i> <?= e((string) $drill['title']) ?></h3>
        <p>
            <span class="muted">Average time to complete:</span>
            <strong><?= $avgHours !== null
                ? e(EngagementService::humanDuration((int) round($avgHours * 3600)))
                : 'no completions in this group yet' ?></strong>
        </p>

        <h4 style="margin-top:18px;">Assessment scores</h4>
        <?php if ($quizzes === []): ?>
            <p class="muted">No member of this group has submitted a graded assessment on this course yet.</p>
        <?php else: ?>
            <?php foreach ($quizzes as $q): ?>
                <?php
                $buckets = CourseAnalyticsService::scoreBuckets((int) $q['id'], $groupMemberIds);
                $bars = [
                    ['label' => '<60',   'value' => $buckets['b0'],  'caption' => $buckets['b0'] . ' members under 60%'],
                    ['label' => '60-69', 'value' => $buckets['b60'], 'caption' => $buckets['b60'] . ' members 60-69%'],
                    ['label' => '70-79', 'value' => $buckets['b70'], 'caption' => $buckets['b70'] . ' members 70-79%'],
                    ['label' => '80-89', 'value' => $buckets['b80'], 'caption' => $buckets['b80'] . ' members 80-89%'],
                    ['label' => '90+',   'value' => $buckets['b90'], 'caption' => $buckets['b90'] . ' members 90%+'],
                ];
                ?>
                <div style="margin:14px 0; padding:12px; border:1px solid var(--border); border-radius:var(--radius);">
                    <div style="display:flex; justify-content:space-between; flex-wrap:wrap; gap:8px;">
                        <strong><?= e((string) $q['title']) ?> <span class="muted">(<?= e((string) $q['lesson_type']) ?>)</span></strong>
                        <span class="muted">
                            <?= e((string) $q['attempts']) ?> attempts,
                            avg <?= $q['avg_pct'] !== null ? e((string) (int) round((float) $q['avg_pct'])) : '0' ?>%
                        </span>
                    </div>
                    <?= render_bar_chart($bars, 160) ?>

                    <?php $questions = CourseAnalyticsService::questionDifficulty((int) $q['id'], $groupMemberIds); ?>
                    <?php if ($questions !== []): ?>
                        <table class="table" style="width:100%; margin-top:8px;">
                            <thead><tr><th>Question</th><th>Answers</th><th>Correct rate</th></tr></thead>
                            <tbody>
                            <?php foreach ($questions as $qq): ?>
                                <tr>
                                    <td><?= e(mb_strimwidth((string) $qq['prompt'], 0, 80, '...')) ?></td>
                                    <td><?= e((string) $qq['answered']) ?></td>
                                    <td>
                                        <?php if ($qq['correct_rate'] === null): ?>
                                            <span class="muted">manually graded</span>
                                        <?php else: ?>
                                            <?= e((string) (int) round((float) $qq['correct_rate'] * 100)) ?>%
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
<?php endif; ?>

<div class="card">
    <h3><i class="bi bi-person-exclamation"></i> Members who have gone quiet</h3>
    <nav class="subnav" aria-label="Inactivity window">
        <?php foreach ([7 => 'No sign-in for 7 days', 14 => '14 days', 30 => '30 days'] as $d => $label): ?>
            <a class="subnav-link<?= $riskDays === $d ? ' active' : '' ?>"
               href="<?= e($viewUrl('analytics')) ?><?= $drill !== null ? '&course=' . e((string) $drillId) : '' ?>&risk_days=<?= e((string) $d) ?>"><?= e($label) ?></a>
        <?php endforeach; ?>
    </nav>
    <?php if ($inactive === []): ?>
        <p class="muted">Every member has signed in within the last <?= e((string) $riskDays) ?> days.</p>
    <?php else: ?>
        <table class="table" style="width:100%;">
            <thead><tr><th>Member</th><th>Last signed in</th></tr></thead>
            <tbody>
            <?php foreach ($inactive as $m): ?>
                <tr>
                    <td><?= e($m['full_name'] ?: $m['username']) ?> <span class="muted">(<?= e((string) $m['username']) ?>)</span></td>
                    <td class="muted">
                        <?= $m['last_login_at'] !== null
                            ? e(fmtDateTime((string) $m['last_login_at'], 'M j, Y'))
                            : 'never' ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>
