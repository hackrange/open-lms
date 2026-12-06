<?php
/**
 * Course chat on the school's Zulip server.
 *
 * The LMS owns channel membership: group channels for student groups, and a
 * course channel for enrolled students with no group channel for that course.
 * Nothing here talks to Zulip. A bridge in the Zulip container fetches
 * bridgeState() through /api/chat-sync.php and posts back to applyReport().
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

namespace Lms;

final class ChatService
{
    /** Zulip's limit on a channel name. */
    public const NAME_MAX = 60;

    /** The bridge counts as gone after this many seconds without a pass. */
    private const BRIDGE_STALE_SECONDS = 180;

    /**
     * SQL: enrollment `e` is covered by a group channel (the student's group
     * is assigned to e's course and has an active channel).
     */
    private const COVERED_BY_GROUP_CHANNEL =
        "EXISTS (SELECT 1 FROM student_group_members gm
                   JOIN course_group_assignments ga ON ga.group_id = gm.group_id
                   JOIN chat_channels gch ON gch.group_id = gm.group_id AND gch.kind = 'group' AND gch.status = 'active'
                  WHERE gm.user_id = e.user_id AND ga.course_id = e.course_id)";

    public static function isEnabled(): bool
    {
        return Settings::get('chat_sync_enabled', '0') === '1';
    }

    public static function courseChannelsEnabled(): bool
    {
        return Settings::get('chat_course_channels', '1') === '1';
    }

    public static function url(): string
    {
        return rtrim((string) Settings::get('chat_url', ''), '/');
    }

    /** A link that opens the channel in Zulip, or null before it exists there. */
    public static function channelLink(array $channel): ?string
    {
        $sid = (int) ($channel['zulip_stream_id'] ?? 0);
        return $sid > 0 ? self::url() . '/#narrow/channel/' . $sid : null;
    }

    // ------------------------------------------------------------- channels

    public static function forGroup(int $groupId): ?array
    {
        $row = Database::run('SELECT * FROM chat_channels WHERE group_id = ?', [$groupId])->fetch();
        return $row ?: null;
    }

    /** Trim a name to what Zulip accepts, on a word boundary where possible. */
    private static function cleanName(string $name): string
    {
        $name = trim((string) preg_replace('/[\x00-\x1F\x7F]+|\s+/u', ' ', $name));
        if (mb_strlen($name) > self::NAME_MAX) {
            $cut = mb_substr($name, 0, self::NAME_MAX);
            $space = mb_strrpos($cut, ' ');
            $name = rtrim($space !== false && $space > 30 ? mb_substr($cut, 0, $space) : $cut, " :-,");
        }
        return $name;
    }

    /** Zulip channel names are unique without regard to case. */
    private static function nameTaken(string $name, int $exceptId = 0): bool
    {
        return (bool) Database::run(
            'SELECT 1 FROM chat_channels WHERE LOWER(name) = LOWER(?) AND id <> ? LIMIT 1',
            [$name, $exceptId]
        )->fetchColumn();
    }

    /**
     * Give a group its channel, or bring back one that was removed.
     *
     * @return array{status:string, message:string}
     */
    public static function createForGroup(int $actorId, int $groupId, string $name, string $description): array
    {
        if (GroupService::getById($groupId) === null) {
            return ['status' => 'error', 'message' => 'That group no longer exists.'];
        }
        $name = self::cleanName($name);
        if ($name === '') {
            return ['status' => 'error', 'message' => 'A channel name is required.'];
        }
        $existing = self::forGroup($groupId);
        if (self::nameTaken($name, $existing !== null ? (int) $existing['id'] : 0)) {
            return ['status' => 'error', 'message' => 'Another channel already uses that name.'];
        }
        $description = mb_substr(trim($description), 0, 500);
        if ($existing !== null) {
            Database::run(
                "UPDATE chat_channels SET name = ?, description = ?, status = 'active', last_error = NULL WHERE id = ?",
                [$name, $description !== '' ? $description : null, (int) $existing['id']]
            );
            $id = (int) $existing['id'];
        } else {
            Database::run(
                "INSERT INTO chat_channels (kind, group_id, name, description, created_by) VALUES ('group', ?, ?, ?, ?)",
                [$groupId, $name, $description !== '' ? $description : null, $actorId]
            );
            $id = (int) Database::pdo()->lastInsertId();
        }
        AuditLog::record('chat_channel_create', $actorId, 'group', $groupId, $name);
        return ['status' => 'ok', 'message' => 'Channel saved. It appears in chat within a minute.', 'id' => $id];
    }

    /** @return array{status:string, message:string} */
    public static function updateForGroup(int $actorId, int $groupId, string $name, string $description): array
    {
        $ch = self::forGroup($groupId);
        if ($ch === null || $ch['status'] !== 'active') {
            return ['status' => 'error', 'message' => 'This group has no channel.'];
        }
        return self::createForGroup($actorId, $groupId, $name, $description);
    }

    /** Archive the group's channel in Zulip. Its history is kept there. */
    public static function removeForGroup(int $actorId, int $groupId): void
    {
        Database::run("UPDATE chat_channels SET status = 'removed' WHERE group_id = ?", [$groupId]);
        AuditLog::record('chat_channel_remove', $actorId, 'group', $groupId);
    }

    /** Make sure every published course with an ungrouped student has a channel. */
    private static function ensureCourseChannels(): void
    {
        $courses = Database::run(
            "SELECT c.id, c.title FROM courses c
              WHERE c.status = 'published'
                AND NOT EXISTS (SELECT 1 FROM chat_channels ch WHERE ch.course_id = c.id)
                AND EXISTS (SELECT 1 FROM enrollments e JOIN users u ON u.id = e.user_id AND u.is_active = 1
                             WHERE e.course_id = c.id AND e.status = 'active'
                               AND NOT " . self::COVERED_BY_GROUP_CHANNEL . ")"
        )->fetchAll();
        foreach ($courses as $c) {
            $base = self::cleanName((string) $c['title']);
            $name = $base;
            for ($n = 2; self::nameTaken($name); $n++) {
                $suffix = ' (' . $n . ')';
                $name = mb_substr($base, 0, self::NAME_MAX - mb_strlen($suffix)) . $suffix;
            }
            Database::run(
                "INSERT IGNORE INTO chat_channels (kind, course_id, name) VALUES ('course', ?, ?)",
                [(int) $c['id'], $name]
            );
        }
    }

    /**
     * Channels this user can open. Same rules as audience().
     *
     * @return array<int, array{id:int, name:string, link:string, unread:int}>
     */
    public static function channelsForUser(int $userId): array
    {
        if (!self::isEnabled()) {
            return [];
        }
        if (!self::hasAccount($userId)) {
            return [];
        }
        $isAdmin = in_array($userId, self::adminIds(), true);
        $rows = Database::run(
            "SELECT ch.*, COALESCE(cu.unread, 0) AS unread FROM chat_channels ch
               LEFT JOIN chat_unread cu ON cu.channel_id = ch.id AND cu.user_id = ?
              WHERE ch.status = 'active' AND ch.zulip_stream_id IS NOT NULL
                AND (
                     (ch.kind = 'group' AND (
                          EXISTS (SELECT 1 FROM student_group_members m WHERE m.group_id = ch.group_id AND m.user_id = ?)
                       OR EXISTS (SELECT 1 FROM student_group_instructors i WHERE i.group_id = ch.group_id AND i.user_id = ?)))
                  OR (ch.kind = 'course' AND ch.course_id IS NOT NULL AND ? = 1 AND (
                          ? = 1
                       OR EXISTS (SELECT 1 FROM course_instructors ci WHERE ci.course_id = ch.course_id AND ci.user_id = ?)
                       OR EXISTS (SELECT 1 FROM enrollments e WHERE e.course_id = ch.course_id AND e.user_id = ? AND e.status = 'active'
                                   AND NOT " . self::COVERED_BY_GROUP_CHANNEL . ")))
                )
              ORDER BY ch.kind DESC, ch.name",
            [$userId, $userId, $userId, self::courseChannelsEnabled() ? 1 : 0, $isAdmin ? 1 : 0, $userId, $userId]
        )->fetchAll();
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'id'     => (int) $r['id'],
                'name'   => (string) $r['name'],
                'link'   => (string) self::channelLink($r),
                'unread' => (int) $r['unread'],
            ];
        }
        return $out;
    }

    public static function hasAccount(int $userId): bool
    {
        return (bool) Database::run(
            "SELECT 1 FROM chat_accounts WHERE user_id = ? AND status = 'active' AND zulip_user_id IS NOT NULL",
            [$userId]
        )->fetchColumn();
    }

    /** chat_unread / chat-open.php id for a user's direct messages. */
    public const DM_ID = 0;

    /**
     * Sidebar entry for direct messages; null without an active chat account.
     *
     * @return array{id:int, name:string, link:string, unread:int}|null
     */
    public static function directMessagesForUser(int $userId): ?array
    {
        if (!self::isEnabled()) {
            return null;
        }
        if (!self::hasAccount($userId)) {
            return null;
        }
        $unread = (int) Database::run(
            'SELECT unread FROM chat_unread WHERE user_id = ? AND channel_id = ?',
            [$userId, self::DM_ID]
        )->fetchColumn();
        return [
            'id'     => self::DM_ID,
            'name'   => 'Direct messages',
            'link'   => self::url() . '/#narrow/is/dm',
            'unread' => $unread,
        ];
    }

    // ------------------------------------------------------------- audience

    /** @return int[] active LMS admins */
    private static function adminIds(): array
    {
        return array_map('intval', Database::run(
            "SELECT DISTINCT u.id FROM user_acl_groups ug
               JOIN acl_groups g ON g.id = ug.group_id AND g.name = 'admin'
               JOIN users u ON u.id = ug.user_id AND u.is_active = 1"
        )->fetchAll(\PDO::FETCH_COLUMN));
    }

    /** @return int[] */
    private static function ids(string $sql, array $params): array
    {
        return array_map('intval', Database::run($sql, $params)->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * Who belongs in one live channel.
     *
     * @return array{members:int[], moderators:int[]}
     */
    private static function audience(array $ch, array $adminIds): array
    {
        if ($ch['kind'] === 'group') {
            $gid = (int) $ch['group_id'];
            $mods = self::ids(
                'SELECT i.user_id FROM student_group_instructors i JOIN users u ON u.id = i.user_id AND u.is_active = 1
                  WHERE i.group_id = ?',
                [$gid]
            );
            $members = self::ids(
                'SELECT m.user_id FROM student_group_members m JOIN users u ON u.id = m.user_id AND u.is_active = 1
                  WHERE m.group_id = ?',
                [$gid]
            );
        } else {
            $cid = (int) $ch['course_id'];
            $mods = array_values(array_unique(array_merge($adminIds, self::ids(
                'SELECT ci.user_id FROM course_instructors ci JOIN users u ON u.id = ci.user_id AND u.is_active = 1
                  WHERE ci.course_id = ?',
                [$cid]
            ))));
            // Students whose group for this course has a channel talk there instead.
            $members = self::ids(
                "SELECT e.user_id FROM enrollments e JOIN users u ON u.id = e.user_id AND u.is_active = 1
                  WHERE e.course_id = ? AND e.status = 'active'
                    AND NOT " . self::COVERED_BY_GROUP_CHANNEL,
                [$cid]
            );
        }
        return ['members' => array_values(array_diff($members, $mods)), 'moderators' => $mods];
    }

    /** Django's form of an LMS Argon2 hash, or null when Zulip cannot check it. */
    private static function zulipHash(?string $hash): ?string
    {
        $hash = (string) $hash;
        return (str_starts_with($hash, '$argon2id$') || str_starts_with($hash, '$argon2i$')) ? 'argon2' . $hash : null;
    }

    // --------------------------------------------------------------- bridge

    /**
     * Everything the bridge should make true in Zulip.
     *
     * @return array{enabled:bool, users?:array, channels?:array}
     */
    public static function bridgeState(): array
    {
        if (!self::isEnabled()) {
            return ['enabled' => false];
        }
        if (self::courseChannelsEnabled()) {
            self::ensureCourseChannels();
        }
        $adminIds = self::adminIds();
        $channelsOut = [];
        $wanted = [];      // user id => true
        $moderators = [];  // user id => true

        foreach (Database::run('SELECT * FROM chat_channels ORDER BY id')->fetchAll() as $ch) {
            $live = $ch['status'] === 'active'
                && ($ch['kind'] === 'group' ? $ch['group_id'] !== null : $ch['course_id'] !== null)
                && ($ch['kind'] === 'group' || self::courseChannelsEnabled());
            if (!$live) {
                // Nothing to archive if it never reached Zulip.
                if ($ch['zulip_stream_id'] !== null) {
                    $channelsOut[] = [
                        'id' => (int) $ch['id'], 'zulip_id' => (int) $ch['zulip_stream_id'],
                        'name' => (string) $ch['name'], 'archived' => true,
                    ];
                }
                continue;
            }
            $a = self::audience($ch, $adminIds);
            foreach ($a['members'] as $uid) {
                $wanted[$uid] = true;
            }
            foreach ($a['moderators'] as $uid) {
                $wanted[$uid] = true;
                $moderators[$uid] = true;
            }
            $channelsOut[] = [
                'id'          => (int) $ch['id'],
                'zulip_id'    => $ch['zulip_stream_id'] !== null ? (int) $ch['zulip_stream_id'] : null,
                'name'        => (string) $ch['name'],
                'description' => (string) ($ch['description'] ?? ''),
                'archived'    => false,
                'members'     => $a['members'],
                'moderators'  => $a['moderators'],
            ];
        }
        foreach ($adminIds as $uid) {
            $moderators[$uid] = true;
        }

        // Include every existing account so a removed LMS user is
        // deactivated in Zulip too.
        $accounts = [];
        foreach (Database::run('SELECT * FROM chat_accounts')->fetchAll() as $acc) {
            $accounts[(int) $acc['user_id']] = $acc;
        }
        $ids = array_keys($wanted + $accounts);
        $users = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            foreach (Database::run(
                "SELECT id, username, email, first_name, last_name, full_name, password_hash, auth_source, is_active
                   FROM users WHERE id IN ($in)",
                $chunk
            )->fetchAll() as $u) {
                $users[(int) $u['id']] = $u;
            }
        }

        $usersOut = [];
        foreach ($ids as $uid) {
            $u = $users[$uid] ?? null;
            $acc = $accounts[$uid] ?? null;
            $active = $u !== null && (int) $u['is_active'] === 1;
            if (!$active && ($acc === null || $acc['zulip_user_id'] === null)) {
                continue; // never reached Zulip, nothing to undo
            }
            $item = [
                'lms_id'   => $uid,
                'zulip_id' => $acc !== null && $acc['zulip_user_id'] !== null ? (int) $acc['zulip_user_id'] : null,
                'email'    => $u !== null ? strtolower((string) $u['email']) : (string) $acc['email'],
                'name'     => $u !== null ? self::displayName($u) : '',
                'active'   => $active,
                'role'     => isset($moderators[$uid]) ? 'moderator' : 'guest',
                'password' => null,
                'pw_fp'    => null,
            ];
            // SSO-only accounts hold a random LMS hash; skip it.
            $hash = $u !== null && $u['auth_source'] !== 'oidc' ? self::zulipHash($u['password_hash']) : null;
            if ($hash !== null) {
                $fp = hash('sha256', $hash);
                if ($acc === null || $acc['pw_fingerprint'] !== $fp) {
                    $item['password'] = $hash;
                    $item['pw_fp'] = $fp;
                }
            }
            $usersOut[] = $item;
        }
        return ['enabled' => true, 'users' => $usersOut, 'channels' => $channelsOut];
    }

    private static function displayName(array $u): string
    {
        $n = trim((string) ($u['full_name'] ?? ''));
        if ($n === '') {
            $n = trim(($u['first_name'] ?? '') . ' ' . ($u['last_name'] ?? ''));
        }
        return mb_substr($n !== '' ? $n : (string) $u['username'], 0, 100);
    }

    /** Store what the bridge did. Unknown or malformed entries are ignored. */
    public static function applyReport(array $report): void
    {
        foreach ((array) ($report['users'] ?? []) as $r) {
            if (!is_array($r) || !is_int($r['lms_id'] ?? null) || !is_string($r['email'] ?? null)) {
                continue;
            }
            $zid = is_int($r['zulip_id'] ?? null) ? $r['zulip_id'] : null;
            $fp = is_string($r['pw_fp'] ?? null) && preg_match('/^[a-f0-9]{64}$/', $r['pw_fp']) ? $r['pw_fp'] : null;
            $err = is_string($r['error'] ?? null) ? mb_substr($r['error'], 0, 500) : null;
            $status = $err !== null ? 'error' : (($r['active'] ?? true) === false ? 'deactivated' : 'active');
            Database::run(
                'INSERT INTO chat_accounts (user_id, zulip_user_id, email, pw_fingerprint, status, last_error, synced_at)
                 VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())
                 ON DUPLICATE KEY UPDATE zulip_user_id = COALESCE(VALUES(zulip_user_id), zulip_user_id),
                     email = VALUES(email), pw_fingerprint = COALESCE(VALUES(pw_fingerprint), pw_fingerprint),
                     status = VALUES(status), last_error = VALUES(last_error), synced_at = VALUES(synced_at)',
                [$r['lms_id'], $zid, mb_substr($r['email'], 0, 255), $fp, $status, $err]
            );
        }
        foreach ((array) ($report['channels'] ?? []) as $r) {
            if (!is_array($r) || !is_int($r['id'] ?? null)) {
                continue;
            }
            $zid = is_int($r['zulip_id'] ?? null) ? $r['zulip_id'] : null;
            $err = is_string($r['error'] ?? null) ? mb_substr($r['error'], 0, 500) : null;
            Database::run(
                'UPDATE chat_channels SET zulip_stream_id = COALESCE(?, zulip_stream_id), last_error = ?,
                        synced_at = UTC_TIMESTAMP() WHERE id = ?',
                [$zid, $err, $r['id']]
            );
        }
        // Unread counts arrive whole on every pass, so they replace the table.
        if (is_array($report['unread'] ?? null)) {
            $before = [];
            foreach (Database::run('SELECT user_id, channel_id, unread FROM chat_unread')->fetchAll() as $r) {
                $before[(int) $r['user_id'] . ':' . (int) $r['channel_id']] = (int) $r['unread'];
            }
            $after = [];
            $pdo = Database::pdo();
            $pdo->beginTransaction();
            try {
                Database::run('DELETE FROM chat_unread');
                foreach ($report['unread'] as $r) {
                    if (is_array($r) && is_int($r['lms_id'] ?? null) && is_int($r['id'] ?? null)
                        && is_int($r['count'] ?? null) && $r['count'] > 0) {
                        Database::run(
                            'INSERT IGNORE INTO chat_unread (user_id, channel_id, unread) VALUES (?, ?, ?)',
                            [$r['lms_id'], $r['id'], min($r['count'], 9999)]
                        );
                        $after[$r['lms_id'] . ':' . $r['id']] = min($r['count'], 9999);
                    }
                }
                $pdo->commit();
            } catch (\Throwable $e) {
                $pdo->rollBack();
                throw $e;
            }
            // Best effort: a push failure must not fail the report.
            try {
                self::pushRises($before, $after);
            } catch (\Throwable $e) {
                error_log('chat push: ' . $e->getMessage());
            }
        }
        Settings::set('chat_bridge_last_seen', (string) time());
    }

    /**
     * Notify users whose unread count rose since the last pass.
     *
     * @param array<string, int> $before "userId:channelId" => count, last pass
     * @param array<string, int> $after  the same, this pass
     */
    private static function pushRises(array $before, array $after): void
    {
        $rises = [];
        foreach ($after as $key => $n) {
            if ($n > ($before[$key] ?? 0)) {
                [$uid, $cid] = array_map('intval', explode(':', $key));
                $rises[$uid][$cid] = $n;
            }
        }
        if ($rises === []) {
            return;
        }

        $uids = array_keys($rises);
        $in = implode(',', array_fill(0, count($uids), '?'));
        // Only users with chat alerts on and a subscribed device.
        $wanted = array_map('intval', Database::run(
            "SELECT u.id FROM users u
               LEFT JOIN push_prefs p ON p.user_id = u.id
              WHERE u.is_active = 1 AND u.id IN ($in)
                AND COALESCE(p.chat, " . (int) PushService::DEFAULT_CHAT . ") = 1
                AND EXISTS (SELECT 1 FROM push_subscriptions s WHERE s.user_id = u.id)",
            $uids
        )->fetchAll(\PDO::FETCH_COLUMN));
        if ($wanted === []) {
            return;
        }

        $names = [];
        foreach (Database::run('SELECT id, name FROM chat_channels')->fetchAll() as $c) {
            $names[(int) $c['id']] = (string) $c['name'];
        }

        foreach ($wanted as $uid) {
            foreach ($rises[$uid] as $cid => $n) {
                if ($cid === self::DM_ID) {
                    $title = 'New direct message';
                } elseif (isset($names[$cid])) {
                    $title = 'New message in #' . $names[$cid];
                } else {
                    continue;
                }
                PushService::enqueue($uid, 'chat', $title, $n . ' unread', '/chat-open.php?c=' . $cid);
            }
            PushService::notify($uid);
        }
    }

    // -------------------------------------------------------------- sign-in

    /** Lifetime of a one-click sign-in token: long enough to post one form. */
    private const SIGN_IN_TTL = 60;

    /**
     * Short-lived HS256 token for Zulip's /accounts/login/jwt/, or null when
     * the user has no active account or no key is set. The key can mint a
     * login for any chat user; keep it secret.
     */
    public static function signInToken(int $userId): ?string
    {
        $key = (string) Settings::get('chat_jwt_key', '');
        if ($key === '' || !self::isEnabled()) {
            return null;
        }
        $email = Database::run(
            "SELECT email FROM chat_accounts WHERE user_id = ? AND status = 'active' AND zulip_user_id IS NOT NULL",
            [$userId]
        )->fetchColumn();
        if (!is_string($email) || $email === '') {
            return null;
        }
        $b64 = static fn (string $s): string => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        $now = time();
        $head = $b64((string) json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
        $body = $b64((string) json_encode(['email' => $email, 'iat' => $now, 'exp' => $now + self::SIGN_IN_TTL]));
        return $head . '.' . $body . '.' . $b64(hash_hmac('sha256', $head . '.' . $body, $key, true));
    }

    // ---------------------------------------------------------------- token

    /** Constant-time check of the bridge's X-Chat-Bridge-Token. */
    public static function verifyBridgeToken(string $token): bool
    {
        $stored = (string) Settings::get('chat_bridge_token_hash', '');
        return $stored !== '' && $token !== '' && hash_equals($stored, hash('sha256', $token));
    }

    /** Issue a new bridge token. Only its hash is kept; show it once. */
    public static function newBridgeToken(int $actorId): string
    {
        $token = bin2hex(random_bytes(32));
        Settings::set('chat_bridge_token_hash', hash('sha256', $token));
        AuditLog::record('chat_bridge_token_rotate', $actorId, 'setting');
        return $token;
    }

    // --------------------------------------------------------------- status

    /** Seconds since the bridge last reported, or null if it never has. */
    public static function bridgeAge(): ?int
    {
        $t = (int) Settings::get('chat_bridge_last_seen', '0');
        return $t > 0 ? max(0, time() - $t) : null;
    }

    public static function bridgeHealthy(): bool
    {
        $age = self::bridgeAge();
        return $age !== null && $age <= self::BRIDGE_STALE_SECONDS;
    }

    /** @return array<int, array> channels with their group or course name */
    public static function listChannels(): array
    {
        return Database::run(
            'SELECT ch.*, g.name AS group_name, c.title AS course_title
               FROM chat_channels ch
               LEFT JOIN student_groups g ON g.id = ch.group_id
               LEFT JOIN courses c ON c.id = ch.course_id
              ORDER BY ch.kind DESC, ch.name'
        )->fetchAll();
    }

    /** @return array<string, int> account count by status */
    public static function accountSummary(): array
    {
        $out = [];
        foreach (Database::run('SELECT status, COUNT(*) n FROM chat_accounts GROUP BY status')->fetchAll() as $r) {
            $out[(string) $r['status']] = (int) $r['n'];
        }
        return $out;
    }

    /** @return array<int, array> accounts the bridge could not sync */
    public static function accountErrors(): array
    {
        return Database::run(
            "SELECT a.user_id, a.email, a.last_error, a.synced_at, u.username
               FROM chat_accounts a LEFT JOIN users u ON u.id = a.user_id
              WHERE a.status = 'error' ORDER BY a.synced_at DESC LIMIT 50"
        )->fetchAll();
    }
}
