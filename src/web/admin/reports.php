<?php
/**
 * Engagement reports: sign-in activity, time spent, and sign-in locations, so
 * instructors and admins can see whether students are active and engaged.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Acl;
use Lms\CourseService;
use Lms\EngagementService;
use Lms\ReportAudience;

$actor = Acl::requirePermission('report.view');

require __DIR__ . '/../includes/partials/charts.php';

// Instructors see only learners in their assigned courses.
$scope = CourseService::reportScope((int) $actor['id']);

// Time window in days, from a small set of presets.
$days = (int) ($_GET['days'] ?? 30);
if (!in_array($days, [7, 30, 90], true)) {
    $days = 30;
}

// Optional audience filter, ANDed with the scope filter so nothing out
// of scope can leak.
$atype = (string) ($_GET['atype'] ?? '');
$aid   = (int) ($_GET['aid'] ?? 0);
$audienceLabel = ReportAudience::describe($atype ?: null, $aid, $scope);
if ($audienceLabel === null) {
    $atype = '';
    $aid   = 0;
}
$userIds = $aid > 0 ? ReportAudience::resolve($atype ?: null, $aid) : null;

$overview = EngagementService::overview($days, $scope, $userIds);
$daily    = EngagementService::dailyActivity($days <= 7 ? 7 : 14, $scope, $userIds);
$people   = EngagementService::perUser($days, 100, $scope, $userIds);
$places   = EngagementService::locations($days, 20, $scope, $userIds);

// Suffix to keep the active audience across the range links below.
$audienceQs = $aid > 0 ? '&atype=' . rawurlencode($atype) . '&aid=' . $aid : '';

$pageTitle   = 'Reports';
$currentPage = 'reports';
require __DIR__ . '/../includes/layout/header.php';

/** Build the daily login bars. */
$loginBars = [];
foreach ($daily as $d) {
    $label = date('j M', strtotime($d['day']));
    $loginBars[] = ['label' => $label, 'value' => $d['logins'],
                    'caption' => $d['logins'] . ' sign-ins, ' . $d['minutes'] . ' min'];
}
$maxSeconds = 0;
foreach ($people as $p) {
    $maxSeconds = max($maxSeconds, (int) $p['seconds']);
}
?>

<nav class="subnav" aria-label="Report type">
    <a class="subnav-link active" href="/admin/reports.php">Engagement</a>
    <a class="subnav-link" href="/admin/analytics.php">Course analytics</a>
</nav>

<?php
$formAction   = '/admin/reports.php';
$hiddenParams = ['days' => $days];
$audienceType = $atype ?: null;
$audienceId   = $aid;
require __DIR__ . '/../includes/partials/report-audience-filter.php';
?>

<nav class="subnav" aria-label="Report range">
    <?php foreach ([7 => 'Last 7 days', 30 => 'Last 30 days', 90 => 'Last 90 days'] as $d => $label): ?>
        <a class="subnav-link<?= $days === $d ? ' active' : '' ?>" href="/admin/reports.php?days=<?= e((string) $d) . $audienceQs ?>"><?= e($label) ?></a>
    <?php endforeach; ?>
</nav>

<div class="card-grid" style="margin-bottom:18px;">
    <div class="card"><h3 style="margin:0;"><?= e((string) $overview['users']) ?></h3><p class="muted" style="margin:0;">Active users</p></div>
    <div class="card"><h3 style="margin:0;"><?= e((string) $overview['sessions']) ?></h3><p class="muted" style="margin:0;">Sign-ins</p></div>
    <div class="card"><h3 style="margin:0;"><?= e(EngagementService::humanDuration($overview['minutes'] * 60)) ?></h3><p class="muted" style="margin:0;">Total time signed in</p></div>
    <div class="card"><h3 style="margin:0;"><?= e((string) $overview['locations']) ?></h3><p class="muted" style="margin:0;">Distinct locations</p></div>
</div>

<div class="card" style="margin-bottom:18px;">
    <h3><i class="bi bi-bar-chart"></i> Sign-in activity</h3>
    <div style="overflow-x:auto;"><?= render_bar_chart($loginBars, 220) ?></div>
</div>

<div class="card" style="margin-bottom:18px;">
    <h3><i class="bi bi-people"></i> Student engagement</h3>
    <?php if ($people === []): ?>
        <p class="muted">No sign-in activity in this period yet.</p>
    <?php else: ?>
        <div style="overflow-x:auto;">
        <table style="width:100%; border-collapse:collapse;">
            <tr style="text-align:left; border-bottom:2px solid var(--border);">
                <th>User</th><th>Time signed in</th><th>Sessions</th><th>Locations</th><th>Last seen</th>
            </tr>
            <?php foreach ($people as $p): ?>
                <tr style="border-bottom:1px solid #eee;">
                    <td style="padding:6px 0;"><?= e($p['full_name'] ?: $p['username']) ?></td>
                    <td>
                        <?= render_mini_bar((float) $p['seconds'], (float) $maxSeconds, EngagementService::humanDuration((int) $p['seconds'])) ?>
                        <span style="margin-left:8px;"><?= e(EngagementService::humanDuration((int) $p['seconds'])) ?></span>
                    </td>
                    <td><?= e((string) $p['sessions']) ?></td>
                    <td><?= e((string) $p['locations']) ?></td>
                    <td class="muted"><?= e(fmtDateTime((string) ($p['last_seen'] ?? ''))) ?></td>
                </tr>
            <?php endforeach; ?>
        </table>
        </div>
    <?php endif; ?>
</div>

<div class="card">
    <h3><i class="bi bi-geo-alt"></i> Sign-in locations</h3>
    <p class="muted">Network address seen at sign-in. Repeated new locations for one user can indicate shared or compromised credentials.</p>
    <?php if ($places === []): ?>
        <p class="muted">No location data in this period yet.</p>
    <?php else: ?>
        <div style="overflow-x:auto;">
        <table style="width:100%; border-collapse:collapse;">
            <tr style="text-align:left; border-bottom:2px solid var(--border);">
                <th>Address</th><th>Sign-ins</th><th>Users</th><th>Last seen</th>
            </tr>
            <?php foreach ($places as $pl): ?>
                <tr style="border-bottom:1px solid #eee;">
                    <td style="padding:6px 0;"><?= e((string) $pl['ip_address']) ?></td>
                    <td><?= e((string) $pl['sessions']) ?></td>
                    <td><?= e((string) $pl['users']) ?></td>
                    <td class="muted"><?= e(fmtDateTime((string) ($pl['last_seen'] ?? ''))) ?></td>
                </tr>
            <?php endforeach; ?>
        </table>
        </div>
    <?php endif; ?>
</div>

<?php require __DIR__ . '/../includes/layout/footer.php'; ?>
