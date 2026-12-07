<?php
/**
 * SAML 2.0 service provider, wrapping onelogin/php-saml. Configuration lives
 * in the saml_config table; trust comes from the signed assertion.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

namespace Lms;

use OneLogin\Saml2\Auth as SamlAuth;
use OneLogin\Saml2\Settings as SamlSettings;
use OneLogin\Saml2\Utils as SamlUtils;

final class SamlService
{
    /** Seconds a sign-in started here may take at the IdP. */
    private const REQUEST_TTL = 600;

    private const REQUEST_COOKIE = 'lms_saml_req';

    public static function config(): array
    {
        $row = Database::run('SELECT * FROM saml_config WHERE id = 1')->fetch();
        return $row ?: [];
    }

    public static function isEnabled(): bool
    {
        $c = self::config();
        return !empty($c['is_enabled'])
            && !empty($c['idp_entity_id'])
            && !empty($c['idp_sso_url'])
            && !empty($c['idp_certificate']);
    }

    private static function baseUrl(): string
    {
        return rtrim((string) Config::get('app.url', 'https://localhost'), '/');
    }

    public static function spEntityId(): string
    {
        $c = self::config();
        return !empty($c['sp_entity_id']) ? (string) $c['sp_entity_id'] : self::baseUrl() . '/saml/metadata.php';
    }

    public static function acsUrl(): string
    {
        return self::baseUrl() . '/saml/acs.php';
    }

    public static function slsUrl(): string
    {
        return self::baseUrl() . '/saml/sls.php';
    }

    /** onelogin settings array. */
    public static function settings(): array
    {
        $c = self::config();
        return [
            'strict'  => true,
            'debug'   => false,
            'baseurl' => self::baseUrl(),
            'sp' => [
                'entityId' => self::spEntityId(),
                'assertionConsumerService' => [
                    'url'     => self::acsUrl(),
                    'binding' => 'urn:oasis:names:tc:SAML:2.0:bindings:HTTP-POST',
                ],
                'singleLogoutService' => [
                    'url'     => self::slsUrl(),
                    'binding' => 'urn:oasis:names:tc:SAML:2.0:bindings:HTTP-Redirect',
                ],
                'NameIDFormat' => 'urn:oasis:names:tc:SAML:1.1:nameid-format:emailAddress',
                'x509cert'     => '',
                'privateKey'   => '',
            ],
            'idp' => [
                'entityId' => (string) ($c['idp_entity_id'] ?? ''),
                'singleSignOnService' => [
                    'url'     => (string) ($c['idp_sso_url'] ?? ''),
                    'binding' => 'urn:oasis:names:tc:SAML:2.0:bindings:HTTP-Redirect',
                ],
                'singleLogoutService' => [
                    'url'     => (string) ($c['idp_slo_url'] ?? ''),
                    'binding' => 'urn:oasis:names:tc:SAML:2.0:bindings:HTTP-Redirect',
                ],
                'x509cert' => (string) ($c['idp_certificate'] ?? ''),
            ],
            'security' => [
                'wantAssertionsSigned'  => true,
                'wantMessagesSigned'    => true,
                'wantNameId'            => true,
                'rejectUnsolicitedResponsesWithInResponseTo' => true,
                'requestedAuthnContext' => false,
                'signatureAlgorithm'    => 'http://www.w3.org/2001/04/xmldsig-more#rsa-sha256',
                'digestAlgorithm'       => 'http://www.w3.org/2001/04/xmlenc#sha256',
            ],
        ];
    }

    private static function auth(): SamlAuth
    {
        // Trust the proxy's forwarded host/scheme so URL checks use the public origin.
        SamlUtils::setProxyVars(true);
        return new SamlAuth(self::settings());
    }

    /** Begin SP-initiated login. Redirects to the IdP and exits. */
    public static function login(?string $returnTo = null): void
    {
        $auth = self::auth();
        $url  = $auth->login($returnTo ?? self::baseUrl() . '/index.php', [], false, false, true);
        $exp  = time() + self::REQUEST_TTL;
        self::setRequestCookie(Encryption::encrypt((string) json_encode(['id' => $auth->getLastRequestID(), 'exp' => $exp])), $exp);
        header('Location: ' . $url, true, 302);
        header('Cache-Control: no-store');
        exit;
    }

    /** Whether the IdP has a Single Logout endpoint configured. */
    public static function sloConfigured(): bool
    {
        return !empty(self::config()['idp_slo_url']);
    }

    /**
     * Begin Single Logout at the IdP; redirects and exits. Plain local logout
     * when no IdP SLO endpoint is configured.
     */
    public static function logout(?string $returnTo = null): void
    {
        if (!self::sloConfigured()) {
            Auth::logout();
            \redirect('/auth/login.php');
        }
        self::auth()->logout(
            $returnTo ?? self::baseUrl() . '/auth/login.php',
            [],
            $_SESSION['saml_nameid'] ?? null,
            $_SESSION['saml_session_index'] ?? null,
            false,
            $_SESSION['saml_nameid_format'] ?? null
        );
        // logout() issues the redirect and exits; nothing runs after it.
    }

    /**
     * Handle the SLS endpoint: an IdP LogoutRequest, or the response to ours.
     * A hit with no SAML message just logs out locally.
     */
    public static function processSlo(): void
    {
        if (!isset($_GET['SAMLRequest']) && !isset($_GET['SAMLResponse'])) {
            Auth::logout();
            \redirect('/auth/login.php');
        }
        $auth = self::auth();
        $auth->processSLO(false, null, false, static function (): void {
            Auth::logout();
        });
        $errors = $auth->getErrors();
        if (!empty($errors)) {
            AuditLog::record('saml_slo_error', null, null, null, implode(', ', $errors) . ' ' . $auth->getLastErrorReason());
            // A message that failed validation must not end the session.
            \redirect('/auth/login.php');
        }
        // processSLO redirects and exits on success; this is the fallback path.
        Auth::logout();
        \redirect('/auth/login.php');
    }

    public static function metadataXml(): string
    {
        $settings = new SamlSettings(self::settings(), true);
        $metadata = $settings->getSPMetadata();
        $errors   = $settings->validateMetadata($metadata);
        if (!empty($errors)) {
            throw new \RuntimeException('Invalid SP metadata: ' . implode(', ', $errors));
        }
        return $metadata;
    }

    /**
     * Process the IdP response at the ACS endpoint.
     *
     * @return array{status:string, message?:string, user?:array, relay?:string}
     */
    public static function processAcs(): array
    {
        $requestId = self::takeRequestId();
        if ($requestId === null && empty(self::config()['allow_idp_initiated'])) {
            AuditLog::record('saml_error', null, null, null, 'response without a matching sign-in request');
            return ['status' => 'error', 'message' => 'Single sign-on was not started here. Sign in again from the sign-in page.'];
        }
        $auth = self::auth();
        $auth->processResponse($requestId);

        $errors = $auth->getErrors();
        if (!empty($errors)) {
            AuditLog::record('saml_error', null, null, null, implode(', ', $errors) . ' ' . $auth->getLastErrorReason());
            return ['status' => 'error', 'message' => 'Single sign-on failed.'];
        }
        if (!$auth->isAuthenticated()) {
            return ['status' => 'error', 'message' => 'Single sign-on was not completed.'];
        }

        // Replay protection: reject an assertion id that was already consumed.
        $assertionId = (string) $auth->getLastAssertionId();
        if ($assertionId === '') {
            return ['status' => 'error', 'message' => 'Single sign-on failed.'];
        }
        Database::run('DELETE FROM saml_used_assertions WHERE expires_at < NOW()');
        $noa     = $auth->getLastAssertionNotOnOrAfter();
        // UTC, like every stored datetime; the purge above compares with NOW().
        $expires = $noa ? gmdate('Y-m-d H:i:s', (int) $noa) : gmdate('Y-m-d H:i:s', time() + 900);
        try {
            Database::run(
                'INSERT INTO saml_used_assertions (assertion_id, expires_at) VALUES (?, ?)',
                [$assertionId, $expires]
            );
        } catch (\Throwable $e) {
            if ($e->getCode() === '23000' || stripos($e->getMessage(), 'duplicate') !== false) {
                AuditLog::record('saml_replay', null, null, null, 'assertion id reuse');
                return ['status' => 'error', 'message' => 'This single sign-on response has already been used.'];
            }
            // Without a replay record the assertion could be used twice: refuse.
            error_log('SAML replay cache: ' . $e->getMessage());
            return ['status' => 'error', 'message' => 'Single sign-on failed.'];
        }

        $attrs  = $auth->getAttributes();
        $nameId = (string) $auth->getNameId();

        // Remember what a later Single Logout request must echo back to the IdP.
        $_SESSION['saml_nameid']        = $nameId;
        $_SESSION['saml_nameid_format'] = (string) $auth->getNameIdFormat();
        $_SESSION['saml_session_index'] = (string) $auth->getSessionIndex();

        $result = self::provision($nameId, $attrs);
        if ($result['status'] !== 'ok') {
            return $result;
        }

        // Only allow same-site relative redirect targets.
        $relay = Security::localPath($_POST['RelayState'] ?? null);
        return ['status' => 'ok', 'user' => $result['user'], 'relay' => $relay];
    }

    /**
     * Map assertion attributes to a local user, creating one if needed.
     *
     * @param array<string, array> $attrs
     * @return array{status:string, message?:string, user?:array}
     */
    private static function provision(string $nameId, array $attrs): array
    {
        $c   = self::config();
        $map = json_decode((string) ($c['attribute_mapping'] ?? '{}'), true) ?: [];

        $first = static function (array $attrs, ?string $key): ?string {
            if ($key === null || $key === '' || !isset($attrs[$key][0])) {
                return null;
            }
            return (string) $attrs[$key][0];
        };

        $email = strtolower($first($attrs, $map['email'] ?? 'email') ?? $nameId);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return ['status' => 'error', 'message' => 'The identity provider did not supply an email address.'];
        }
        $username  = $first($attrs, $map['username'] ?? 'username') ?? explode('@', $email)[0];
        $fullName  = $first($attrs, $map['full_name'] ?? 'displayName') ?? '';

        // Bind on the immutable NameID, not the mutable email.
        $subject = trim($nameId);
        $autoActivate = (int) ($c['auto_activate'] ?? 1) === 1;

        $user = false;
        if ($subject !== '') {
            // SAML accounts and admin-linked password accounts match on the
            // subject. An OIDC link does not: an object id is not a NameID.
            $user = Database::run(
                'SELECT * FROM users
                  WHERE sso_subject = ? AND (auth_source = "saml" OR sso_link = "saml")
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
                    && ($byEmail['sso_link'] ?? null) !== 'saml') {
                    AuditLog::record('saml_link_refused', (int) $byEmail['id'], 'user', (int) $byEmail['id'], $email);
                    return ['status' => 'error', 'message' => 'An account with this email address already exists. Ask an administrator to enable single sign-on for it.'];
                }
                // Email only finds an unbound account. It never overrides an
                // existing binding to another provider or identity.
                $src   = (string) ($byEmail['auth_source'] ?? 'local');
                $bound = (string) ($byEmail['sso_subject'] ?? '');
                if (!in_array($src, ['local', 'saml', 'scim'], true)
                    || ($bound !== '' && !hash_equals($bound, $subject))) {
                    AuditLog::record('saml_subject_mismatch', (int) $byEmail['id'], 'user', (int) $byEmail['id'], $email);
                    return ['status' => 'error', 'message' => 'This sign-in does not match the account on file for that email address. Ask an administrator for help.'];
                }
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
                 VALUES (?, ?, ?, ?, "saml", ?, ?, 1)',
                [$username, $email, $fullName, Encryption::hashPassword(bin2hex(random_bytes(16))),
                 $subject !== '' ? $subject : null, $autoActivate ? 1 : 0]
            );
            $userId = (int) Database::pdo()->lastInsertId();

            $defaultRole = (string) ($c['default_role'] ?? 'student');
            $gid = Database::run('SELECT id FROM acl_groups WHERE name = ?', [$defaultRole])->fetchColumn();
            if ($gid) {
                Database::run('INSERT IGNORE INTO user_acl_groups (user_id, group_id) VALUES (?, ?)',
                    [$userId, (int) $gid]);
            }
            AuditLog::record('saml_provision', $userId, 'user', $userId, $email);
            $user = Database::run('SELECT * FROM users WHERE id = ?', [$userId])->fetch();

            if (!$autoActivate) {
                return ['status' => 'error', 'message' => 'Your account was created and is pending administrator approval.'];
            }
        }

        if ((int) $user['is_active'] !== 1) {
            return ['status' => 'error', 'message' => 'This account is not active.'];
        }

        // Group-to-role sync from the assertion.
        $groupAttr = (string) ($c['group_attribute'] ?? '');
        if ($groupAttr !== '' && isset($attrs[$groupAttr]) && is_array($attrs[$groupAttr])) {
            self::syncGroups((int) $user['id'], $attrs[$groupAttr]);
        }

        return ['status' => 'ok', 'user' => $user];
    }

    /**
     * Reconcile membership for groups that have an explicit mapping with
     * auto_assign. Manually assigned roles are left untouched.
     *
     * @param string[] $idpGroups
     */
    private static function syncGroups(int $userId, array $idpGroups): void
    {
        $mappings = Database::run(
            'SELECT idp_group, acl_group_id FROM saml_group_mappings WHERE auto_assign = 1'
        )->fetchAll();
        if ($mappings === []) {
            return;
        }
        $idpSet = array_map('strval', $idpGroups);
        foreach ($mappings as $m) {
            $has = in_array((string) $m['idp_group'], $idpSet, true);
            if ($has) {
                Database::run('INSERT IGNORE INTO user_acl_groups (user_id, group_id) VALUES (?, ?)',
                    [$userId, (int) $m['acl_group_id']]);
            } else {
                Database::run('DELETE FROM user_acl_groups WHERE user_id = ? AND group_id = ?',
                    [$userId, (int) $m['acl_group_id']]);
            }
        }
        Acl::invalidate($userId);
    }

    private static function uniqueUsername(string $base): string
    {
        $base = preg_replace('/[^a-zA-Z0-9_.\-]/', '', $base) ?: 'user';
        $base = substr($base, 0, 140);
        $name = $base;
        $n = 1;
        while (Database::run('SELECT 1 FROM users WHERE username = ?', [$name])->fetchColumn()) {
            $name = $base . (++$n);
        }
        return $name;
    }

    /**
     * The AuthnRequest id this browser is waiting on, or null. Single use.
     */
    private static function takeRequestId(): ?string
    {
        $raw = (string) ($_COOKIE[self::REQUEST_COOKIE] ?? '');
        if ($raw === '') {
            return null;
        }
        self::setRequestCookie('', time() - 3600);
        $json = Encryption::decrypt($raw);
        $data = $json !== null ? json_decode($json, true) : null;
        if (!is_array($data) || !is_string($data['id'] ?? null) || $data['id'] === ''
            || (int) ($data['exp'] ?? 0) < time()) {
            return null;
        }
        return $data['id'];
    }

    /** The IdP posts back cross-site, so the cookie needs SameSite=None (and Secure). */
    private static function setRequestCookie(string $value, int $expires): void
    {
        $https = Security::isHttps();
        setcookie(self::REQUEST_COOKIE, $value, [
            'expires'  => $expires,
            'path'     => '/saml/',
            'secure'   => $https,
            'httponly' => true,
            'samesite' => $https ? 'None' : 'Lax',
        ]);
    }
}
