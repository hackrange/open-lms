<?php
/**
 * OpenID Connect sign-in (authorization-code flow) for Microsoft Entra ID.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

namespace Lms;

final class OidcService
{
    /** Clock-skew allowance for token times, in seconds. */
    private const LEEWAY = 120;

    public static function config(): array
    {
        $row = Database::run('SELECT * FROM oidc_config WHERE id = 1')->fetch();
        return $row ?: [];
    }

    public static function isEnabled(): bool
    {
        $c = self::config();
        return !empty($c['is_enabled'])
            && !empty($c['tenant_id'])
            && !empty($c['client_id'])
            && !empty($c['client_secret_enc']);
    }

    public static function buttonLabel(): string
    {
        $c = self::config();
        $label = trim((string) ($c['button_label'] ?? ''));
        return $label !== '' ? $label : 'Sign in with Microsoft';
    }

    /** Whether LMS sign-out should also end the Microsoft session (OIDC logout). */
    public static function forceLogout(): bool
    {
        return (int) (self::config()['force_logout'] ?? 1) === 1;
    }

    /** Whether the in-LMS email inbox (Graph Mail.Read) is enabled. */
    public static function mailEnabled(): bool
    {
        return self::isEnabled() && Settings::get('oidc_mail_enabled', '0') === '1';
    }

    /** Outlook on the web deep link; login_hint picks this account over any other browser session. */
    public static function mailUrl(string $email): string
    {
        $tenant = trim((string) (self::config()['tenant_id'] ?? ''));
        $email  = trim($email);
        if ($tenant === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return 'https://outlook.office.com/mail/';
        }
        $params = [
            'client_id'     => '00000002-0000-0ff1-ce00-000000000000',
            'response_type' => 'code',
            'redirect_uri'  => 'https://outlook.office365.com/owa/',
            'scope'         => 'openid',
            'login_hint'    => $email,
        ];
        return 'https://login.microsoftonline.com/' . rawurlencode($tenant)
            . '/oauth2/v2.0/authorize?' . http_build_query($params);
    }

    /**
     * Whether this learner can be sent to Office on the web as themselves.
     * The address must be in an 'o365_domains' domain when that setting is set.
     */
    public static function officeAvailableFor(?array $user): bool
    {
        if (!self::isEnabled() || $user === null) {
            return false;
        }
        $email = trim((string) ($user['email'] ?? ''));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return false;
        }
        $domains = array_filter(array_map(
            static fn ($d) => strtolower(trim($d, " \t.")),
            explode(',', (string) Settings::get('o365_domains', ''))
        ));
        if ($domains === []) {
            return true;
        }
        $have = strtolower(substr(strrchr($email, '@') ?: '', 1));
        return in_array($have, $domains, true);
    }

    /** Excel on the web deep link for a specific account, like mailUrl(). */
    public static function excelUrl(string $email): string
    {
        $tenant = trim((string) (self::config()['tenant_id'] ?? ''));
        $email  = trim($email);
        $target = 'https://www.office.com/launch/excel';
        if ($tenant === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $target;
        }
        $params = [
            'client_id'     => '4345a7b9-9a63-4910-a426-35363201d503', // Office 365 portal
            'response_type' => 'code',
            'redirect_uri'  => $target,
            'scope'         => 'openid',
            'login_hint'    => $email,
        ];
        return 'https://login.microsoftonline.com/' . rawurlencode($tenant)
            . '/oauth2/v2.0/authorize?' . http_build_query($params);
    }

    /**
     * Base URL for this request: the request host when it is on the allowlist,
     * so Microsoft returns to the host that holds the transaction cookie.
     * Never trust a Host header that is not on the allowlist.
     */
    private static function baseUrl(): string
    {
        $canonical = rtrim((string) Config::get('app.url', 'https://localhost'), '/');
        $host = self::requestHost();
        if ($host !== '' && in_array($host, self::allowedHosts(), true)) {
            return (Security::isHttps() ? 'https://' : 'http://') . $host;
        }
        return $canonical;
    }

    /** The request Host header, lowercased and with any port stripped. */
    private static function requestHost(): string
    {
        $host = strtolower(trim((string) ($_SERVER['HTTP_HOST'] ?? '')));
        if ($host === '') {
            return '';
        }
        // Strip a :port suffix; IPv6 brackets are left alone.
        if (($colon = strrpos($host, ':')) !== false && strpos($host, ']') === false) {
            $host = substr($host, 0, $colon);
        }
        return $host;
    }

    /**
     * Whether to offer the Microsoft 365 links: OIDC is on and the visited host
     * is the email's domain or a subdomain of it (label-boundary match).
     */
    public static function siteDomainMatches(string $email): bool
    {
        if (!self::isEnabled()) {
            return false;
        }
        $host = self::requestHost();
        $at   = strrpos($email, '@');
        if ($host === '' || $at === false) {
            return false;
        }
        $emailDomain = strtolower(trim(substr($email, $at + 1)));
        if ($emailDomain === '') {
            return false;
        }
        return $host === $emailDomain || str_ends_with($host, '.' . $emailDomain);
    }

    /**
     * Hosts on which single sign-on may complete: the app.url host plus the
     * 'oidc_alt_domains' setting. Each must be a redirect URI on the Entra app.
     *
     * @return array<int, string>
     */
    public static function allowedHosts(): array
    {
        $hosts = [];
        $canonical = strtolower((string) parse_url((string) Config::get('app.url', ''), PHP_URL_HOST));
        if ($canonical !== '') {
            $hosts[] = $canonical;
        }
        foreach (preg_split('/[,\s]+/', (string) Settings::get('oidc_alt_domains', '')) ?: [] as $d) {
            $d = strtolower(trim($d, " \t.\r\n/"));
            // Bare host or full URL.
            if (str_contains($d, '://')) {
                $d = (string) parse_url($d, PHP_URL_HOST);
            }
            if ($d !== '' && !in_array($d, $hosts, true)) {
                $hosts[] = $d;
            }
        }
        return $hosts;
    }

    public static function redirectUri(): string
    {
        return self::baseUrl() . '/auth/oidc-callback.php';
    }

    /**
     * The redirect and sign-out URIs to register on the Entra app, per allowed host.
     *
     * @return array<int, array{host:string, redirect:string, logout:string}>
     */
    public static function registrableUris(): array
    {
        $scheme = Security::isHttps() ? 'https://' : 'http://';
        $out = [];
        foreach (self::allowedHosts() as $host) {
            $out[] = [
                'host'     => $host,
                'redirect' => $scheme . $host . '/auth/oidc-callback.php',
                'logout'   => $scheme . $host . '/auth/login.php',
            ];
        }
        return $out;
    }

    private static function authority(string $tenant): string
    {
        return 'https://login.microsoftonline.com/' . rawurlencode($tenant);
    }

    // --------------------------------------------------------------- login
    /** Begin login: store a one-time state and nonce, then redirect to Entra. Exits. */
    public static function begin(?string $returnTo = null): void
    {
        $c = self::config();
        $state = bin2hex(random_bytes(16));
        $nonce = bin2hex(random_bytes(16));
        // Local, same-site return target only.
        $return = Security::localPath(is_string($returnTo) ? $returnTo : null);
        // The session cookie is SameSite=Strict and is not sent on the return
        // from Microsoft, so the transaction rides in its own Lax cookie.
        self::putTxCookie(['state' => $state, 'nonce' => $nonce, 'return' => $return]);

        // Delegated Graph scopes for Teams; these need admin consent in Entra.
        $scope = (string) ($c['scopes'] ?? 'openid profile email User.Read');
        if (TeamsService::isEnabled()) {
            $scope .= ' ' . TeamsService::delegatedScopes();
        }
        // Mail scopes, only once the admin has enabled in-LMS email.
        if (self::mailEnabled()) {
            $scope .= ' offline_access Mail.ReadWrite Mail.Send';
        }

        $params = [
            'client_id'     => (string) $c['client_id'],
            'response_type' => 'code',
            'redirect_uri'  => self::redirectUri(),
            'response_mode' => 'query',
            'scope'         => $scope,
            'state'         => $state,
            'nonce'         => $nonce,
        ];
        \redirect(self::authority((string) $c['tenant_id']) . '/oauth2/v2.0/authorize?' . http_build_query($params));
    }

    /**
     * End the Microsoft session too. The caller clears the local session first. Exits.
     * Microsoft returns to our login page only if that URL is registered on the app.
     */
    public static function logout(): void
    {
        $c = self::config();
        $params = ['post_logout_redirect_uri' => self::baseUrl() . '/auth/login.php'];
        \redirect(self::authority((string) $c['tenant_id']) . '/oauth2/v2.0/logout?' . http_build_query($params));
    }

    /**
     * Handle the redirect back from Entra.
     *
     * @return array{status:string, message?:string, user?:array, relay?:string}
     */
    public static function handleCallback(): array
    {
        $c = self::config();

        if (isset($_GET['error'])) {
            AuditLog::record('oidc_error', null, null, null,
                (string) $_GET['error'] . ': ' . (string) ($_GET['error_description'] ?? ''));
            return ['status' => 'error', 'message' => 'Sign-in was cancelled or failed.'];
        }

        $code  = (string) ($_GET['code'] ?? '');
        $state = (string) ($_GET['state'] ?? '');
        $tx = self::takeTxCookie();
        $expectedState = (string) ($tx['state'] ?? '');
        $expectedNonce = (string) ($tx['nonce'] ?? '');
        $relay = (string) ($tx['return'] ?? '/index.php');

        if ($code === '' || $state === '' || $expectedState === '' || !hash_equals($expectedState, $state)) {
            AuditLog::record('oidc_error', null, null, null, 'state verification failed (login transaction cookie missing or mismatched)');
            return ['status' => 'error', 'message' => 'Single sign-on could not be verified. Please try again.'];
        }

        try {
            $tokens = self::exchangeCode($code);
            $claims = self::validateIdToken((string) ($tokens['id_token'] ?? ''), $expectedNonce);
        } catch (\Throwable $e) {
            AuditLog::record('oidc_error', null, null, null, $e->getMessage());
            return ['status' => 'error', 'message' => 'Single sign-on failed.'];
        }

        $result = self::provision($claims);
        if ($result['status'] !== 'ok') {
            AuditLog::record('oidc_error', null, null, null, 'provision: ' . ($result['message'] ?? ''));
            return $result;
        }

        // Keep the delegated Graph token so the learner can use Teams as themselves.
        if (TeamsService::isEnabled() && !empty($tokens['access_token'])) {
            GraphService::storeUserToken((int) $result['user']['id'], $tokens);
        }
        return ['status' => 'ok', 'user' => $result['user'], 'relay' => $relay];
    }

    /**
     * Exchange the authorization code for tokens at Entra's token endpoint.
     *
     * @return array<string, mixed>
     */
    private static function exchangeCode(string $code): array
    {
        $c = self::config();
        $secret = (string) (Encryption::decrypt((string) ($c['client_secret_enc'] ?? '')) ?? '');
        $body = http_build_query([
            'client_id'     => (string) $c['client_id'],
            'client_secret' => $secret,
            'code'          => $code,
            'redirect_uri'  => self::redirectUri(),
            'grant_type'    => 'authorization_code',
            'scope'         => (string) ($c['scopes'] ?? 'openid profile email User.Read'),
        ]);
        $resp = self::httpPost(self::authority((string) $c['tenant_id']) . '/oauth2/v2.0/token', $body);
        $json = json_decode($resp, true);
        if (!is_array($json) || empty($json['id_token'])) {
            throw new \RuntimeException('Token exchange did not return an id_token.');
        }
        return $json;
    }

    /**
     * Validate an ID token (RS256 signature, issuer, tenant, audience, expiry,
     * nonce) and return its claims.
     *
     *
     * @return array<string, mixed>
     */
    private static function validateIdToken(string $jwt, string $expectedNonce): array
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            throw new \RuntimeException('Malformed ID token.');
        }
        [$h64, $p64, $s64] = $parts;
        $header  = json_decode(self::b64urlDecode($h64), true);
        $payload = json_decode(self::b64urlDecode($p64), true);
        if (!is_array($header) || !is_array($payload)) {
            throw new \RuntimeException('Unreadable ID token.');
        }
        if (($header['alg'] ?? '') !== 'RS256') {
            throw new \RuntimeException('Unexpected token algorithm.');
        }

        $pem = self::jwksCertificate((string) ($header['kid'] ?? ''));
        $pub = openssl_pkey_get_public($pem);
        if ($pub === false) {
            throw new \RuntimeException('Could not load the signing certificate.');
        }
        $ok = openssl_verify($h64 . '.' . $p64, self::b64urlDecode($s64), $pub, OPENSSL_ALGO_SHA256);
        if ($ok !== 1) {
            throw new \RuntimeException('ID token signature is invalid.');
        }

        $c   = self::config();
        $now = time();
        $tid = (string) ($payload['tid'] ?? '');
        // Issuer must be the Microsoft v2 issuer for the token's tenant.
        $expectedIss = 'https://login.microsoftonline.com/' . $tid . '/v2.0';
        if (($payload['iss'] ?? '') !== $expectedIss) {
            throw new \RuntimeException('Unexpected token issuer.');
        }
        // The tenant must be the one configured GUID. "common" or
        // "organizations" would accept any Microsoft tenant, so fail closed.
        if (!preg_match('/^[0-9a-f-]{36}$/i', (string) $c['tenant_id']) || strcasecmp($tid, (string) $c['tenant_id']) !== 0) {
            throw new \RuntimeException('Token tenant does not match configuration.');
        }
        if ((string) ($payload['aud'] ?? '') !== (string) $c['client_id']) {
            throw new \RuntimeException('Token audience does not match this application.');
        }
        if ((int) ($payload['exp'] ?? 0) < $now - self::LEEWAY) {
            throw new \RuntimeException('ID token has expired.');
        }
        if (isset($payload['nbf']) && (int) $payload['nbf'] > $now + self::LEEWAY) {
            throw new \RuntimeException('ID token is not yet valid.');
        }
        if ($expectedNonce === '' || (string) ($payload['nonce'] ?? '') !== $expectedNonce) {
            throw new \RuntimeException('ID token nonce does not match.');
        }
        return $payload;
    }

    /** PEM certificate for a JWKS key id, from Entra's published keys. */
    private static function jwksCertificate(string $kid): string
    {
        $c    = self::config();
        $resp = self::httpGet(self::authority((string) $c['tenant_id']) . '/discovery/v2.0/keys');
        $jwks = json_decode($resp, true);
        foreach (($jwks['keys'] ?? []) as $key) {
            if (($key['kid'] ?? '') === $kid && !empty($key['x5c'][0])) {
                return "-----BEGIN CERTIFICATE-----\n"
                    . chunk_split((string) $key['x5c'][0], 64, "\n")
                    . "-----END CERTIFICATE-----\n";
            }
        }
        throw new \RuntimeException('No matching signing key was found.');
    }

    /**
     * Map ID-token claims to a local user, creating one if needed.
     *
     * @param array<string, mixed> $claims
     * @return array{status:string, message?:string, user?:array}
     */
    private static function provision(array $claims): array
    {
        $c   = self::config();
        $map = json_decode((string) ($c['attribute_mapping'] ?? '{}'), true) ?: [];

        $claim = static function (array $claims, string $key): string {
            return isset($claims[$key]) ? (string) $claims[$key] : '';
        };

        $email = strtolower(
            $claim($claims, $map['email'] ?? 'email')
            ?: $claim($claims, 'preferred_username')
            ?: $claim($claims, 'upn')
        );
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return ['status' => 'error', 'message' => 'Microsoft did not supply an email address.'];
        }
        // An address the provider marks unverified proves nothing; refuse it.
        // A provider that does not send the claim is unaffected.
        if (array_key_exists('email_verified', $claims)
            && in_array($claims['email_verified'], [false, 'false', 0, '0'], true)) {
            AuditLog::record('oidc_email_unverified', null, 'user', null, $email);
            return ['status' => 'error', 'message' => 'Your sign-in provider has not confirmed your email address. Confirm it there, then try again.'];
        }
        $username = $claim($claims, $map['username'] ?? 'preferred_username');
        if ($username === '') {
            $username = explode('@', $email)[0];
        }
        $fullName = trim(
            ($claim($claims, 'name'))
            ?: trim($claim($claims, 'given_name') . ' ' . $claim($claims, 'family_name'))
        );

        // Bind on the immutable provider id (Entra oid, else sub), not the email.
        $subject = $claim($claims, 'oid') ?: $claim($claims, 'sub');
        $autoActivate = (int) ($c['auto_activate'] ?? 1) === 1;

        $user = false;
        if ($subject !== '') {
            // OIDC accounts and admin-linked password accounts match on the
            // subject. A SAML link does not: its NameID is not an Entra object id.
            $user = Database::run(
                'SELECT * FROM users
                  WHERE sso_subject = ? AND (auth_source = "oidc" OR sso_link = "oidc")
                  LIMIT 1',
                [$subject]
            )->fetch();
        }
        if (!$user) {
            $byEmail = Database::run('SELECT * FROM users WHERE email = ? LIMIT 1', [$email])->fetch();
            if ($byEmail) {
                // Never take over a local password account by email; that would
                // bypass its password and second factor. An admin can link it.
                if (($byEmail['auth_source'] ?? 'local') === 'local'
                    && ($byEmail['sso_link'] ?? null) !== 'oidc') {
                    AuditLog::record('oidc_link_refused', (int) $byEmail['id'], 'user', (int) $byEmail['id'], $email);
                    return ['status' => 'error', 'message' => 'An account with this email address already exists. Ask an administrator to enable single sign-on for it.'];
                }
                // Email only finds an unbound account. It never overrides an
                // existing binding to another provider or identity.
                $src   = (string) ($byEmail['auth_source'] ?? 'local');
                $bound = (string) ($byEmail['sso_subject'] ?? '');
                if (!in_array($src, ['local', 'oidc', 'scim'], true)
                    || ($bound !== '' && !hash_equals($bound, $subject))) {
                    AuditLog::record('oidc_subject_mismatch', (int) $byEmail['id'], 'user', (int) $byEmail['id'], $email);
                    return ['status' => 'error', 'message' => 'This sign-in does not match the account on file for that email address. Ask an administrator for help.'];
                }
                // Bind the subject for next time.
                if ($subject !== '' && empty($byEmail['sso_subject'])) {
                    Database::run('UPDATE users SET sso_subject = ? WHERE id = ?', [$subject, (int) $byEmail['id']]);
                }
                $user = $byEmail;
            }
        }

        if (!$user) {
            $username = self::uniqueUsername($username);
            Database::run(
                'INSERT INTO users (username, email, full_name, password_hash, auth_source, sso_subject, is_active, email_verified)
                 VALUES (?, ?, ?, ?, "oidc", ?, ?, 1)',
                [$username, $email, $fullName, Encryption::hashPassword(bin2hex(random_bytes(16))),
                 $subject !== '' ? $subject : null, $autoActivate ? 1 : 0]
            );
            $userId = (int) Database::pdo()->lastInsertId();

            $defaultRole = (string) ($c['default_role'] ?? 'student');
            $gid = Database::run('SELECT id FROM acl_groups WHERE name = ?', [$defaultRole])->fetchColumn();
            if ($gid) {
                Database::run('INSERT IGNORE INTO user_acl_groups (user_id, group_id) VALUES (?, ?)', [$userId, (int) $gid]);
            }
            AuditLog::record('oidc_provision', $userId, 'user', $userId, $email);
            $user = Database::run('SELECT * FROM users WHERE id = ?', [$userId])->fetch();

            if (!$autoActivate) {
                return ['status' => 'error', 'message' => 'Your account was created and is pending administrator approval.'];
            }
        }

        if ((int) $user['is_active'] !== 1) {
            return ['status' => 'error', 'message' => 'This account is not active.'];
        }

        // Refresh the display name from the directory.
        if ($fullName !== '' && $fullName !== (string) ($user['full_name'] ?? '')) {
            Database::run('UPDATE users SET full_name = ? WHERE id = ?', [$fullName, (int) $user['id']]);
        }
        return ['status' => 'ok', 'user' => $user];
    }

    private static function uniqueUsername(string $base): string
    {
        $base = preg_replace('/[^a-zA-Z0-9_.\-]/', '', $base) ?: 'user';
        $name = $base;
        $n = 1;
        while (Database::run('SELECT 1 FROM users WHERE username = ?', [$name])->fetchColumn()) {
            $name = $base . '.' . (++$n);
        }
        return $name;
    }

    // --------------------------------------------------------------- http
    private static function httpGet(string $url): string
    {
        return self::http($url, null);
    }

    private static function httpPost(string $url, string $body): string
    {
        return self::http($url, $body);
    }

    private static function http(string $url, ?string $postBody): string
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 10,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        if ($postBody !== null) {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $postBody);
            curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/x-www-form-urlencoded']);
        }
        $resp = curl_exec($ch);
        $err  = curl_error($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($resp === false || $code >= 400) {
            throw new \RuntimeException('HTTP request to Microsoft failed (' . ($err !== '' ? $err : (string) $code) . ').');
        }
        return (string) $resp;
    }

    private static function b64urlDecode(string $data): string
    {
        $pad = strlen($data) % 4;
        if ($pad > 0) {
            $data .= str_repeat('=', 4 - $pad);
        }
        return (string) base64_decode(strtr($data, '-_', '+/'), true);
    }

    // ------------------------------------------------- login transaction cookie
    /**
     * Store the login transaction (state, nonce, return path) in an encrypted
     * SameSite=Lax cookie.
     *
     * @param array<string, string> $data
     */
    private static function putTxCookie(array $data): void
    {
        self::setTxCookie(Encryption::encrypt((string) json_encode($data)), time() + 600);
    }

    /**
     * Read and immediately clear the login transaction cookie.
     *
     * @return array<string, mixed>
     */
    private static function takeTxCookie(): array
    {
        $raw = (string) ($_COOKIE['oidc_tx'] ?? '');
        self::setTxCookie('', time() - 3600); // clear it (single use)
        if ($raw === '') {
            return [];
        }
        $json = Encryption::decrypt($raw);
        $data = $json !== null ? json_decode($json, true) : null;
        return is_array($data) ? $data : [];
    }

    private static function setTxCookie(string $value, int $expires): void
    {
        setcookie('oidc_tx', $value, [
            'expires'  => $expires,
            'path'     => '/',
            'secure'   => Security::isHttps(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
}
