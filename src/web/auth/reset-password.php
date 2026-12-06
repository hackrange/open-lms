<?php
/**
 * Password-reset completion page: checks the emailed token and sets a new
 * password. Throttled per IP.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Auth;
use Lms\Security;
use Lms\RateLimiter;
use Lms\PasswordReset;

if (Auth::isLoggedIn()) {
    redirect('/index.php');
}
if (!PasswordReset::enabled()) {
    http_response_code(404);
    exit('Not found.');
}

$token   = trim((string) ($_GET['token'] ?? $_POST['token'] ?? ''));
$error   = '';
$success = false;

$ipKey = 'pwreset_do:' . Security::clientIp();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Security::requireCsrf();
    if (RateLimiter::isLocked($ipKey)) {
        $error = 'Too many attempts. Please try again in a few minutes.';
    } else {
        $r = PasswordReset::complete($token, (string) ($_POST['password'] ?? ''));
        if ($r['status'] === 'ok') {
            $success = true;
        } else {
            RateLimiter::recordFailure($ipKey, 12, 900);
            $error = $r['message'];
        }
    }
}

$validToken = !$success && PasswordReset::validateToken($token) !== null;

$pageTitle    = 'Reset password';
$authSubtitle = 'Choose a new password';
require __DIR__ . '/../includes/layout/auth-header.php';
?>

<?php if ($success): ?>
    <div class="alert alert-success">Your password has been reset. You can now sign in.</div>
    <p style="text-align:center;"><a class="btn btn-block" href="/auth/login.php">Sign in</a></p>
<?php elseif (!$validToken): ?>
    <div class="alert alert-error"><?= e($error !== '' ? $error : 'This reset link is invalid or has expired.') ?></div>
    <p style="text-align:center;"><a href="/auth/forgot-password.php">Request a new reset link</a></p>
<?php else: ?>
    <?php if ($error !== ''): ?>
        <div class="alert alert-error"><?= e($error) ?></div>
    <?php endif; ?>
    <form method="post" action="/auth/reset-password.php" autocomplete="off">
        <?= csrfField() ?>
        <input type="hidden" name="token" value="<?= e($token) ?>">
        <div class="form-group">
            <label for="password">New password</label>
            <input class="form-control" type="password" id="password" name="password" required autofocus autocomplete="new-password">
        </div>
        <button class="btn btn-block" type="submit"><i class="bi bi-check2-circle"></i> Set new password</button>
    </form>
<?php endif; ?>

<?php require __DIR__ . '/../includes/layout/auth-footer.php'; ?>
