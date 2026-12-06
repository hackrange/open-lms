<?php
/**
 * Reports tab: gradebook, engagement, and course analytics for this group.
 * The view is chosen by ?view= and each view lives in its own partial.
 * Expects $editId and $formUrl.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);
if (!defined('APP_ROOT')) { return; }

use Lms\GroupService;

/** View key => label, in the order they appear. */
$reportViews = [
    'gradebook'  => 'Gradebook',
    'engagement' => 'Reports',
    'analytics'  => 'Course Analytics',
    'ttx'        => 'Tabletop',
];

$reportView = (string) ($_GET['view'] ?? 'gradebook');
if (!isset($reportViews[$reportView])) {
    $reportView = 'gradebook';
}

// Shared by all three views. memberIds() and courseIds() return [0] when empty,
// which matches nobody rather than everybody.
$groupMembers   = GroupService::listMembers($editId);
$groupCourses   = GroupService::listGroupCourses($editId);
$groupMemberIds = GroupService::memberIds($editId);

/** Link to one view of this tab, keeping the group and tab. */
$viewUrl = static fn (string $v): string =>
    '/admin/groups.php?edit=' . $editId . '&tab=reports&view=' . $v;
?>

<nav class="subnav" aria-label="Report view">
    <?php foreach ($reportViews as $key => $label): ?>
        <a class="subnav-link<?= $key === $reportView ? ' active' : '' ?>" href="<?= e($viewUrl($key)) ?>"
           <?= $key === $reportView ? 'aria-current="page"' : '' ?>><?= e($label) ?></a>
    <?php endforeach; ?>
</nav>

<p class="muted">
    <i class="bi bi-funnel"></i>
    Scoped to this group: <strong><?= e((string) count($groupMembers)) ?></strong>
    member<?= count($groupMembers) === 1 ? '' : 's' ?>,
    <strong><?= e((string) count($groupCourses)) ?></strong>
    assigned course<?= count($groupCourses) === 1 ? '' : 's' ?>.
</p>

<?php if ($groupMembers === []): ?>
    <div class="alert alert-info">This group has no members yet, so there is nothing to report on.</div>
<?php else: ?>
    <?php require __DIR__ . '/groups-report-' . $reportView . '.php'; ?>
<?php endif; ?>
