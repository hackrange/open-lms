<?php
/**
 * Client for a lab node's broker, which owns the lab container lifecycle.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

namespace Lms;

final class BrokerClient
{
    /** Health of a node: ['ok'=>bool, 'running'=>int, 'capacity'=>int] or null. */
    public static function health(array $node): ?array
    {
        return self::call($node, 'GET', '/health', null);
    }

    /**
     * Boot a fresh lab. Returns the connection details
     * (labId, host, port, username, password, protocol, ready) or null.
     * $net is the egress descriptor from LabNetRuleService::resolve.
     */
    public static function provision(array $node, string $image, string $protocol, array $net, string $caps = 'default', string $companionImage = '', array $env = []): ?array
    {
        $mode = (string) ($net['mode'] ?? 'none');
        $body = [
            'image'          => $image,
            'protocol'       => $protocol,
            'net_mode'       => $mode,
            'allow_internet' => $mode === 'full',
        ];
        if ($mode === 'rule' || $mode === 'filtered') {
            $body['proxy_port'] = (int) ($net['port'] ?? 0);
            $body['apt_pin']    = (string) ($net['apt_pin'] ?? '');
        }
        // Optional fields below are sent only when set, so an older broker
        // is unaffected.
        if (!empty($net['private_nets']) && ($mode === 'none' || $mode === 'rule')) {
            $body['private_nets'] = true;
        }
        if (in_array($caps, ['offsec', 'netlab'], true)) {
            $body['caps'] = $caps;
        }
        // Sidecar launched beside the lab on a private per-lab network.
        if ($companionImage !== '') {
            $body['companion_image'] = $companionImage;
        }
        // Per-learner values; only LAB_ keys are sent.
        $env = array_filter(
            $env,
            static fn ($v, $k) => is_string($k) && str_starts_with($k, 'LAB_') && is_scalar($v),
            ARRAY_FILTER_USE_BOTH
        );
        if ($env !== []) {
            $body['env'] = array_map('strval', $env);
        }
        $r = self::call($node, 'POST', '/provision', $body);
        return (is_array($r) && !empty($r['labId'])) ? $r : null;
    }

    /** Push the admin internet-access rules to a node's gateway. */
    public static function syncNetRules(array $node, array $rules): bool
    {
        $r = self::call($node, 'POST', '/net-rules', ['rules' => $rules]);
        return is_array($r) && !empty($r['ok']);
    }

    /** Push the private networks a Full internet lab may reach. */
    public static function syncPrivateNets(array $node, array $payload): bool
    {
        $r = self::call($node, 'POST', '/private-nets', [
            'restrict' => !empty($payload['restrict']),
            'cidrs'    => array_values((array) ($payload['cidrs'] ?? [])),
            'all'      => !empty($payload['all']),
        ]);
        return is_array($r) && !empty($r['ok']);
    }

    /**
     * Boot a multi-node Ansible lab: a control node plus $nodes managed nodes
     * on a private network. Returns the control node's connection details
     * plus groupId + nodes, or null.
     */
    public static function provisionGroup(array $node, int $nodes, array $net = ['mode' => 'none']): ?array
    {
        $mode = (string) ($net['mode'] ?? 'none');
        $body = [
            'nodes'          => $nodes,
            'net_mode'       => $mode,
            'allow_internet' => $mode === 'full',
        ];
        if ($mode === 'rule' || $mode === 'filtered') {
            $body['proxy_port'] = (int) ($net['port'] ?? 0);
            $body['apt_pin']    = (string) ($net['apt_pin'] ?? '');
        }
        if (!empty($net['private_nets']) && ($mode === 'none' || $mode === 'rule')) {
            $body['private_nets'] = true;
        }
        $r = self::call($node, 'POST', '/provision-group', $body);
        return (is_array($r) && !empty($r['groupId'])) ? $r : null;
    }

    /** Stop and remove a lab; a "group:" labId tears down the whole group. */
    public static function destroy(array $node, string $labId): bool
    {
        if (str_starts_with($labId, 'group:')) {
            $r = self::call($node, 'POST', '/destroy-group', ['groupId' => substr($labId, 6)]);
            return is_array($r) && !empty($r['ok']);
        }
        $r = self::call($node, 'POST', '/destroy', ['labId' => $labId]);
        return is_array($r) && !empty($r['ok']);
    }

    /**
     * Stop every managed lab on this node older than $maxAgeSeconds, including
     * containers no ticket tracks. Null when the node could not be reached.
     */
    public static function reap(array $node, int $maxAgeSeconds): ?array
    {
        return self::call($node, 'POST', '/reap', ['max_age' => max(60, $maxAgeSeconds)]);
    }

    private static function call(array $node, string $method, string $path, ?array $body): ?array
    {
        $url    = rtrim((string) ($node['broker_url'] ?? ''), '/') . $path;
        $secret = (string) (Encryption::decrypt((string) ($node['broker_secret_enc'] ?? '')) ?? '');

        $headers = ['X-Broker-Secret: ' . $secret];

        // Optional remote auth: HTTP basic plus a current TOTP code.
        $user = trim((string) ($node['broker_user'] ?? ''));
        if ($user !== '') {
            $pass = (string) (Encryption::decrypt((string) ($node['broker_pass_enc'] ?? '')) ?? '');
            $headers[] = 'Authorization: Basic ' . base64_encode($user . ':' . $pass);
            $totpSeed = (string) (Encryption::decrypt((string) ($node['broker_totp_enc'] ?? '')) ?? '');
            if ($totpSeed !== '') {
                $code = self::totpCode($totpSeed);
                if ($code !== null) {
                    $headers[] = 'X-Broker-TOTP: ' . $code;
                }
            }
        }
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
        }

        $opts = ['http' => [
            'follow_location' => 0,
            'method'        => $method,
            'timeout'       => 45,
            'ignore_errors' => true,
            'header'        => implode("\r\n", $headers),
        ]];
        if ($body !== null) {
            $opts['http']['content'] = json_encode($body);
        }

        $resp = @file_get_contents($url, false,
            NodeTls::context($url, $node['tls_fingerprint'] ?? null, $opts['http']));
        if ($resp === false) {
            return null;
        }
        $data = json_decode($resp, true);
        return is_array($data) ? $data : null;
    }

    /** Current 6-digit TOTP for a base32 seed (tolerant of otpauth:// URIs). */
    private static function totpCode(string $secret): ?string
    {
        $secret = trim($secret);
        if ($secret === '' || !class_exists(\OTPHP\TOTP::class)) {
            return null;
        }
        try {
            if (str_starts_with($secret, 'otpauth://')) {
                $totp = \OTPHP\Factory::loadFromProvisioningUri($secret);
            } else {
                $totp = \OTPHP\TOTP::createFromSecret(strtoupper(str_replace(' ', '', $secret)));
            }
            return $totp->now();
        } catch (\Throwable) {
            return null;
        }
    }
}
