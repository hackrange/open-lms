<?php
/**
 * Launch one of the signed-in user's own Guacamole connections (their "live
 * environment") through the /lab/<ticket>/ reverse proxy. The sign-in happens
 * server-side with the user's own account, so Guacamole decides which
 * connection names resolve.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

// Acts on a plain GET, so it must not be reachable from an image or frame tag.
\Lms\Security::refuseEmbeddedRequest();

use Lms\Acl;
use Lms\GuacamoleService;

$user = Acl::requireAuth();
$uid  = (int) $user['id'];

// Phones are refused, as for lesson labs. See Lms\Device.
if (\Lms\Device::isPhone()) {
    require APP_ROOT . '/includes/partials/lab-phone-refusal.php';
    exit;
}

if (!GuacamoleService::hasAccount($uid)) {
    http_response_code(404);
    exit('No live environment is available for your account.');
}

// Cross-site visits never launch directly.
if (\Lms\Security::isCrossSiteRequest()) {
    redirect('/environment.php');
}
$connection = trim((string) ($_GET['connection'] ?? ''));
if ($connection === '') {
    redirect('/environment.php');
}

$launch = GuacamoleService::createLabTicket(
    ['auth_mode' => 'profile', 'connection' => $connection],
    $user
);
if ($launch !== null) {
    redirect('/lessons/guac-boot.php?t=' . rawurlencode($launch['ticket']));
}

http_response_code(502);
header('Content-Type: text/html; charset=utf-8');
echo '<!doctype html><meta charset="utf-8"><title>Environment unavailable</title>'
   . '<p>Your live environment could not be started right now. Please try again shortly.</p>';
