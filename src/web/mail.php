<?php
/**
 * In-LMS mail client: the signed-in user's Outlook mailbox through Microsoft
 * Graph with their delegated token. Three panes, driven by mail-api.php,
 * mail-body.php and mail-send.php. ?popout=1 renders a standalone window.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/init.php';

use Lms\Acl;
use Lms\GraphService;
use Lms\OidcService;

$user = Acl::requireAuth();
$uid  = (int) $user['id'];

if (!OidcService::mailEnabled()) {
    http_response_code(404);
    exit('Email is not enabled.');
}

$popout      = isset($_GET['popout']);
$pageTitle   = '';
$currentPage = 'mail';

// Not connected to Microsoft (e.g. local login): offer the O365 sign-in.
if (!GraphService::hasUserToken($uid)) {
    if ($popout) {
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><meta charset="utf-8"><title>Email</title>'
           . '<p style="font:15px system-ui;padding:20px;">Sign in with Office 365 to read your email. '
           . '<a href="/auth/oidc-login.php?return=' . e(rawurlencode('/mail.php?popout=1')) . '">Sign in with Microsoft</a>.</p>';
        exit;
    }
    require __DIR__ . '/includes/layout/header.php';
    echo '<h1 class="page-title">Email</h1>';
    echo '<div class="alert alert-info">Sign in with Office 365 to read and send your email here.</div>';
    echo '<p><a class="btn" href="/auth/oidc-login.php?return=' . e(rawurlencode('/mail.php')) . '"><i class="bi bi-microsoft"></i> Sign in with Microsoft</a></p>';
    require __DIR__ . '/includes/layout/footer.php';
    exit;
}

$nonce = e(cspNonce());

if ($popout) {
    header('Content-Type: text/html; charset=utf-8');
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Email</title>
<link rel="stylesheet" href="/assets/css/bootstrap-icons.min.css">
<link rel="stylesheet" href="<?= e(asset('/assets/css/app.css')) ?>">
<link rel="stylesheet" href="<?= e(asset('/assets/css/mail.css')) ?>">
</head>
<body style="background:var(--body-bg); margin:0;">
<?php require __DIR__ . '/includes/partials/mail-app.php'; ?>
<script src="<?= e(asset('/assets/js/mail-compose.js')) ?>"></script>
<script src="<?= e(asset('/assets/js/mail.js')) ?>"></script>
</body>
</html>
    <?php
    exit;
}

require __DIR__ . '/includes/layout/header.php';
?>
<link rel="stylesheet" href="<?= e(asset('/assets/css/mail.css')) ?>">
<?php require __DIR__ . '/includes/partials/mail-app.php'; ?>
<script src="<?= e(asset('/assets/js/mail-compose.js')) ?>"></script>
<script src="<?= e(asset('/assets/js/mail.js')) ?>"></script>
<?php require __DIR__ . '/includes/layout/footer.php'; ?>
