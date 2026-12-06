<?php
// Exercise the dynamic lab path end to end: launch (boots a container + ticket),
// report, then expire + prune (tears the container down).
// Author: Tim Rice
declare(strict_types=1);
require '/tmp/cli_boot.php';

use Lms\GuacamoleService;
use Lms\Database;

$content = ['lab' => [
    'enabled'     => 1,
    'image'       => 'kali-lab-ssh:latest',
    'protocol'    => 'ssh',
    'ttl_minutes' => 30,
]];
$user = ['id' => 1, 'username' => 'admin'];

echo "=== launch ===\n";
$launch = GuacamoleService::createLabTicket($content, $user);
echo 'launch: ' . json_encode($launch) . "\n";
if (!$launch) {
    echo "LAUNCH FAILED\n";
    exit(1);
}
$row = Database::run(
    'SELECT ticket, backend_host, lab_id, node_id, expires_at FROM guac_lab_tickets WHERE ticket = ?',
    [$launch['ticket']]
)->fetch();
echo 'ticket row: ' . json_encode($row) . "\n";

if (($argv[1] ?? '') === 'teardown') {
    echo "=== expire + prune (teardown) ===\n";
    Database::run('UPDATE guac_lab_tickets SET expires_at = DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE ticket = ?', [$launch['ticket']]);
    GuacamoleService::pruneTickets();
    $still = Database::run('SELECT COUNT(*) FROM guac_lab_tickets WHERE ticket = ?', [$launch['ticket']])->fetchColumn();
    echo "ticket rows left: {$still}\n";
}
