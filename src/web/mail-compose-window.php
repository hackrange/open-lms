<?php
/**
 * Compose window as a real browser window. The opener hands the draft over
 * through sessionStorage under a one-time key, never the query string.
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

if (!OidcService::mailEnabled() || !GraphService::hasUserToken($uid)) {
    http_response_code(404);
    exit('Email is not available.');
}

$nonce = e(cspNonce());
header('Content-Type: text/html; charset=utf-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>New message</title>
<link rel="stylesheet" href="<?= e(asset('/assets/css/bootstrap-icons.min.css')) ?>">
<link rel="stylesheet" href="<?= e(asset('/assets/css/app.css')) ?>">
<link rel="stylesheet" href="<?= e(asset('/assets/css/mail.css')) ?>">
</head>
<body class="mail-compose-standalone">
<?php require __DIR__ . '/includes/partials/mail-compose.php'; ?>
<script src="<?= e(asset('/assets/js/mail-compose.js')) ?>"></script>
<script nonce="<?= $nonce ?>">
(function () {
    'use strict';
    var params = new URLSearchParams(window.location.search);
    var key = params.get('k') || '';
    var draft = {};
    if (key) {
        try {
            draft = JSON.parse(window.sessionStorage.getItem(key) || '{}');
            window.sessionStorage.removeItem(key);   // one use only
        } catch (e) { draft = {}; }
    }
    if (!window.LmsMailCompose) { return; }
    window.LmsMailCompose.openWindowMode(draft);
    if (draft.subject) { document.title = draft.subject; }
}());
</script>
</body>
</html>
