<?php
/**
 * Single Logout Service. Handles an IdP-initiated LogoutRequest or the
 * LogoutResponse to our own SP-initiated logout, clearing the local session.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Auth;
use Lms\SamlService;

// No SAML message: treat it as a plain sign-out link.
if (!isset($_GET['SAMLRequest']) && !isset($_GET['SAMLResponse'])
    && !isset($_POST['SAMLRequest']) && !isset($_POST['SAMLResponse'])) {
    redirect('/auth/logout.php');
}

// SAML disabled: log out locally.
if (!SamlService::isEnabled()) {
    Auth::logout();
    redirect('/auth/login.php');
}

// Validates the message, clears the session and redirects.
try {
    SamlService::processSlo();
} catch (\Throwable $e) {
    error_log('SAML SLS: ' . $e->getMessage());
    redirect('/auth/login.php');
}
