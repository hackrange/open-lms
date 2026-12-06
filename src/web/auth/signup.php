<?php
/**
 * Open self-signup. The new student account must verify its email before
 * signing in. Rate limited per client IP.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Auth;
use Lms\Config;
use Lms\Security;
use Lms\Turnstile;
use Lms\Registration;

if (Auth::isLoggedIn()) {
    redirect('/index.php');
}

$signupEnabled = (bool) Config::get('auth.signup.enabled', false);

$error   = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $signupEnabled) {
    Security::requireCsrf();
    $result = Registration::submitForm($_POST);
    if ($result['status'] === 'ok') {
        redirect('/auth/verify-otp.php?email=' . urlencode(strtolower(trim((string) ($_POST['email'] ?? '')))));
    } elseif ($result['status'] === 'exists') {
        // Same destination as a new address, so the form does not reveal
        // whether an email has an account. No code is sent.
        redirect('/auth/verify-otp.php?email=' . urlencode(strtolower(trim((string) ($_POST['email'] ?? '')))));
    } else {
        $error = $result['message'];
    }
}

$pageTitle    = 'Create account';
$authSubtitle = 'Create your student account';
require __DIR__ . '/../includes/layout/auth-header.php';
?>

<?php if (!$signupEnabled): ?>
    <div class="alert alert-info">Signups are currently closed. Please contact an administrator.</div>
<?php elseif ($success !== ''): ?>
    <div class="alert alert-success"><?= e($success) ?></div>
    <p style="text-align:center;"><a href="/auth/login.php">Back to sign in</a></p>
<?php else: ?>
    <?php if ($error !== ''): ?>
        <div class="alert alert-error"><?= e($error) ?></div>
    <?php endif; ?>
    <form method="post" action="/auth/signup.php" autocomplete="off">
        <?= csrfField() ?>
        <div class="form-group">
            <label for="first_name">First name</label>
            <input class="form-control" type="text" id="first_name" name="first_name"
                   value="<?= e($_POST['first_name'] ?? '') ?>" required autofocus>
        </div>
        <div class="form-group">
            <label for="last_name">Last name</label>
            <input class="form-control" type="text" id="last_name" name="last_name"
                   value="<?= e($_POST['last_name'] ?? '') ?>" required>
        </div>
        <div class="form-group">
            <label for="email">Email</label>
            <input class="form-control" type="email" id="email" name="email"
                   value="<?= e($_POST['email'] ?? '') ?>" required>
            <small class="muted">Your email address is also your sign-in name.</small>
        </div>
        <div class="form-group">
            <label for="password">Password</label>
            <input class="form-control" type="password" id="password" name="password" required autocomplete="new-password">
            <small class="muted">At least 12 characters. Avoid common or previously-breached passwords.</small>
        </div>
        <?= Turnstile::widget() ?>
        <button class="btn btn-block" type="submit"><i class="bi bi-person-plus"></i> Create account</button>
    </form>
    <?= Turnstile::scriptTag() ?>
    <p style="text-align:center; margin-top:18px;">
        Already have an account? <a href="/auth/login.php">Sign in</a>
    </p>
<?php endif; ?>

<?php require __DIR__ . '/../includes/layout/auth-footer.php'; ?>
