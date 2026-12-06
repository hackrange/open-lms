<?php
/**
 * "Forgot password" request page. Always shows the same confirmation, so it
 * does not reveal whether an address has an account.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Auth;
use Lms\Security;
use Lms\Turnstile;
use Lms\PasswordReset;

if (Auth::isLoggedIn()) {
    redirect('/index.php');
}

$available = PasswordReset::enabled();
$done      = false;
$message   = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $available) {
    Security::requireCsrf();
    if (!Turnstile::verify((string) ($_POST['cf-turnstile-response'] ?? ''), Security::clientIp())) {
        $message = 'Please complete the verification challenge and try again.';
    } else {
        $r = PasswordReset::requestReset((string) ($_POST['email'] ?? ''), Security::clientIp());
        $done    = true;
        $message = $r['message'];
    }
}

$pageTitle    = 'Reset password';
$authSubtitle = 'Reset your password';
require __DIR__ . '/../includes/layout/auth-header.php';
?>

<?php if (!$available): ?>
    <div class="alert alert-info">Password reset is not available. Please contact an administrator.</div>
    <p style="text-align:center;"><a href="/auth/login.php">Back to sign in</a></p>
<?php elseif ($done): ?>
    <div class="alert alert-success"><?= e($message) ?></div>
    <p style="text-align:center;"><a href="/auth/login.php">Back to sign in</a></p>
<?php else: ?>
    <?php if ($message !== ''): ?>
        <div class="alert alert-error"><?= e($message) ?></div>
    <?php endif; ?>
    <p class="muted">Enter your account email and we'll send you a link to choose a new password.</p>
    <form method="post" action="/auth/forgot-password.php" autocomplete="off">
        <?= csrfField() ?>
        <div class="form-group">
            <label for="email">Email</label>
            <input class="form-control" type="email" id="email" name="email"
                   value="<?= e($_POST['email'] ?? '') ?>" required autofocus>
        </div>
        <?= Turnstile::widget() ?>
        <button class="btn btn-block" type="submit"><i class="bi bi-envelope"></i> Send reset link</button>
    </form>
    <?= Turnstile::scriptTag() ?>
    <p style="text-align:center; margin-top:14px;"><a href="/auth/login.php">Back to sign in</a></p>
<?php endif; ?>

<?php require __DIR__ . '/../includes/layout/auth-footer.php'; ?>
