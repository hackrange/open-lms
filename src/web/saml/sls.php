<?php
/**
 * Single Logout Service. Handles an IdP-initiated LogoutRequest or the
 * LogoutResponse to our own SP-initiated logout, clearing the local session.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

// Can end the session on a GET, so it must not load from an image or frame tag.
\Lms\Security::refuseEmbeddedRequest();

use Lms\SamlService;

// No SAML message: treat it as a plain sign-out link.
if (!isset($_GET['SAMLRequest']) && !isset($_GET['SAMLResponse'])
    && !isset($_POST['SAMLRequest']) && !isset($_POST['SAMLResponse'])) {
    redirect('/auth/logout.php');
}

// SAML disabled: there is no message to act on, so the session is left alone.
if (!SamlService::isEnabled()) {
    redirect('/auth/login.php');
}

// Validates the message, clears the session and redirects.
try {
    SamlService::processSlo();
} catch (\Throwable $e) {
    error_log('SAML SLS: ' . $e->getMessage());
    redirect('/auth/login.php');
}
