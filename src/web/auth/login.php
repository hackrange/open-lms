<?php
/**
 * Local login, step one. Hands over to the TOTP step when it is enabled.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Auth;
use Lms\Security;
use Lms\SamlService;
use Lms\OidcService;

if (Auth::isLoggedIn()) {
    redirect('/index.php');
}

$error        = '';
$localEnabled = Auth::localLoginEnabled();
$samlEnabled  = SamlService::isEnabled();
$oidcEnabled  = OidcService::isEnabled();
$ssoEnabled   = $samlEnabled || $oidcEnabled;
$samlOnly     = $ssoEnabled && !$localEnabled;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Security::requireCsrf();
    $username = trim((string) ($_POST['username'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');
    // Read by Auth::establishSession once the password (and any code) is good.
    $_SESSION['remember_requested'] = !empty($_POST['remember']) && \Lms\RememberDevice::enabled();

    // The form may post in SAML-only mode so the break-glass admin can get in;
    // Auth::login enforces that rule.
    $result = Auth::login($username, $password);
    switch ($result['status']) {
        case 'ok':
            redirect(\Lms\Acl::intendedUrl());
        case 'requires_totp':
            // Leave intended_url in the session; the TOTP step consumes it.
            redirect('/auth/totp.php');
        default:
            $error = $result['message'] ?? 'Unable to sign in.';
    }
}

$pageTitle    = 'Sign in';
$authSubtitle = 'Sign in to continue';
require __DIR__ . '/../includes/layout/auth-header.php';
?>

<?php if ($error !== ''): ?>
    <div class="alert alert-error"><?= e($error) ?></div>
<?php endif; ?>
<?php if (isset($_GET['exists'])): ?>
    <div class="alert alert-info">An account with that email already exists. Please sign in below.</div>
<?php endif; ?>

<?php if ($samlEnabled): ?>
    <a class="btn btn-block" href="/saml/login.php">
        <i class="bi bi-shield-lock"></i> Sign in with single sign-on
    </a>
<?php endif; ?>

<?php if ($oidcEnabled): ?>
    <a class="btn btn-block" href="/auth/oidc-login.php" style="<?= $samlEnabled ? 'margin-top:12px;' : '' ?>">
        <i class="bi bi-microsoft"></i> <?= e(OidcService::buttonLabel()) ?>
    </a>
<?php endif; ?>

<?php if ($localEnabled): ?>
    <form method="post" action="/auth/login.php" autocomplete="off" style="<?= $ssoEnabled ? 'margin-top:12px;' : '' ?>">
        <?= csrfField() ?>
        <div class="form-group">
            <label for="username">Username or email</label>
            <input class="form-control" type="text" id="username" name="username" required <?= $samlEnabled ? '' : 'autofocus' ?>>
        </div>
        <div class="form-group">
            <label for="password">Password</label>
            <input class="form-control" type="password" id="password" name="password" required>
        </div>
        <?php if (\Lms\RememberDevice::enabled()): ?>
            <div class="form-group">
                <label style="font-weight:normal;">
                    <input type="checkbox" name="remember" value="1">
                    Keep me signed in on this device for <?= e((string) \Lms\RememberDevice::days()) ?> days
                </label>
                <p class="muted" style="font-size:0.8rem; margin:4px 0 0;">Only on a device that is yours alone. Signing out turns it off.</p>
            </div>
        <?php endif; ?>
        <button class="btn <?= $ssoEnabled ? 'btn-secondary' : '' ?> btn-block" type="submit">
            <i class="bi bi-box-arrow-in-right"></i> Sign in
        </button>
        <?php if (\Lms\PasswordReset::enabled()): ?>
            <p style="text-align:center; margin-top:12px;">
                <a href="/auth/forgot-password.php" style="font-size:0.85rem;">Forgot your password?</a>
            </p>
        <?php endif; ?>
    </form>
<?php elseif ($samlOnly): ?>
    <!-- Break-glass: hidden by default, only the designated admin may use it. -->
    <p style="text-align:center; margin-top:16px;">
        <a href="#" id="breakGlassToggle" style="color:var(--muted); font-size:0.85rem;">Administrator local sign-in</a>
    </p>
    <form method="post" action="/auth/login.php" autocomplete="off" id="breakGlassForm" style="display:none; margin-top:8px;">
        <?= csrfField() ?>
        <div class="alert alert-info">Break-glass sign-in for the administrator account only. Everyone else must use single sign-on.</div>
        <div class="form-group">
            <label for="username">Administrator username or email</label>
            <input class="form-control" type="text" id="username" name="username" required>
        </div>
        <div class="form-group">
            <label for="password">Password</label>
            <input class="form-control" type="password" id="password" name="password" required>
        </div>
        <button class="btn btn-secondary btn-block" type="submit">
            <i class="bi bi-unlock"></i> Break-glass sign in
        </button>
    </form>
    <script nonce="<?= e(cspNonce()) ?>">
        (function () {
            var toggle = document.getElementById('breakGlassToggle');
            var form = document.getElementById('breakGlassForm');
            if (toggle && form) {
                toggle.addEventListener('click', function (ev) {
                    ev.preventDefault();
                    form.style.display = form.style.display === 'none' ? 'block' : 'none';
                });
            }
        })();
    </script>
<?php else: ?>
    <div class="alert alert-info">Local sign-in is disabled.</div>
<?php endif; ?>

<?php if ($localEnabled && (bool) \Lms\Config::get('auth.signup.enabled', false)): ?>
<p style="text-align:center; margin-top:18px;">
    New here? <a href="/auth/signup.php">Create an account</a>
</p>
<?php endif; ?>

<?php require __DIR__ . '/../includes/layout/auth-footer.php'; ?>
