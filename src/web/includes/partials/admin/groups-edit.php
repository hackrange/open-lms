<?php
/**
 * One student group, split across tabs chosen by ?tab=. Expects $editId,
 * $editing and $canAdminGroups from the caller.
 *
 * Author: Tim Rice
 *
 * Hiding a tab is presentation only; groups-handle.php enforces access.
 */

declare(strict_types=1);
if (!defined('APP_ROOT')) { return; }

/** Tab key => label, icon, and whether it needs group administration rights. */
$groupTabs = array_filter([
    'message' => ['label' => 'Message',           'icon' => 'bi-envelope',        'admin' => false],
    'members' => ['label' => 'Members',           'icon' => 'bi-people',          'admin' => true],
    'courses' => ['label' => 'Courses',           'icon' => 'bi-journal-text',    'admin' => true],
    'meeting' => ['label' => 'Scheduled Meeting', 'icon' => 'bi-calendar-event',  'admin' => false],
    // The group's private chat channel. Admins create it; instructors open it.
    'discussion' => ['label' => 'Discussion',     'icon' => 'bi-chat-dots',       'admin' => false],
    'details' => ['label' => 'Group Details',     'icon' => 'bi-pencil',          'admin' => true],
    'reports' => ['label' => 'Reports',           'icon' => 'bi-clipboard-data',  'admin' => false],
    // Instructor's view of the class ranking: full names and every score.
    'leaderboard' => ['label' => 'Leaderboard',   'icon' => 'bi-trophy',          'admin' => false],
], static fn (array $t): bool => $canAdminGroups || !$t['admin']);

$groupTab = (string) ($_GET['tab'] ?? 'message');
if (!isset($groupTabs[$groupTab])) {
    $groupTab = 'message';
}

// Every form in a tab posts here, so the same tab is redisplayed with its notice.
$formUrl = '/admin/groups.php?edit=' . $editId . '&tab=' . $groupTab;
?>

<p class="muted"><a href="/admin/groups.php"><i class="bi bi-arrow-left"></i> All groups</a></p>

<h2 style="margin:0 0 6px; font-size:1.2rem;"><?= e((string) $editing['name']) ?></h2>
<?php if (trim((string) ($editing['description'] ?? '')) !== ''): ?>
    <p class="muted" style="margin-top:0;"><?= e((string) $editing['description']) ?></p>
<?php endif; ?>

<nav class="subnav" aria-label="Group sections">
    <?php foreach ($groupTabs as $key => $meta): ?>
        <a class="subnav-link<?= $key === $groupTab ? ' active' : '' ?>"
           href="/admin/groups.php?edit=<?= e((string) $editId) ?>&tab=<?= e($key) ?>"
           <?= $key === $groupTab ? 'aria-current="page"' : '' ?>>
            <i class="bi <?= e($meta['icon']) ?>"></i> <?= e($meta['label']) ?>
        </a>
    <?php endforeach; ?>
</nav>

<?php require __DIR__ . '/groups-tab-' . $groupTab . '.php'; ?>
