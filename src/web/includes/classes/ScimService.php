<?php
/**
 * SCIM 2.0 provisioning (Users resource). Bearer-token authenticated and rate
 * limited per client IP. Provisioned users get the student role; DELETE
 * deactivates.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

namespace Lms;

final class ScimService
{
    private const CT = 'application/scim+json';

    /** Token management -------------------------------------------------- */

    /** Create a token, returning the plaintext once; only the hash is stored. */
    public static function createToken(int $actorId, string $label, string $allowedIps = '', int $days = 0): string
    {
        $plain = bin2hex(random_bytes(32));
        // Optional limits: source addresses and a lifetime.
        $ips  = UserTokenService::normalizeIps($allowedIps);
        $days = max(0, min(3650, $days));
        Database::run(
            'INSERT INTO scim_tokens (token_hash, label, allowed_ips, expires_at)
             VALUES (?, ?, ?, IF(? > 0, DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? DAY), NULL))',
            [hash('sha256', $plain), substr($label, 0, 120), $ips !== null && $ips !== '' ? $ips : null, $days, $days]
        );
        AuditLog::record('scim_token_create', $actorId, 'scim_token', (int) Database::pdo()->lastInsertId(), $label);
        return $plain;
    }

    public static function revokeToken(int $actorId, int $tokenId): void
    {
        Database::run('UPDATE scim_tokens SET is_revoked = 1 WHERE id = ?', [$tokenId]);
        AuditLog::record('scim_token_revoke', $actorId, 'scim_token', $tokenId);
    }

    /**
     * @return array<int, array>
     */
    public static function listTokens(): array
    {
        return Database::run('SELECT id, label, is_revoked, last_used_at, created_at, allowed_ips, expires_at FROM scim_tokens ORDER BY id DESC')->fetchAll();
    }

    /** Request handling -------------------------------------------------- */

    public static function handle(): void
    {
        header('Content-Type: ' . self::CT);

        $path   = self::path();
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

        // Public discovery endpoint.
        if ($method === 'GET' && $path === '/ServiceProviderConfig') {
            self::json(200, self::serviceProviderConfig());
            return;
        }

        if (!self::authenticate()) {
            header('WWW-Authenticate: Bearer');
            self::error(401, 'Authentication required.');
            return;
        }

        // /Users and /Users/{id}
        if ($path === '/Users' || $path === '/Users/') {
            if ($method === 'GET') { self::listUsers(); return; }
            if ($method === 'POST') { self::createUser(); return; }
            self::error(405, 'Method not allowed.');
            return;
        }
        if (preg_match('#^/Users/(\d+)$#', $path, $m)) {
            $id = (int) $m[1];
            switch ($method) {
                case 'GET':    self::getUser($id); return;
                case 'PUT':    self::replaceUser($id); return;
                case 'PATCH':  self::patchUser($id); return;
                case 'DELETE': self::deleteUser($id); return;
                default: self::error(405, 'Method not allowed.'); return;
            }
        }

        self::error(404, 'Not found.');
    }

    private static function path(): string
    {
        if (!empty($_SERVER['PATH_INFO'])) {
            return (string) $_SERVER['PATH_INFO'];
        }
        // Fallback: derive from the request URI after /scim/v2.
        $uri = (string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
        if (preg_match('#/scim/v2(/.*)$#', $uri, $m)) {
            return $m[1];
        }
        if (preg_match('#/scim-router\.php(/.*)$#', $uri, $m)) {
            return $m[1];
        }
        return '/';
    }

    private static function authenticate(): bool
    {
        $ipKey = 'scim:' . Security::clientIp();
        if (RateLimiter::isLocked($ipKey)) {
            return false;
        }

        $header = '';
        foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION'] as $k) {
            if (!empty($_SERVER[$k])) { $header = (string) $_SERVER[$k]; break; }
        }
        if ($header === '' && function_exists('getallheaders')) {
            foreach (getallheaders() as $name => $value) {
                if (strtolower($name) === 'authorization') { $header = (string) $value; break; }
            }
        }
        if (!preg_match('/^Bearer\s+(.+)$/i', trim($header), $m)) {
            self::recordFailure($ipKey);
            return false;
        }

        $hash = hash('sha256', trim($m[1]));
        $row  = Database::run(
            'SELECT id, allowed_ips FROM scim_tokens
              WHERE token_hash = ? AND is_revoked = 0
                AND (expires_at IS NULL OR expires_at > UTC_TIMESTAMP())',
            [$hash]
        )->fetch();
        // Outside its address list a token is a wrong token.
        if ($row && !UserTokenService::ipAllowed((string) ($row['allowed_ips'] ?? ''), Security::clientIp())) {
            AuditLog::record('scim_token_wrong_address', null, 'scim_token', (int) $row['id'], Security::clientIp());
            $row = false;
        }

        if (!$row) {
            self::recordFailure($ipKey);
            return false;
        }
        Database::run('UPDATE scim_tokens SET last_used_at = NOW() WHERE id = ?', [(int) $row['id']]);
        RateLimiter::clear($ipKey);
        return true;
    }

    private static function recordFailure(string $ipKey): void
    {
        RateLimiter::recordFailure(
            $ipKey,
            (int) Config::get('scim.max_auth_failures', 10),
            (int) Config::get('scim.lockout_window', 900)
        );
    }

    /** Users operations -------------------------------------------------- */

    private static function listUsers(): void
    {
        $start = max(1, (int) ($_GET['startIndex'] ?? 1));
        $count = min(100, max(0, (int) ($_GET['count'] ?? 100)));
        $offset = $start - 1;

        $where = '';
        $params = [];
        if (isset($_GET['filter']) && trim((string) $_GET['filter']) !== '') {
            // A filter this service cannot apply is an error, never "match everything".
            if (!self::parseFilter((string) $_GET['filter'], $col, $val)) {
                self::error(400, 'That filter is not supported. Use userName, emails.value or externalId with eq.');
                return;
            }
            $where = "WHERE {$col} = ?";
            $params[] = $val;
        }

        $total = (int) Database::run("SELECT COUNT(*) FROM users {$where}", $params)->fetchColumn();
        $rows  = Database::run(
            "SELECT * FROM users {$where} ORDER BY id LIMIT {$count} OFFSET {$offset}",
            $params
        )->fetchAll();

        self::json(200, [
            'schemas'      => ['urn:ietf:params:scim:api:messages:2.0:ListResponse'],
            'totalResults' => $total,
            'startIndex'   => $start,
            'itemsPerPage' => count($rows),
            'Resources'    => array_map([self::class, 'formatUser'], $rows),
        ]);
    }

    private static function getUser(int $id): void
    {
        $user = Database::run('SELECT * FROM users WHERE id = ?', [$id])->fetch();
        if (!$user) { self::error(404, 'User not found.'); return; }
        self::json(200, self::formatUser($user));
    }

    private static function createUser(): void
    {
        $body = self::body();
        $email = strtolower(trim((string) (self::primaryEmail($body) ?? '')));
        $userName = trim((string) ($body['userName'] ?? $email));

        $nameIn = is_array($body['name'] ?? null) ? $body['name'] : [];
        if (!self::nameOk($nameIn['givenName'] ?? null) || !self::nameOk($nameIn['familyName'] ?? null) || strlen((string) $email) > 255) {
            self::error(400, 'A name must be text of at most 120 characters, and an email at most 255.');
            return;
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $userName === '') {
            self::error(400, 'userName and a valid email are required.');
            return;
        }
        if (Database::run('SELECT 1 FROM users WHERE email = ?', [$email])->fetchColumn()) {
            self::error(409, 'A user with that email already exists.');
            return;
        }
        $userName = self::uniqueUsername($userName);
        $active   = array_key_exists('active', $body) ? (bool) $body['active'] : true;
        $name     = $body['name'] ?? [];
        $full     = trim((string) (($name['givenName'] ?? '') . ' ' . ($name['familyName'] ?? '')));
        if ($full === '' && !empty($name['formatted'])) { $full = (string) $name['formatted']; }

        Database::run(
            'INSERT INTO users (username, email, full_name, first_name, last_name, password_hash, auth_source, is_active, email_verified)
             VALUES (?, ?, ?, ?, ?, ?, "scim", ?, 1)',
            [
                $userName, $email, $full,
                (string) ($name['givenName'] ?? ''),
                (string) ($name['familyName'] ?? ''),
                Encryption::hashPassword(bin2hex(random_bytes(16))),
                $active ? 1 : 0,
            ]
        );
        $id = (int) Database::pdo()->lastInsertId();

        // Default role only; SCIM can never grant admin.
        $gid = Database::run('SELECT id FROM acl_groups WHERE name = "student"')->fetchColumn();
        if ($gid) {
            Database::run('INSERT IGNORE INTO user_acl_groups (user_id, group_id) VALUES (?, ?)', [$id, (int) $gid]);
        }
        AuditLog::record('scim_user_create', null, 'user', $id, $email);

        $user = Database::run('SELECT * FROM users WHERE id = ?', [$id])->fetch();
        self::json(201, self::formatUser($user));
    }

    private static function replaceUser(int $id): void
    {
        $user = self::managedUser($id);
        if ($user === null) { self::error(404, 'User not found.'); return; }

        $body  = self::body();
        $email = strtolower(trim((string) (self::primaryEmail($body) ?? $user['email'])));
        $newUserName = trim((string) ($body['userName'] ?? $user['username']));
        $nameIn = is_array($body['name'] ?? null) ? $body['name'] : [];
        if (!self::nameOk($nameIn['givenName'] ?? null) || !self::nameOk($nameIn['familyName'] ?? null) || strlen((string) $email) > 255) {
            self::error(400, 'A name must be text of at most 120 characters, and an email at most 255.');
            return;
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || !self::userNameOk($newUserName)) {
            self::error(400, 'userName and a valid email are required.');
            return;
        }
        // Sign-in accepts a username or an email, so neither may equal either
        // identifier of another account.
        if (Database::run('SELECT 1 FROM users WHERE (email IN (?, ?) OR username IN (?, ?)) AND id <> ?',
                [$email, $newUserName, $email, $newUserName, $id])->fetchColumn()) {
            self::error(409, 'Another user already has that userName or email.');
            return;
        }
        if (strcasecmp($email, (string) $user['email']) !== 0) {
            // A reset link mailed to the old address must not survive the move.
            Auth::voidResetTokens($id);
        }
        $name  = $body['name'] ?? [];
        $full  = trim((string) (($name['givenName'] ?? '') . ' ' . ($name['familyName'] ?? '')));
        $active = array_key_exists('active', $body) ? (bool) $body['active'] : (bool) $user['is_active'];

        Database::run(
            'UPDATE users SET username = ?, email = ?, full_name = ?, first_name = ?, last_name = ?, is_active = ? WHERE id = ?',
            [
                $newUserName,
                $email,
                $full !== '' ? $full : $user['full_name'],
                (string) ($name['givenName'] ?? $user['first_name']),
                (string) ($name['familyName'] ?? $user['last_name']),
                $active ? 1 : 0,
                $id,
            ]
        );
        AuditLog::record('scim_user_replace', null, 'user', $id);
        $user = Database::run('SELECT * FROM users WHERE id = ?', [$id])->fetch();
        self::json(200, self::formatUser($user));
    }

    private static function patchUser(int $id): void
    {
        $user = self::managedUser($id);
        if ($user === null) { self::error(404, 'User not found.'); return; }

        $body = self::body();
        foreach ((array) ($body['Operations'] ?? []) as $op) {
            $pathAttr = strtolower((string) ($op['path'] ?? ''));
            $value    = $op['value'] ?? null;
            if ($pathAttr === 'active') {
                Database::run('UPDATE users SET is_active = ? WHERE id = ?', [self::truthy($value) ? 1 : 0, $id]);
            } elseif ($pathAttr === 'username') {
                $newUserName = is_scalar($value) ? trim((string) $value) : '';
                if (!self::userNameOk($newUserName)) {
                    self::error(400, 'userName is not valid.');
                    return;
                }
                if (Database::run('SELECT 1 FROM users WHERE (username = ? OR email = ?) AND id <> ?', [$newUserName, $newUserName, $id])->fetchColumn()) {
                    self::error(409, 'Another user already has that userName.');
                    return;
                }
                Database::run('UPDATE users SET username = ? WHERE id = ?', [$newUserName, $id]);
            } elseif ($pathAttr === 'name.givenname' || $pathAttr === 'name.familyname') {
                if (!self::nameOk($value)) {
                    self::error(400, 'A name must be text of at most 120 characters.');
                    return;
                }
                $column = $pathAttr === 'name.givenname' ? 'first_name' : 'last_name';
                Database::run("UPDATE users SET {$column} = ? WHERE id = ?", [trim((string) $value), $id]);
            } elseif ($pathAttr === '' && is_array($value) && array_key_exists('active', $value)) {
                Database::run('UPDATE users SET is_active = ? WHERE id = ?', [self::truthy($value['active']) ? 1 : 0, $id]);
            }
        }
        AuditLog::record('scim_user_patch', null, 'user', $id);
        $user = Database::run('SELECT * FROM users WHERE id = ?', [$id])->fetch();
        self::json(200, self::formatUser($user));
    }

    private static function deleteUser(int $id): void
    {
        // Soft delete: deactivate, preserving history.
        if (self::managedUser($id) === null) { self::error(404, 'User not found.'); return; }
        Database::run('UPDATE users SET is_active = 0 WHERE id = ?', [$id]);
        AuditLog::record('scim_user_deactivate', null, 'user', $id);
        http_response_code(204);
    }

    /** Helpers ----------------------------------------------------------- */

    /**
     * The account a SCIM write may touch, or null. Password accounts and
     * administrators are refused exactly like an id that does not exist.
     */
    private static function managedUser(int $id): ?array
    {
        $user = Database::run('SELECT * FROM users WHERE id = ?', [$id])->fetch();
        if (!$user) {
            return null;
        }
        if (!in_array((string) ($user['auth_source'] ?? 'local'), ['scim', 'oidc', 'saml'], true)
            || Acl::isAdmin($id)) {
            AuditLog::record('scim_write_refused', null, 'user', $id, 'protected account');
            return null;
        }
        return $user;
    }

    /** A name part the users table can hold: text, at most 120 characters. */
    private static function nameOk(mixed $value): bool
    {
        return $value === null || (is_scalar($value) && mb_strlen(trim((string) $value)) <= 120);
    }

    /** A userName the users table can hold and the rest of the app can show. */
    private static function userNameOk(string $userName): bool
    {
        return $userName !== '' && strlen($userName) <= 150
            && preg_match('/[\x00-\x1f\x7f\x5c<>"\']/', $userName) === 0;
    }

    private static function formatUser(array $u): array
    {
        return [
            'schemas'    => ['urn:ietf:params:scim:schemas:core:2.0:User'],
            'id'         => (string) $u['id'],
            'externalId' => (string) $u['email'],
            'userName'   => (string) $u['username'],
            'name'       => [
                'givenName'  => (string) ($u['first_name'] ?? ''),
                'familyName' => (string) ($u['last_name'] ?? ''),
                'formatted'  => (string) ($u['full_name'] ?? ''),
            ],
            'emails'     => [['value' => (string) $u['email'], 'primary' => true]],
            'active'     => (int) $u['is_active'] === 1,
            'meta'       => [
                'resourceType' => 'User',
                'location'     => rtrim((string) Config::get('app.url', ''), '/') . '/scim/v2/Users/' . (int) $u['id'],
            ],
        ];
    }

    private static function primaryEmail(array $body): ?string
    {
        if (!empty($body['emails']) && is_array($body['emails'])) {
            foreach ($body['emails'] as $em) {
                if (!empty($em['primary']) && !empty($em['value'])) { return (string) $em['value']; }
            }
            if (!empty($body['emails'][0]['value'])) { return (string) $body['emails'][0]['value']; }
        }
        return null;
    }

    private static function parseFilter(string $filter, ?string &$col, ?string &$val): bool
    {
        if (!preg_match('/^\s*(\S+)\s+eq\s+"([^"]*)"\s*$/i', $filter, $m)) {
            return false;
        }
        $map = [
            'username'     => 'username',
            'emails.value' => 'email',
            'email'        => 'email',
            'externalid'   => 'email',
        ];
        $key = strtolower($m[1]);
        if (!isset($map[$key])) {
            return false;
        }
        $col = $map[$key];
        $val = $m[2];
        return true;
    }

    private static function uniqueUsername(string $base): string
    {
        $base = preg_replace('/[^a-zA-Z0-9_.\-]/', '', $base) ?: 'user';
        $name = substr($base, 0, 140);
        $n = 1;
        while (Database::run('SELECT 1 FROM users WHERE username = ?', [$name])->fetchColumn()) {
            $name = substr($base, 0, 135) . (++$n);
        }
        return $name;
    }

    private static function truthy(mixed $v): bool
    {
        return $v === true || $v === 1 || $v === '1' || strtolower((string) $v) === 'true';
    }

    private static function body(): array
    {
        $raw = file_get_contents('php://input') ?: '';
        $data = json_decode($raw, true);
        return is_array($data) ? $data : [];
    }

    private static function serviceProviderConfig(): array
    {
        return [
            'schemas'               => ['urn:ietf:params:scim:schemas:core:2.0:ServiceProviderConfig'],
            'patch'                 => ['supported' => true],
            'bulk'                  => ['supported' => false],
            'filter'                => ['supported' => true, 'maxResults' => 100],
            'changePassword'        => ['supported' => false],
            'sort'                  => ['supported' => false],
            'etag'                  => ['supported' => false],
            'authenticationSchemes' => [[
                'type' => 'oauthbearertoken',
                'name' => 'Bearer Token',
                'description' => 'Authentication via SCIM bearer token.',
            ]],
        ];
    }

    private static function json(int $status, array $data): void
    {
        http_response_code($status);
        echo json_encode($data, JSON_UNESCAPED_SLASHES);
    }

    private static function error(int $status, string $detail): void
    {
        self::json($status, [
            'schemas' => ['urn:ietf:params:scim:api:messages:2.0:Error'],
            'detail'  => $detail,
            'status'  => (string) $status,
        ]);
    }
}
