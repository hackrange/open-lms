<?php
/**
 * Begin OpenID Connect (Microsoft Entra ID) sign-in. Redirects to the provider.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\OidcService;

if (!OidcService::isEnabled()) {
    http_response_code(404);
    exit('Not found.');
}

$returnTo = isset($_GET['return']) ? (string) $_GET['return'] : null;
OidcService::begin($returnTo);
