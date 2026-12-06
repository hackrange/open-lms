<?php
/**
 * Group engagement report: sign-in activity, time signed in, and sign-in
 * locations for this group's members.
 *
 * Expects $editId, $groupMemberIds and $viewUrl.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);
if (!defined('APP_ROOT')) { return; }

use Lms\EngagementService;

require_once APP_ROOT . '/includes/partials/charts.php';

// Time window in days.
$days = (int) ($_GET['days'] ?? 30);
if (!in_array($days, [7, 30, 90], true)) {
    $days = 30;
}

// The audience is the group's membership, so no course scope is needed.
$overview = EngagementService::overview($days, null, $groupMemberIds);
$daily    = EngagementService::dailyActivity($days <= 7 ? 7 : 14, null, $groupMemberIds);
$people   = EngagementService::perUser($days, 200, null, $groupMemberIds);
$places   = EngagementService::locations($days, 20, null, $groupMemberIds);

$loginBars = [];
foreach ($daily as $d) {
    $loginBars[] = [
        'label'   => date('j M', strtotime($d['day'])),
        'value'   => $d['logins'],
        'caption' => $d['logins'] . ' sign-ins, ' . $d['minutes'] . ' min',
    ];
}
$maxSeconds = 0;
foreach ($people as $p) {
    $maxSeconds = max($maxSeconds, (int) $p['seconds']);
}
?>

<nav class="subnav" aria-label="Report range">
    <?php foreach ([7 => 'Last 7 days', 30 => 'Last 30 days', 90 => 'Last 90 days'] as $d => $label): ?>
        <a class="subnav-link<?= $days === $d ? ' active' : '' ?>"
           href="<?= e($viewUrl('engagement')) ?>&days=<?= e((string) $d) ?>"><?= e($label) ?></a>
    <?php endforeach; ?>
</nav>

<div class="card-grid" style="margin-bottom:18px;">
    <div class="card"><h3 style="margin:0;"><?= e((string) $overview['users']) ?></h3><p class="muted" style="margin:0;">Members who signed in</p></div>
    <div class="card"><h3 style="margin:0;"><?= e((string) $overview['sessions']) ?></h3><p class="muted" style="margin:0;">Sign-ins</p></div>
    <div class="card"><h3 style="margin:0;"><?= e(EngagementService::humanDuration($overview['minutes'] * 60)) ?></h3><p class="muted" style="margin:0;">Total time signed in</p></div>
    <div class="card"><h3 style="margin:0;"><?= e((string) $overview['locations']) ?></h3><p class="muted" style="margin:0;">Distinct locations</p></div>
</div>

<div class="card" style="margin-bottom:18px;">
    <h3><i class="bi bi-bar-chart"></i> Sign-in activity</h3>
    <div style="overflow-x:auto;"><?= render_bar_chart($loginBars, 220) ?></div>
</div>

<div class="card" style="margin-bottom:18px;">
    <h3><i class="bi bi-people"></i> Member engagement</h3>
    <?php if ($people === []): ?>
        <p class="muted">No sign-in activity from this group in this period.</p>
    <?php else: ?>
        <div style="overflow-x:auto;">
        <table style="width:100%; border-collapse:collapse;">
            <tr style="text-align:left; border-bottom:2px solid var(--border);">
                <th>Member</th><th>Time signed in</th><th>Sessions</th><th>Locations</th><th>Last seen</th>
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
                    <td class="muted"><?= e((string) $p['last_seen']) ?></td>
                </tr>
            <?php endforeach; ?>
        </table>
        </div>
    <?php endif; ?>
</div>

<div class="card">
    <h3><i class="bi bi-geo-alt"></i> Sign-in locations</h3>
    <p class="muted">Network address seen at sign-in. Repeated new locations for one member can indicate shared or compromised credentials.</p>
    <?php if ($places === []): ?>
        <p class="muted">No location data for this group in this period.</p>
    <?php else: ?>
        <div style="overflow-x:auto;">
        <table style="width:100%; border-collapse:collapse;">
            <tr style="text-align:left; border-bottom:2px solid var(--border);">
                <th>Address</th><th>Sign-ins</th><th>Members</th><th>Last seen</th>
            </tr>
            <?php foreach ($places as $pl): ?>
                <tr style="border-bottom:1px solid #eee;">
                    <td style="padding:6px 0;"><?= e((string) $pl['ip_address']) ?></td>
                    <td><?= e((string) $pl['sessions']) ?></td>
                    <td><?= e((string) $pl['users']) ?></td>
                    <td class="muted"><?= e((string) $pl['last_seen']) ?></td>
                </tr>
            <?php endforeach; ?>
        </table>
        </div>
    <?php endif; ?>
</div>
