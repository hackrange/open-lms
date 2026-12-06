<?php
/**
 * Start or stop impersonating another user ("view as"). Authority is decided
 * by Impersonation against the real acting user, never by the posted id.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/init.php';

use Lms\Acl;
use Lms\Security;
use Lms\Impersonation;

$user = Acl::requireAuth();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('/index.php');
}
Security::requireCsrf();

$action = (string) ($_POST['action'] ?? '');

// Only ever redirect to a local, same-site path.
$safeReturn = static fn (?string $path): string => \Lms\Security::localPath($path);

if ($action === 'stop') {
    Impersonation::stop();
    redirect($safeReturn($_POST['return'] ?? ''));
}

if ($action === 'start') {
    // Nesting is refused inside start().
    $actorId  = (int) $user['id'];
    $targetId = (int) ($_POST['user_id'] ?? 0);
    if (!Impersonation::start($actorId, $targetId)) {
        http_response_code(403);
        exit('You cannot impersonate this user.');
    }
    redirect('/index.php');
}

redirect('/index.php');
