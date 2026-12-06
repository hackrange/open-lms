<?php
/**
 * User profile: change password and manage two-factor authentication.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/init.php';

use Lms\Acl;
use Lms\Auth;
use Lms\Database;
use Lms\Encryption;
use Lms\Security;
use Lms\Totp;
use Lms\Qr;
use Lms\UserService;

$user = Acl::requireAuth();
$uid  = (int) $user['id'];

$error   = '';
$success = '';
$newToken = '';
$qrSvg   = '';
$pendingSecret = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Security::requireCsrf();
    $action = (string) ($_POST['action'] ?? '');

    // No profile changes on someone else's account while viewing as them.
    if (\Lms\Impersonation::isActive()) {
        $action = '';
        $error  = 'Profile changes are turned off while you are viewing as another user.';
    }

    // Step-up checks are guesses at a secret, so rate-limit them like sign-in.
    $stepUpKey = 'stepup:' . $uid;
    if (in_array($action, ['change_password', 'disable_totp'], true) && \Lms\RateLimiter::isLocked($stepUpKey)) {
        $action = '';
        $error  = 'Too many attempts. Try again later.';
    }

    // ---------------------------------------------------------------- name
    if ($action === 'update_name') {
        $r = UserService::updateName(
            $uid,
            $uid,
            (string) ($_POST['first_name'] ?? ''),
            (string) ($_POST['last_name'] ?? '')
        );
        if ($r['status'] === 'ok') {
            $success = $r['message'];
            $user['first_name'] = trim((string) ($_POST['first_name'] ?? ''));
            $user['last_name']  = trim((string) ($_POST['last_name'] ?? ''));
            $user['full_name']  = trim($user['first_name'] . ' ' . $user['last_name']);
        } else {
            $error = $r['message'];
        }
    }

    if ($action === 'update_personal_email') {
        $r = UserService::updatePersonalEmail($uid, $uid, (string) ($_POST['personal_email'] ?? ''), true);
        if ($r['status'] === 'ok') {
            $success = $r['message'];
            $user['personal_email'] = strtolower(trim((string) ($_POST['personal_email'] ?? ''))) ?: null;
        } else {
            $error = $r['message'];
        }
    }

    // ------------------------------------------------------------ password
    if ($action === 'change_password') {
        $current = (string) ($_POST['current_password'] ?? '');
        $new     = (string) ($_POST['new_password'] ?? '');

        $row = Database::run('SELECT password_hash FROM users WHERE id = ?', [$uid])->fetch();
        [$policyOk, $policyErrors] = Auth::passwordMeetsPolicy($new);

        if (!$row || $row['password_hash'] === null
            || !Encryption::verifyPassword($current, (string) $row['password_hash'])) {
            \Lms\RateLimiter::recordFailure($stepUpKey, 5, 900);
            $error = 'Your current password is incorrect.';
        } elseif (!$policyOk) {
            $error = implode(' ', $policyErrors);
        } elseif (hash_equals($current, $new)) {
            $error = 'Choose a password that is different from your current one.';
        } else {
            Database::run('UPDATE users SET password_hash = ?, must_change_password = 0 WHERE id = ?',
                [Encryption::hashPassword($new), $uid]);
            // Revoke the other sessions; keep this one.
            Auth::revokeSessions($uid, true);
            \Lms\NotificationService::passwordChanged($user);
            $success = 'Password updated.';
        }
    }

    // -------------------------------------------------------- totp: begin
    if ($action === 'begin_totp' && (int) ($user['totp_enabled'] ?? 0) === 1) {
        $action = '';
        $error  = 'Two-factor authentication is already on. Turn it off first to set up a new authenticator.';
    }
    if ($action === 'begin_totp') {
        $enrollment = Auth::beginTotpEnrollment($user);
        $_SESSION['totp_setup_secret'] = $enrollment['secret'];
        $pendingSecret = $enrollment['secret'];
        $qrSvg = Qr::svg($enrollment['uri']);
    }

    // ------------------------------------------------------ totp: confirm
    if ($action === 'confirm_totp') {
        $secret = (string) ($_SESSION['totp_setup_secret'] ?? '');
        $code   = (string) ($_POST['code'] ?? '');
        if ($secret !== '' && Auth::confirmTotp($uid, $secret, $code)) {
            unset($_SESSION['totp_setup_secret']);
            $success = 'Two-factor authentication is now enabled.';
            $user['totp_enabled'] = 1;
        } else {
            $error = 'That code did not match. Start setup again and try once more.';
            unset($_SESSION['totp_setup_secret']);
        }
    }

    // ------------------------------------------------------- totp: disable
    if ($action === 'disable_totp') {
        // Step-up: needs a current code, so a hijacked session cannot strip 2FA.
        $row    = Database::run('SELECT totp_secret_encrypted FROM users WHERE id = ?', [$uid])->fetch();
        $secret = $row && $row['totp_secret_encrypted'] !== null
            ? Encryption::decrypt((string) $row['totp_secret_encrypted']) : null;
        if ($secret === null || !\Lms\Totp::verify($secret, (string) ($_POST['code'] ?? ''))) {
            \Lms\RateLimiter::recordFailure($stepUpKey, 5, 900);
            $error = 'Enter a valid current authentication code to turn off two-factor authentication.';
        } else {
            Auth::disableTotp($uid);
            \Lms\NotificationService::twoFactorDisabled($user);
            $success = 'Two-factor authentication disabled.';
            $user['totp_enabled'] = 0;
        }
    }

    // ------------------------------------------------------ personal tokens
    require __DIR__ . '/includes/partials/profile-tokens-handle.php';

    // ------------------------------------------- push notifications: opt-in
    // A posted checkbox cannot switch on a source this account is not offered.
    if ($action === 'save_push_prefs') {
        $allowed = \Lms\PushService::sourcesFor($user);
        \Lms\PushService::savePrefs(
            $uid,
            $allowed['discussions'] && isset($_POST['push_discussions']),
            $allowed['email'] && isset($_POST['push_email']),
            $allowed['chat'] && isset($_POST['push_chat'])
        );
        $success = 'Notification choices saved.';
    }
}

$totpEnabled = (int) $user['totp_enabled'] === 1;

// Reading the public key also creates the VAPID pair on first use.
$pushSources = \Lms\PushService::sourcesFor($user);
$pushOffered = \Lms\PushService::availableFor($user);
$pushPrefs   = $pushOffered ? \Lms\PushService::prefs($uid) : ['discussions' => false, 'email' => false, 'chat' => false];
$pushKey     = $pushOffered ? \Lms\WebPush::publicKey() : '';

// The student's school mailbox, once the sync has created or linked it.
$mailbox = \Lms\MailboxService::activeForUser($uid);
$webmailLink = $mailbox !== null ? \Lms\MailboxService::webmailLink($mailbox) : '';

$pageTitle   = 'Profile';
$currentPage = '';
require __DIR__ . '/includes/layout/header.php';
?>

<?php if ($error !== ''): ?>
    <div class="alert alert-error"><?= e($error) ?></div>
<?php endif; ?>
<?php if ($success !== ''): ?>
    <div class="alert alert-success"><?= e($success) ?></div>
<?php endif; ?>

<div class="card-grid">
    <!-- Your name -->
    <div class="card">
        <h3><i class="bi bi-person-vcard"></i> Your name</h3>
        <form method="post" action="/profile.php">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="update_name">
            <div class="form-group">
                <label for="first_name">First name</label>
                <input class="form-control" type="text" id="first_name" name="first_name"
                       value="<?= e($user['first_name'] ?? '') ?>" required>
            </div>
            <div class="form-group">
                <label for="last_name">Last name</label>
                <input class="form-control" type="text" id="last_name" name="last_name"
                       value="<?= e($user['last_name'] ?? '') ?>" required>
            </div>
            <button class="btn" type="submit">Save name</button>
        </form>
    </div>

    <!-- Email addresses -->
    <div class="card">
        <h3><i class="bi bi-envelope-at"></i> Email</h3>
        <div class="form-group">
            <label>Login email</label>
            <input class="form-control" type="email" value="<?= e($user['email'] ?? '') ?>" disabled>
            <p class="muted" style="font-size:0.85rem; margin:4px 0 0;">Used to sign in. Contact an administrator to change it.</p>
        </div>
        <?php if ($mailbox !== null): ?>
            <div class="form-group">
                <label>School mailbox</label>
                <input class="form-control" type="email" value="<?= e((string) $mailbox['address']) ?>" disabled>
                <p class="muted" style="font-size:0.85rem; margin:4px 0 0;">
                    Its password is your LMS password and changes when you change it here.
                    <?php if (($user['auth_source'] ?? 'local') !== 'local' && (int) ($user['sso_link'] ?? 0) !== 1): ?>
                        You sign in with single sign-on, so you have no LMS password yet; ask an administrator to set one.
                    <?php endif; ?>
                    <?php if ($webmailLink !== ''): ?>
                        <a href="<?= e($webmailLink) ?>" target="_blank" rel="noopener noreferrer">Open webmail</a>
                    <?php endif; ?>
                </p>
            </div>
        <?php endif; ?>
        <form method="post" action="/profile.php">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="update_personal_email">
            <div class="form-group">
                <label for="personal_email">Personal email</label>
                <input class="form-control" type="email" id="personal_email" name="personal_email"
                       value="<?= e($user['personal_email'] ?? '') ?>" placeholder="you@personal.example">
                <p class="muted" style="font-size:0.85rem; margin:4px 0 0;">For communications only, never for signing in. Leave blank to remove.</p>
            </div>
            <button class="btn" type="submit">Save personal email</button>
        </form>
    </div>

    <!-- Change password -->
    <div class="card">
        <h3><i class="bi bi-key"></i> Change password</h3>
        <?php if ((int) (Database::run('SELECT must_change_password FROM users WHERE id = ?', [$uid])->fetchColumn() ?: 0) === 1): ?>
            <div class="alert alert-info">This account is still using its generated password. Choose a new password to continue.</div>
        <?php endif; ?>
        <form method="post" action="/profile.php" autocomplete="off">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="change_password">
            <div class="form-group">
                <label for="current_password">Current password</label>
                <input class="form-control" type="password" id="current_password" name="current_password" required>
            </div>
            <div class="form-group">
                <label for="new_password">New password</label>
                <input class="form-control" type="password" id="new_password" name="new_password" required>
            </div>
            <button class="btn" type="submit">Update password</button>
        </form>
    </div>

    <!-- Two-factor -->
    <div class="card" id="totp">
        <h3><i class="bi bi-shield-lock"></i> Two-factor authentication</h3>
        <?php if ($totpEnabled): ?>
            <p class="muted">Two-factor authentication is <strong>enabled</strong>. To turn it off, confirm a current code from your authenticator.</p>
            <form method="post" action="/profile.php" autocomplete="off" style="display:flex; gap:8px; align-items:end; flex-wrap:wrap;">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="disable_totp">
                <div class="form-group" style="margin:0;">
                    <label for="disable_code">Authentication code</label>
                    <input class="form-control" type="text" id="disable_code" name="code"
                           inputmode="numeric" pattern="[0-9]*" maxlength="8" style="width:140px;" required>
                </div>
                <button class="btn btn-secondary" type="submit">Disable</button>
            </form>
        <?php elseif ($qrSvg !== ''): ?>
            <p class="muted">Scan this code with your authenticator app, then enter the 6-digit code.</p>
            <div style="margin:12px 0;"><?= $qrSvg /* trusted server-generated SVG */ ?></div>
            <?php $secretGrouped = trim(chunk_split((string) $pendingSecret, 4, ' ')); ?>
            <p class="muted" style="margin-bottom:4px;">Can't scan it? Enter this key manually in your app (type: time-based):</p>
            <p style="margin:0 0 12px;"><code style="font-size:1.05rem; letter-spacing:1px; user-select:all; background:var(--box); padding:4px 8px; border-radius:4px; border:1px solid var(--border);"><?= e($secretGrouped) ?></code></p>
            <form method="post" action="/profile.php" autocomplete="off">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="confirm_totp">
                <div class="form-group">
                    <label for="code">Authentication code</label>
                    <input class="form-control" type="text" id="code" name="code"
                           inputmode="numeric" pattern="[0-9]*" maxlength="8" required>
                </div>
                <button class="btn" type="submit">Confirm and enable</button>
            </form>
        <?php else: ?>
            <p class="muted">Add a second step at sign-in using an authenticator app.</p>
            <form method="post" action="/profile.php">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="begin_totp">
                <button class="btn" type="submit">Set up two-factor</button>
            </form>
        <?php endif; ?>
    </div>

    <?php require __DIR__ . '/includes/partials/profile-tokens.php'; ?>

    <?php if ($pushOffered): ?>
        <!-- Notifications -->
        <div class="card">
            <h3><i class="bi bi-bell"></i> Notifications</h3>
            <p class="muted">
                Choose what is worth interrupting you for, then turn notifications on
                for each device you want them on.
            </p>
            <form method="post" action="/profile.php">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="save_push_prefs">
                <?php if ($pushSources['discussions']): ?>
                    <div class="form-group">
                        <label>
                            <input type="checkbox" name="push_discussions" value="1"
                                   <?= $pushPrefs['discussions'] ? 'checked' : '' ?>>
                            New discussion messages
                        </label>
                    </div>
                <?php endif; ?>
                <?php if ($pushSources['email']): ?>
                    <div class="form-group">
                        <label>
                            <input type="checkbox" name="push_email" value="1"
                                   <?= $pushPrefs['email'] ? 'checked' : '' ?>>
                            New email
                        </label>
                    </div>
                <?php endif; ?>
                <?php if ($pushSources['chat']): ?>
                    <div class="form-group">
                        <label>
                            <input type="checkbox" name="push_chat" value="1"
                                   <?= $pushPrefs['chat'] ? 'checked' : '' ?>>
                            New chat messages
                        </label>
                    </div>
                <?php endif; ?>
                <button class="btn" type="submit">Save choices</button>
            </form>

            <?php // Per device: the subscription belongs to this browser, not the account. ?>
            <div id="push-setup"
                 data-csrf="<?= e(csrfToken()) ?>"
                 data-vapid="<?= e($pushKey) ?>"
                 style="border-top:1px solid var(--border); margin-top:14px; padding-top:12px;">
                <p class="muted" id="push-status">Checking this device...</p>
                <button class="btn btn-secondary" type="button" id="push-toggle" disabled>
                    Turn on notifications on this device
                </button>
                <p class="muted" style="font-size:0.85rem; margin:10px 0 0;">
                    <i class="bi bi-phone"></i>
                    On iPhone and iPad, add this site to your Home Screen first. Safari
                    delivers notifications only to an installed app.
                </p>
            </div>
        </div>
    <?php endif; ?>
</div>

<?php if ($pushOffered): ?>
    <script nonce="<?= e(cspNonce()) ?>" src="<?= e(asset('/assets/js/push.js')) ?>"></script>
<?php endif; ?>

<?php require __DIR__ . '/includes/layout/footer.php'; ?>
