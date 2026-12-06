<?php
/**
 * Client for the Proxmox exam-VM brokers (pve-broker.py), authenticated with an
 * X-Broker-Token header. Each VM is routed to the broker of its own server.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

namespace Lms;

final class PveBrokerClient
{
    /** True once at least one enabled Proxmox server is configured. */
    public static function isConfigured(): bool
    {
        $n = PveNodeService::primary();
        return $n !== null && trim((string) ($n['broker_url'] ?? '')) !== '';
    }

    /** Roll a VM back to its clean baseline and start it. Does not wait for a guest IP. */
    public static function start(?array $node, int $vmid): ?array
    {
        return self::call($node, '/start', ['vmid' => $vmid, 'wait_ip' => false]);
    }

    /** Reset (stop + rollback) a VM after an exam. */
    public static function reset(?array $node, int $vmid, int $timeout = 60): ?array
    {
        return self::call($node, '/reset', ['vmid' => $vmid], $timeout);
    }

    /** Reboot-then-grade a VM against an exam definition; returns the scorecard. */
    public static function grade(?array $node, int $vmid, string $examId): ?array
    {
        return self::call($node, '/grade', ['vmid' => $vmid, 'exam' => $examId], 600);
    }

    /**
     * Open a VGA console session. The returned 'cookie' is the PVE login
     * ticket and must stay server-side.
     */
    public static function console(?array $node, int $vmid): ?array
    {
        return self::call($node, '/console', ['vmid' => $vmid]);
    }

    /** Health of one server's broker: ['ok'=>bool,'pool'=>..,'pool_vmids'=>[..]] or null. */
    public static function health(array $node): ?array
    {
        return self::call($node, '/health', [], 15, 'GET');
    }

    /**
     * Start a background job seeding new pooled VMs. $specs is a list of
     * ['vmid'=>int,'name'=>string,'ip'=>string]. Returns ['job_id'=>..,'count'=>..] or null.
     */
    public static function seedPool(array $node, array $specs): ?array
    {
        return self::call($node, '/seed-pool', ['specs' => array_values($specs)], 30);
    }

    /** Progress of a seed job: ['vms'=>{vmid:status},'done'=>bool] or null. */
    public static function seedStatus(array $node, string $jobId): ?array
    {
        return self::call($node, '/seed-status', ['job_id' => $jobId], 15);
    }

    /** Student-safe exam definition (no checks), answered by the primary server. */
    public static function exam(string $examId): ?array
    {
        return self::call(PveNodeService::primary(), '/exam', ['exam' => $examId]);
    }

    private static function call(?array $node, string $path, array $body, int $timeout = 60, string $method = 'POST'): ?array
    {
        if ($node === null) {
            return null;
        }
        $url   = rtrim((string) ($node['broker_url'] ?? ''), '/');
        $token = PveNodeService::brokerToken($node);
        if ($url === '' || $token === '') {
            return null;
        }
        $http = [
            'follow_location' => 0,
            'method'        => $method,
            'timeout'       => $timeout,
            'ignore_errors' => true,
            'header'        => "Content-Type: application/json\r\n" . 'X-Broker-Token: ' . $token . "\r\n",
        ];
        if ($method !== 'GET') {
            $http['content'] = json_encode($body);
        }
        $resp = @file_get_contents($url . $path, false,
            NodeTls::context($url, $node['tls_fingerprint'] ?? null, $http));
        if ($resp === false) {
            $why = error_get_last()['message'] ?? 'unknown error';
            self::logFailure($node, $path, $why);
            return null;
        }
        $data = json_decode($resp, true);
        if (!is_array($data)) {
            self::logFailure($node, $path, 'broker returned a non-JSON response');
            return null;
        }
        return $data;
    }

    /** Log why a broker call failed. Not shown to users: the message can carry the broker URL. */
    private static function logFailure(?array $node, string $path, string $why): void
    {
        $name = (string) ($node['name'] ?? 'unknown');
        $why  = preg_replace('/\s+/', ' ', trim($why));
        error_log(sprintf(
            'PveBrokerClient: %s call to Proxmox server "%s" failed: %s',
            $path, $name, $why
        ));
    }

    /** One-line reason the primary broker is unreachable, safe for admin UI, or null when it answers. */
    public static function primaryFault(): ?string
    {
        $node = PveNodeService::primary();
        if ($node === null) {
            return 'No Proxmox server is configured or enabled.';
        }
        if (trim((string) ($node['broker_url'] ?? '')) === '') {
            return sprintf('Proxmox server "%s" has no broker URL set.', (string) $node['name']);
        }
        if (PveNodeService::brokerToken($node) === '') {
            return sprintf('Proxmox server "%s" has no broker token set.', (string) $node['name']);
        }
        $health = self::health($node);
        if (!is_array($health) || empty($health['ok'])) {
            return sprintf(
                'The broker on Proxmox server "%s" is not responding. Check the '
                . 'lms-pve-broker service on that host.',
                (string) $node['name']
            );
        }
        return null;
    }
}
