<?php
/**
 * Lockdown card: how long a signed-in session lasts.
 *
 * Author: Tim Rice
 *
 * Expects $sessIdle, $sessAbsolute, $sessRotate, $rememberDays (ints), set by admin/lockdown.php.
 */
declare(strict_types=1);
if (!defined('APP_ROOT')) { exit; }
?>
<!-- Sign-in sessions -->
<div class="card" style="margin-bottom:18px;">
    <h3><i class="bi bi-hourglass-split"></i> Sign-in sessions</h3>
    <p class="muted">How long somebody stays signed in. Reading a lesson counts as being here: the page
        reports activity while it is open and in use, so a learner working through a chapter is not
        signed out for having nothing to click. Stepping away still ends the session on the idle
        timeout, and the ceiling ends it regardless.</p>
    <form method="post" action="/admin/lockdown.php" style="display:flex; gap:14px; align-items:end; flex-wrap:wrap;">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="save_sessions">
        <div class="form-group" style="margin:0;">
            <label for="sess_idle">Idle timeout (minutes)</label>
            <input class="form-control" type="number" id="sess_idle" name="sess_idle" min="5" max="720"
                   value="<?= e((string) $sessIdle) ?>" style="width:150px;">
        </div>
        <div class="form-group" style="margin:0;">
            <label for="sess_absolute">Maximum session (hours)</label>
            <input class="form-control" type="number" id="sess_absolute" name="sess_absolute" min="1" max="24"
                   value="<?= e((string) $sessAbsolute) ?>" style="width:150px;">
        </div>
        <div class="form-group" style="margin:0;">
            <label for="sess_rotate">Rotate session id (minutes)</label>
            <input class="form-control" type="number" id="sess_rotate" name="sess_rotate" min="1" max="120"
                   value="<?= e((string) $sessRotate) ?>" style="width:150px;">
        </div>
        <div class="form-group" style="margin:0;">
            <label for="remember_days">Keep signed in (days, 0 = off)</label>
            <input class="form-control" type="number" id="remember_days" name="remember_days" min="0" max="90"
                   value="<?= e((string) $rememberDays) ?>" style="width:150px;">
        </div>
        <button class="btn" type="submit">Save</button>
    </form>
    <p class="muted" style="margin-bottom:0;">Rotating the id regularly shrinks the window in which a stolen
        one is worth anything. It happens on page loads only, never mid-request, so background work is not
        interrupted. Sessions are tied to the network they began on rather than to one exact address, so a
        learner moving between wifi and mobile data stays signed in.</p>
    <p class="muted" style="margin-bottom:0;">Keep signed in adds a box to the sign-in form. A device signed in
        with it signs itself back in after the idle timeout, until that many days after the password was
        typed. Signing out, a password change or reset, deactivation, and the user editor's Forget devices
        button all end it.</p>
</div>
