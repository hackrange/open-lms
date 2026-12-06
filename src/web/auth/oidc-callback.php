<?php
/**
 * OpenID Connect redirect endpoint. Redirects client-side, because a server
 * redirect would not carry the new SameSite=Strict cookie across the
 * cross-site return.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Auth;
use Lms\OidcService;

if (!OidcService::isEnabled()) {
    http_response_code(404);
    exit('Not found.');
}

$result = OidcService::handleCallback();

if ($result['status'] === 'ok') {
    Auth::establishSession($result['user']);
    // Lets sign-out end the Microsoft session too.
    $_SESSION['sso_provider'] = 'oidc';
    // Same-origin only: the page they were headed to, else the relay state.
    $relay = \Lms\Acl::intendedUrl(((string) $result['relay']) ?: '/index.php');
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
       . '<meta http-equiv="refresh" content="0;url=' . e($relay) . '">'
       . '<title>Signing in</title></head><body>'
       . '<p>Signed in. <a href="' . e($relay) . '">Continue</a>.</p>'
       . '</body></html>';
    exit;
}

$pageTitle    = 'Sign-in failed';
$authSubtitle = '';
require __DIR__ . '/../includes/layout/auth-header.php';
echo '<div class="alert alert-error">' . e($result['message'] ?? 'Single sign-on failed.') . '</div>';
echo '<p style="text-align:center;"><a class="btn btn-block" href="/auth/login.php">Back to sign in</a></p>';
require __DIR__ . '/../includes/layout/auth-footer.php';
