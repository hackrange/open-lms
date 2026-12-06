<?php
/**
 * General Settings: the cohort leaderboard's weights and targets (view).
 *
 * Author: Tim Rice
 *
 * Saved by settings-leaderboard-handle.php.
 */

declare(strict_types=1);
if (!defined('APP_ROOT')) { return; }

use Lms\LeaderboardService;

$lb = LeaderboardService::config();
?>

<div class="card" style="max-width:620px; margin-top:18px;">
    <h3 style="margin-top:0;"><i class="bi bi-trophy"></i> Leaderboard</h3>
    <p class="muted">Every learner in a student group is scored out of
        <?= e((string) LeaderboardService::MAX_SCORE) ?> from their graded assessments, the labs they
        start, and the time they spend signed in. Each part is measured against a target, so a score
        means the same thing in every class.</p>

    <form method="post" action="/admin/settings.php">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="save_leaderboard">

        <div class="form-group">
            <label>
                <input type="checkbox" name="enabled" value="1" <?= $lb['enabled'] === 1 ? 'checked' : '' ?>>
                Show the leaderboard to learners
            </label>
            <small class="muted">Off hides the learner page and the class tab entirely.</small>
        </div>

        <h4 style="margin-bottom:6px;">Weights</h4>
        <p class="muted" style="margin-top:0; font-size:0.85rem;">Points available from each part.
            These must total <?= e((string) LeaderboardService::MAX_SCORE) ?>.</p>
        <div class="settings-grid">
            <div class="form-group">
                <label for="weight_tests">Test scores</label>
                <input class="form-control" type="number" id="weight_tests" name="weight_tests"
                       min="0" max="1000" value="<?= e((string) $lb['weight_tests']) ?>" required>
            </div>
            <div class="form-group">
                <label for="weight_labs">Labs launched</label>
                <input class="form-control" type="number" id="weight_labs" name="weight_labs"
                       min="0" max="1000" value="<?= e((string) $lb['weight_labs']) ?>" required>
            </div>
            <div class="form-group">
                <label for="weight_time">Time signed in</label>
                <input class="form-control" type="number" id="weight_time" name="weight_time"
                       min="0" max="1000" value="<?= e((string) $lb['weight_time']) ?>" required>
            </div>
        </div>

        <h4 style="margin-bottom:6px;">Targets for full marks</h4>
        <div class="settings-grid">
            <div class="form-group">
                <label for="target_tests">Graded assessments</label>
                <input class="form-control" type="number" id="target_tests" name="target_tests"
                       min="1" max="999" value="<?= e((string) $lb['target_tests']) ?>" required>
            </div>
            <div class="form-group">
                <label for="target_labs">Lab sessions</label>
                <input class="form-control" type="number" id="target_labs" name="target_labs"
                       min="1" max="999" value="<?= e((string) $lb['target_labs']) ?>" required>
            </div>
            <div class="form-group">
                <label for="target_hours">Hours signed in</label>
                <input class="form-control" type="number" id="target_hours" name="target_hours"
                       min="1" max="999" value="<?= e((string) $lb['target_hours']) ?>" required>
            </div>
        </div>
        <small class="muted">At most three lab launches count per learner per day, and a single login
            session counts for at most twelve hours, so neither part can be farmed.</small>

        <h4 style="margin:16px 0 6px;">Board</h4>
        <div class="settings-grid">
            <div class="form-group">
                <label for="window_days">Scoring window (days)</label>
                <input class="form-control" type="number" id="window_days" name="window_days"
                       min="1" max="3650" value="<?= e((string) $lb['window_days']) ?>" required>
            </div>
            <div class="form-group">
                <label for="leaders">Leaders shown to learners</label>
                <input class="form-control" type="number" id="leaders" name="leaders"
                       min="1" max="25" value="<?= e((string) $lb['leaders']) ?>" required>
            </div>
        </div>
        <small class="muted">Learners see this many names, as a first name and last initial, plus their
            own score and rank. Instructors always see the full class ranking.</small>

        <p style="margin-top:16px;">
            <button class="btn" type="submit"><i class="bi bi-check-lg"></i> Save leaderboard settings</button>
        </p>
    </form>
</div>
