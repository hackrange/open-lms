<?php
/**
 * Web push notifications: subscriptions, per-user opt-ins and the pending
 * queue. Delivery itself is Lms\WebPush.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

namespace Lms;

final class PushService
{
    /** Match the column widths. */
    private const MAX_TITLE = 200;
    private const MAX_BODY  = 400;

    /** Opt-ins for someone who has never saved a choice (no push_prefs row). */
    public const DEFAULT_DISCUSSIONS = true;
    public const DEFAULT_EMAIL       = true;
    public const DEFAULT_CHAT        = true;

    // --------------------------------------------------------------- sources

    /**
     * Which notification sources this person can actually be offered.
     *
     * @return array{email: bool, discussions: bool, chat: bool}
     */
    public static function sourcesFor(array $user): array
    {
        $domainOk = OidcService::siteDomainMatches((string) ($user['email'] ?? ''));

        return [
            'email'       => $domainOk && OidcService::mailEnabled(),
            'discussions' => $domainOk && TeamsService::isEnabled(),
            // The chat server is not Microsoft, so no domain gate.
            'chat'        => ChatService::isEnabled() && ChatService::hasAccount((int) ($user['id'] ?? 0)),
        ];
    }

    /** True when there is at least one source worth showing a toggle for. */
    public static function availableFor(array $user): bool
    {
        return in_array(true, self::sourcesFor($user), true);
    }

    // ----------------------------------------------------------- preferences

    /**
     * This person's opt-ins; the defaults apply until they save a choice.
     *
     * @return array{discussions: bool, email: bool, chat: bool}
     */
    public static function prefs(int $userId): array
    {
        $row = Database::run(
            'SELECT discussions, email, chat FROM push_prefs WHERE user_id = ?',
            [$userId]
        )->fetch();

        return [
            'discussions' => $row === false ? self::DEFAULT_DISCUSSIONS : (bool) $row['discussions'],
            'email'       => $row === false ? self::DEFAULT_EMAIL : (bool) $row['email'],
            'chat'        => $row === false ? self::DEFAULT_CHAT : (bool) $row['chat'],
        ];
    }

    public static function savePrefs(int $userId, bool $discussions, bool $email, bool $chat): void
    {
        Database::run(
            'INSERT INTO push_prefs (user_id, discussions, email, chat) VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE discussions = VALUES(discussions), email = VALUES(email), chat = VALUES(chat)',
            [$userId, $discussions ? 1 : 0, $email ? 1 : 0, $chat ? 1 : 0]
        );
    }

    // ---------------------------------------------------------- subscriptions

    /** Record a browser's subscription, keyed by its endpoint. */
    public static function subscribe(
        int $userId,
        string $endpoint,
        string $p256dh,
        string $auth,
        string $userAgent
    ): void {
        Database::run(
            'INSERT INTO push_subscriptions
                 (user_id, endpoint_hash, endpoint, p256dh, auth_secret, user_agent)
             VALUES (?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                 user_id     = VALUES(user_id),
                 p256dh      = VALUES(p256dh),
                 auth_secret = VALUES(auth_secret),
                 user_agent  = VALUES(user_agent),
                 failures    = 0',
            [
                $userId,
                hash('sha256', $endpoint),
                $endpoint,
                mb_substr($p256dh, 0, 255),
                mb_substr($auth, 0, 255),
                mb_substr($userAgent, 0, 255),
            ]
        );

        // Cap devices per account, newest kept: delivery walks them one at a
        // time with a timeout each.
        $keep = Database::run(
            'SELECT id FROM push_subscriptions WHERE user_id = ? ORDER BY id DESC LIMIT ' . self::MAX_DEVICES,
            [$userId]
        )->fetchAll(\PDO::FETCH_COLUMN);
        if (count($keep) === self::MAX_DEVICES) {
            Database::run(
                'DELETE FROM push_subscriptions WHERE user_id = ? AND id < ?',
                [$userId, (int) min(array_map('intval', $keep))]
            );
        }
    }

    /** The most devices one account may have registered for push. */
    private const MAX_DEVICES = 10;

    /** Scoped to the owner, so one person cannot drop another's device. */
    public static function unsubscribe(int $userId, string $endpoint): void
    {
        Database::run(
            'DELETE FROM push_subscriptions WHERE user_id = ? AND endpoint_hash = ?',
            [$userId, hash('sha256', $endpoint)]
        );
    }

    /**
     * The user a device belongs to, proven by its endpoint plus auth secret
     * instead of a session. Constant-time compare.
     */
    public static function userForSubscription(string $endpoint, string $auth): ?int
    {
        if ($endpoint === '' || strlen($endpoint) > 2048 || $auth === '' || strlen($auth) > 255) {
            return null;
        }
        $row = Database::run(
            'SELECT user_id, auth_secret FROM push_subscriptions WHERE endpoint_hash = ?',
            [hash('sha256', $endpoint)]
        )->fetch();
        if (!$row || (string) $row['auth_secret'] === '' || !hash_equals((string) $row['auth_secret'], $auth)) {
            return null;
        }
        return (int) $row['user_id'];
    }

    public static function hasSubscription(int $userId): bool
    {
        return (int) Database::run(
            'SELECT COUNT(*) FROM push_subscriptions WHERE user_id = ?',
            [$userId]
        )->fetchColumn() > 0;
    }

    // ----------------------------------------------------------------- queue

    public static function enqueue(
        int $userId,
        string $kind,
        string $title,
        string $body,
        string $url
    ): void {
        Database::run(
            'INSERT INTO push_queue (user_id, kind, title, body, url) VALUES (?, ?, ?, ?, ?)',
            [
                $userId,
                mb_substr($kind, 0, 32),
                mb_substr($title, 0, self::MAX_TITLE),
                mb_substr($body, 0, self::MAX_BODY),
                mb_substr($url, 0, 500),
            ]
        );
    }

    /**
     * What this person's service worker should show, oldest first.
     *
     * @return list<array<string, mixed>>
     */
    public static function pending(int $userId, int $limit = 10): array
    {
        return Database::run(
            'SELECT id, kind, title, body, url FROM push_queue
             WHERE user_id = ? AND delivered_at IS NULL
             ORDER BY id LIMIT ' . max(1, min(50, $limit)),
            [$userId]
        )->fetchAll();
    }

    /** Mark what was actually shown, scoped to the owner. */
    public static function markDelivered(int $userId, array $ids): void
    {
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if ($ids === []) {
            return;
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        Database::run(
            "UPDATE push_queue SET delivered_at = NOW()
             WHERE user_id = ? AND delivered_at IS NULL AND id IN ($in)",
            array_merge([$userId], $ids)
        );
    }

    /** Drop queue rows nobody came back for. */
    public static function pruneQueue(int $days = 7): void
    {
        Database::run(
            'DELETE FROM push_queue WHERE created_at < (NOW() - INTERVAL ? DAY)',
            [max(1, $days)]
        );
    }

    // -------------------------------------------------------------- delivery

    /**
     * Wake every device this person has; the service worker then fetches the
     * text from push-pending.php. A 404 or 410, or repeated failures, drops
     * the subscription.
     */
    public static function notify(int $userId): void
    {
        $subs = Database::run(
            'SELECT id, endpoint FROM push_subscriptions WHERE user_id = ?',
            [$userId]
        )->fetchAll();

        foreach ($subs as $sub) {
            $status = WebPush::send((string) $sub['endpoint']);

            if ($status >= 200 && $status < 300) {
                Database::run(
                    'UPDATE push_subscriptions SET last_sent_at = NOW(), failures = 0 WHERE id = ?',
                    [(int) $sub['id']]
                );
                continue;
            }

            if ($status === 404 || $status === 410) {
                Database::run('DELETE FROM push_subscriptions WHERE id = ?', [(int) $sub['id']]);
                continue;
            }

            Database::run(
                'UPDATE push_subscriptions SET failures = failures + 1 WHERE id = ?',
                [(int) $sub['id']]
            );
            Database::run(
                'DELETE FROM push_subscriptions WHERE id = ? AND failures >= 10',
                [(int) $sub['id']]
            );
        }
    }
}
