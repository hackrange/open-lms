<?php
/**
 * Email verification landing page. Consumes a single-use token.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Registration;

$token  = (string) ($_GET['token'] ?? '');
$result = $token !== ''
    ? Registration::verifyEmail($token)
    : ['status' => 'error', 'message' => 'No verification token was provided.'];

$pageTitle    = 'Email verification';
$authSubtitle = '';
require __DIR__ . '/../includes/layout/auth-header.php';
?>

<?php if ($result['status'] === 'ok'): ?>
    <div class="alert alert-success"><?= e($result['message']) ?></div>
<?php else: ?>
    <div class="alert alert-error"><?= e($result['message']) ?></div>
<?php endif; ?>

<p style="text-align:center;"><a class="btn btn-block" href="/auth/login.php">Go to sign in</a></p>

<?php require __DIR__ . '/../includes/layout/auth-footer.php'; ?>
