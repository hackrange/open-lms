<?php
/**
 * Machine endpoint: a pve-broker fetches its Proxmox connection config by
 * presenting its X-Broker-Token (constant-time match).
 *
 * The response includes the decrypted Proxmox API token: serve only to the
 * holder of the matching broker token, over TLS.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\PveNodeService;
use Lms\AuditLog;

header('Content-Type: application/json');
header('Cache-Control: no-store');

// Count and record wrong tokens per address.
$throttleKey = 'pvecfg:' . \Lms\Security::clientIp();
if (\Lms\RateLimiter::isLocked($throttleKey)) {
    http_response_code(429);
    echo json_encode(['ok' => false, 'error' => 'too many attempts']);
    exit;
}

$token = (string) ($_SERVER['HTTP_X_BROKER_TOKEN'] ?? '');
if ($token === '') {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'missing X-Broker-Token']);
    exit;
}

$cfg = PveNodeService::configForBrokerToken($token);
if ($cfg === null) {
    \Lms\RateLimiter::recordFailure($throttleKey, 10, 900);
    AuditLog::record('pve_broker_config_refused', null, 'pve_node', null);
    // Do not reveal whether the token or the enabled flag was the problem.
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'unauthorized']);
    exit;
}

AuditLog::record('pve_broker_config_fetch', null, 'pve_node', (int) $cfg['node_id'], 'name=' . $cfg['name']);
echo json_encode(['ok' => true] + $cfg);
