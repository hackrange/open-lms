<?php
/**
 * Open one of the learner's chat channels, or their direct messages (c=0),
 * signing them in to chat first with a short-lived signed token.
 *
 * Only a channel the learner belongs to can be opened, and an admin viewing
 * as someone else is never signed in to chat as them.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/init.php';

use Lms\Acl;
use Lms\ChatService;
use Lms\Impersonation;

$user = Acl::requireAuth();
$uid  = (int) $user['id'];

$wanted  = (int) ($_GET['c'] ?? -1);
$channel = null;
$dm = ChatService::directMessagesForUser($uid);
foreach (array_merge($dm !== null ? [$dm] : [], ChatService::channelsForUser($uid)) as $ch) {
    if ($ch['id'] === $wanted) {
        $channel = $ch;
        break;
    }
}
if ($channel === null) {
    http_response_code(404);
    exit('That chat channel is not available to you.');
}

if (Impersonation::isActive()) {
    http_response_code(403);
    exit('Chat sign-in is not available while viewing the LMS as another user.');
}

// Already signed in to chat this session, or no way to sign in: go straight
// to the channel.
$token = empty($_SESSION['chat_signed_in']) ? ChatService::signInToken($uid) : null;
if ($token === null) {
    redirect($channel['link']);
}
$_SESSION['chat_signed_in'] = true;

$action = ChatService::url() . '/accounts/login/jwt/';
$nonce  = cspNonce();
// This page alone may post a form to the chat server.
header("Content-Security-Policy: default-src 'none'; script-src 'nonce-{$nonce}'; style-src 'unsafe-inline'; "
    . "base-uri 'none'; frame-ancestors 'none'; form-action " . ChatService::url());
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Opening chat</title>
</head>
<body style="font-family: system-ui, sans-serif; padding: 24px; color: #0e0e0e;">
<form id="chat-sign-in" method="post" action="<?= e($action) ?>">
    <input type="hidden" name="token" value="<?= e($token) ?>">
    <p>Signing you in to chat&hellip;</p>
    <noscript><button type="submit">Continue to chat</button></noscript>
</form>
<script nonce="<?= e($nonce) ?>">document.getElementById('chat-sign-in').submit();</script>
</body>
</html>
