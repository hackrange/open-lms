<?php
/**
 * Live Labs: POST handling (save / delete / test a lab node). Produces
 * $error / $notice for the page. Admin-gated by the caller.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);
if (!defined('APP_ROOT')) { return; }

use Lms\LabNodeService;
use Lms\NodeTls;
use Lms\BrokerClient;
use Lms\GuacamoleService;
use Lms\LabNetRuleService;
use Lms\LabPrivateNetService;
use Lms\PveNodeService;
use Lms\PveBrokerClient;
use Lms\Security;

/** Push the private networks Full internet labs may reach to every enabled node. */
$syncPrivateNets = static function (): string {
    $payload = LabPrivateNetService::payload();
    $ok = 0; $fail = 0;
    foreach (LabNodeService::listNodes() as $node) {
        if (empty($node['enabled'])) {
            continue;
        }
        BrokerClient::syncPrivateNets($node, $payload) ? $ok++ : $fail++;
    }
    return $fail === 0
        ? "Sent to {$ok} node(s). A node applies it within a minute."
        : "Sent to {$ok} node(s); {$fail} did not accept it. Check that the node is reachable and its broker is up to date, then save again.";
};

/** Push the current internet-access rules to every enabled node's gateway. */
$syncNetRules = static function (): string {
    $rules   = LabNetRuleService::syncPayload();
    $ok = 0; $fail = 0;
    foreach (LabNodeService::listNodes() as $node) {
        if (empty($node['enabled'])) {
            continue;
        }
        if (BrokerClient::syncNetRules($node, $rules)) {
            $ok++;
        } else {
            $fail++;
        }
    }
    return $fail === 0
        ? "Internet-access rules synced to {$ok} node(s)."
        : "Synced to {$ok} node(s); {$fail} did not respond.";
};

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_POST['lab_action'] ?? '') === '') {
    return;
}
if (!Security::validateCsrf($_POST['csrf_token'] ?? null, false)) {
    $error = 'Your session expired. Please try again.';
    return;
}

switch ((string) $_POST['lab_action']) {
    case 'save_vm_console':
        // Shown to learners beside the VM console. Same character set as the seed script.
        $pw = trim((string) ($_POST['vm_console_password'] ?? ''));
        if ($pw !== '' && !preg_match('/^[A-Za-z0-9._@%+=-]{6,64}$/', $pw)) {
            $error = 'Use 6 to 64 letters, digits or . _ @ % + = -';
            break;
        }
        \Lms\Settings::set('vm_console_password', $pw);
        \Lms\AuditLog::record('vm_console_login_update', (int) $actor['id'], 'labs', null, $pw === '' ? 'cleared' : 'set');
        $notice = 'VM console login saved.';
        break;

    case 'save_node':
        if (trim((string) ($_POST['name'] ?? '')) === '') {
            $error = 'A node name is required.';
            break;
        }
        if (NodeTls::normalize((string) ($_POST['tls_fingerprint'] ?? '')) === null) {
            $error = 'The certificate fingerprint must be a SHA-256 fingerprint: 64 hex digits, with or without colons.';
            break;
        }
        try {
            LabNodeService::save($_POST);
            // Give the /lab proxy the node's pinned certificate (or drop it).
            NodeTls::syncProxyCerts();
            $notice = 'Lab node saved.';
        } catch (\Throwable $e) {
            $error = 'Could not save the node.';
        }
        break;

    case 'delete_node':
        LabNodeService::delete((int) ($_POST['node_id'] ?? 0));
        NodeTls::syncProxyCerts();
        $notice = 'Lab node removed.';
        break;

    case 'toggle_node':
        $enable = ($_POST['enable'] ?? '') === '1';
        $node = LabNodeService::getNode((int) ($_POST['node_id'] ?? 0));
        if ($node === null || !LabNodeService::setEnabled((int) $node['id'], $enable)) {
            $error = 'That lab node no longer exists.';
            break;
        }
        $name = (string) $node['name'];
        if ($enable) {
            // A disabled node misses rule syncs; catch it up as it rejoins the pool.
            $synced = BrokerClient::syncNetRules($node, LabNetRuleService::syncPayload());
            BrokerClient::syncPrivateNets($node, LabPrivateNetService::payload());
            $notice = "Node {$name} enabled; new labs can be scheduled on it again."
                    . ($synced ? '' : '  (Its internet-access rules did not sync; use Re-sync rules.)');
        } else {
            $notice = "Node {$name} disabled; new labs go to the other enabled nodes.  Labs already running on it are unaffected.";
            if (LabNodeService::enabledNodes() === []) {
                $notice .= '  Warning: no lab nodes are enabled now, so no lab can start.';
            }
        }
        break;

    case 'test_node':
        $node = LabNodeService::getNode((int) ($_POST['node_id'] ?? 0));
        $health = $node !== null ? BrokerClient::health($node) : null;
        if ($health !== null && !empty($health['ok'])) {
            $notice = 'Broker reachable: ' . (int) ($health['running'] ?? 0)
                    . ' running of ' . (int) ($health['capacity'] ?? 0) . ' capacity.';
        } else {
            $error = 'The broker did not respond. Check the URL and shared secret.';
        }
        break;

    case 'add_image':
        $newImageTag = trim((string) ($_POST['image_tag'] ?? ''));
        if ($newImageTag === '') {
            $error = 'An image name (Docker tag) is required.';
            break;
        }
        // Edit with a changed tag: drop the old entry so it is a rename, not a copy.
        $origImageTag = trim((string) ($_POST['orig_image_tag'] ?? ''));
        if ($origImageTag !== '' && $origImageTag !== $newImageTag) {
            GuacamoleService::removeLabImage($origImageTag);
        }
        GuacamoleService::addLabImage($newImageTag, (string) ($_POST['image_label'] ?? ''));
        $notice = 'Lab image saved.';
        break;

    case 'remove_image':
        GuacamoleService::removeLabImage((string) ($_POST['image_tag'] ?? ''));
        $notice = 'Lab image removed.';
        break;

    case 'save_registry':
        \Lms\Settings::set('labs.registry', trim((string) ($_POST['labs_registry'] ?? '')));
        $notice = 'Image registry saved.';
        break;

    case 'save_net_rule':
        $slug = LabNetRuleService::saveRule(
            (string) ($_POST['rule_name'] ?? ''),
            (string) ($_POST['rule_domains'] ?? ''),
            (string) ($_POST['rule_apt_pin'] ?? ''),
            (string) ($_POST['rule_slug'] ?? ''),
            !empty($_POST['rule_nat'])
        );
        if ($slug === '') {
            $error = 'A rule needs a name and at least one valid domain.';
            break;
        }
        $notice = 'Rule saved.  ' . $syncNetRules();
        break;

    case 'delete_net_rule':
        LabNetRuleService::removeRule((string) ($_POST['rule_slug'] ?? ''));
        $notice = 'Rule removed.  ' . $syncNetRules();
        break;

    case 'sync_net_rules':
        $notice = $syncNetRules();
        $syncPrivateNets();
        break;

    case 'save_private_nets':
        $restrict = !empty($_POST['lab_private_restrict']);
        $allLabs = !empty($_POST['lab_private_all']);
        $bad = LabPrivateNetService::save($restrict, mb_substr((string) ($_POST['lab_private_cidrs'] ?? ''), 0, 4000), $allLabs);
        if ($bad !== []) {
            $error = 'Not saved. These are not IPv4 networks in CIDR form (/8 to /32): ' . implode(', ', array_slice($bad, 0, 8));
            break;
        }
        \Lms\AuditLog::record(
            'lab_private_nets_update', (int) $actor['id'], 'labs', null,
            ($restrict ? 'limited to: ' : 'not limited; list: ') . (implode(' ', LabPrivateNetService::cidrs()) ?: '(none)')
                . ($allLabs ? '; every lab may reach them' : '')
        );
        $notice = 'Private network access saved.  ' . $syncPrivateNets();
        break;

    case 'save_pve_node':
        if (trim((string) ($_POST['name'] ?? '')) === ''
            || trim((string) ($_POST['broker_url'] ?? '')) === '') {
            $error = 'A Proxmox server needs a name and a broker URL.';
            break;
        }
        if (NodeTls::normalize((string) ($_POST['tls_fingerprint'] ?? '')) === null) {
            $error = 'The certificate fingerprint must be a SHA-256 fingerprint: 64 hex digits, with or without colons.';
            break;
        }
        if (NodeTls::normalize((string) ($_POST['console_fingerprint'] ?? '')) === null) {
            $error = 'The Proxmox certificate fingerprint must be a SHA-256 fingerprint: 64 hex digits, with or without colons.';
            break;
        }
        PveNodeService::save($_POST);
        // Fetch the pinned Proxmox certificate for the console proxy.
        NodeTls::syncProxyCerts();
        $notice = 'Proxmox server saved.';
        break;

    case 'delete_pve_node':
        if (PveNodeService::delete((int) ($_POST['pve_node_id'] ?? 0))) {
            $notice = 'Proxmox server removed.';
        } else {
            $error = 'That server still has pooled VMs assigned to it. Reassign or remove those VMs first.';
        }
        break;

    case 'test_pve_node':
        $pnode  = PveNodeService::getNode((int) ($_POST['pve_node_id'] ?? 0));
        $health = $pnode !== null ? PveBrokerClient::health($pnode) : null;
        if ($health !== null && !empty($health['ok'])) {
            $notice = 'Broker reachable. Pool "' . e((string) ($health['pool'] ?? '?')) . '": '
                    . count((array) ($health['pool_vmids'] ?? [])) . ' VM(s) gated in.';
        } else {
            $error = 'The Proxmox broker did not respond. Check the broker URL and token.';
        }
        break;

    case 'seed_pve_pool':
        $pnode = PveNodeService::getNode((int) ($_POST['seed_node_id'] ?? 0));
        $count = max(1, min(50, (int) ($_POST['seed_count'] ?? 0)));
        $startVmid  = (int) ($_POST['seed_start_vmid'] ?? 0);
        $ipPrefix   = trim((string) ($_POST['seed_ip_prefix'] ?? ''));
        $ipStart    = (int) ($_POST['seed_ip_start'] ?? 0);
        $namePrefix = trim((string) ($_POST['seed_name_prefix'] ?? 'rhcsa-')) ?: 'rhcsa-';
        $indexStart = max(1, (int) ($_POST['seed_index_start'] ?? 1));
        if ($pnode === null) {
            $error = 'Pick a Proxmox server to seed.';
        } elseif ($startVmid <= 0 || $ipPrefix === '' || $ipStart <= 0) {
            $error = 'Seeding needs a start VMID, an IP prefix (e.g. 10.0.20.) and a start octet.';
        } elseif (!preg_match('/^[a-z][a-z0-9-]{0,24}$/', $namePrefix)
            || !preg_match('/^(\d{1,3}\.){3}$/', $ipPrefix)
            || $ipStart + $count - 1 > 254
            || filter_var($ipPrefix . $ipStart, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            // These go into commands the broker runs on the Proxmox host:
            // a name and an address, nothing else.
            $error = 'The name prefix must be lowercase letters, digits and dashes, and the IP prefix three numbers each followed by a dot (e.g. 10.0.20.).';
        } else {
            $specs = [];
            for ($i = 0; $i < $count; $i++) {
                $specs[] = ['vmid' => $startVmid + $i, 'name' => $namePrefix . ($indexStart + $i),
                            'ip' => $ipPrefix . ($ipStart + $i)];
            }
            $r = PveBrokerClient::seedPool($pnode, $specs);
            if (is_array($r) && !empty($r['job_id'])) {
                $notice = 'Seeding started (job ' . e((string) $r['job_id']) . '): ' . $count
                        . ' VM(s), VMIDs ' . $startVmid . '-' . ($startVmid + $count - 1)
                        . '. Each takes a few minutes; click "Sync pool" on the server to register them as they finish.';
            } else {
                $error = 'Could not start seeding (broker unreachable, or the seed script is not installed on that server).';
            }
        }
        break;

    case 'unregister_pve_vm':
        $res = PveNodeService::unregisterVm((int) ($_POST['reg_node_id'] ?? 0), (int) ($_POST['vmid'] ?? 0));
        if (!empty($res['ok'])) {
            $notice = 'VM ' . (int) ($_POST['vmid'] ?? 0) . ' removed from the pool.';
        } else {
            $error = (string) ($res['error'] ?? 'Could not remove that VM.');
        }
        break;

    case 'sync_pve_pool':
        $res = PveNodeService::syncPool(
            (int) ($_POST['pve_node_id'] ?? 0),
            (string) ($_POST['sync_label'] ?? 'rocky-rhcsa')
        );
        if (!empty($res['ok'])) {
            $notice = 'Pool synced: ' . (int) $res['added'] . ' VM(s) registered as "'
                    . e((string) ($_POST['sync_label'] ?? 'rocky-rhcsa')) . '" ('
                    . (int) $res['already'] . ' already, ' . (int) $res['pool_total'] . ' in the Proxmox pool).';
        } else {
            $error = (string) ($res['error'] ?? 'Pool sync failed.');
        }
        break;

    case 'register_pve_vms':
        // Parse "9100-9105, 9110" into a VMID list.
        $vmids = [];
        foreach (preg_split('/[\s,]+/', (string) ($_POST['reg_vmids'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) as $tok) {
            if (preg_match('/^(\d+)-(\d+)$/', $tok, $m)) {
                for ($v = (int) $m[1]; $v <= (int) $m[2] && $v - (int) $m[1] < 256; $v++) { $vmids[] = $v; }
            } elseif (ctype_digit($tok)) {
                $vmids[] = (int) $tok;
            }
        }
        if ($vmids === []) {
            $error = 'Enter one or more VMIDs (e.g. 9100-9105, 9110).';
            break;
        }
        $res = PveNodeService::registerVms(
            (int) ($_POST['reg_node_id'] ?? 0), $vmids, (string) ($_POST['reg_label'] ?? '')
        );
        if (!empty($res['ok'])) {
            $notice = 'Registered ' . (int) $res['added'] . ' and relabeled ' . (int) $res['updated']
                    . ' VM(s) as "' . e((string) ($_POST['reg_label'] ?? '')) . '".';
        } else {
            $error = (string) ($res['error'] ?? 'Registration failed.');
        }
        break;
}
