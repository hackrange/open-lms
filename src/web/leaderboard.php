<?php
/**
 * The learner's own score and their cohort's leaderboard.
 *
 * Author: Tim Rice
 *
 * Only the learner's own groups are shown; a group id from the query string
 * is honored only when it is one of them. Leaders appear as first name and
 * last initial; all other scores stay private.
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/init.php';

use Lms\Acl;
use Lms\BadgeService;
use Lms\LeaderboardService;

$user = Acl::requireAuth();
$uid  = (int) $user['id'];

$newBadges = BadgeService::evaluate($uid);

if (!LeaderboardService::enabled()) {
    http_response_code(404);
    exit('The leaderboard is not enabled.');
}

$groups = LeaderboardService::groupsForUser($uid);

$pageTitle   = 'Leaderboard';
$currentPage = 'leaderboard';

if ($groups === []) {
    require __DIR__ . '/includes/layout/header.php';
    echo '<div class="alert alert-info"><i class="bi bi-trophy"></i> You are not in a class yet, so there is '
       . 'no leaderboard to show. Once you join one, your score and your class ranking appear here.</div>';
    require __DIR__ . '/includes/layout/footer.php';
    return;
}

// An id that is not one of the learner's groups falls back to their first.
$groupId = (int) ($_GET['group'] ?? 0);
$current = null;
foreach ($groups as $g) {
    if ((int) $g['id'] === $groupId) {
        $current = $g;
        break;
    }
}
$current ??= $groups[0];
$groupId   = (int) $current['id'];

$config  = LeaderboardService::config();
$rows    = LeaderboardService::forGroup($groupId);
$maxScore = LeaderboardService::maxScore($config);
$leaders = array_slice($rows, 0, max(1, $config['leaders']));

$me = null;
foreach ($rows as $row) {
    if ((int) $row['user_id'] === $uid) {
        $me = $row;
        break;
    }
}
$inLeaders = false;
foreach ($leaders as $leader) {
    if ((int) $leader['user_id'] === $uid) {
        $inLeaders = true;
        break;
    }
}

require __DIR__ . '/includes/layout/header.php';
require __DIR__ . '/includes/partials/badge-awards.php';
?>

<?php if (count($groups) > 1): ?>
    <nav class="subnav" aria-label="Your classes">
        <?php foreach ($groups as $g): ?>
            <a class="subnav-link<?= (int) $g['id'] === $groupId ? ' active' : '' ?>"
               href="/leaderboard.php?group=<?= e((string) $g['id']) ?>"><?= e((string) $g['name']) ?></a>
        <?php endforeach; ?>
    </nav>
<?php endif; ?>

<?php if ($me === null): ?>
    <div class="alert alert-info"><i class="bi bi-trophy"></i> You are not scored in
        <strong><?= e((string) $current['name']) ?></strong>. Instructors are left off their own class board.</div>
<?php else: ?>
    <?php $pct = (int) round($me['score'] / $maxScore * 100); ?>
    <div class="card score-card">
        <div class="score-headline">
            <div class="score-dial" style="--score-pct: <?= e((string) $pct) ?>;">
                <span class="score-value"><?= e((string) $me['score']) ?></span>
                <span class="score-outof">of <?= e((string) $maxScore) ?></span>
            </div>
            <div class="score-summary">
                <p class="score-tier"><i class="bi <?= e($me['tier']['icon']) ?>"></i> <?= e($me['tier']['name']) ?></p>
                <p class="score-rank">Rank <strong><?= e((string) $me['rank']) ?></strong> of
                    <?= e((string) count($rows)) ?> in <?= e((string) $current['name']) ?></p>
                <p class="muted score-window">Counted over the last <?= e((string) $config['window_days']) ?> days.</p>
            </div>
        </div>

        <?php
        // Score components: label, icon, points, max, detail.
        $parts = [
            ['Test scores', 'bi-clipboard-check', $me['tests']['points'], $me['tests']['max'],
                $me['tests']['count'] === 0
                    ? 'No graded assessments yet'
                    : $me['tests']['average'] . '% average across ' . $me['tests']['count']
                        . ' assessment' . ($me['tests']['count'] === 1 ? '' : 's')
                        . ($me['tests']['count'] < $config['target_tests']
                            ? ' (' . $config['target_tests'] . ' counts for full marks)' : '')],
            ['Labs launched', 'bi-pc-display', $me['labs']['points'], $me['labs']['max'],
                $me['labs']['count'] . ' of ' . $config['target_labs'] . ' lab sessions'],
            ['Time signed in', 'bi-clock-history', $me['time']['points'], $me['time']['max'],
                $me['time']['hours'] . ' of ' . $config['target_hours'] . ' hours'],
        ];
        ?>
        <div class="score-parts">
            <?php foreach ($parts as [$label, $icon, $points, $max, $detail]): ?>
                <div class="score-part">
                    <div class="score-part-head">
                        <span><i class="bi <?= e($icon) ?>"></i> <?= e($label) ?></span>
                        <strong><?= e((string) $points) ?> / <?= e((string) $max) ?></strong>
                    </div>
                    <div class="progress-bar">
                        <div class="progress-fill" style="width:<?= e((string) (int) round($points / max(1, $max) * 100)) ?>%;"></div>
                    </div>
                    <p class="muted score-part-detail"><?= e($detail) ?></p>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
<?php endif; ?>

<div class="card">
    <h3 style="margin-top:0;"><i class="bi bi-trophy-fill"></i> Top of <?= e((string) $current['name']) ?></h3>
    <?php if ($leaders === []): ?>
        <p class="muted">Nobody has scored in this class yet. Be the first.</p>
    <?php else: ?>
        <ol class="leader-list">
            <?php foreach ($leaders as $leader): ?>
                <?php $isMe = (int) $leader['user_id'] === $uid; ?>
                <li class="leader-row<?= $isMe ? ' is-me' : '' ?>">
                    <span class="leader-rank">#<?= e((string) $leader['rank']) ?></span>
                    <span class="leader-name">
                        <i class="bi <?= e($leader['tier']['icon']) ?>"></i>
                        <?= e($isMe ? 'You' : $leader['short_name']) ?>
                    </span>
                    <span class="leader-score"><?= e((string) $leader['score']) ?></span>
                </li>
            <?php endforeach; ?>
        </ol>

        <?php if ($me !== null && !$inLeaders): ?>
            <ol class="leader-list leader-you">
                <li class="leader-row is-me">
                    <span class="leader-rank">#<?= e((string) $me['rank']) ?></span>
                    <span class="leader-name"><i class="bi <?= e($me['tier']['icon']) ?>"></i> You</span>
                    <span class="leader-score"><?= e((string) $me['score']) ?></span>
                </li>
            </ol>
            <?php
            // Points behind the last name on the board.
            $gap = (int) $leaders[count($leaders) - 1]['score'] - (int) $me['score'];
            ?>
            <?php if ($gap > 0): ?>
                <p class="muted"><i class="bi bi-graph-up-arrow"></i>
                    <?= e((string) $gap) ?> point<?= $gap === 1 ? '' : 's' ?> from the board.</p>
            <?php endif; ?>
        <?php endif; ?>
    <?php endif; ?>

    <?php
    $myBadges = BadgeService::recentFor($uid, 5);
    ?>
    <?php if ($myBadges !== []): ?>
        <div class="badge-strip-head" style="margin-top:18px;">
            <h3 style="margin:0;"><i class="bi bi-trophy-fill"></i> Your badges
                (<?= e((string) BadgeService::countFor($uid)) ?> of <?= e((string) BadgeService::total()) ?>)</h3>
            <a class="btn btn-secondary btn-sm" href="/badges.php">All badges</a>
        </div>
        <div class="badge-strip">
            <?php foreach ($myBadges as $b): ?>
                <?php $chip = BadgeService::TIERS[$b['tier']] ?? ['color' => 'var(--muted)']; ?>
                <span class="badge-chip" style="--badge-color: <?= e($chip['color']) ?>;"
                      title="<?= e((string) $b['blurb']) ?>">
                    <i class="bi <?= e((string) $b['icon']) ?>"></i> <?= e((string) $b['name']) ?>
                </span>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <p class="muted score-explainer">
        Scores come from your graded assessments, the labs you start, and the time you spend signed in,
        over the last <?= e((string) $config['window_days']) ?> days. Classmates only ever see the names at
        the top of the board and their own score.
    </p>
</div>

<?php require __DIR__ . '/includes/layout/footer.php'; ?>
