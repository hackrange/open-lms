<?php
/**
 * Leaderboard tab: the whole class ranked, with the figures behind each score.
 *
 * Author: Tim Rice
 *
 * Instructor's view, with full names and every score. Expects $editId and
 * $editing; the caller has already checked access to this group.
 */

declare(strict_types=1);
if (!defined('APP_ROOT')) { return; }

use Lms\BadgeService;
use Lms\EngagementService;
use Lms\LeaderboardService;

$lbConfig = LeaderboardService::config();
$lbRows   = LeaderboardService::forGroup($editId);
$lbMax    = LeaderboardService::maxScore($lbConfig);
// Milestone badges each member has earned, counted in one query for the class.
$lbBadges = BadgeService::countsFor(array_map(static fn (array $r): int => (int) $r['user_id'], $lbRows));
?>

<?php if (!LeaderboardService::enabled()): ?>
    <div class="alert alert-info">
        <i class="bi bi-trophy"></i> The leaderboard is switched off for this instance.
        An administrator can turn it on in General Settings.
    </div>
<?php endif; ?>

<p class="muted">
    <i class="bi bi-funnel"></i>
    Every member of this class scored out of <strong><?= e((string) $lbMax) ?></strong>
    over the last <strong><?= e((string) $lbConfig['window_days']) ?></strong> days.
    Instructors are not scored. Learners see only the top
    <?= e((string) $lbConfig['leaders']) ?> by first name and last initial, plus their own rank.
</p>

<?php if ($lbRows === []): ?>
    <div class="alert alert-info">This class has no scored members yet.</div>
<?php else: ?>
    <?php
    // Class summary: who is stalled, and the average.
    $lbTotal   = 0;
    $lbStalled = 0;
    foreach ($lbRows as $r) {
        $lbTotal += $r['score'];
        if ($r['score'] === 0) {
            $lbStalled++;
        }
    }
    $lbAverage = (int) round($lbTotal / count($lbRows));
    ?>
    <div class="card-grid" style="margin-bottom:16px;">
        <div class="card">
            <h3 style="margin-top:0;"><i class="bi bi-people"></i> Class average</h3>
            <p class="stat"><?= e((string) $lbAverage) ?> <span class="muted">/ <?= e((string) $lbMax) ?></span></p>
        </div>
        <div class="card">
            <h3 style="margin-top:0;"><i class="bi bi-trophy-fill"></i> Top score</h3>
            <p class="stat"><?= e((string) $lbRows[0]['score']) ?>
                <span class="muted"><?= e($lbRows[0]['name']) ?></span></p>
        </div>
        <div class="card">
            <h3 style="margin-top:0;"><i class="bi bi-exclamation-triangle"></i> No activity</h3>
            <p class="stat"><?= e((string) $lbStalled) ?>
                <span class="muted">learner<?= $lbStalled === 1 ? '' : 's' ?> at zero</span></p>
        </div>
    </div>

    <div style="overflow-x:auto;">
        <table class="table" style="width:100%;">
            <thead>
                <tr>
                    <th style="width:60px;">Rank</th>
                    <th>Learner</th>
                    <th style="width:110px;">Score</th>
                    <th style="width:110px;">Tier</th>
                    <th>Test scores</th>
                    <th>Labs</th>
                    <th>Time signed in</th>
                    <th>Badges</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($lbRows as $row): ?>
                    <tr>
                        <td><strong><?= e((string) $row['rank']) ?></strong></td>
                        <td><?= e($row['name']) ?></td>
                        <td>
                            <strong><?= e((string) $row['score']) ?></strong>
                            <div class="progress-bar" style="margin-top:4px;">
                                <div class="progress-fill" style="width:<?= e((string) (int) round($row['score'] / $lbMax * 100)) ?>%;"></div>
                            </div>
                        </td>
                        <td><i class="bi <?= e($row['tier']['icon']) ?>"></i> <?= e($row['tier']['name']) ?></td>
                        <td>
                            <?= e((string) $row['tests']['points']) ?>
                            <span class="muted" style="font-size:0.85rem;">
                                <?= $row['tests']['count'] === 0
                                    ? '(none graded)'
                                    : '(' . e((string) $row['tests']['average']) . '% over '
                                      . e((string) $row['tests']['count']) . ')' ?>
                            </span>
                        </td>
                        <td>
                            <?= e((string) $row['labs']['points']) ?>
                            <span class="muted" style="font-size:0.85rem;">(<?= e((string) $row['labs']['count']) ?>)</span>
                        </td>
                        <td>
                            <?= e((string) $row['time']['points']) ?>
                            <span class="muted" style="font-size:0.85rem;">(<?= e(EngagementService::humanDuration($row['time']['seconds'])) ?>)</span>
                        </td>
                        <td>
                            <i class="bi bi-award"></i>
                            <?= e((string) ($lbBadges[(int) $row['user_id']] ?? 0)) ?>
                            <span class="muted" style="font-size:0.85rem;">of <?= e((string) BadgeService::total()) ?></span>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>
