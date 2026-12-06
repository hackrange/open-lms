<?php
/**
 * TLS settings for the LMS's own calls to lab nodes and Proxmox brokers.
 *
 * With a SHA-256 fingerprint the call is pinned to that certificate; an
 * https:// URL without one gets the normal CA check; http:// is left alone.
 *
 * Author: Tim Rice
 */
declare(strict_types=1);

namespace Lms;

final class NodeTls
{
    /**
     * Canonical fingerprint: 64 lowercase hex digits. Accepts openssl's
     * "AB:CD:..." form and prefix. '' for blank input, null when invalid.
     */
    public static function normalize(?string $in): ?string
    {
        $s = trim((string) $in);
        if ($s === '') {
            return '';
        }
        $s = (string) preg_replace('/^(sha-?256)?\s*(fingerprint)?\s*[=:]?\s*/i', '', $s);
        $s = strtolower(str_replace([':', ' '], '', $s));
        return preg_match('/^[0-9a-f]{64}$/', $s) === 1 ? $s : null;
    }

    /**
     * Stream context for a call to $url; the 'ssl' options come from the URL
     * and the pin.
     *
     * @param array<string, mixed> $http
     * @return resource
     */
    public static function context(string $url, ?string $fingerprint, array $http)
    {
        $opts = ['http' => $http];
        if (stripos($url, 'https://') === 0) {
            $pin = self::normalize($fingerprint);
            if ($pin !== null && $pin !== '') {
                // The pin replaces the chain and name checks.
                $opts['ssl'] = [
                    'verify_peer'       => false,
                    'verify_peer_name'  => false,
                    'peer_fingerprint'  => ['sha256' => $pin],
                    'SNI_enabled'       => true,
                ];
            } else {
                $opts['ssl'] = ['verify_peer' => true, 'verify_peer_name' => true];
            }
        }
        return stream_context_create($opts);
    }

    /** Where the /lab proxy's node certificates go (see lms-node-tls-sync). */
    public const PROXY_CERT_DIR = '/persistent/guacproxy/nodetls';

    /**
     * File stem "<host>_<port>" for a node's proxy base URL, or null. Must
     * match what lms-node-tls-sync accepts.
     */
    public static function proxyCertName(string $baseUrl): ?string
    {
        $p = parse_url(trim($baseUrl));
        if (!is_array($p) || strtolower((string) ($p['scheme'] ?? '')) !== 'https') {
            return null;
        }
        $host = strtolower((string) ($p['host'] ?? ''));
        $port = (int) ($p['port'] ?? 443);
        if (preg_match('/^[a-z0-9][a-z0-9.-]{0,252}$/', $host) !== 1 || $port < 1 || $port > 65535) {
            return null;
        }
        return $host . '_' . $port;
    }

    /**
     * Fetch this node's certificate for the /lab proxy over a connection pinned
     * to its fingerprint. Returns true when the file changed.
     *
     * @param array<string, mixed> $node a lab_nodes row
     */
    public static function ensureProxyCert(array $node): bool
    {
        return self::ensureCertFor((string) ($node['guac_base_url'] ?? ''), $node['tls_fingerprint'] ?? null);
    }

    /** The https:// base for a Proxmox console, from "host" or "host:port" (default 8006). */
    public static function pveConsoleBase(string $pveHost): string
    {
        $h = preg_replace('~^https?://~i', '', trim($pveHost)) ?? '';
        $h = explode('/', $h, 2)[0];
        if ($h === '') {
            return '';
        }
        return 'https://' . (str_contains($h, ':') ? $h : $h . ':8006');
    }

    /** As ensureProxyCert, for any proxied backend's https:// base and pin. */
    public static function ensureCertFor(string $base, ?string $fingerprint): bool
    {
        $pin  = self::normalize((string) $fingerprint);
        $name = self::proxyCertName($base);
        if ($pin === null || $pin === '' || $name === null) {
            return false;
        }
        $file = self::PROXY_CERT_DIR . '/' . $name . '.pem';
        if (is_file($file)) {
            $have = @openssl_x509_fingerprint((string) @file_get_contents($file), 'sha256');
            if (is_string($have) && hash_equals($pin, strtolower($have))) {
                return false;
            }
        }

        [$host, $port] = explode('_', $name, 2);
        $ctx = stream_context_create(['ssl' => [
            'verify_peer'       => false,
            'verify_peer_name'  => false,
            'peer_fingerprint'  => ['sha256' => $pin],
            'capture_peer_cert' => true,
            'SNI_enabled'       => true,
            'peer_name'         => $host,
        ]]);
        $sock = @stream_socket_client('ssl://' . $host . ':' . $port, $errno, $errstr, 10,
            STREAM_CLIENT_CONNECT, $ctx);
        if ($sock === false) {
            return false;   // wrong pin or node down: write nothing
        }
        $cert = stream_context_get_params($sock)['options']['ssl']['peer_certificate'] ?? null;
        fclose($sock);
        $pem = '';
        if ($cert === null || !openssl_x509_export($cert, $pem)) {
            return false;
        }
        $got = strtolower((string) openssl_x509_fingerprint($pem, 'sha256'));
        if (!hash_equals($pin, $got)) {
            return false;
        }

        if (!is_dir(self::PROXY_CERT_DIR)) {
            @mkdir(self::PROXY_CERT_DIR, 0755, true);
        }
        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, $pem, LOCK_EX) === false) {
            return false;
        }
        @chmod($tmp, 0644);
        return @rename($tmp, $file);
    }

    /** Sync the proxy's certificate folder with the lab nodes; reload Apache on change. */
    public static function syncProxyCerts(): void
    {
        $changed = false;
        $keep = [];
        foreach (LabNodeService::listNodes() as $node) {
            $name = self::proxyCertName((string) ($node['guac_base_url'] ?? ''));
            $pin  = self::normalize((string) ($node['tls_fingerprint'] ?? ''));
            if ($name === null || $pin === null || $pin === '') {
                continue;
            }
            $keep[$name . '.pem'] = true;
            $changed = self::ensureProxyCert($node) || $changed;
        }
        // Proxmox servers: the exam console is proxied to them directly.
        foreach (PveNodeService::all() as $pve) {
            $base = self::pveConsoleBase((string) ($pve['pve_host'] ?? ''));
            $name = self::proxyCertName($base);
            $pin  = self::normalize((string) ($pve['console_fingerprint'] ?? ''));
            if ($name === null || $pin === null || $pin === '') {
                continue;
            }
            $keep[$name . '.pem'] = true;
            $changed = self::ensureCertFor($base, $pin) || $changed;
        }
        foreach ((array) @scandir(self::PROXY_CERT_DIR) as $f) {
            if (is_string($f) && str_ends_with($f, '.pem') && !isset($keep[$f])) {
                $changed = @unlink(self::PROXY_CERT_DIR . '/' . $f) || $changed;
            }
        }
        if ($changed) {
            WafService::requestReload();
        }
    }

    /** True when calls to $url travel unencrypted to another host. */
    public static function isPlainRemote(string $url): bool
    {
        if (stripos($url, 'http://') !== 0) {
            return false;
        }
        $host = (string) parse_url($url, PHP_URL_HOST);
        // A bare service name is a container on this host's Docker network.
        if ($host === '' || $host === 'localhost' || !str_contains($host, '.')) {
            return false;
        }
        return !str_starts_with($host, '127.');
    }
}
