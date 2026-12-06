<?php
/**
 * Apache Guacamole lab access.
 *
 * Author: Tim Rice
 *
 * Sign-on mode, chosen per lesson:
 *   - profile: the learner's own Guacamole account, set by an administrator.
 *   - login:   a shared account stored on the lesson.
 *   - token:   a signed guacamole-auth-json token (server extension required).
 *   - none:    no sign-on; Launch just opens the server.
 */

declare(strict_types=1);

namespace Lms;

final class GuacamoleService
{
    // ------------------------------------------------------ per-user accounts

    public static function accountFor(int $userId): ?array
    {
        $row = Database::run('SELECT * FROM guacamole_accounts WHERE user_id = ?', [$userId])->fetch();
        return $row ?: null;
    }

    public static function hasAccount(int $userId): bool
    {
        $a = self::accountFor($userId);
        return $a !== null && trim((string) $a['base_url']) !== '' && trim((string) $a['username']) !== '';
    }

    /** A null password or TOTP secret keeps the stored value; '' clears it. */
    public static function saveAccount(int $userId, string $baseUrl, string $username, ?string $password, ?string $totpSecret): void
    {
        $existing = self::accountFor($userId);

        $encPassword = self::nextSecret($existing['password_enc'] ?? null, $password);
        $encTotp     = self::nextSecret($existing['totp_secret_enc'] ?? null, $totpSecret);

        Database::run(
            'INSERT INTO guacamole_accounts (user_id, base_url, username, password_enc, totp_secret_enc)
             VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE base_url = VALUES(base_url), username = VALUES(username),
                                     password_enc = VALUES(password_enc), totp_secret_enc = VALUES(totp_secret_enc)',
            [$userId, rtrim(trim($baseUrl), '/'), trim($username), $encPassword, $encTotp]
        );
        AuditLog::record('guac_account_set', $userId, 'user', $userId);
    }

    public static function clearAccount(int $userId): void
    {
        Database::run('DELETE FROM guacamole_accounts WHERE user_id = ?', [$userId]);
        AuditLog::record('guac_account_clear', $userId, 'user', $userId);
    }

    private static function nextSecret(?string $current, ?string $input): ?string
    {
        if ($input === null) {
            return $current;
        }
        return $input === '' ? null : Encryption::encrypt($input);
    }

    // ------------------------------------------------------------ lesson mode

    /** How this lesson signs learners in: dynamic | none | profile | login | token. */
    public static function authMode(array $content): string
    {
        // An enabled Live Lab takes precedence over the static modes.
        if (!empty($content['lab']['enabled'])
            && (trim((string) ($content['lab']['image'] ?? '')) !== ''
                || in_array((string) ($content['lab']['type'] ?? ''), ['ansible', 'vm'], true))) {
            return 'dynamic';
        }
        $mode = (string) ($content['auth_mode'] ?? 'none');
        if ($mode === 'profile') {
            return 'profile';
        }
        if ($mode === 'login' && trim((string) ($content['guac_username'] ?? '')) !== '') {
            return 'login';
        }
        if ($mode === 'token' && self::validSecret(self::reveal($content, 'secret'))
            && trim((string) ($content['hostname'] ?? '')) !== '') {
            return 'token';
        }
        return 'none';
    }

    public static function baseUrl(array $content): string
    {
        $url = rtrim(trim((string) ($content['base_url'] ?? '')), '/');
        return self::baseUrlAllowed($url) ? $url : '';
    }

    /**
     * Whether a lesson may name this address as its lab server. Only https
     * addresses of registered lab nodes: the address is proxied from our origin.
     */
    public static function baseUrlAllowed(string $url): bool
    {
        if ($url === '') {
            return false;
        }
        $p = parse_url($url);
        if (!is_array($p) || strtolower((string) ($p['scheme'] ?? '')) !== 'https' || empty($p['host'])) {
            return false;
        }
        $authority = strtolower((string) $p['host']) . ':' . (int) ($p['port'] ?? 443);
        foreach (LabNodeService::listNodes() as $node) {
            foreach (['guac_base_url', 'guac_api_url'] as $field) {
                $n = parse_url(trim((string) ($node[$field] ?? '')));
                if (is_array($n) && !empty($n['host'])
                    && strtolower((string) $n['host']) . ':' . (int) ($n['port'] ?? 443) === $authority) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Allowlist of lab images an author may attach to a lesson, image => label.
     *
     * @return array<string, string>
     */
    public static function labImages(): array
    {
        // Admin setting first, then config, then the bundled default.
        $stored = Settings::get('labs.images');
        if ($stored !== null && $stored !== '') {
            $decoded = json_decode($stored, true);
            if (is_array($decoded) && $decoded !== []) {
                return $decoded;
            }
        }
        $cfg = Config::get('labs.images', null);
        if (is_array($cfg) && $cfg !== []) {
            return $cfg;
        }
        return [
            'kali-lab-ssh:latest'  => 'Kali Linux, command line (use SSH)',
            'kali-lab-gui:latest'  => 'Kali Linux, full desktop (use RDP)',
            'rocky-lab-ssh:latest' => 'Rocky Linux (RHEL-compatible), command line (use SSH)',
        ];
    }

    /**
     * Sidecar images an author can attach to a container lab; '' means none.
     * Same lookup order as labImages().
     */
    public static function labCompanions(): array
    {
        $stored = Settings::get('labs.companions');
        if ($stored !== null && $stored !== '') {
            $decoded = json_decode($stored, true);
            if (is_array($decoded) && $decoded !== []) {
                return $decoded;
            }
        }
        $cfg = Config::get('labs.companions', null);
        if (is_array($cfg) && $cfg !== []) {
            return $cfg;
        }
        return [
            ''                        => 'None',
        ];
    }

    /** Add or update one image; the first edit captures the defaults. */
    public static function addLabImage(string $tag, string $label): void
    {
        $tag = trim($tag);
        if ($tag === '') {
            return;
        }
        $label  = trim($label);
        $images = self::labImages();
        $images[$tag] = $label !== '' ? $label : $tag;
        Settings::set('labs.images', (string) json_encode($images, JSON_UNESCAPED_SLASHES));
    }

    /** Emptying the list brings the bundled default back. */
    public static function removeLabImage(string $tag): void
    {
        $images = self::labImages();
        unset($images[trim($tag)]);
        Settings::set('labs.images', (string) json_encode($images, JSON_UNESCAPED_SLASHES));
    }

    /** Profile mode needs an account; the static modes need a server address. */
    public static function launchable(array $content, int $userId): bool
    {
        $mode = self::authMode($content);
        if ($mode === 'dynamic') {
            return true;   // a node is chosen at launch; provisioning surfaces any failure
        }
        if ($mode === 'profile') {
            return self::hasAccount($userId);
        }
        return self::baseUrl($content) !== '';
    }

    /**
     * Connection names visible to a user's own Guacamole account, sorted;
     * [] on any failure.
     *
     * @return list<string>
     */
    public static function connectionNames(int $userId): array
    {
        // Reuse the cached session: a fresh login burns the current TOTP code,
        // and the launch that follows would be refused.
        $resp = self::currentSessionToken($userId);
        if ($resp === null) {
            return [];
        }
        $ds = (string) ($resp['dataSource'] ?? '');
        if ($ds === '') {
            return [];
        }
        return self::listConnectionNames((string) $resp['base'], (string) $resp['authToken'], $ds);
    }

    /**
     * @return list<string>
     */
    private static function listConnectionNames(string $baseUrl, string $authToken, string $dataSource): array
    {
        $url = $baseUrl . '/api/session/data/' . rawurlencode($dataSource) . '/connections?token=' . rawurlencode($authToken);
        $ctx = stream_context_create(['http' => ['follow_location' => 0, 'method' => 'GET', 'timeout' => 10, 'ignore_errors' => true]]);
        $body = @file_get_contents($url, false, $ctx);
        if ($body === false) {
            return [];
        }
        $conns = json_decode($body, true);
        if (!is_array($conns)) {
            return [];
        }
        $names = [];
        foreach ($conns as $conn) {
            if (is_array($conn) && trim((string) ($conn['name'] ?? '')) !== '') {
                $names[(string) $conn['name']] = true;
            }
        }
        $out = array_keys($names);
        sort($out, SORT_NATURAL | SORT_FLAG_CASE);
        return $out;
    }

    // ------------------------------------------------------- lab reverse proxy

    /** Apache RewriteMap, written here and read live by Apache. */
    private const ROUTE_MAP = '/persistent/guacproxy/routes.map';

    private const TICKET_TTL = 8 * 3600;

    /**
     * Sign the learner in, store an opaque ticket for the backend host and
     * token, and publish it to the route map. Returns
     * ['ticket' => ..., 'client_id' => ..., 'has_token' => bool] or null.
     */
    public static function createLabTicket(array $content, array $user): ?array
    {
        $userId  = (int) ($user['id'] ?? 0);
        $dynamic = self::authMode($content) === 'dynamic';
        self::$launchFailure = null;
        $session = self::establishSession($content, $user);
        // Full while this learner's own lab holds a slot: free it, then retry.
        if ($session === null && $dynamic && (self::$launchFailure['code'] ?? '') === 'full'
            && self::reapUserDynamicLabs($userId) > 0) {
            for ($try = 0; $try < 3 && $session === null && (self::$launchFailure['code'] ?? '') === 'full'; $try++) {
                sleep(1);   // the node counts a lab until its container is gone
                $session = self::establishSession($content, $user);
            }
        }
        if ($session === null) {
            $why = (string) (self::$launchFailure['reason'] ?? '');
            AuditLog::record('guac_lab_launch_failed', $userId, 'user', $userId,
                self::authMode($content) . ($why !== '' ? ': ' . $why : ''));
            return null;
        }

        $labId  = (string) ($session['lab_id'] ?? '');
        $nodeId = (int) ($session['node_id'] ?? 0);

        $host = self::backendAuthority((string) $session['base']);
        if ($host === '') {
            // Cannot route to it: tear down any container that booted.
            if ($labId !== '' && $nodeId > 0 && ($node = LabNodeService::getNode($nodeId)) !== null) {
                BrokerClient::destroy($node, $labId);
            }
            return null;
        }
        // One disposable lab per learner: the new one replaces the previous.
        if ($dynamic) {
            self::reapUserDynamicLabs($userId);
        }

        $authToken  = (string) ($session['authToken'] ?? '');
        $ds         = (string) ($session['dataSource'] ?? '');
        $connection = trim((string) ($session['connection'] ?? $content['connection'] ?? ''));

        // Dynamic labs arrive with a client id; static modes resolve it here.
        $clientId = (string) ($session['client_id'] ?? '');
        if ($clientId === '' && $authToken !== '' && $connection !== '' && $ds !== '') {
            $resolved = self::resolveClientId((string) $session['base'], $authToken, $ds, $connection);
            if ($resolved !== null) {
                $clientId = $resolved;
            }
        }

        $ticket = bin2hex(random_bytes(16)); // 32 lowercase hex, matches Apache regex
        Database::run(
            'INSERT INTO guac_lab_tickets
                (ticket, user_id, backend_host, auth_token_enc, guac_username, data_source, available_sources,
                 client_id, lab_id, node_id, idle_minutes, last_seen_at, expires_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), DATE_ADD(NOW(), INTERVAL ? SECOND))',
            [
                $ticket, $userId, $host,
                $authToken === '' ? null : Encryption::encrypt($authToken),
                (string) ($session['username'] ?? ''),
                $ds,
                json_encode(array_values((array) ($session['availableDataSources'] ?? []))),
                $clientId,
                $labId === '' ? null : $labId,
                $nodeId > 0 ? $nodeId : null,
                max(1, (int) ($session['idle_minutes'] ?? 10)),
                (int) ($session['ttl_seconds'] ?? self::TICKET_TTL),
            ]
        );

        self::pruneTickets();
        self::writeRouteMap();
        AuditLog::record('guac_lab_launch', $userId, 'user', $userId);

        return ['ticket' => $ticket, 'client_id' => $clientId, 'has_token' => $authToken !== ''];
    }

    /** @var array{code: string, reason: string}|null */
    private static ?array $launchFailure = null;

    /**
     * Why the latest createLabTicket() failed: a fixed code for the learner's
     * message and the reason for staff. Null when nothing was recorded.
     *
     * @return array{code: string, reason: string}|null
     */
    public static function lastLaunchFailure(): ?array
    {
        return self::$launchFailure;
    }

    private static function launchFailed(string $code, string $reason): null
    {
        self::$launchFailure = ['code' => $code, 'reason' => $reason];
        return null;
    }

    /** Failure of the latest broker call on $node, as code and staff reason. */
    private static function brokerFailed(array $node): null
    {
        $last = BrokerClient::lastResult();
        $reason = 'node ' . (string) ($node['name'] ?? '') . ': ' . match ($last['fault']) {
            'unreachable'  => 'no connection to the broker',
            'pin_mismatch' => 'the node certificate does not match the pinned fingerprint',
            'no_pin'       => 'no certificate fingerprint is set and the node certificate is not trusted',
            'no_answer'    => 'the broker did not answer',
            'unauthorized' => 'the broker refused the shared secret (HTTP ' . $last['status'] . ')',
            default        => 'broker answered HTTP ' . $last['status']
                              . ($last['error'] !== '' ? ' ' . $last['error'] : ''),
        };
        return self::launchFailed(BrokerClient::launchFault(), $reason);
    }

    /**
     * Sign a learner in per the lesson's mode. Returns base, authToken,
     * dataSource, availableDataSources, username; null on failure.
     */
    private static function establishSession(array $content, array $user): ?array
    {
        $userId = (int) ($user['id'] ?? 0);

        switch (self::authMode($content)) {
            case 'dynamic':
                return self::provisionDynamic($content, $user);

            case 'profile':
                return self::currentSessionToken($userId);

            case 'login':
                $base = self::baseUrl($content);
                $resp = self::login(
                    $base,
                    (string) ($content['guac_username'] ?? ''),
                    self::reveal($content, 'guac_password'),
                    trim(self::reveal($content, 'guac_totp_secret'))
                );
                return $resp === null ? null : $resp + ['base' => $base];

            case 'token':
                $base  = self::baseUrl($content);
                $token = self::signToken($content, (string) ($user['username'] ?? ''));
                if ($token === null) {
                    return null;
                }
                $resp = self::exchange($base, ['data' => $token]);
                return $resp === null ? null : $resp + ['base' => $base];

            default: // none: proxy the server, learner signs in there
                $base = self::baseUrl($content);
                return $base === '' ? null : [
                    'base' => $base, 'authToken' => '', 'dataSource' => '',
                    'availableDataSources' => [], 'username' => '',
                ];
        }
    }

    /**
     * Disposable lab: start a container on a node and sign a token pointing at
     * it. Any failure after boot destroys the container. Adds lab_id, node_id
     * and ttl_seconds for createLabTicket().
     */
    private static function provisionDynamic(array $content, array $user): ?array
    {
        $lab     = (array) ($content['lab'] ?? []);
        $labType = (string) ($lab['type'] ?? '');
        $proto   = (string) ($lab['protocol'] ?? 'ssh');

        $node = LabNodeService::pickNode();
        if ($node === null) {
            return match (LabNodeService::pickFault()) {
                'full'        => self::launchFailed('full', 'every enabled lab node is full'),
                'unreachable' => self::launchFailed('unreachable', 'no enabled lab node answered its health check'),
                default       => self::launchFailed('unreachable', 'no lab node is enabled'),
            };
        }

        if ($labType === 'ansible') {
            // Control node plus managed nodes on a private network; the learner
            // lands on the control node.
            $nodes = max(1, min(4, (int) ($lab['nodes'] ?? 2)));
            $netMode = (string) ($lab['net_mode'] ?? (!empty($lab['allow_internet']) ? 'full' : 'none'));
            $groupNet = LabNetRuleService::resolve($netMode);
            if ((!empty($lab['private_nets']) || LabPrivateNetService::allLabs()) && LabPrivateNetService::cidrs() !== []) {
                $groupNet['private_nets'] = true;
            }
            $prov = BrokerClient::provisionGroup($node, $nodes, $groupNet);
            if ($prov === null) {
                return self::brokerFailed($node);
            }
            $labId = 'group:' . (string) $prov['groupId'];
            if (empty($prov['ready'])) {
                BrokerClient::destroy($node, $labId);
                return self::launchFailed('failed', 'the group control node did not become ready');
            }
            $proto = 'ssh';
        } else {
            $image = trim((string) ($lab['image'] ?? ''));
            if ($image === '') {
                return self::launchFailed('failed', 'the lesson has no machine image');
            }
            // Egress policy; allow_internet is the fallback for lessons without net_mode.
            $netMode = (string) ($lab['net_mode'] ?? (!empty($lab['allow_internet']) ? 'full' : 'none'));
            $net = LabNetRuleService::resolve($netMode);
            if ((!empty($lab['private_nets']) || LabPrivateNetService::allLabs()) && LabPrivateNetService::cidrs() !== []) {
                $net['private_nets'] = true;
            }
            // 'offsec' adds NET_RAW, 'netlab' adds NET_ADMIN; anything else is
            // the hardened default.
            $caps = (string) ($lab['caps'] ?? 'default');
            if (!in_array($caps, ['default', 'offsec', 'netlab'], true)) {
                $caps = 'default';
            }
            // Optional sidecar; must be a plain image ref.
            $companion = trim((string) ($lab['companion_image'] ?? ''));
            if ($companion !== '' && !preg_match('#^[A-Za-z0-9._/:-]+$#', $companion)) {
                $companion = '';
            }
            // Per-learner lab identity, passed to the container as environment.
            $env = !empty($lab['identity'])
                ? LabIdentityService::env((int) ($user['id'] ?? 0))
                : [];
            $prov = BrokerClient::provision($node, $image, $proto, $net, $caps, $companion, $env);
            if ($prov === null) {
                return self::brokerFailed($node);
            }
            $labId = (string) $prov['labId'];
            if (empty($prov['ready'])) {
                BrokerClient::destroy($node, $labId);
                return self::launchFailed('failed', 'the lab did not become ready on its ' . $proto
                    . ' port; check that Access matches the image');
            }
            $proto = (string) $prov['protocol'];
        }

        // Lab RDP/VNC servers use self-signed certificates.
        $connParams = match ($proto) {
            'rdp'   => ['security' => 'any', 'ignore-cert' => 'true', 'resize-method' => 'display-update', 'enable-wallpaper' => 'true'],
            'vnc'   => ['ignore-cert' => 'true'],
            default => [],
        };

        $tokenContent = [
            'secret'        => (string) (Encryption::decrypt((string) ($node['json_secret_enc'] ?? '')) ?? ''),
            'protocol'      => $proto,
            'hostname'      => (string) $prov['host'],
            'port'          => (string) $prov['port'],
            'conn_username' => (string) $prov['username'],
            'conn_password' => (string) $prov['password'],
            'connection'    => 'Lab',
            'conn_params'   => $connParams,
        ];
        $token = self::signToken($tokenContent, (string) ($user['username'] ?? 'student'));
        // The token response is a live session: pin the node's certificate.
        $apiBase   = rtrim((string) ($node['guac_api_url'] ?: $node['guac_base_url']), '/');
        $proxyBase = rtrim((string) $node['guac_base_url'], '/');
        $pin       = $node['tls_fingerprint'] ?? null;
        // The /lab proxy needs the pinned certificate too.
        if (NodeTls::ensureProxyCert($node)) {
            WafService::requestReload();
        }
        $resp = $token === null ? null : self::exchange($apiBase, ['data' => $token], $pin);
        if ($resp === null) {
            BrokerClient::destroy($node, $labId);
            return self::launchFailed('failed', 'node ' . (string) ($node['name'] ?? '')
                . ': the Guacamole sign-in failed; check the Guacamole API URL and JSON secret');
        }

        $clientId = self::resolveClientId(
            $apiBase, (string) ($resp['authToken'] ?? ''), (string) ($resp['dataSource'] ?? ''), 'Lab', $pin
        );

        $ttlMinutes = max(1, (int) ($lab['ttl_minutes'] ?? 30));
        return $resp + [
            'base'         => $proxyBase,   // backend_host for the /lab proxy (TLS front)
            'connection'   => 'Lab',
            'client_id'    => $clientId ?? '',
            'lab_id'       => $labId,
            'node_id'      => (int) $node['id'],
            'ttl_seconds'  => $ttlMinutes * 60,
            'idle_minutes' => max(1, (int) ($lab['idle_minutes'] ?? 10)),
        ];
    }

    /**
     * Session token for the learner's own account, reusing the cached one while
     * it is valid. Returns the token response merged with 'base', or null.
     */
    public static function currentSessionToken(int $userId): ?array
    {
        $acct = self::accountFor($userId);
        if ($acct === null || trim((string) $acct['base_url']) === '' || trim((string) $acct['username']) === '') {
            return null;
        }
        $base = rtrim(trim((string) $acct['base_url']), '/');

        // Re-POSTing a cached token needs no TOTP.
        $cached = (string) (Encryption::decrypt((string) ($acct['session_token_enc'] ?? '')) ?? '');
        if ($cached !== '') {
            $resp = self::exchange($base, ['token' => $cached]);
            if ($resp !== null) {
                self::cacheSession($userId, (string) $resp['authToken']);
                return $resp + ['base' => $base];
            }
        }

        // A fresh login consumes the current TOTP code.
        $resp = self::login(
            $base,
            (string) $acct['username'],
            (string) (Encryption::decrypt((string) ($acct['password_enc'] ?? '')) ?? ''),
            (string) (Encryption::decrypt((string) ($acct['totp_secret_enc'] ?? '')) ?? '')
        );
        if ($resp === null) {
            return null;
        }
        self::cacheSession($userId, (string) $resp['authToken']);
        return $resp + ['base' => $base];
    }

    private static function cacheSession(int $userId, string $token): void
    {
        Database::run(
            'UPDATE guacamole_accounts
                SET session_token_enc = ?, session_expires_at = DATE_ADD(NOW(), INTERVAL 50 MINUTE)
              WHERE user_id = ?',
            [Encryption::encrypt($token), $userId]
        );
    }

    /** The ticket, only if this user owns it and it has not expired. */
    public static function ticketFor(string $ticket, int $userId): ?array
    {
        if (preg_match('/^[a-f0-9]{32}$/', $ticket) !== 1) {
            return null;
        }
        $row = Database::run(
            'SELECT * FROM guac_lab_tickets WHERE ticket = ? AND user_id = ? AND expires_at > NOW()',
            [$ticket, $userId]
        )->fetch();
        return $row ?: null;
    }

    /** Seed object for the Guacamole client's localStorage, or null if no token. */
    public static function ticketAuthResult(array $ticket): ?array
    {
        $token = (string) (Encryption::decrypt((string) ($ticket['auth_token_enc'] ?? '')) ?? '');
        if ($token === '') {
            return null;
        }
        $sources = json_decode((string) ($ticket['available_sources'] ?? '[]'), true);
        return [
            'authToken'            => $token,
            'username'             => (string) ($ticket['guac_username'] ?? ''),
            'dataSource'           => (string) ($ticket['data_source'] ?? ''),
            'availableDataSources' => is_array($sources) ? array_values($sources) : [],
        ];
    }

    /** Heartbeat from the ticket's owner. */
    public static function touchTicket(string $ticket, int $userId): void
    {
        if (preg_match('/^[a-f0-9]{32}$/', $ticket) !== 1) {
            return;
        }
        Database::run(
            'UPDATE guac_lab_tickets SET last_seen_at = NOW() WHERE ticket = ? AND user_id = ?',
            [$ticket, $userId]
        );
    }

    /**
     * How long past expiry a ticket row is kept while its teardown keeps
     * failing. After that sweepOrphanedLabs() finds the container by age.
     */
    private const TEARDOWN_GRACE = 2 * 3600;

    /** Tear down expired labs and drop their tickets. */
    public static function pruneTickets(): void
    {
        // Drop a row only once its container is gone: the row is the only
        // record of where that container lives.
        $stale = Database::run(
            "SELECT ticket, lab_id, node_id, expires_at FROM guac_lab_tickets
             WHERE expires_at <= NOW() AND lab_id IS NOT NULL AND lab_id <> ''"
        )->fetchAll();

        $done = [];
        foreach ($stale as $row) {
            $node = LabNodeService::getNode((int) $row['node_id']);
            // The broker says 'ok' for a container already gone, so false means
            // the node was unreachable: keep the row and retry.
            $gone = $node !== null && BrokerClient::destroy($node, (string) $row['lab_id']);

            $expired = Database::epoch((string) $row['expires_at']) ?? 0;
            if ($gone || ($expired > 0 && (time() - $expired) > self::TEARDOWN_GRACE)) {
                $done[] = (string) $row['ticket'];
            }
        }

        foreach (array_chunk($done, 100) as $chunk) {
            Database::run(
                'DELETE FROM guac_lab_tickets WHERE ticket IN ('
                . implode(',', array_fill(0, count($chunk), '?')) . ')',
                $chunk
            );
        }

        // Tickets with no container behind them.
        Database::run(
            "DELETE FROM guac_lab_tickets
             WHERE expires_at <= NOW() AND (lab_id IS NULL OR lab_id = '')"
        );

        // Stop routing the ended labs right away.
        self::writeRouteMap();
    }

    /**
     * Ask each node to stop any lab container older than a ticket can be,
     * which catches containers the ticket table has lost track of.
     */
    public static function sweepOrphanedLabs(): void
    {
        $maxAge = self::TICKET_TTL + self::TEARDOWN_GRACE;
        foreach (LabNodeService::listNodes() as $node) {
            if (empty($node['enabled'])) {
                continue;
            }
            BrokerClient::reap($node, $maxAge);
        }
    }

    /** Destroy and forget every disposable lab a learner holds; returns how many. */
    private static function reapUserDynamicLabs(int $userId): int
    {
        $rows = Database::run(
            "SELECT ticket, lab_id, node_id FROM guac_lab_tickets
             WHERE user_id = ? AND lab_id IS NOT NULL AND lab_id <> ''",
            [$userId]
        )->fetchAll();
        // As in pruneTickets(): keep the row until the container is gone.
        $done = [];
        foreach ($rows as $row) {
            $node = LabNodeService::getNode((int) $row['node_id']);
            if ($node !== null && BrokerClient::destroy($node, (string) $row['lab_id'])) {
                $done[] = (string) $row['ticket'];
            }
        }
        if ($done !== []) {
            Database::run(
                'DELETE FROM guac_lab_tickets WHERE ticket IN ('
                . implode(',', array_fill(0, count($done), '?')) . ')',
                $done
            );
            self::writeRouteMap();
        }
        return count($done);
    }

    /**
     * Rewrite the Apache RewriteMap from the live tickets, one "<ticket> <host>"
     * per line. Apache re-reads it on mtime change; no reload needed.
     */
    public static function writeRouteMap(): void
    {
        $dir = dirname(self::ROUTE_MAP);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $rows = Database::run(
            'SELECT ticket, backend_host FROM guac_lab_tickets WHERE expires_at > NOW()'
        )->fetchAll();

        $buf = '';
        foreach ($rows as $r) {
            $t = (string) $r['ticket'];
            $h = trim((string) $r['backend_host']);
            if (preg_match('/^[a-f0-9]{32}$/', $t) === 1 && $h !== '' && strpbrk($h, " \t\r\n") === false) {
                $buf .= $t . ' ' . $h . "\n";
            }
        }

        $tmp = self::ROUTE_MAP . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, $buf, LOCK_EX) === false) {
            return;
        }
        @chmod($tmp, 0644);
        @rename($tmp, self::ROUTE_MAP); // atomic replace; Apache never sees a partial file
    }

    /** Host[:port] of a base URL; the route map does not support a path. */
    private static function backendAuthority(string $baseUrl): string
    {
        $p = parse_url(trim($baseUrl));
        if ($p === false || empty($p['host'])) {
            return '';
        }
        $host = (string) $p['host'];
        if (!empty($p['port'])) {
            $host .= ':' . (int) $p['port'];
        }
        return $host;
    }

    // ---------------------------------------------------------------- launch

    /** Sign the learner in and return the Guacamole client URL to open, or null. */
    public static function launchUrl(array $content, array $user): ?string
    {
        $connection = trim((string) ($content['connection'] ?? ''));
        $userId     = (int) ($user['id'] ?? 0);

        switch (self::authMode($content)) {
            case 'profile':
                $acct = self::accountFor($userId);
                if ($acct === null || trim((string) $acct['base_url']) === '') {
                    return null;
                }
                $base = rtrim(trim((string) $acct['base_url']), '/');
                $resp = self::login(
                    $base,
                    (string) $acct['username'],
                    (string) (Encryption::decrypt((string) ($acct['password_enc'] ?? '')) ?? ''),
                    (string) (Encryption::decrypt((string) ($acct['totp_secret_enc'] ?? '')) ?? '')
                );
                return $resp === null ? null : self::clientUrl($base, $resp, $connection);

            case 'login':
                $base = self::baseUrl($content);
                $resp = self::login(
                    $base,
                    (string) ($content['guac_username'] ?? ''),
                    self::reveal($content, 'guac_password'),
                    trim(self::reveal($content, 'guac_totp_secret'))
                );
                return $resp === null ? null : self::clientUrl($base, $resp, $connection);

            case 'token':
                $base  = self::baseUrl($content);
                $token = self::signToken($content, (string) ($user['username'] ?? ''));
                if ($token === null) {
                    return null;
                }
                $resp = self::exchange($base, ['data' => $token]);
                return $resp === null ? null : self::clientUrl($base, $resp, $connection);

            default:
                $base = self::baseUrl($content);
                return $base !== '' ? $base : null;
        }
    }

    private static function login(string $baseUrl, string $username, string $password, string $totpSecret): ?array
    {
        if ($baseUrl === '' || $username === '') {
            return null;
        }
        $fields = ['username' => $username, 'password' => $password];
        if ($totpSecret !== '') {
            $code = self::totpCode($totpSecret);
            if ($code === null) {
                // Secret is set but not a valid key: fail the launch cleanly.
                error_log('GuacamoleService: unusable TOTP secret on a lab account; login aborted.');
                return null;
            }
            $fields['guac-totp'] = $code;
        }
        return self::exchange($baseUrl, $fields);
    }

    /** Current TOTP code, or null. Accepts a pasted otpauth:// URI and stray spacing or case. */
    private static function totpCode(string $secret): ?string
    {
        $secret = trim($secret);

        if (stripos($secret, 'otpauth://') === 0) {
            $query = (string) parse_url($secret, PHP_URL_QUERY);
            parse_str($query, $params);
            $secret = (string) ($params['secret'] ?? '');
        }

        $secret = strtoupper(preg_replace('/\s+/', '', $secret));
        if ($secret === '') {
            return null;
        }
        try {
            return \OTPHP\TOTP::createFromSecret($secret)->now();
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * POST to the Guacamole token endpoint; returns the decoded response or null.
     * $pin is a lab node's certificate fingerprint, when there is one.
     *
     * @param array<string,string> $fields
     */
    private static function exchange(string $baseUrl, array $fields, ?string $pin = null): ?array
    {
        $ctx = NodeTls::context($baseUrl, $pin, [
            'follow_location' => 0,
            'method'        => 'POST',
            'header'        => "Content-Type: application/x-www-form-urlencoded\r\n",
            'content'       => http_build_query($fields),
            'timeout'       => 10,
            'ignore_errors' => true,
        ]);
        $body = @file_get_contents($baseUrl . '/api/tokens', false, $ctx);
        if ($body === false) {
            return null;
        }
        $json = json_decode($body, true);
        if (!is_array($json) || ($json['authToken'] ?? '') === '') {
            return null;
        }
        return $json;
    }

    /**
     * Client URL for a token response, deep-linked to the connection when it resolves.
     *
     * @param array<string,mixed> $tokenResponse
     */
    private static function clientUrl(string $baseUrl, array $tokenResponse, string $connection): string
    {
        $authToken = (string) $tokenResponse['authToken'];
        $tokenQs   = 'token=' . rawurlencode($authToken);

        if ($connection !== '') {
            $ds = (string) ($tokenResponse['dataSource'] ?? '');
            $clientId = self::resolveClientId($baseUrl, $authToken, $ds, $connection);
            if ($clientId !== null) {
                return $baseUrl . '/#/client/' . $clientId . '?' . $tokenQs;
            }
        }
        return $baseUrl . '/#/?' . $tokenQs;
    }

    /** Client identifier for a named connection: base64 of "<id>\0c\0<dataSource>", or null. */
    private static function resolveClientId(string $baseUrl, string $authToken, string $dataSource, string $name,
                                            ?string $pin = null): ?string
    {
        if ($dataSource === '') {
            return null;
        }
        $url = $baseUrl . '/api/session/data/' . rawurlencode($dataSource) . '/connections?token=' . rawurlencode($authToken);
        $ctx = NodeTls::context($url, $pin, ['follow_location' => 0, 'method' => 'GET', 'timeout' => 10, 'ignore_errors' => true]);
        $body = @file_get_contents($url, false, $ctx);
        if ($body === false) {
            return null;
        }
        $conns = json_decode($body, true);
        if (!is_array($conns)) {
            return null;
        }
        foreach ($conns as $id => $conn) {
            if (is_array($conn) && strcasecmp((string) ($conn['name'] ?? ''), $name) === 0) {
                $identifier = (string) ($conn['identifier'] ?? $id);
                return base64_encode($identifier . "\0" . 'c' . "\0" . $dataSource);
            }
        }
        return null;
    }

    // ------------------------------------------------------ auth-json (token)

    private static function validSecret(string $secret): bool
    {
        return preg_match('/^[0-9a-fA-F]{32}$/', trim($secret)) === 1;
    }

    /** Decrypt a stored credential; raw value is the fallback for plaintext rows. */
    private static function reveal(array $content, string $key): string
    {
        $raw = (string) ($content[$key] ?? '');
        if ($raw === '') {
            return '';
        }
        return Encryption::decrypt($raw) ?? $raw;
    }

    /** Signed, encrypted guacamole-auth-json token, or null if the secret is invalid. */
    public static function signToken(array $content, string $username): ?string
    {
        $secret = trim(self::reveal($content, 'secret'));
        if (!self::validSecret($secret)) {
            return null;
        }
        $key = (string) hex2bin($secret);

        $connName = trim((string) ($content['connection'] ?? '')) !== ''
            ? (string) $content['connection'] : 'Lab';
        $params = [];
        foreach (['hostname' => 'hostname', 'port' => 'port', 'conn_username' => 'username', 'conn_password' => 'password'] as $src => $dst) {
            $val = $src === 'conn_password' ? self::reveal($content, 'conn_password') : (string) ($content[$src] ?? '');
            if ($val !== '') {
                $params[$dst] = $val;
            }
        }
        foreach ((array) ($content['conn_params'] ?? []) as $k => $val) {
            $k = (string) $k;
            $val = (string) $val;
            if ($k !== '' && $val !== '') {
                $params[$k] = $val;
            }
        }

        $payload = [
            'username'    => $username,
            'expires'     => (time() + 3600) * 1000,
            'connections' => [$connName => ['protocol' => (string) ($content['protocol'] ?? 'ssh'), 'parameters' => $params]],
        ];
        $json   = (string) json_encode($payload, JSON_UNESCAPED_SLASHES);
        $signed = hash_hmac('sha256', $json, $key, true) . $json;
        $cipher = openssl_encrypt($signed, 'aes-128-cbc', $key, OPENSSL_RAW_DATA, str_repeat("\0", 16));
        return $cipher === false ? null : base64_encode($cipher);
    }

    /** Decrypt and verify an auth-json token. Returns the payload or null. */
    public static function decodeToken(array $content, string $token): ?array
    {
        $secret = trim(self::reveal($content, 'secret'));
        if (!self::validSecret($secret)) {
            return null;
        }
        $key = (string) hex2bin($secret);
        $raw = base64_decode($token, true);
        if ($raw === false) {
            return null;
        }
        $plain = openssl_decrypt($raw, 'aes-128-cbc', $key, OPENSSL_RAW_DATA, str_repeat("\0", 16));
        if ($plain === false || strlen($plain) < 32) {
            return null;
        }
        $sig  = substr($plain, 0, 32);
        $json = substr($plain, 32);
        if (!hash_equals(hash_hmac('sha256', $json, $key, true), $sig)) {
            return null;
        }
        $decoded = json_decode($json, true);
        return is_array($decoded) ? $decoded : null;
    }
}
