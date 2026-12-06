<?php
/**
 * Lockdown card: what counts as somebody being present, and therefore what the
 * reports, the leaderboard and the badges credit as time.
 *
 * Author: Tim Rice
 *
 * Expects $actBeat, $actWindow, $actConsole (ints) and $actMedia (bool), set by
 * admin/lockdown.php.
 */
declare(strict_types=1);
if (!defined('APP_ROOT')) { exit; }
?>
<!-- Time counted -->
<div class="card" style="margin-bottom:18px;">
    <h3><i class="bi bi-stopwatch"></i> Time counted</h3>
    <p class="muted">Time in the system is the time somebody is actually working, not the time a tab has been
        open. The page reports in while it is being used and stops on its own when it is not, so an idle
        afternoon earns nothing and a forgotten tab earns nothing. These numbers decide where the line falls.</p>
    <form method="post" action="/admin/lockdown.php" style="display:flex; gap:14px; align-items:end; flex-wrap:wrap;">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="save_activity">
        <div class="form-group" style="margin:0;">
            <label for="act_window">Counts as present for (minutes)</label>
            <input class="form-control" type="number" id="act_window" name="act_window" min="1" max="60"
                   value="<?= e((string) $actWindow) ?>" style="width:170px;">
        </div>
        <div class="form-group" style="margin:0;">
            <label for="act_console">Same, in a lab console (minutes)</label>
            <input class="form-control" type="number" id="act_console" name="act_console" min="1" max="120"
                   value="<?= e((string) $actConsole) ?>" style="width:170px;">
        </div>
        <div class="form-group" style="margin:0;">
            <label for="act_beat">Report in every (seconds)</label>
            <input class="form-control" type="number" id="act_beat" name="act_beat" min="15" max="300"
                   value="<?= e((string) $actBeat) ?>" style="width:170px;">
        </div>
        <div class="form-group" style="margin:0;">
            <label style="display:flex; align-items:center; gap:6px;">
                <input type="checkbox" name="act_media" value="1" <?= $actMedia ? 'checked' : '' ?>>
                Playing a video counts
            </label>
        </div>
        <button class="btn" type="submit">Save</button>
    </form>
    <p class="muted" style="margin-bottom:0;">A learner who stops touching anything is still counted for the
        first figure, which is why it should cover a screenful of reading without covering a coffee break.
        The console figure is longer because nothing typed inside an embedded console reaches the page around
        it, so an hour of real work there would otherwise look like an hour of nothing. Playing a video counts
        on its own, since a lecture is watched in silence; turn it off only if you would rather a video
        counted for nobody. No single gap can ever be worth more than three reporting intervals.</p>
</div>
