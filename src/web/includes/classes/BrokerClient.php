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
        if (is_array($r) && !empty($r['labId'])) {
            return $r;
        }
        self::refused($r);
        return null;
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
        if (is_array($r) && !empty($r['groupId'])) {
            return $r;
        }
        self::refused($r);
        return null;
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

    /**
     * Outcome of the latest call: fault is '' (answered 2xx), unreachable,
     * pin_mismatch, no_pin, no_answer, unauthorized or refused.
     *
     * @var array{fault: string, status: int, error: string, presented: string}
     */
    private static array $last = ['fault' => '', 'status' => 0, 'error' => '', 'presented' => ''];

    /** @return array{fault: string, status: int, error: string, presented: string} */
    public static function lastResult(): array
    {
        return self::$last;
    }

    /** One of the fixed launch failure codes for the latest call. */
    public static function launchFault(): string
    {
        $l = self::$last;
        if ($l['fault'] === '' || $l['fault'] === 'unauthorized') {
            return 'failed';
        }
        if ($l['fault'] !== 'refused') {
            return 'unreachable';
        }
        if ($l['status'] === 429) {
            return 'full';
        }
        if (stripos($l['error'], 'no such image') !== false) {
            return 'image_missing';
        }
        if (stripos($l['error'], 'sysbox') !== false) {
            return 'needs_sysbox';
        }
        return 'failed';
    }

    /** Mark a 2xx answer without the expected field as a refusal. */
    private static function refused(?array $r): void
    {
        if (self::$last['fault'] === '') {
            self::$last['fault'] = 'refused';
            self::$last['error'] = self::errorText($r ?? []);
        }
    }

    /** The broker's own error and detail, one printable line, never a secret. */
    private static function errorText(array $data): string
    {
        $detail = $data['detail'] ?? '';
        if (is_string($detail) && $detail !== '' && is_array($j = json_decode($detail, true))) {
            $detail = (string) ($j['message'] ?? '');
        }
        $text = trim((string) ($data['error'] ?? '') . (is_string($detail) && $detail !== '' ? ': ' . $detail : ''));
        $text = (string) preg_replace('/[^\x20-\x7E]+/', ' ', $text);
        return substr($text, 0, 200);
    }

    /**
     * Look at the node's TLS endpoint without trusting it: whether it answers
     * and the SHA-256 fingerprint of the certificate it presents.
     *
     * @return array{connected: bool, presented: string}
     */
    private static function probe(string $url, bool $verify = false, int $timeout = 5): array
    {
        $out = ['connected' => false, 'presented' => ''];
        $p = parse_url($url);
        $host = (string) ($p['host'] ?? '');
        if (!is_array($p) || $host === '') {
            return $out;
        }
        $https = strtolower((string) ($p['scheme'] ?? '')) === 'https';
        $port  = (int) ($p['port'] ?? ($https ? 443 : 80));
        $ctx = stream_context_create(['ssl' => [
            'verify_peer' => $verify, 'verify_peer_name' => $verify,
            'capture_peer_cert' => true, 'SNI_enabled' => true,
        ]]);
        $sock = @stream_socket_client(($https ? 'ssl://' : 'tcp://') . $host . ':' . $port, $errno, $errstr,
            $timeout, STREAM_CLIENT_CONNECT, $ctx);
        if ($sock === false) {
            return $out;
        }
        $out['connected'] = true;
        $cert = stream_context_get_params($sock)['options']['ssl']['peer_certificate'] ?? null;
        fclose($sock);
        if ($cert !== null) {
            $out['presented'] = strtolower((string) openssl_x509_fingerprint($cert, 'sha256'));
        }
        return $out;
    }

    /**
     * TLS state of $url against the pin: fault is unreachable, pin_mismatch
     * (a different certificate), no_pin (no pin and not CA-trusted) or
     * no_answer (TLS is fine); presented is the certificate the node showed.
     *
     * @return array{fault: string, presented: string}
     */
    public static function tlsFault(string $url, ?string $fingerprint): array
    {
        $probe = self::probe($url);
        if (!$probe['connected']) {
            return ['fault' => 'unreachable', 'presented' => ''];
        }
        if (stripos($url, 'https://') !== 0) {
            return ['fault' => 'no_answer', 'presented' => ''];
        }
        $pin = NodeTls::normalize($fingerprint);
        if ($pin === null || $pin === '') {
            return self::probe($url, true)['connected']
                ? ['fault' => 'no_answer', 'presented' => '']
                : ['fault' => 'no_pin', 'presented' => $probe['presented']];
        }
        if ($probe['presented'] === '' || !hash_equals($pin, $probe['presented'])) {
            return ['fault' => 'pin_mismatch', 'presented' => $probe['presented']];
        }
        return ['fault' => 'no_answer', 'presented' => ''];
    }

    private static function call(array $node, string $method, string $path, ?array $body): ?array
    {
        self::$last = ['fault' => '', 'status' => 0, 'error' => '', 'presented' => ''];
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
            self::$last = self::tlsFault($url, $node['tls_fingerprint'] ?? null) + self::$last;
            return null;
        }
        $status = 0;
        foreach (http_get_last_response_headers() ?? [] as $h) {
            // The last status line wins.
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) {
                $status = (int) $m[1];
            }
        }
        $data = json_decode($resp, true);
        self::$last['status'] = $status;
        if ($status === 401 || $status === 403) {
            self::$last['fault'] = 'unauthorized';
        } elseif ($status < 200 || $status >= 300) {
            self::$last['fault'] = 'refused';
            self::$last['error'] = self::errorText(is_array($data) ? $data : []);
        }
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
