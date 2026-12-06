<?php
/**
 * Sign out. A single sign-on user is also logged out at the identity provider
 * when it supports it.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

// Acts on a plain GET, so it must not be reachable from an image or frame tag.
\Lms\Security::refuseEmbeddedRequest();

use Lms\Auth;
use Lms\SamlService;
use Lms\OidcService;

$user = Auth::currentUser();

// Sign out only on a CSRF-checked POST or a link from our own pages; anything
// else gets a page that asks first.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    \Lms\Security::requireCsrf();
} elseif ($user !== null && !\Lms\Security::isSameOriginRequest()) {
    $pageTitle = 'Sign out';
    require __DIR__ . '/../includes/layout/auth-header.php';
    ?>
    <h2>Sign out?</h2>
    <p class="muted">You are signed in as <?= e((string) ($user['full_name'] ?: $user['username'])) ?>.</p>
    <form method="post" action="/auth/logout.php">
        <?= csrfField() ?>
        <button class="btn btn-block" type="submit">Sign out</button>
    </form>
    <p style="margin-top:12px;"><a href="/index.php">Stay signed in</a></p>
    <?php
    require __DIR__ . '/../includes/layout/auth-footer.php';
    exit;
}
// The method recorded at sign-in wins over the account's auth_source.
$provider = (string) ($_SESSION['sso_provider'] ?? ($user['auth_source'] ?? ''));

if ($provider === 'saml' && SamlService::isEnabled() && SamlService::sloConfigured()) {
    // Redirects and exits.
    SamlService::logout();
}

if ($provider === 'oidc' && OidcService::isEnabled() && OidcService::forceLogout()) {
    Auth::logout();          // clear the local session first
    OidcService::logout();   // redirect to Microsoft's logout endpoint (exits)
}

Auth::logout();
redirect('/auth/login.php');
