<?php
/**
 * Web Push delivery: VAPID signing and the POST to a browser's push service.
 *
 * Pushes carry no body; the service worker fetches the text from push_queue.
 * Never rotate the VAPID keypair: every existing subscription is bound to it.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

namespace Lms;

final class WebPush
{
    private const SETTING_PRIVATE = 'push_vapid_private_pem';
    private const SETTING_PUBLIC  = 'push_vapid_public';

    /** Twelve hours, the longest a push service accepts. */
    private const JWT_TTL = 43200;

    public static function publicKey(): string
    {
        return self::keys()['public'];
    }

    /**
     * Deliver one empty push. Returns the HTTP status, or 0 if no request was
     * made. 201 is success; 404/410 mean the subscription is gone for good.
     */
    public static function send(string $endpoint): int
    {
        $ip = self::endpointAllowed($endpoint);
        if ($ip === null) {
            error_log('Push endpoint refused (not a public https host): ' . $endpoint);
            return 0;
        }
        $host = (string) parse_url($endpoint, PHP_URL_HOST);
        $port = (int) (parse_url($endpoint, PHP_URL_PORT) ?: 443);

        $ch = curl_init($endpoint);
        if ($ch === false) {
            return 0;
        }
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => '',
            CURLOPT_HTTPHEADER     => [
                'Authorization: ' . self::vapidHeader($endpoint),
                'TTL: 3600',
                'Urgency: normal',
                'Content-Length: 0',
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 10,
            // No redirects: one would bypass the endpoint check.
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
            // Pin the validated IP so DNS rebinding cannot swap it.
            CURLOPT_RESOLVE        => [$host . ':' . $port . ':' . (str_contains($ip, ':') ? '[' . $ip . ']' : $ip)],
        ]);
        curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        return $status;
    }

    /**
     * SSRF guard for a browser-supplied endpoint: https only, and every address
     * the host resolves to must be public. Returns the IP to connect to, or null.
     */
    private static function endpointAllowed(string $endpoint): ?string
    {
        $parts = parse_url($endpoint);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https') {
            return null;
        }
        $host = trim((string) ($parts['host'] ?? ''), '[]');
        if ($host === '') {
            return null;
        }

        $ips = filter_var($host, FILTER_VALIDATE_IP) !== false
            ? [$host]
            : array_values(array_filter(array_merge(
                gethostbynamel($host) ?: [],
                array_map(
                    static fn (array $r): string => (string) ($r['ipv6'] ?? ''),
                    @dns_get_record($host, DNS_AAAA) ?: []
                )
            )));

        if ($ips === []) {
            return null;
        }
        foreach ($ips as $ip) {
            // Refuse IPv6 that wraps an IPv4 address (::ffff:10.0.0.1); it
            // passes the range flags below.
            $packed = @inet_pton($ip);
            if ($packed !== false && strlen($packed) === 16
                && substr($packed, 0, 10) === str_repeat("\0", 10)) {
                return null;
            }
            $public = filter_var(
                $ip,
                FILTER_VALIDATE_IP,
                FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
            );
            if ($public === false) {
                return null;
            }
            // The flags still pass some non-public ranges.
            foreach (self::NOT_PUBLIC as $cidr) {
                if (self::inCidr($ip, $cidr)) {
                    return null;
                }
            }
        }

        return $ips[0];
    }

    /**
     * Non-public ranges the PHP filter flags let through: CGNAT, IETF,
     * benchmark, documentation, multicast, NAT64 and 6to4.
     */
    private const NOT_PUBLIC = [
        '100.64.0.0/10',
        '192.0.0.0/24',
        '192.0.2.0/24',
        '198.18.0.0/15',
        '198.51.100.0/24',
        '203.0.113.0/24',
        '224.0.0.0/4',
        '64:ff9b::/96',
        '64:ff9b:1::/48',
        '2001:db8::/32',
        '2002::/16',
    ];

    private static function inCidr(string $ip, string $cidr): bool
    {
        [$net, $bits] = explode('/', $cidr, 2);
        $ipBin  = @inet_pton($ip);
        $netBin = @inet_pton($net);
        if ($ipBin === false || $netBin === false || strlen($ipBin) !== strlen($netBin)) {
            return false;
        }
        $bits  = (int) $bits;
        $whole = intdiv($bits, 8);
        if ($whole > 0 && substr($ipBin, 0, $whole) !== substr($netBin, 0, $whole)) {
            return false;
        }
        $rest = $bits % 8;
        if ($rest === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $rest)) & 0xFF;
        return (ord($ipBin[$whole]) & $mask) === (ord($netBin[$whole]) & $mask);
    }

    /** The Authorization header value: the signed token plus our public key. */
    private static function vapidHeader(string $endpoint): string
    {
        $parts  = parse_url($endpoint);
        $origin = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '');

        $header = self::b64url((string) json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
        $claims = self::b64url((string) json_encode([
            'aud' => $origin,
            'exp' => time() + self::JWT_TTL,
            // Contact for the push service operator; the site URL is allowed.
            'sub' => rtrim((string) Config::get('app.url', ''), '/') ?: 'https://localhost',
        ]));

        $signingInput = $header . '.' . $claims;
        $key = openssl_pkey_get_private(self::keys()['pem']);
        if ($key === false) {
            throw new \RuntimeException('VAPID private key could not be read.');
        }
        $der = '';
        if (!openssl_sign($signingInput, $der, $key, OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('VAPID signing failed.');
        }

        $jwt = $signingInput . '.' . self::b64url(self::derToRaw($der));

        return 'vapid t=' . $jwt . ', k=' . self::keys()['public'];
    }

    /**
     * DER ECDSA signature (30 <len> 02 <rlen> <r> 02 <slen> <s>) to the raw
     * r||s that JWS wants, each padded to 32 bytes.
     */
    private static function derToRaw(string $der): string
    {
        $pos = 0;
        if (($der[$pos++] ?? '') !== "\x30") {
            throw new \RuntimeException('Malformed ECDSA signature.');
        }
        $len = ord($der[$pos++]);
        if ($len > 0x80) {
            $pos += $len - 0x80;      // multi-byte length, skip the length bytes
        }

        $readInt = static function () use ($der, &$pos): string {
            if (($der[$pos++] ?? '') !== "\x02") {
                throw new \RuntimeException('Malformed ECDSA signature.');
            }
            $n = ord($der[$pos++]);
            $v = substr($der, $pos, $n);
            $pos += $n;
            return ltrim($v, "\x00");
        };

        $r = $readInt();
        $s = $readInt();
        if (strlen($r) > 32 || strlen($s) > 32) {
            throw new \RuntimeException('Malformed ECDSA signature.');
        }

        return str_pad($r, 32, "\x00", STR_PAD_LEFT) . str_pad($s, 32, "\x00", STR_PAD_LEFT);
    }

    /**
     * The stored keypair, generated on first use.
     *
     * @return array{pem: string, public: string}
     */
    private static function keys(): array
    {
        $pem    = (string) (Settings::get(self::SETTING_PRIVATE, '') ?? '');
        $public = (string) (Settings::get(self::SETTING_PUBLIC, '') ?? '');
        if ($pem !== '' && $public !== '') {
            return ['pem' => $pem, 'public' => $public];
        }

        $res = openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_EC,
            'curve_name'       => 'prime256v1',
        ]);
        if ($res === false || !openssl_pkey_export($res, $pem)) {
            throw new \RuntimeException('Could not generate a VAPID keypair.');
        }
        $details = openssl_pkey_get_details($res);
        if (!is_array($details) || !isset($details['ec']['x'], $details['ec']['y'])) {
            throw new \RuntimeException('Could not read the VAPID public point.');
        }

        // Uncompressed point: 0x04 then x and y, each a full 32 bytes.
        $public = self::b64url(
            "\x04"
            . str_pad((string) $details['ec']['x'], 32, "\x00", STR_PAD_LEFT)
            . str_pad((string) $details['ec']['y'], 32, "\x00", STR_PAD_LEFT)
        );

        Settings::set(self::SETTING_PRIVATE, $pem, true);
        Settings::set(self::SETTING_PUBLIC, $public);

        return ['pem' => $pem, 'public' => $public];
    }

    private static function b64url(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }
}
