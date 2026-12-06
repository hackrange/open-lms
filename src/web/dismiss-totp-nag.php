<?php
/**
 * Dismiss the "set up two-factor" nag for the current login session. The prompt
 * reappears on the next sign-in until the user enables TOTP.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/init.php';

use Lms\Acl;
use Lms\Security;

Acl::requireAuth();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && Security::validateCsrf($_POST['csrf_token'] ?? null, false)) {
    $_SESSION['totp_nag_dismissed'] = 1;
}

// Only ever redirect to a local path.
redirect(Security::localPath($_POST['return'] ?? null));
