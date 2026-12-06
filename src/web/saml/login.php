<?php
/**
 * SP-initiated SAML login. Redirects the browser to the identity provider.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Auth;
use Lms\Config;
use Lms\SamlService;

if (Auth::isLoggedIn()) {
    redirect('/index.php');
}
if (!SamlService::isEnabled()) {
    redirect('/auth/login.php');
}

// Optional same-site return target.
$returnTo = null;
$raw = (string) ($_GET['returnTo'] ?? '');
if ($raw !== '' && preg_match('#^/[A-Za-z0-9/_.\-?=&]*$#', $raw) && !str_contains($raw, "\n")) {
    $returnTo = rtrim((string) Config::get('app.url', ''), '/') . $raw;
}

SamlService::login($returnTo);
