<?php
/**
 * One badge, earned or not.
 *
 * Author: Tim Rice
 *
 * Expects $badge from BadgeService::forUser() or recentFor(): the catalog entry
 * plus earned, detail, awarded_at, and percent. A locked badge shows progress.
 */

declare(strict_types=1);
if (!defined('APP_ROOT') || !isset($badge) || !is_array($badge)) {
    return;
}

$badgeTier  = \Lms\BadgeService::TIERS[$badge['tier']] ?? ['label' => '', 'color' => 'var(--muted)'];
$badgeEarned = !empty($badge['earned']);
?>
<div class="badge-tile<?= $badgeEarned ? ' is-earned' : '' ?>" style="--badge-color: <?= e($badgeTier['color']) ?>;">
    <div class="badge-medal">
        <i class="bi <?= e((string) $badge['icon']) ?>"></i>
    </div>
    <div class="badge-body">
        <p class="badge-name"><?= e((string) $badge['name']) ?></p>
        <p class="badge-blurb muted"><?= e((string) $badge['blurb']) ?></p>

        <?php if ($badgeEarned): ?>
            <p class="badge-meta muted">
                <i class="bi bi-check2-circle"></i>
                <?php if (!empty($badge['awarded_at'])): ?>
                    Earned <?= e(fmtDateTime((string) $badge['awarded_at'], 'M j, Y')) ?>
                <?php else: ?>
                    Earned
                <?php endif; ?>
                <?php if (trim((string) ($badge['detail'] ?? '')) !== ''): ?>
                    &middot; <?= e((string) $badge['detail']) ?>
                <?php endif; ?>
            </p>
        <?php else: ?>
            <div class="progress-bar" title="<?= e((string) ($badge['percent'] ?? 0)) ?>%">
                <div class="progress-fill" style="width:<?= e((string) ($badge['percent'] ?? 0)) ?>%;"></div>
            </div>
            <p class="badge-meta muted">
                <?= e((string) ($badge['value'] ?? 0)) ?> of <?= e((string) $badge['target']) ?>
                <?= e((string) $badge['unit']) ?>
            </p>
        <?php endif; ?>
    </div>
    <span class="badge-tier" style="color: <?= e($badgeTier['color']) ?>;"><?= e($badgeTier['label']) ?></span>
</div>
