<?php
/**
 * "You just earned a badge" banner.
 *
 * Author: Tim Rice
 *
 * Expects $newBadges from BadgeService::evaluate().
 */

declare(strict_types=1);
if (!defined('APP_ROOT') || empty($newBadges) || !is_array($newBadges)) {
    return;
}
?>
<div class="alert alert-success badge-award">
    <i class="bi bi-stars"></i>
    <span>
        <strong>
            <?= count($newBadges) === 1 ? 'New badge earned:' : count($newBadges) . ' new badges earned:' ?>
        </strong>
        <?php $badgeNames = array_map(static fn (array $b): string => (string) $b['name'], $newBadges); ?>
        <?= e(implode(', ', $badgeNames)) ?>.
    </span>
    <a class="btn btn-sm" href="/badges.php"><i class="bi bi-trophy"></i> See your badges</a>
</div>
