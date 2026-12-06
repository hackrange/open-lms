<?php
/**
 * Microsoft Teams integration: one designated Team holds one channel per course,
 * and learners read and post in that channel as themselves (delegated Graph).
 *
 * Channels are created with the app-only token; messages are read and posted
 * with the learner's delegated token.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

namespace Lms;

final class TeamsService
{
    /** Delegated scopes added to OIDC sign-in so we can read/post as the user. */
    public const DELEGATED_SCOPES = 'offline_access ChannelMessage.Read.All ChannelMessage.Send Channel.ReadBasic.All Team.ReadBasic.All';

    /**
     * Scope for editing or deleting your own message. Off by default: asking
     * for an unconsented scope at sign-in blocks every sign-in.
     */
    private const EDIT_SCOPE = 'ChannelMessage.ReadWrite';

    /** Whether an administrator has confirmed the write permission is consented. */
    public static function canEditMessages(): bool
    {
        return Settings::get('teams_allow_message_edit', '0') === '1';
    }

    /** Delegated scopes to request at sign-in; a refresh cannot add more. */
    public static function delegatedScopes(): string
    {
        return self::canEditMessages()
            ? self::DELEGATED_SCOPES . ' ' . self::EDIT_SCOPE
            : self::DELEGATED_SCOPES;
    }

    public static function config(): array
    {
        $row = Database::run('SELECT * FROM teams_config WHERE id = 1')->fetch();
        return $row ?: [];
    }

    public static function isEnabled(): bool
    {
        $c = self::config();
        return !empty($c['is_enabled']) && !empty($c['team_id']) && GraphService::isConfigured();
    }

    public static function teamId(): string
    {
        return (string) (self::config()['team_id'] ?? '');
    }

    /** The course's channel mapping row, or null. */
    public static function channelFor(int $courseId): ?array
    {
        $row = Database::run('SELECT * FROM course_teams WHERE course_id = ?', [$courseId])->fetch();
        return $row ?: null;
    }

    public static function channelByToken(string $token): ?array
    {
        if (!preg_match('/^[0-9a-f]{32}$/', $token)) {
            return null;
        }
        $row = Database::run('SELECT * FROM course_teams WHERE token = ?', [$token])->fetch();
        return $row ?: null;
    }

    /** The course's discussion token, created on first use; '' without a channel. */
    public static function tokenFor(int $courseId): string
    {
        $ch = self::channelFor($courseId);
        if ($ch === null) {
            return '';
        }
        $token = (string) ($ch['token'] ?? '');
        if (!preg_match('/^[0-9a-f]{32}$/', $token)) {
            $token = bin2hex(random_bytes(16));
            Database::run('UPDATE course_teams SET token = ? WHERE course_id = ?', [$token, $courseId]);
        }
        return $token;
    }

    /** The course's channel mapping row, creating the channel if needed. */
    public static function ensureChannel(array $course): array
    {
        $courseId = (int) $course['id'];
        $existing = self::channelFor($courseId);
        if ($existing !== null) {
            return $existing;
        }
        $team = self::teamId();
        $resp = GraphService::post("teams/{$team}/channels", [
            'displayName' => self::channelName($course),
            'description' => 'Discussion for ' . (string) $course['title'],
        ]);
        $channelId = (string) ($resp['id'] ?? '');
        if ($channelId === '') {
            throw new \RuntimeException('Teams did not return a channel id.');
        }
        Database::run(
            'INSERT INTO course_teams (course_id, channel_id, web_url, token) VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE channel_id = VALUES(channel_id), web_url = VALUES(web_url),
                 token = COALESCE(token, VALUES(token))',
            [$courseId, $channelId, (string) ($resp['webUrl'] ?? ''), bin2hex(random_bytes(16))]
        );
        AuditLog::record('teams_channel_create', null, 'course', $courseId, $channelId);
        return self::channelFor($courseId) ?? [];
    }

    /** Graph caps a message page at 20 threads once replies are expanded. */
    private const MAX_THREADS = 20;

    /**
     * Recent channel threads with their replies, read as the user, newest
     * first. Falls back to thread starters if the tenant rejects the expand.
     *
     * @return array<int, array>
     */
    public static function listMessages(int $userId, int $courseId, int $top = 20): array
    {
        $ch = self::channelFor($courseId);
        if ($ch === null) {
            return [];
        }
        $team = self::teamId();
        $path = "teams/{$team}/channels/{$ch['channel_id']}/messages?\$top=" . max(1, min(self::MAX_THREADS, $top));
        try {
            $resp = GraphService::getAs($userId, $path . '&$expand=replies');
        } catch (\RuntimeException $e) {
            if (!str_contains($e->getMessage(), 'Graph 400')) {
                throw $e;
            }
            error_log('Teams reply expand rejected, falling back to thread starters: ' . $e->getMessage());
            $resp = GraphService::getAs($userId, $path);
        }
        return $resp['value'] ?? [];
    }

    /**
     * Threads oldest first, each with its replies, bodies sanitized. Empty
     * (system or deleted) messages are dropped.
     *
     * @return array<int, array{id:string, author:string, authorId:string, created:string,
     *                          subject:string, body:string, replies:array<int, array>}>
     */
    public static function threads(int $userId, int $courseId, int $top = 20): array
    {
        $mine  = self::graphIdOf($userId);
        $token = self::tokenFor($courseId);
        $out   = [];
        foreach (self::listMessages($userId, $courseId, $top) as $m) {
            $thread = self::shape($m, $mine, $token);
            if ($thread === null) {
                continue;
            }
            $replies = [];
            foreach ((array) ($m['replies'] ?? []) as $r) {
                $shaped = self::shape($r, $mine, $token);
                if ($shaped !== null) {
                    $shaped['parentId'] = $thread['id'];
                    $replies[] = $shaped;
                }
            }
            usort($replies, static fn (array $a, array $b): int => strcmp($a['created'], $b['created']));
            $thread['replies'] = $replies;
            $out[] = $thread;
        }
        // Graph returns newest first; the panel reads downwards.
        return array_reverse($out);
    }

    /**
     * One Graph message shaped for the panel, or null when its body is empty.
     *
     * @param array<string, mixed> $m
     * @param string $viewerGraphId the reader's Entra object id, to mark their own
     * @param string $token the discussion token, for rewriting inline images
     * @return array<string, mixed>|null
     */
    private static function shape(array $m, string $viewerGraphId = '', string $token = ''): ?array
    {
        $raw  = self::inlineEmoji((string) ($m['body']['content'] ?? ''));
        $body = HtmlSanitizer::clean(self::proxyImages($raw, $token));
        if (!self::hasContent($body)) {
            return null;
        }
        $authorId = (string) ($m['from']['user']['id'] ?? '');
        return [
            'id'       => (string) ($m['id'] ?? ''),
            'author'   => (string) ($m['from']['user']['displayName'] ?? 'Someone'),
            'authorId' => $authorId,
            'created'  => (string) ($m['createdDateTime'] ?? ''),
            'subject'  => trim((string) ($m['subject'] ?? '')),
            'body'     => $body,
            // UI hint only; every write re-checks ownership against Graph.
            'mine'     => $viewerGraphId !== '' && $authorId === $viewerGraphId,
            'edited'   => trim((string) ($m['lastEditedDateTime'] ?? '')) !== '',
            'parentId' => '',
        ];
    }

    // ----------------------------------------------------- inline images
    /**
     * Graph hostedContents URL of an inline image, in a thread starter or a
     * reply. These need a bearer token, so they are served through our proxy.
     */
    private const HOSTED_IMAGE_RE = '#https://graph\.microsoft\.com/(?:v1\.0|beta)'
        . '/teams/[^/"\'\s]+/channels/[^/"\'\s]+/messages/([0-9]{5,32})'
        . '(?:/replies/([0-9]{5,32}))?/hostedContents/([A-Za-z0-9%_=-]{8,2048})/(?:\$|%24)value#i';

    /** What a hosted content id may contain once decoded. */
    private const HOSTED_ID_RE = '#^[A-Za-z0-9_=-]{8,2048}$#';

    /** Point inline images at our proxy. Without a discussion token the body is left alone. */
    private static function proxyImages(string $html, string $token): string
    {
        if ($token === '' || stripos($html, 'hostedcontents') === false) {
            return $html;
        }
        return (string) preg_replace_callback(
            self::HOSTED_IMAGE_RE,
            static function (array $m) use ($token): string {
                // .../messages/A/replies/B: B is the message, A its thread.
                $reply = ($m[2] ?? '') !== '';
                $query = [
                    'c' => $token,
                    'm' => $reply ? $m[2] : $m[1],
                    'p' => $reply ? $m[1] : '',
                    'h' => rawurldecode($m[3]),
                ];
                // &amp; because this lands in an attribute value.
                return '/courses/teams-image.php?' . str_replace('&', '&amp;', http_build_query($query));
            },
            $html
        );
    }

    /** Put the Graph image addresses back before a body is sent to Teams. */
    private static function restoreImages(string $html, int $courseId): string
    {
        if (stripos($html, 'teams-image.php') === false) {
            return $html;
        }
        $ch = self::channelFor($courseId);
        if ($ch === null) {
            return $html;
        }
        $base = 'https://graph.microsoft.com/v1.0/teams/' . self::teamId()
              . '/channels/' . (string) $ch['channel_id'] . '/messages/';
        return (string) preg_replace_callback(
            '#(?:https?://[^\s"\'<>]+)?/courses/teams-image\.php\?([^\s"\'<>]+)#i',
            static function (array $m) use ($base): string {
                parse_str(str_replace('&amp;', '&', $m[1]), $q);
                $msg    = (string) ($q['m'] ?? '');
                $parent = (string) ($q['p'] ?? '');
                $hosted = (string) ($q['h'] ?? '');
                if (preg_match('/^[0-9]{5,32}$/', $msg) !== 1
                    || ($parent !== '' && preg_match('/^[0-9]{5,32}$/', $parent) !== 1)
                    || preg_match(self::HOSTED_ID_RE, $hosted) !== 1) {
                    return $m[0];
                }
                $path = $parent !== '' ? $parent . '/replies/' . $msg : $msg;
                return $base . $path . '/hostedContents/' . rawurlencode($hosted) . '/$value';
            },
            $html
        );
    }

    /**
     * One inline image from this course's channel, read with the learner's token.
     *
     * @return array{type:string, body:string}|null
     */
    public static function hostedImage(int $userId, int $courseId, string $messageId, string $parentId, string $hostedId): ?array
    {
        if (preg_match(self::HOSTED_ID_RE, $hostedId) !== 1) {
            return null;
        }
        // messagePath() validates the ids and pins the request to this channel.
        $path = self::messagePath($courseId, $messageId, $parentId)
              . '/hostedContents/' . rawurlencode($hostedId) . '/$value';
        return GraphService::getBytesAs($userId, $path);
    }

    /** Replace Teams <emoji> elements with the character in their alt text. */
    private static function inlineEmoji(string $html): string
    {
        if (stripos($html, '<emoji') === false) {
            return $html;
        }
        return (string) preg_replace(
            '#<emoji\b[^>]*\balt="([^"<>]*)"[^>]*>(?:\s*</emoji>)?#i',
            '$1',
            $html
        );
    }

    /** Text or an image counts as content. */
    private static function hasContent(string $html): bool
    {
        return trim(strip_tags($html)) !== '' || stripos($html, '<img') !== false;
    }

    /** Post a message to the course channel as the user; $html is sanitized here. */
    public static function postMessage(int $userId, int $courseId, string $html, string $subject = ''): void
    {
        $ch = self::channelFor($courseId);
        if ($ch === null) {
            throw new \RuntimeException('This course has no Teams channel yet.');
        }
        $clean = HtmlSanitizer::clean(self::restoreImages($html, $courseId));
        if (!self::hasContent($clean)) {
            return;
        }
        $body = ['body' => ['contentType' => 'html', 'content' => $clean]];
        $subject = trim($subject);
        if ($subject !== '') {
            $body['subject'] = mb_substr($subject, 0, 255);
        }
        $team = self::teamId();
        GraphService::postAs($userId, "teams/{$team}/channels/{$ch['channel_id']}/messages", $body);
        AuditLog::record('teams_message', $userId, 'course', $courseId);
    }

    /** Reply to an existing thread as the user. */
    public static function postReply(int $userId, int $courseId, string $messageId, string $html): void
    {
        $ch = self::channelFor($courseId);
        if ($ch === null) {
            throw new \RuntimeException('This course has no Teams channel yet.');
        }
        // Channel message ids are digit strings.
        if (!preg_match('/^[0-9]{5,32}$/', $messageId)) {
            throw new \RuntimeException('That message could not be found.');
        }
        $clean = HtmlSanitizer::clean(self::restoreImages($html, $courseId));
        if (!self::hasContent($clean)) {
            return;
        }
        $team = self::teamId();
        GraphService::postAs(
            $userId,
            "teams/{$team}/channels/{$ch['channel_id']}/messages/{$messageId}/replies",
            ['body' => ['contentType' => 'html', 'content' => $clean]]
        );
        AuditLog::record('teams_reply', $userId, 'course', $courseId, $messageId);
    }

    // ------------------------------------------------------- editing your own
    /** Graph path of a message in this course's channel; a reply when $parentId is set. */
    private static function messagePath(int $courseId, string $messageId, string $parentId = ''): string
    {
        $ch = self::channelFor($courseId);
        if ($ch === null) {
            throw new \RuntimeException('This course has no Teams channel yet.');
        }
        // Only digit-string ids ever reach a URL.
        foreach ([$messageId, $parentId] as $id) {
            if ($id !== '' && preg_match('/^[0-9]{5,32}$/', $id) !== 1) {
                throw new \RuntimeException('That message could not be found.');
            }
        }
        if ($messageId === '') {
            throw new \RuntimeException('That message could not be found.');
        }
        $base = 'teams/' . self::teamId() . '/channels/' . $ch['channel_id'] . '/messages/';
        return $parentId !== ''
            ? $base . $parentId . '/replies/' . $messageId
            : $base . $messageId;
    }

    /**
     * The path of a message this user wrote, or an exception. Ownership is
     * checked against Graph's author, never taken from the request.
     */
    private static function ownedMessagePath(int $userId, int $courseId, string $messageId, string $parentId = ''): string
    {
        $path = self::messagePath($courseId, $messageId, $parentId);
        $mine = self::graphIdOf($userId);
        $msg  = GraphService::getAs($userId, $path);
        $author = (string) ($msg['from']['user']['id'] ?? '');
        if ($mine === '' || $author === '' || $author !== $mine) {
            throw new \RuntimeException('Graph 403: not the author of this message.');
        }
        return $path;
    }

    /** Rewrite the body of a message the learner wrote. */
    public static function editMessage(int $userId, int $courseId, string $messageId, string $parentId, string $html): void
    {
        $clean = HtmlSanitizer::clean(self::restoreImages($html, $courseId));
        if (!self::hasContent($clean)) {
            throw new \RuntimeException('A message cannot be left empty. Delete it instead.');
        }
        $path = self::ownedMessagePath($userId, $courseId, $messageId, $parentId);
        GraphService::patchAs($userId, $path, ['body' => ['contentType' => 'html', 'content' => $clean]]);
        AuditLog::record('teams_message_edit', $userId, 'course', $courseId, $messageId);
    }

    /** Soft-delete a message the learner wrote, as the Teams client does. */
    public static function deleteMessage(int $userId, int $courseId, string $messageId, string $parentId): void
    {
        $path = self::ownedMessagePath($userId, $courseId, $messageId, $parentId);
        GraphService::postAsEmpty($userId, $path . '/softDelete');
        AuditLog::record('teams_message_delete', $userId, 'course', $courseId, $messageId);
    }

    // --------------------------------------------------------------- unread state
    /**
     * Messages and replies by others since the learner last opened the discussion.
     *
     * @param array<int, array> $threads from threads()
     */
    public static function unreadCount(int $userId, int $courseId, array $threads): int
    {
        $since = Database::epoch(self::lastRead($userId, $courseId));
        if ($since === null) {
            // Never opened: count the last week only.
            $since = time() - 604800;
        }
        $mine  = self::graphIdOf($userId);
        $count = 0;
        foreach ($threads as $t) {
            foreach (array_merge([$t], $t['replies'] ?? []) as $m) {
                $at = strtotime((string) $m['created']);   // Graph sends ISO-8601 with a zone
                if ($at !== false && $at > $since && ($mine === '' || (string) $m['authorId'] !== $mine)) {
                    $count++;
                }
            }
        }
        return $count;
    }

    /** When the learner last opened this discussion (UTC), or '' if never. */
    public static function lastRead(int $userId, int $courseId): string
    {
        $at = Database::run(
            'SELECT last_read_at FROM course_discussion_reads WHERE user_id = ? AND course_id = ?',
            [$userId, $courseId]
        )->fetchColumn();
        return $at === false ? '' : (string) $at;
    }

    public static function markRead(int $userId, int $courseId): void
    {
        Database::run(
            'INSERT INTO course_discussion_reads (user_id, course_id, last_read_at)
             VALUES (?, ?, UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE last_read_at = UTC_TIMESTAMP()',
            [$userId, $courseId]
        );
        // Clear the sidebar bubble now, not on the next ms-unread pass.
        Database::run(
            "UPDATE ms_unread SET unread = 0 WHERE user_id = ? AND source = 'teams' AND course_id = ?",
            [$userId, $courseId]
        );
    }

    /** The learner's Entra object id (Graph's from.user.id), or '' if never signed in via Entra. */
    private static function graphIdOf(int $userId): string
    {
        $sub = Database::run('SELECT sso_subject FROM users WHERE id = ?', [$userId])->fetchColumn();
        return $sub === false ? '' : (string) $sub;
    }

    /**
     * Turn a Graph failure into a message a learner can act on; the raw error
     * goes to the log. A 403 almost always means not a member of the team.
     *
     * @param bool $posting True for a failed post, false for a failed read.
     */
    public static function friendlyError(\Throwable $e, bool $posting = false): string
    {
        $raw = $e->getMessage();
        error_log('Teams ' . ($posting ? 'post' : 'read') . ' failed: ' . $raw);

        $act = $posting ? 'post here' : 'read this discussion';

        // Our own ownership check; must not read as the membership 403 below.
        if (str_contains($raw, 'not the author of this message')) {
            return 'You can only change or delete your own messages.';
        }
        // Never reached Microsoft (timeout, DNS, TLS).
        if (str_contains($raw, 'Graph request failed')) {
            return 'Microsoft Teams could not be reached just now. Please try again in a moment.';
        }
        if (!preg_match('/Graph (\d{3})/', $raw, $m)) {
            return 'The discussion is unavailable right now. Please try again in a moment.';
        }

        return match ((int) $m[1]) {
            // Not a team member, or added only minutes ago.
            403 => 'You have not been added to this course\'s Teams yet, so you cannot ' . $act
                 . ' at the moment. Ask your instructor to add you. If you were just added, give it a'
                 . ' few minutes and reload this page.',
            // Delegated token gone or never consented.
            401 => 'Your Microsoft sign-in has expired. Sign out and sign in with Office 365 again to '
                 . $act . '.',
            404 => 'This course\'s discussion channel could not be found in Teams. It may have been '
                 . 'renamed or removed; your instructor can create it again.',
            429 => 'Teams is busy right now. Please wait a moment and try again.',
            500, 502, 503, 504 => 'Microsoft Teams is having trouble right now. Please try again shortly.',
            default => 'The discussion is unavailable right now. Please try again in a moment.',
        };
    }

    /** Deep link to open the course channel in the Teams client. */
    public static function deepLink(int $courseId): string
    {
        $ch = self::channelFor($courseId);
        return $ch !== null ? (string) ($ch['web_url'] ?? '') : '';
    }

    /** Prefix + course title, minus the characters Teams disallows, max 50. */
    private static function channelName(array $course): string
    {
        $prefix = (string) (self::config()['channel_prefix'] ?? '');
        $name = trim($prefix . (string) $course['title']);
        $name = preg_replace('/[#%&*{}\/\\\\:<>?+|"\x00-\x1F]/', '', $name) ?? $name;
        $name = trim($name, " .");
        if ($name === '') {
            $name = 'Course ' . (int) $course['id'];
        }
        return mb_substr($name, 0, 50);
    }
}
