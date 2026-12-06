<?php
/**
 * Guacamole lab boot page: sends the browser to the proxied client at
 * /lab/<ticket>/ (on the lab address when LAB_URL is set). The ticket must
 * belong to the signed-in user.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Acl;
use Lms\GuacamoleService;

$user = Acl::requireAuth();
$uid  = (int) $user['id'];

$ticket = (string) ($_GET['t'] ?? '');
$row    = GuacamoleService::ticketFor($ticket, $uid);
if ($row === null) {
    http_response_code(404);
    exit('This lab session is not available. Please launch the lab again.');
}

$clientId = (string) $row['client_id'];
$auth     = GuacamoleService::ticketAuthResult($row); // null in "learner signs in" mode

// Deep-link to the connection when one resolved, else home. The sign-in token
// rides in the URL fragment, which never reaches a server or its logs.
$labPath  = \Lms\Security::labOrigin() . '/lab/' . $ticket . '/';
$fragment = $clientId !== '' ? '#/client/' . $clientId : '#/';
$authToken = is_array($auth) ? (string) ($auth['authToken'] ?? '') : '';
if ($authToken !== '') {
    $fragment .= '?token=' . rawurlencode($authToken);
}

$nonce = cspNonce();
// Encoded to be safe inside a <script> element.
$seedJson = $auth === null
    ? 'null'
    : json_encode($auth, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES);
$destJson = json_encode($labPath . $fragment, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES);

header('Content-Type: text/html; charset=utf-8');
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Starting lab…</title>
    <style nonce="<?= e($nonce) ?>">
        body { font-family: system-ui, -apple-system, Segoe UI, Roboto, sans-serif;
               display: flex; align-items: center; justify-content: center;
               min-height: 100vh; margin: 0; color: #0E0E0E; background: #fff; }
        .box { text-align: center; }
        .spin { width: 34px; height: 34px; border: 3px solid #eee; border-top-color: #D71105;
                border-radius: 50%; animation: r 0.8s linear infinite; margin: 0 auto 14px; }
        @keyframes r { to { transform: rotate(360deg); } }
        noscript { color: #b00; }
        #startFallback { display: none; margin-top: 6px; }
        .startbtn { display: inline-block; margin-top: 8px; padding: 12px 22px; background: #D71105;
                    color: #fff; text-decoration: none; border-radius: 6px; font-weight: 600; }
    </style>
</head>
<body>
    <div class="box">
        <div class="spin" id="bootSpin"></div>
        <p id="bootMsg">Starting your lab…</p>
        <div id="startFallback">
            <a class="startbtn" href="<?= e($labPath . $fragment) ?>">Open your lab</a>
        </div>
        <noscript>JavaScript is required to start the lab.</noscript>
    </div>
    <script nonce="<?= e($nonce) ?>">
        (function () {
            // Clear stale auth first: 1.6 stores auth as JSON, and a raw token in
            // GUAC_AUTH_TOKEN makes the client throw on load and render blank.
            try {
                localStorage.removeItem('GUAC_AUTH_TOKEN');
                localStorage.removeItem('GUAC_AUTH');
            } catch (e) { /* storage disabled: harmless */ }

            function offerButton() {
                var s = document.getElementById('bootSpin');
                if (s) { s.style.display = 'none'; }
                var m = document.getElementById('bootMsg');
                if (m) { m.textContent = 'Your lab is ready'; }
                var f = document.getElementById('startFallback');
                if (f) { f.style.display = 'block'; }
            }

            // iOS Safari blocks scripted navigation without a gesture, so touch devices get a tap target.
            var coarse = (window.matchMedia && window.matchMedia('(pointer: coarse)').matches) ||
                         ('ontouchstart' in window) || (navigator.maxTouchPoints > 0);
            if (coarse) {
                offerButton();
            } else {
                location.replace(<?= $destJson ?>);
                setTimeout(offerButton, 1500); // safety net if navigation is blocked
            }
        })();
    </script>
</body>
</html>
