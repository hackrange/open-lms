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
    public static function ensureCertFor(string $base, ?string $fingerprint, ?callable $issuers = null): bool
    {
        $pin  = self::normalize((string) $fingerprint);
        $name = self::proxyCertName($base);
        if ($pin === null || $pin === '' || $name === null) {
            return false;
        }
        $file = self::PROXY_CERT_DIR . '/' . $name . '.pem';
        $leaf = self::PROXY_CERT_DIR . '/' . $name . '.leaf';
        if (is_file($file)) {
            $stored = (string) @file_get_contents($file);
            $have   = @openssl_x509_fingerprint($stored, 'sha256');
            if (is_string($have) && hash_equals($pin, strtolower($have))
                && @openssl_x509_verify($stored, $stored) === 1) {
                return false;
            }
            // The trust file holds the issuer when the pinned certificate is not self-signed.
            $pinned = is_file($leaf) ? (string) @file_get_contents($leaf) : '';
            $have   = $pinned !== '' ? @openssl_x509_fingerprint($pinned, 'sha256') : false;
            if (is_string($have) && hash_equals($pin, strtolower($have))
                && @openssl_x509_verify($pinned, $stored) === 1) {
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
        // Apache trusts a certificate only through a self-signed one, so a
        // certificate issued by a private CA is trusted through that CA.
        $trust = $pem;
        if (@openssl_x509_verify($pem, $pem) !== 1) {
            $trust = null;
            foreach ($issuers !== null ? (array) $issuers($pin) : [] as $ca) {
                if (is_string($ca) && @openssl_x509_verify($pem, $ca) === 1
                    && @openssl_x509_verify($ca, $ca) === 1) {
                    $clean = '';
                    $x509  = @openssl_x509_read($ca);
                    if ($x509 !== false && openssl_x509_export($x509, $clean)) {
                        $trust = $clean;
                        break;
                    }
                }
            }
            if ($trust === null) {
                return false;
            }
            if (!self::writeCert($leaf, $pem)) {
                return false;
            }
        } else {
            @unlink($leaf);
        }
        return self::writeCert($file, $trust);
    }

    private static function writeCert(string $file, string $pem): bool
    {
        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, $pem, LOCK_EX) === false) {
            return false;
        }
        @chmod($tmp, 0644);
        return @rename($tmp, $file);
    }

    /** Pin a Proxmox server's console certificate for the proxy. */
    public static function ensurePveCert(array $pve, ?string $pveHost = null): bool
    {
        $base = self::pveConsoleBase((string) ($pveHost ?? $pve['pve_host'] ?? ''));
        return self::ensureCertFor($base, $pve['console_fingerprint'] ?? null,
            static fn (string $pin): array => self::pveIssuers($base, $pve, $pin));
    }

    /**
     * CA certificates a Proxmox server reports for itself, read over a
     * connection that accepts only the pinned certificate.
     *
     * @return array<int, string>
     */
    private static function pveIssuers(string $base, array $pve, string $pin): array
    {
        $node  = (string) ($pve['pve_node'] ?? '');
        $token = (string) (Encryption::decrypt((string) ($pve['pve_token_enc'] ?? '')) ?? '');
        if ($base === '' || $token === '' || preg_match('/\A[A-Za-z0-9][A-Za-z0-9-]{0,62}\z/', $node) !== 1
            || strpbrk($token, "\r\n") !== false) {
            return [];
        }
        $ctx = stream_context_create([
            'http' => ['header' => 'Authorization: PVEAPIToken=' . $token . "\r\n", 'timeout' => 10, 'ignore_errors' => true],
            'ssl'  => ['verify_peer' => false, 'verify_peer_name' => false, 'peer_fingerprint' => ['sha256' => $pin]],
        ]);
        $body = @file_get_contents($base . '/api2/json/nodes/' . $node . '/certificates/info', false, $ctx);
        $rows = is_string($body) ? (json_decode($body, true)['data'] ?? null) : null;
        $out  = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (is_array($row) && is_string($row['pem'] ?? null) && strlen($row['pem']) < 16384) {
                $out[] = $row['pem'];
            }
        }
        return $out;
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
            $keep[$name . '.leaf'] = true;
            $changed = self::ensurePveCert($pve) || $changed;
        }
        foreach ((array) @scandir(self::PROXY_CERT_DIR) as $f) {
            if (is_string($f) && (str_ends_with($f, '.pem') || str_ends_with($f, '.leaf')) && !isset($keep[$f])) {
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
