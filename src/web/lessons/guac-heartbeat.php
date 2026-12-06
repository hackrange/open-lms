<?php
/**
 * Lab heartbeat: the open lab page pings this to keep its ticket's last_seen_at
 * fresh. JSON only, never redirects.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\GuacamoleService;

header('Content-Type: application/json');

$user = currentUser();
if ($user === null) {
    http_response_code(401);
    echo '{"ok":false}';
    exit;
}

$ticket = (string) ($_GET['t'] ?? '');
$row = GuacamoleService::ticketFor($ticket, (int) $user['id']); // owner-scoped
if ($row === null) {
    http_response_code(404);
    echo '{"ok":false}';
    exit;
}

GuacamoleService::touchTicket($ticket, (int) $user['id']);
echo '{"ok":true}';
