<?php
/**
 * Student mailboxes on the school mail domain (example.net).
 *
 * Author: Tim Rice
 *
 * Every user gets one address whose password is their LMS password, pushed as
 * the stored hash. A name-derived address that matches an unmanaged mailbox
 * is never linked automatically: the user is held for an administrator.
 */

declare(strict_types=1);

namespace Lms;

final class MailboxService
{
    /** Reconcile every managed mailbox, not just changed ones, this often. */
    private const FULL_SYNC_SECONDS = 3600;

    /** Local parts no student may hold. Mirrors the broker's own list. */
    private const RESERVED = [
        'abuse', 'admin', 'administrator', 'billing', 'contact', 'help', 'hostmaster',
        'info', 'it', 'mailer-daemon', 'no-reply', 'noreply', 'postmaster', 'root',
        'sales', 'security', 'support', 'webmaster', 'hr', 'dmarc', 'spam', 'ham',
    ];

    public static function isEnabled(): bool
    {
        return Settings::get('mailbox_sync_enabled', '0') === '1' && MailboxBrokerClient::isConfigured();
    }

    public static function domain(): string
    {
        return strtolower(trim((string) Settings::get('mailbox_domain', '')));
    }

    private static function orgDomain(): string
    {
        return strtolower(trim((string) Settings::get('mailbox_org_domain', '')));
    }

    /** The user's mailbox when it is in service and the sync is on, else null. */
    public static function activeForUser(int $userId): ?array
    {
        if (Settings::get('mailbox_sync_enabled', '0') !== '1') {
            return null;
        }
        $mailbox = self::forUser($userId);
        return ($mailbox !== null && in_array($mailbox['status'], ['active', 'error'], true)) ? $mailbox : null;
    }

    /**
     * Webmail link with the address pre-filled (SOGo reads ?hint=). The trailing
     * slash and from=lms/ survive SOGo's redirects. Empty when no URL is set.
     */
    public static function webmailLink(array $mailbox): string
    {
        $webmailUrl = trim((string) Settings::get('mailbox_webmail_url', ''));
        if ($webmailUrl === '') {
            return '';
        }
        [$path, $query] = array_pad(explode('?', $webmailUrl, 2), 2, '');
        return rtrim($path, '/') . '/?' . ($query !== '' ? $query . '&' : '')
            . 'hint=' . rawurlencode((string) $mailbox['address']) . '&from=lms/';
    }

    /** The user's mailbox row, or null. */
    public static function forUser(int $userId): ?array
    {
        $row = Database::run('SELECT * FROM user_mailboxes WHERE user_id = ?', [$userId])->fetch();
        return $row ?: null;
    }

    // --------------------------------------------------------------- naming

    /** Lowercase ASCII letters and digits only: "José O'Neil" -> "jose", "oneil". */
    private static function slug(string $s): string
    {
        $s = trim($s);
        if ($s === '') {
            return '';
        }
        if (function_exists('transliterator_transliterate')) {
            $t = transliterator_transliterate('Any-Latin; Latin-ASCII', $s);
            if (is_string($t)) {
                $s = $t;
            }
        } else {
            $t = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
            if (is_string($t)) {
                $s = $t;
            }
        }
        return preg_replace('/[^a-z0-9]+/', '', strtolower($s)) ?? '';
    }

    private static function validLocal(string $local): bool
    {
        return (bool) preg_match('/^[a-z0-9](?:[a-z0-9.\-]{0,62}[a-z0-9])?$/', $local)
            && !str_contains($local, '..')
            && !in_array($local, self::RESERVED, true);
    }

    /** "first.last", or the username's local part when the name is unusable. */
    private static function nameLocal(array $u): string
    {
        $first = (string) ($u['first_name'] ?? '');
        $last  = (string) ($u['last_name'] ?? '');
        if (trim($first) === '' && trim($last) === '') {
            $parts = preg_split('/\s+/', trim((string) ($u['full_name'] ?? ''))) ?: [];
            $first = $parts[0] ?? '';
            $last  = count($parts) > 1 ? (string) end($parts) : '';
        }
        $f = self::slug($first);
        $l = self::slug($last);
        if ($f !== '' && $l !== '') {
            return substr($f . '.' . $l, 0, 60);
        }
        $fallback = self::slug(explode('@', (string) ($u['username'] ?? ''))[0]);
        return substr($fallback, 0, 60);
    }

    /** The local part a verified email proves the user owns, or ''. */
    private static function provenLocal(array $u): string
    {
        if ((int) ($u['email_verified'] ?? 0) !== 1) {
            return '';
        }
        $email = strtolower(trim((string) ($u['email'] ?? '')));
        [$local, $dom] = array_pad(explode('@', $email, 2), 2, '');
        if ($dom === '' || ($dom !== self::domain() && $dom !== self::orgDomain())) {
            return '';
        }
        return self::validLocal($local) ? $local : '';
    }

    private static function displayName(array $u): string
    {
        $n = trim((string) ($u['full_name'] ?? ''));
        if ($n === '') {
            $n = trim(($u['first_name'] ?? '') . ' ' . ($u['last_name'] ?? ''));
        }
        return $n !== '' ? $n : (string) $u['username'];
    }

    /** The stored LMS hash in Dovecot's {SCHEME} form, or null if unsupported. */
    private static function schemeHash(?string $hash): ?string
    {
        $hash = (string) $hash;
        if (str_starts_with($hash, '$argon2id$')) {
            return '{ARGON2ID}' . $hash;
        }
        if (str_starts_with($hash, '$argon2i$')) {
            return '{ARGON2I}' . $hash;
        }
        if (preg_match('/^\$2[aby]\$\d{2}\$/', $hash)) {
            return '{BLF-CRYPT}' . $hash;
        }
        return null;
    }

    // ------------------------------------------------------------- planning

    /**
     * Decide an address for every user who has none. $write false is a dry run.
     *
     * @return array{decisions: array<int, array>, error: ?string}
     */
    public static function plan(bool $write): array
    {
        $domain = self::domain();
        if ($domain === '') {
            return ['decisions' => [], 'error' => 'No mail domain is set.'];
        }
        $users = Database::run(
            'SELECT u.id, u.username, u.email, u.email_verified, u.first_name, u.last_name, u.full_name
               FROM users u
               LEFT JOIN user_mailboxes m ON m.user_id = u.id
              WHERE (m.user_id IS NULL OR (m.status = "pending" AND m.address IS NULL))
                AND u.is_active = 1 AND u.email_verified = 1
              ORDER BY u.id'
        )->fetchAll();
        if ($users === []) {
            return ['decisions' => [], 'error' => null];
        }

        $taken = array_fill_keys(Database::run(
            'SELECT address FROM user_mailboxes WHERE address IS NOT NULL'
        )->fetchAll(\PDO::FETCH_COLUMN), true);

        // Ask the mail server about every address a decision could need at once.
        $ask = [];
        foreach ($users as $u) {
            if (($p = self::provenLocal($u)) !== '') {
                $ask[] = $p . '@' . $domain;
            }
            $base = self::nameLocal($u);
            if (self::validLocal($base)) {
                $ask[] = $base . '@' . $domain;
                for ($i = 2; $i <= 20; $i++) {
                    $ask[] = $base . $i . '@' . $domain;
                }
            }
        }
        $remote = MailboxBrokerClient::lookup($ask);
        if ($remote === null) {
            return ['decisions' => [], 'error' => 'The mailbox broker did not answer.'];
        }

        // Proven owners go first so a name-derived address cannot take theirs.
        usort($users, static fn (array $a, array $b): int =>
            [self::provenLocal($a) === '' ? 1 : 0, (int) $a['id']] <=> [self::provenLocal($b) === '' ? 1 : 0, (int) $b['id']]);

        $decisions = [];
        foreach ($users as $u) {
            $d = self::decide($u, $domain, $taken, $remote, false);
            if ($d['address'] !== null) {
                $taken[$d['address']] = true;
            }
            $decisions[] = $d;
            if ($write) {
                self::storeDecision((int) $u['id'], $d);
            }
        }
        return ['decisions' => $decisions, 'error' => null];
    }

    /**
     * @param array<string, bool>  $taken  addresses LMS users already hold
     * @param array<string, array> $remote broker lookup results
     * @param bool $skipUnmanaged          an admin chose "new address": number past
     *                                     an unmanaged first.last instead of holding
     */
    private static function decide(array $u, string $domain, array $taken, array $remote, bool $skipUnmanaged): array
    {
        $base = ['user_id' => (int) $u['id'], 'username' => (string) $u['username'],
                 'name' => self::displayName($u), 'address' => null, 'action' => 'hold', 'reason' => null];

        if (($p = self::provenLocal($u)) !== '') {
            $addr = $p . '@' . $domain;
            if (isset($taken[$addr])) {
                return array_merge($base, ['reason' => 'Their verified address ' . $addr . ' already belongs to another LMS user.']);
            }
            $r = $remote[$addr] ?? null;
            if (!empty($r['exists'])) {
                return !empty($r['linkable'])
                    ? array_merge($base, ['address' => $addr, 'action' => 'link'])
                    : array_merge($base, ['reason' => $addr . ' exists but is an administrator mailbox.']);
            }
            return array_merge($base, ['address' => $addr, 'action' => 'create']);
        }

        $local = self::nameLocal($u);
        if (!self::validLocal($local)) {
            return array_merge($base, ['reason' => 'No usable name to build an address from.']);
        }
        for ($i = 1; $i <= 20; $i++) {
            $addr = ($i === 1 ? $local : $local . $i) . '@' . $domain;
            if (isset($taken[$addr])) {
                continue;
            }
            if (!empty($remote[$addr]['exists'])) {
                if ($i === 1 && !$skipUnmanaged) {
                    return array_merge($base, ['address' => null, 'suggest' => $addr,
                        'reason' => 'An existing mailbox, ' . $addr . ', matches this name. Link it only if it is theirs.']);
                }
                continue;
            }
            return array_merge($base, ['address' => $addr, 'action' => 'create']);
        }
        return array_merge($base, ['reason' => 'Every numbered address for this name is taken.']);
    }

    private static function storeDecision(int $userId, array $d): void
    {
        $held = $d['action'] === 'hold';
        Database::run(
            'INSERT INTO user_mailboxes (user_id, address, status, origin, hold_reason, suggested_address)
             VALUES (?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE address = VALUES(address), status = VALUES(status),
                                     origin = VALUES(origin), hold_reason = VALUES(hold_reason),
                                     suggested_address = VALUES(suggested_address)',
            [$userId, $held ? null : $d['address'], $held ? 'held' : 'pending',
             $held ? null : ($d['action'] === 'link' ? 'linked' : 'created'),
             $held ? substr((string) $d['reason'], 0, 255) : null,
             $held ? ($d['suggest'] ?? null) : null]
        );
    }

    // ---------------------------------------------------------- admin holds

    /** @return array<int, array> held users, newest first */
    public static function held(): array
    {
        return Database::run(
            'SELECT m.user_id, m.hold_reason, m.suggested_address, m.updated_at, u.username, u.email, u.full_name
               FROM user_mailboxes m JOIN users u ON u.id = m.user_id
              WHERE m.status = "held" ORDER BY m.updated_at DESC'
        )->fetchAll();
    }

    /**
     * An administrator confirms an existing mailbox belongs to a held user.
     *
     * @return array{status:string, message:string}
     */
    public static function linkHeld(int $actorId, int $userId, string $address): array
    {
        $address = strtolower(trim($address));
        [$local, $dom] = array_pad(explode('@', $address, 2), 2, '');
        if ($dom !== self::domain() || !self::validLocal($local)) {
            return ['status' => 'error', 'message' => 'Enter an address on ' . self::domain() . '.'];
        }
        $row = self::forUser($userId);
        if ($row === null || $row['status'] !== 'held') {
            return ['status' => 'error', 'message' => 'That user is not waiting for a mailbox.'];
        }
        if (Database::run('SELECT 1 FROM user_mailboxes WHERE address = ?', [$address])->fetchColumn()) {
            return ['status' => 'error', 'message' => 'That address already belongs to another LMS user.'];
        }
        $r = MailboxBrokerClient::lookup([$address]);
        if ($r === null) {
            return ['status' => 'error', 'message' => 'The mailbox broker did not answer.'];
        }
        if (empty($r[$address]['exists']) || empty($r[$address]['linkable'])) {
            return ['status' => 'error', 'message' => 'No linkable mailbox with that address exists.'];
        }
        Database::run(
            'UPDATE user_mailboxes SET address = ?, status = "pending", origin = "linked",
                    hold_reason = NULL, suggested_address = NULL, pushed_fingerprint = NULL WHERE user_id = ?',
            [$address, $userId]
        );
        AuditLog::record('mailbox_link', $actorId, 'user', $userId, $address);
        return ['status' => 'ok', 'message' => 'Linked ' . $address . '. Its password changes to the LMS password on the next sync.'];
    }

    /**
     * An administrator gives a held user a fresh numbered address instead.
     *
     * @return array{status:string, message:string}
     */
    public static function createForHeld(int $actorId, int $userId): array
    {
        $row = self::forUser($userId);
        $u   = UserService::getById($userId);
        if ($row === null || $row['status'] !== 'held' || $u === null) {
            return ['status' => 'error', 'message' => 'That user is not waiting for a mailbox.'];
        }
        $domain = self::domain();
        $local  = self::nameLocal($u);
        if (!self::validLocal($local)) {
            return ['status' => 'error', 'message' => 'This user has no usable name. Link an address instead.'];
        }
        $ask = [$local . '@' . $domain];
        for ($i = 2; $i <= 20; $i++) {
            $ask[] = $local . $i . '@' . $domain;
        }
        $remote = MailboxBrokerClient::lookup($ask);
        if ($remote === null) {
            return ['status' => 'error', 'message' => 'The mailbox broker did not answer.'];
        }
        $taken = array_fill_keys(Database::run(
            'SELECT address FROM user_mailboxes WHERE address IS NOT NULL'
        )->fetchAll(\PDO::FETCH_COLUMN), true);
        // A verified-domain user is held only for a conflict; numbering by name is still fine.
        $u['email_verified'] = 0;
        $d = self::decide($u, $domain, $taken, $remote, true);
        if ($d['action'] !== 'create') {
            return ['status' => 'error', 'message' => (string) $d['reason']];
        }
        self::storeDecision($userId, $d);
        AuditLog::record('mailbox_create_new', $actorId, 'user', $userId, $d['address']);
        return ['status' => 'ok', 'message' => 'Assigned ' . $d['address'] . '. It is created on the next sync.'];
    }

    /**
     * Move a user to a new address. The old mailbox stays on the mail server
     * until an administrator deletes it there.
     *
     * @return array{status:string, message:string}
     */
    public static function rename(int $actorId, string $from, string $to): array
    {
        $from = strtolower(trim($from));
        $to   = strtolower(trim($to));
        [$local, $dom] = array_pad(explode('@', $to, 2), 2, '');
        if ($dom !== self::domain() || !self::validLocal($local)) {
            return ['status' => 'error', 'message' => 'Enter a new address on ' . self::domain() . '.'];
        }
        if ($from === $to) {
            return ['status' => 'error', 'message' => 'The new address is the same as the current one.'];
        }
        $row = Database::run('SELECT user_id, status FROM user_mailboxes WHERE address = ?', [$from])->fetch();
        if (!$row || !in_array($row['status'], ['pending', 'active', 'disabled', 'error'], true)) {
            return ['status' => 'error', 'message' => 'No LMS user holds ' . $from . '.'];
        }
        if (Database::run('SELECT 1 FROM user_mailboxes WHERE address = ?', [$to])->fetchColumn()) {
            return ['status' => 'error', 'message' => 'That address already belongs to another LMS user.'];
        }
        $r = MailboxBrokerClient::lookup([$to]);
        if ($r === null) {
            return ['status' => 'error', 'message' => 'The mailbox broker did not answer.'];
        }
        if (!empty($r[$to]['exists'])) {
            return ['status' => 'error', 'message' => $to . ' already exists on the mail server.'];
        }
        $uid = (int) $row['user_id'];
        Database::run(
            'UPDATE user_mailboxes SET address = ?, status = "pending", origin = "created", last_synced_at = NULL,
                    pushed_fingerprint = NULL, last_error = NULL, unread = NULL, unread_at = NULL
              WHERE user_id = ? AND address = ?',
            [$to, $uid, $from]
        );
        AuditLog::record('mailbox_rename', $actorId, 'user', $uid, $from . ' -> ' . $to);
        return ['status' => 'ok', 'message' => 'Moved to ' . $to . '. It is created with the LMS password on the next sync. '
            . $from . ' is no longer managed: delete it in iRedAdmin once any mail in it is moved.'];
    }

    // -------------------------------------------------------------- syncing

    /**
     * One cron pass: assign addresses to new users, then push every changed
     * mailbox (all of them on the hourly full pass).
     *
     * @return array{assigned:int, pushed:int, failed:int, error:?string}
     */
    public static function sync(): array
    {
        $out = ['assigned' => 0, 'pushed' => 0, 'failed' => 0, 'error' => null];
        if (!self::isEnabled()) {
            return $out;
        }
        $plan = self::plan(true);
        if ($plan['error'] !== null) {
            $out['error'] = $plan['error'];
            return $out;
        }
        $out['assigned'] = count($plan['decisions']);

        $last = (int) Settings::get('mailbox_last_full_sync', '0');
        $full = time() - $last >= self::FULL_SYNC_SECONDS;

        $rows = Database::run(
            'SELECT m.user_id, m.address, m.status, m.origin, m.pushed_fingerprint, m.last_synced_at,
                    u.id AS uid, u.username, u.first_name, u.last_name, u.full_name, u.is_active, u.password_hash
               FROM user_mailboxes m LEFT JOIN users u ON u.id = m.user_id
              WHERE m.address IS NOT NULL AND m.status <> "held"'
        )->fetchAll();

        $work = [];
        foreach ($rows as $r) {
            $exists = $r['uid'] !== null;
            if (!$exists && $r['status'] === 'orphaned') {
                continue;
            }
            $item = [
                'address'  => (string) $r['address'],
                'name'     => $exists ? self::displayName($r) : '',
                'password' => $exists ? self::schemeHash($r['password_hash']) : null,
                'active'   => $exists && (int) $r['is_active'] === 1,
                'mode'     => $r['last_synced_at'] === null
                    ? ($r['origin'] === 'linked' ? 'link' : 'create')
                    : 'update',
            ];
            $fp = hash('sha256', json_encode([$item['password'], $item['name'], $item['active']]));
            if (!$full && $fp === $r['pushed_fingerprint'] && $r['last_synced_at'] !== null) {
                continue;
            }
            $work[] = ['row' => $r, 'item' => $item, 'fp' => $fp, 'exists' => $exists];
        }

        foreach (array_chunk($work, MailboxBrokerClient::BATCH) as $chunk) {
            $results = MailboxBrokerClient::sync(array_column($chunk, 'item'));
            if ($results === null || count($results) !== count($chunk)) {
                $out['error'] = 'The mailbox broker did not answer.';
                return $out;
            }
            foreach ($chunk as $i => $w) {
                self::recordResult($w, $results[$i]) ? $out['pushed']++ : $out['failed']++;
            }
        }
        if ($full) {
            Settings::set('mailbox_last_full_sync', (string) time());
        }
        return $out;
    }

    /** Seconds to wait before asking again after the broker refused /unread. */
    private const UNREAD_BACKOFF_SECONDS = 600;

    /** Refresh the unread count on every mailbox in service, in one broker call. */
    public static function refreshUnread(): void
    {
        if (!self::isEnabled() || time() < (int) Settings::get('mailbox_unread_retry_at', '0')) {
            return;
        }
        $addresses = Database::run(
            "SELECT address FROM user_mailboxes
              WHERE address IS NOT NULL AND status IN ('active', 'error') AND last_synced_at IS NOT NULL"
        )->fetchAll(\PDO::FETCH_COLUMN);
        if ($addresses === []) {
            return;
        }
        $counts = MailboxBrokerClient::unread(array_map('strval', $addresses));
        if ($counts === null) {
            Settings::set('mailbox_unread_retry_at', (string) (time() + self::UNREAD_BACKOFF_SECONDS));
            return;
        }
        foreach ($counts as $address => $n) {
            Database::run(
                'UPDATE user_mailboxes SET unread = ?, unread_at = UTC_TIMESTAMP() WHERE address = ?',
                [is_int($n) ? max(0, $n) : null, (string) $address]
            );
        }
    }

    private static function recordResult(array $w, array $res): bool
    {
        $uid = (int) $w['row']['user_id'];
        if (!empty($res['ok'])) {
            $status = !$w['exists'] ? 'orphaned' : ($w['item']['active'] ? 'active' : 'disabled');
            // Match the address too, so a rename during this pass is not marked synced.
            Database::run(
                'UPDATE user_mailboxes SET status = ?, pushed_fingerprint = ?, last_synced_at = UTC_TIMESTAMP(),
                        last_error = NULL WHERE user_id = ? AND address = ?',
                [$status, $w['fp'], $uid, $w['item']['address']]
            );
            if (!empty($res['created'])) {
                AuditLog::record('mailbox_created', null, 'user', $uid, $w['item']['address']);
            }
            return true;
        }
        $err = substr((string) ($res['error'] ?? 'unknown error'), 0, 500);
        if ($err === 'exists' && $w['item']['mode'] === 'create') {
            // The address was created by hand since it was assigned: hold, never take over.
            Database::run(
                'UPDATE user_mailboxes SET address = NULL, origin = NULL, status = "held",
                        hold_reason = ? WHERE user_id = ? AND address = ?',
                [substr($w['item']['address'] . ' was created on the mail server before the LMS could create it.', 0, 255), $uid, $w['item']['address']]
            );
            return false;
        }
        // Store the fingerprint so a failing row waits for a change or the full pass.
        Database::run(
            'UPDATE user_mailboxes SET status = "error", last_error = ?, pushed_fingerprint = ? WHERE user_id = ? AND address = ?',
            [$err, $w['fp'], $uid, $w['item']['address']]
        );
        error_log('MailboxService: ' . $w['item']['address'] . ': ' . $err);
        return false;
    }

    /** Counts by status, for the admin tab. */
    public static function summary(): array
    {
        $out = array_fill_keys(['pending', 'active', 'disabled', 'held', 'error', 'orphaned'], 0);
        foreach (Database::run('SELECT status, COUNT(*) AS n FROM user_mailboxes GROUP BY status')->fetchAll() as $r) {
            $out[$r['status']] = (int) $r['n'];
        }
        $out['unassigned'] = (int) Database::run(
            'SELECT COUNT(*) FROM users u LEFT JOIN user_mailboxes m ON m.user_id = u.id WHERE m.user_id IS NULL'
        )->fetchColumn();
        return $out;
    }

    /** @return array<int, array> rows in error, for the admin tab */
    public static function errors(): array
    {
        return Database::run(
            'SELECT m.user_id, m.address, m.last_error, u.username
               FROM user_mailboxes m LEFT JOIN users u ON u.id = m.user_id
              WHERE m.status = "error" ORDER BY m.updated_at DESC LIMIT 50'
        )->fetchAll();
    }
}
