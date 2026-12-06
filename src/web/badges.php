<?php
/**
 * My Badges: the milestones this learner has passed, and the ones in reach.
 *
 * Author: Tim Rice
 *
 * Always the session's own user; no request parameter selects a learner.
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/init.php';

use Lms\Acl;
use Lms\BadgeService;

$user = Acl::requireAuth();
$uid  = (int) $user['id'];

// Award anything earned since the last look.
$newBadges = BadgeService::evaluate($uid);

$badges  = BadgeService::forUser($uid);
$earned  = array_values(array_filter($badges, static fn (array $b): bool => $b['earned']));
$locked  = array_values(array_filter($badges, static fn (array $b): bool => !$b['earned']));
$streak  = BadgeService::currentStreak($uid);

$pageTitle   = 'My Badges';
$currentPage = 'badges';
require __DIR__ . '/includes/layout/header.php';
require __DIR__ . '/includes/partials/badge-awards.php';
?>

<div class="badge-summary card">
    <div>
        <p class="stat"><?= e((string) count($earned)) ?>
            <span class="muted">of <?= e((string) BadgeService::total()) ?> badges</span></p>
        <p class="muted" style="margin:0;">Earned by doing the work: finishing lessons, starting labs,
            passing assessments, and turning up.</p>
    </div>
    <?php if ($streak > 0): ?>
        <div class="badge-streak">
            <i class="bi bi-fire"></i>
            <span class="badge-streak-count"><?= e((string) $streak) ?></span>
            <span class="muted">day<?= $streak === 1 ? '' : 's' ?> in a row</span>
        </div>
    <?php endif; ?>
</div>

<h2 class="badge-heading"><i class="bi bi-trophy-fill"></i> Earned</h2>
<?php if ($earned === []): ?>
    <div class="alert alert-info">
        <i class="bi bi-flag"></i> No badges yet. Finish a lesson or start a lab and the first one is yours.
    </div>
<?php else: ?>
    <div class="badge-grid">
        <?php foreach ($earned as $badge): ?>
            <?php require __DIR__ . '/includes/partials/badge-tile.php'; ?>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<?php if ($locked !== []): ?>
    <h2 class="badge-heading"><i class="bi bi-lock"></i> Still to earn</h2>
    <div class="badge-grid">
        <?php foreach ($locked as $badge): ?>
            <?php require __DIR__ . '/includes/partials/badge-tile.php'; ?>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<?php require __DIR__ . '/includes/layout/footer.php'; ?>
