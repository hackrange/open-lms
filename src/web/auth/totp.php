<?php
/**
 * Login step two: TOTP verification. Rate limited per pending user.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Auth;
use Lms\Security;

if (Auth::isLoggedIn()) {
    redirect('/index.php');
}

if (empty($_SESSION['pending_totp_user_id'])) {
    redirect('/auth/login.php');
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Security::requireCsrf();
    $code = (string) ($_POST['code'] ?? '');

    $result = Auth::verifyTotp($code);
    if ($result['status'] === 'ok') {
        redirect(\Lms\Acl::intendedUrl());
    }
    $error = $result['message'] ?? 'Invalid code.';
}

$pageTitle    = 'Two-factor';
$authSubtitle = 'Enter the code from your authenticator app';
require __DIR__ . '/../includes/layout/auth-header.php';
?>

<?php if ($error !== ''): ?>
    <div class="alert alert-error"><?= e($error) ?></div>
<?php endif; ?>

<form method="post" action="/auth/totp.php" autocomplete="off">
    <?= csrfField() ?>
    <div class="form-group">
        <label for="code">Authentication code</label>
        <input class="form-control" type="text" id="code" name="code" inputmode="numeric"
               pattern="[0-9]*" maxlength="8" required autofocus>
    </div>
    <button class="btn btn-block" type="submit"><i class="bi bi-check2-circle"></i> Verify</button>
</form>

<p style="text-align:center; margin-top:18px;">
    <a href="/auth/logout.php">Cancel</a>
</p>

<?php require __DIR__ . '/../includes/layout/auth-footer.php'; ?>
