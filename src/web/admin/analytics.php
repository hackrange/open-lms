<?php
/**
 * Course analytics: completion funnels, time to complete, assessment score
 * distributions, question difficulty, and at-risk learners.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Acl;
use Lms\CourseService;
use Lms\Database;
use Lms\EnrollmentService;
use Lms\LessonService;
use Lms\CourseAnalyticsService;
use Lms\EngagementService;
use Lms\ReportAudience;
use Lms\Security;

$actor = Acl::requirePermission('report.view');
$uid   = (int) $actor['id'];

// Non-admins (instructors) see only the courses they are assigned to.
$scope = CourseService::reportScope($uid);

// Unenrolling needs course.edit, and each posted pair is re-checked with
// canManage() for that course.
$canUnenroll = Acl::isAdmin($uid) || Acl::hasPermission($uid, 'course.edit');
$error       = '';
$notice      = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Security::requireCsrf();
    if ((string) ($_POST['action'] ?? '') === 'unenroll') {
        // row button posts one pair; the toolbar posts every checked row
        $one   = trim((string) ($_POST['one'] ?? ''));
        $pairs = $one !== '' ? [$one] : array_map('strval', (array) ($_POST['pair'] ?? []));

        $dropped = 0;
        $denied  = 0;
        foreach (array_unique($pairs) as $pair) {
            [$targetUser, $targetCourse] = array_pad(explode(':', $pair, 2), 2, '');
            $targetUser   = (int) $targetUser;
            $targetCourse = (int) $targetCourse;
            if ($targetUser <= 0 || $targetCourse <= 0) {
                continue;
            }
            $target = CourseService::getById($targetCourse);
            if ($target === null || !CourseService::canManage($uid, $target)) {
                $denied++;
                continue;
            }
            EnrollmentService::drop($targetUser, $targetCourse, $uid);
            $dropped++;
        }

        if ($dropped > 0) {
            $notice = $dropped === 1
                ? 'Unenrolled 1 learner.'
                : 'Unenrolled ' . $dropped . ' learners.';
        }
        if ($denied > 0) {
            $error = 'Skipped ' . $denied . ' ' . ($denied === 1 ? 'enrollment' : 'enrollments')
                . ' in courses you do not manage.';
        }
        if ($dropped === 0 && $denied === 0) {
            $error = 'No learners were selected.';
        }
    }
}

// Optional audience filter (one user or a student group), within scope only.
$atype = (string) ($_GET['atype'] ?? '');
$aid   = (int) ($_GET['aid'] ?? 0);
$audienceLabel = ReportAudience::describe($atype ?: null, $aid, $scope);
if ($audienceLabel === null) {
    $atype = '';
    $aid   = 0;
}
$userIds    = $aid > 0 ? ReportAudience::resolve($atype ?: null, $aid) : null;
$audienceQs = $aid > 0 ? '&atype=' . rawurlencode($atype) . '&aid=' . $aid : '';

$funnel   = CourseAnalyticsService::courseFunnel($scope, $userIds);
$riskDays = max(1, min(365, (int) ($_GET['risk_days'] ?? 14)));
$risk     = CourseAnalyticsService::atRisk($riskDays, 100, $scope, $userIds);

// Optional drill-down into one course; must be inside the actor's scope.
$courseId = (int) ($_GET['course'] ?? 0);
$course   = $courseId > 0 ? CourseService::getById($courseId) : null;
if ($course !== null && $scope !== null && !in_array((int) $course['id'], $scope, true)) {
    $course = null;
}

require_once __DIR__ . '/../includes/partials/charts.php';

$pageTitle   = 'Course analytics';
$currentPage = 'analytics';
require __DIR__ . '/../includes/layout/header.php';
?>

<nav class="subnav" aria-label="Report type">
    <a class="subnav-link" href="/admin/reports.php">Engagement</a>
    <a class="subnav-link active" href="/admin/analytics.php">Course analytics</a>
</nav>

<?php if ($error !== ''): ?><div class="alert alert-error"><?= e($error) ?></div><?php endif; ?>
<?php if ($notice !== ''): ?><div class="alert alert-success"><?= e($notice) ?></div><?php endif; ?>

<?php
$formAction   = '/admin/analytics.php';
$hiddenParams = array_filter(['course' => $courseId, 'risk_days' => $riskDays], static fn ($v) => $v > 0);
$audienceType = $atype ?: null;
$audienceId   = $aid;
require __DIR__ . '/../includes/partials/report-audience-filter.php';
?>

<!-- Completion funnel across all published courses -->
<div class="card" style="margin-bottom:18px;">
    <h3><i class="bi bi-funnel"></i> Completion funnel</h3>
    <?php if ($funnel === []): ?>
        <p class="muted">No published courses yet.</p>
    <?php else: ?>
        <div style="overflow-x:auto;">
        <table class="table" style="width:100%;">
            <thead><tr>
                <th>Course</th><th>Enrolled</th><th>Started</th><th>Completed</th>
                <th>Completion rate</th><th></th>
            </tr></thead>
            <tbody>
            <?php foreach ($funnel as $f): ?>
                <?php
                $enrolled = (int) $f['enrolled'];
                $rate     = $enrolled > 0 ? (int) round((int) $f['completed'] / $enrolled * 100) : 0;
                ?>
                <tr>
                    <td><a href="/admin/analytics.php?course=<?= e((string) $f['id']) . $audienceQs ?>"><?= e($f['title']) ?></a></td>
                    <td><?= e((string) $enrolled) ?></td>
                    <td><?= e((string) $f['started']) ?></td>
                    <td><?= e((string) $f['completed']) ?></td>
                    <td>
                        <?= render_mini_bar((float) $f['completed'], (float) max(1, $enrolled), $rate . '%') ?>
                        <span style="margin-left:8px;"><?= e((string) $rate) ?>%</span>
                    </td>
                    <td><a class="btn btn-secondary" href="/admin/analytics.php?course=<?= e((string) $f['id']) . $audienceQs ?>">Details</a></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    <?php endif; ?>
</div>

<?php if ($course !== null): ?>
    <?php
    $avgHours = CourseAnalyticsService::avgHoursToComplete($courseId, $userIds);
    $quizzes  = CourseAnalyticsService::quizStats($courseId, $userIds);
    ?>
    <div class="card" style="margin-bottom:18px;">
        <h3><i class="bi bi-graph-up-arrow"></i> <?= e($course['title']) ?></h3>
        <p>
            <span class="muted">Average time to complete:</span>
            <strong><?= $avgHours !== null ? e(EngagementService::humanDuration((int) round($avgHours * 3600))) : 'no completions yet' ?></strong>
        </p>

        <h4 style="margin-top:18px;">Assessment scores</h4>
        <?php if ($quizzes === []): ?>
            <p class="muted">This course has no graded assessments with submissions yet.</p>
        <?php else: ?>
            <?php foreach ($quizzes as $q): ?>
                <?php
                $buckets = CourseAnalyticsService::scoreBuckets((int) $q['id'], $userIds);
                $bars = [
                    ['label' => '<60',   'value' => $buckets['b0'],  'caption' => $buckets['b0'] . ' learners under 60%'],
                    ['label' => '60-69', 'value' => $buckets['b60'], 'caption' => $buckets['b60'] . ' learners 60-69%'],
                    ['label' => '70-79', 'value' => $buckets['b70'], 'caption' => $buckets['b70'] . ' learners 70-79%'],
                    ['label' => '80-89', 'value' => $buckets['b80'], 'caption' => $buckets['b80'] . ' learners 80-89%'],
                    ['label' => '90+',   'value' => $buckets['b90'], 'caption' => $buckets['b90'] . ' learners 90%+'],
                ];
                ?>
                <div style="margin:14px 0; padding:12px; border:1px solid var(--border); border-radius:var(--radius);">
                    <div style="display:flex; justify-content:space-between; flex-wrap:wrap; gap:8px;">
                        <strong><?= e($q['title']) ?> <span class="muted">(<?= e($q['lesson_type']) ?>)</span></strong>
                        <span class="muted">
                            <?= e((string) $q['attempts']) ?> attempts,
                            avg <?= $q['avg_pct'] !== null ? e((string) (int) round((float) $q['avg_pct'])) : '0' ?>%
                        </span>
                    </div>
                    <?= render_bar_chart($bars, 160) ?>

                    <?php $questions = CourseAnalyticsService::questionDifficulty((int) $q['id'], $userIds); ?>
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

<?php if ($userIds !== null): ?>
<!-- Audience roster: every active, not-yet-completed learner in the selected
     user/group, with progress and last sign-in. Inactive ones are badged. -->
<?php
$roster    = CourseAnalyticsService::audienceRoster($scope, $userIds);
$riskCutoff = time() - $riskDays * 86400;
?>
<div class="card">
    <h3><i class="bi bi-people"></i> Learner progress<?= $audienceLabel !== null ? ' &mdash; ' . e($audienceLabel) : '' ?></h3>
    <p class="muted">Active learners in this selection who have not completed their enrolled course(s), with progress and
        last sign-in. Anyone inactive for at least <?= e((string) $riskDays) ?> days is flagged at risk.</p>
    <nav class="subnav" aria-label="Inactivity window" style="margin-bottom:12px;">
        <?php foreach ([7 => '7 days', 14 => '14 days', 30 => '30 days'] as $d => $label): ?>
            <a class="subnav-link<?= $riskDays === $d ? ' active' : '' ?>"
               href="/admin/analytics.php?risk_days=<?= e((string) $d) ?><?= $courseId ? '&course=' . e((string) $courseId) : '' ?><?= $audienceQs ?>"><?= e($label) ?></a>
        <?php endforeach; ?>
    </nav>
    <?php if ($roster === []): ?>
        <p class="muted">No active, in-progress learners in this selection.</p>
    <?php else: ?>
        <div style="overflow-x:auto;">
        <table class="table" style="width:100%;">
            <thead><tr><th>Learner</th><th>Course</th><th>Progress</th><th>Last sign-in</th><th>Status</th></tr></thead>
            <tbody>
            <?php foreach ($roster as $r): ?>
                <?php
                $prog    = LessonService::courseProgress((int) $r['user_id'], (int) $r['course_id']);
                $name    = trim((string) ($r['full_name'] ?? '')) !== '' ? $r['full_name'] : $r['username'];
                $last    = $r['last_login_at'] ? strtotime((string) $r['last_login_at']) : null;
                $atRisk  = $last === null || $last < $riskCutoff;
                ?>
                <tr>
                    <td><?= e((string) $name) ?></td>
                    <td><?= e((string) $r['title']) ?></td>
                    <td>
                        <?= render_mini_bar((float) $prog['percent'], 100.0, $prog['percent'] . '%') ?>
                        <span style="margin-left:8px;"><?= e((string) $prog['percent']) ?>%</span>
                    </td>
                    <td><?= $last !== null ? e(date('j M Y', $last)) : '<span class="muted">never</span>' ?></td>
                    <td>
                        <?php if ($atRisk): ?>
                            <span class="pill pill-risk"><i class="bi bi-exclamation-triangle"></i> At risk</span>
                        <?php else: ?>
                            <span class="pill pill-ok">Active</span>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    <?php endif; ?>
</div>
<?php else: ?>
<!-- At-risk learners (no audience filter) -->
<div class="card">
    <h3><i class="bi bi-exclamation-triangle"></i> At-risk learners</h3>
    <p class="muted">Enrolled in a published course they have not completed, and inactive for at least
        <?= e((string) $riskDays) ?> days.</p>
    <nav class="subnav" aria-label="Inactivity window" style="margin-bottom:12px;">
        <?php foreach ([7 => '7 days', 14 => '14 days', 30 => '30 days'] as $d => $label): ?>
            <a class="subnav-link<?= $riskDays === $d ? ' active' : '' ?>"
               href="/admin/analytics.php?risk_days=<?= e((string) $d) ?><?= $courseId ? '&course=' . e((string) $courseId) : '' ?>"><?= e($label) ?></a>
        <?php endforeach; ?>
    </nav>
    <?php if ($risk === []): ?>
        <p class="muted">No at-risk learners in this window. </p>
    <?php else: ?>
        <?php $riskQs = '?risk_days=' . $riskDays . ($courseId ? '&course=' . $courseId : ''); ?>
        <form method="post" action="/admin/analytics.php<?= e($riskQs) ?>" id="risk-form">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="unenroll">
        <?php if ($canUnenroll): ?>
            <div style="display:flex; gap:12px; align-items:center; flex-wrap:wrap; margin-bottom:10px;">
                <button type="submit" class="btn btn-danger btn-sm" id="risk-unenroll-selected" disabled>
                    <i class="bi bi-person-dash"></i> Unenroll selected
                </button>
                <span class="muted" id="risk-selected-count">No learners selected.</span>
            </div>
        <?php endif; ?>
        <div style="overflow-x:auto;">
        <table class="table" style="width:100%;" id="risk-table">
            <thead><tr>
                <?php if ($canUnenroll): ?>
                    <th style="width:1%;">
                        <input type="checkbox" id="risk-select-all" aria-label="Select every at-risk learner">
                    </th>
                <?php endif; ?>
                <th class="sortable" data-sort-key="learner" tabindex="0" role="button" aria-sort="none"
                    style="cursor:pointer; user-select:none;">Learner<span class="sort-ind" aria-hidden="true"></span></th>
                <th class="sortable" data-sort-key="course" tabindex="0" role="button" aria-sort="none"
                    style="cursor:pointer; user-select:none;">Course<span class="sort-ind" aria-hidden="true"></span></th>
                <th class="sortable" data-sort-key="progress" tabindex="0" role="button" aria-sort="none"
                    style="cursor:pointer; user-select:none;">Progress<span class="sort-ind" aria-hidden="true"></span></th>
                <th class="sortable" data-sort-key="lastlogin" tabindex="0" role="button" aria-sort="none"
                    style="cursor:pointer; user-select:none;">Last sign-in<span class="sort-ind" aria-hidden="true"></span></th>
                <?php if ($canUnenroll): ?><th></th><?php endif; ?>
            </tr></thead>
            <tbody>
            <?php foreach ($risk as $r): ?>
                <?php
                $prog = LessonService::courseProgress((int) $r['user_id'], (int) $r['course_id']);
                $name = trim((string) ($r['full_name'] ?? '')) !== '' ? $r['full_name'] : $r['username'];
                // unix seconds, so "never" (0) sorts as least recent
                $lastTs = Database::epoch($r['last_login_at'] ?? null) ?? 0;
                $pair   = (int) $r['user_id'] . ':' . (int) $r['course_id'];
                ?>
                <tr data-learner="<?= e(mb_strtolower((string) $name)) ?>"
                    data-course="<?= e(mb_strtolower((string) $r['title'])) ?>"
                    data-progress="<?= e((string) (int) $prog['percent']) ?>"
                    data-lastlogin="<?= e((string) $lastTs) ?>">
                    <?php if ($canUnenroll): ?>
                        <td>
                            <input type="checkbox" class="risk-pick" name="pair[]" value="<?= e($pair) ?>"
                                   aria-label="Select <?= e((string) $name) ?> in <?= e((string) $r['title']) ?>">
                        </td>
                    <?php endif; ?>
                    <td><?= e((string) $name) ?></td>
                    <td><?= e((string) $r['title']) ?></td>
                    <td>
                        <?= render_mini_bar((float) $prog['percent'], 100.0, $prog['percent'] . '%') ?>
                        <span style="margin-left:8px;"><?= e((string) $prog['percent']) ?>%</span>
                    </td>
                    <td><?= $lastTs > 0 ? e(fmtDateTime((string) $r['last_login_at'], 'j M Y')) : '<span class="muted">never</span>' ?></td>
                    <?php if ($canUnenroll): ?>
                        <td>
                            <button type="submit" name="one" value="<?= e($pair) ?>"
                                    class="btn btn-danger btn-sm risk-unenroll-one"
                                    data-learner-name="<?= e((string) $name) ?>"
                                    data-course-name="<?= e((string) $r['title']) ?>">Unenroll</button>
                        </td>
                    <?php endif; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        </form>

        <script nonce="<?= e(cspNonce()) ?>">
        (function () {
            var table = document.getElementById('risk-table');
            if (!table) { return; }
            var tbody = table.querySelector('tbody');
            var rows = Array.prototype.slice.call(tbody.querySelectorAll('tr'));
            var sortKey = null;
            var sortDir = 1; // 1 = ascending, -1 = descending

            function compare(a, b) {
                if (sortKey === 'learner' || sortKey === 'course') {
                    return (a.getAttribute('data-' + sortKey) || '')
                        .localeCompare(b.getAttribute('data-' + sortKey) || '') * sortDir;
                }
                var av = parseInt(a.getAttribute('data-' + sortKey) || '0', 10);
                var bv = parseInt(b.getAttribute('data-' + sortKey) || '0', 10);
                return (av - bv) * sortDir;
            }

            function sortBy(key) {
                if (sortKey === key) { sortDir = -sortDir; }
                else { sortKey = key; sortDir = 1; }

                table.querySelectorAll('th.sortable').forEach(function (th) {
                    var active = th.getAttribute('data-sort-key') === sortKey;
                    var ind = th.querySelector('.sort-ind');
                    if (ind) { ind.textContent = active ? (sortDir === 1 ? ' ▲' : ' ▼') : ''; }
                    th.setAttribute('aria-sort', active ? (sortDir === 1 ? 'ascending' : 'descending') : 'none');
                });

                // Re-lay the tbody in one reflow.
                var frag = document.createDocumentFragment();
                rows.slice().sort(compare).forEach(function (tr) { frag.appendChild(tr); });
                tbody.appendChild(frag);
            }

            table.querySelectorAll('th.sortable').forEach(function (th) {
                th.addEventListener('click', function () { sortBy(th.getAttribute('data-sort-key')); });
                th.addEventListener('keydown', function (ev) {
                    if (ev.key === 'Enter' || ev.key === ' ') {
                        ev.preventDefault();
                        sortBy(th.getAttribute('data-sort-key'));
                    }
                });
            });

            // Selection and unenroll confirmation.
            var selectAll = document.getElementById('risk-select-all');
            var bulkBtn = document.getElementById('risk-unenroll-selected');
            var counter = document.getElementById('risk-selected-count');
            var picks = Array.prototype.slice.call(table.querySelectorAll('.risk-pick'));

            function refresh() {
                var n = picks.filter(function (cb) { return cb.checked; }).length;
                if (bulkBtn) { bulkBtn.disabled = n === 0; }
                if (counter) {
                    counter.textContent = n === 0
                        ? 'No learners selected.'
                        : (n === 1 ? '1 learner selected.' : n + ' learners selected.');
                }
                if (selectAll) {
                    selectAll.checked = n > 0 && n === picks.length;
                    selectAll.indeterminate = n > 0 && n < picks.length;
                }
            }

            picks.forEach(function (cb) { cb.addEventListener('change', refresh); });
            if (selectAll) {
                selectAll.addEventListener('change', function () {
                    picks.forEach(function (cb) { cb.checked = selectAll.checked; });
                    refresh();
                });
            }
            if (bulkBtn) {
                bulkBtn.addEventListener('click', function (ev) {
                    var n = picks.filter(function (cb) { return cb.checked; }).length;
                    var msg = 'Unenroll ' + n + (n === 1 ? ' learner' : ' learners')
                        + ' from their course? They lose access to the course and its progress stops counting.';
                    if (!window.confirm(msg)) { ev.preventDefault(); }
                });
            }
            table.querySelectorAll('.risk-unenroll-one').forEach(function (btn) {
                btn.addEventListener('click', function (ev) {
                    var msg = 'Unenroll ' + btn.getAttribute('data-learner-name')
                        + ' from ' + btn.getAttribute('data-course-name') + '?';
                    if (!window.confirm(msg)) { ev.preventDefault(); }
                });
            });

            refresh();
        }());
        </script>
    <?php endif; ?>
</div>
<?php endif; ?>

<?php require __DIR__ . '/../includes/layout/footer.php'; ?>
