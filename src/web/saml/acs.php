<?php
/**
 * Assertion Consumer Service: the identity provider POSTs the SAML response
 * here. On success the session is established and the browser is redirected
 * client-side.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Auth;
use Lms\SamlService;

if (!SamlService::isEnabled()) {
    http_response_code(404);
    exit('Not found.');
}

try {
    $result = SamlService::processAcs();
} catch (\Throwable $e) {
    // A malformed response is a failed sign-in, not a server error.
    error_log('SAML ACS: ' . $e->getMessage());
    $result = ['status' => 'error', 'message' => 'Single sign-on failed.'];
}

if ($result['status'] === 'ok') {
    Auth::establishSession($result['user']);
    // Used for SLO and the O365 mail shortcut.
    $_SESSION['sso_provider'] = 'saml';
    // The page the user was headed to, else RelayState, else the dashboard.
    $relay = \Lms\Acl::intendedUrl(((string) $result['relay']) ?: '/index.php');
    // Client-side redirect: a server redirect after the cross-site POST would
    // not carry the new SameSite=Strict cookie.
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
