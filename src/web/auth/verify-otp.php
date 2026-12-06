<?php
/**
 * Email verification by one-time code. Rate limited per client IP (guessing)
 * and per address (resend abuse).
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Auth;
use Lms\Security;
use Lms\RateLimiter;
use Lms\Registration;

if (Auth::isLoggedIn()) {
    redirect('/index.php');
}

$error   = '';
$success = '';
$email   = strtolower(trim((string) ($_GET['email'] ?? $_POST['email'] ?? '')));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Security::requireCsrf();
    $action = (string) ($_POST['action'] ?? 'verify');
    $ip     = Security::clientIp();

    if ($action === 'resend') {
        $resendKey = 'otpresend:' . $ip;
        $addrKey   = 'otpresend_addr:' . hash('sha256', $email);
        if (RateLimiter::isLocked($resendKey) || RateLimiter::isLocked($addrKey)) {
            $error = 'Too many code requests. Please wait a few minutes and try again.';
        } else {
            RateLimiter::recordFailure($resendKey, 5, 900);
            RateLimiter::recordFailure($addrKey, 3, 900);
            Registration::resendEmailOtp($email);
            // Same response whether or not the address exists.
            $success = 'If that address needs verification, a new code is on its way.';
        }
    } else {
        $verifyKey = 'otpverify:' . $ip;
        if (RateLimiter::isLocked($verifyKey)) {
            $error = 'Too many attempts. Please wait a few minutes and try again.';
        } else {
            $result = Registration::verifyEmailOtp($email, (string) ($_POST['code'] ?? ''));
            if ($result['status'] === 'ok') {
                $success = $result['message'];
                // Signed up from a course link: first sign-in goes to the course.
                $signup = $result['signup'] ?? null;
                if (is_array($signup)) {
                    $title = (string) $signup['course']['title'];
                    $success = $signup['outcome'] === 'waiting'
                        ? 'Your email is verified. Enrollment in ' . $title . ' is not open yet, so we will email you as soon as it opens.'
                        : 'Your email is verified and you are enrolled in ' . $title . '. Sign in to start the course.';
                    $_SESSION['intended_url'] = $signup['outcome'] === 'waiting'
                        ? '/courses/catalog.php'
                        : courseUrl($signup['course']);
                }
            } else {
                RateLimiter::recordFailure($verifyKey, 10, 900);
                $error = $result['message'];
            }
        }
    }
}

$pageTitle    = 'Verify your email';
$authSubtitle = 'Enter the code we emailed you';
require __DIR__ . '/../includes/layout/auth-header.php';
?>

<?php if ($success !== ''): ?>
    <div class="alert alert-success"><?= e($success) ?></div>
    <p style="text-align:center;"><a class="btn btn-block" href="/auth/login.php">Go to sign in</a></p>
<?php else: ?>
    <?php if ($error !== ''): ?><div class="alert alert-error"><?= e($error) ?></div><?php endif; ?>

    <form method="post" action="/auth/verify-otp.php" autocomplete="off">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="verify">
        <div class="form-group">
            <label for="email">Email address</label>
            <input class="form-control" type="email" id="email" name="email" value="<?= e($email) ?>" required>
        </div>
        <div class="form-group">
            <label for="code">Verification code</label>
            <input class="form-control" type="text" id="code" name="code" inputmode="numeric"
                   pattern="[0-9]*" maxlength="10" placeholder="10 digit code" required autofocus>
        </div>
        <button class="btn btn-block" type="submit"><i class="bi bi-check2-circle"></i> Verify</button>
    </form>

    <form method="post" action="/auth/verify-otp.php" style="margin-top:12px;">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="resend">
        <input type="hidden" name="email" value="<?= e($email) ?>">
        <button class="btn btn-secondary btn-block" type="submit">Resend code</button>
    </form>
<?php endif; ?>

<?php require __DIR__ . '/../includes/layout/auth-footer.php'; ?>
