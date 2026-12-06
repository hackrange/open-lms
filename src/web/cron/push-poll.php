<?php
/**
 * Poll Microsoft Graph for new mail and discussion messages and push a
 * notification to the devices of whoever asked for them. Run by cron.
 *
 * Each person and source has a watermark in push_poll_state; the first pass
 * for a source only records it and announces nothing. Best effort: a failure
 * costs one source one pass.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

ob_start();
require __DIR__ . '/../includes/init.php';
ob_end_clean();

use Lms\CourseService;
use Lms\Database;
use Lms\GraphService;
use Lms\NotificationService;
use Lms\PushService;
use Lms\TeamsService;

// The source gates compare an email domain with the visited host; cron has
// none, so use the canonical host. No configured URL means nothing to do.
$canonicalHost = parse_url(NotificationService::baseUrl(), PHP_URL_HOST);
if (!is_string($canonicalHost) || $canonicalHost === '') {
    error_log('push-poll: no app URL is configured, so email domains cannot be checked. Set it in General Settings.');
    exit(0);
}
$_SERVER['HTTP_HOST'] = $canonicalHost;

/** Users handled per pass. */
const MAX_USERS = 25;

/** Channels examined per person per pass. */
const MAX_CHANNELS = 5;

/** Leave a source alone if it was read this recently. */
const RECHECK_SECONDS = 110;

/** Messages read per source per pass. */
const PAGE_SIZE = 10;

// -------------------------------------------------------------- state helpers

/** @return array{last_item_id: string, last_item_at: ?string, checked_at: ?string}|null */
function pollState(int $userId, string $source): ?array
{
    $row = Database::run(
        'SELECT last_item_id, last_item_at, checked_at FROM push_poll_state
         WHERE user_id = ? AND source = ?',
        [$userId, $source]
    )->fetch();

    return $row === false ? null : $row;
}

function dueForCheck(?array $state): bool
{
    if ($state === null || ($state['checked_at'] ?? null) === null) {
        return true;
    }

    // checked_at is UTC; do not strtotime() it.
    return (time() - (int) Database::epoch((string) $state['checked_at'])) >= RECHECK_SECONDS;
}

function saveState(int $userId, string $source, ?string $lastId, ?string $lastAt): void
{
    Database::run(
        'INSERT INTO push_poll_state (user_id, source, last_item_id, last_item_at, checked_at)
         VALUES (?, ?, ?, ?, NOW())
         ON DUPLICATE KEY UPDATE
             last_item_id = VALUES(last_item_id),
             last_item_at = VALUES(last_item_at),
             checked_at   = NOW()',
        [$userId, $source, (string) ($lastId ?? ''), $lastAt]
    );
}

/** Graph ISO 8601 UTC timestamp to a UTC datetime column value. */
function toDb(?string $iso): ?string
{
    if ($iso === null || $iso === '') {
        return null;
    }
    $t = strtotime($iso);

    return $t === false ? null : gmdate('Y-m-d H:i:s', $t);
}

/** A one-line preview from a Graph HTML body. */
function preview(string $html): string
{
    $text = trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    $text = (string) preg_replace('/\s+/u', ' ', $text);

    return mb_substr($text, 0, 140);
}

// ------------------------------------------------------------------ the mail

function pollMail(array $user): bool
{
    $uid   = (int) $user['id'];
    $state = pollState($uid, 'mail');
    if (!dueForCheck($state)) {
        return false;
    }

    try {
        $resp = GraphService::getAs(
            $uid,
            'me/mailFolders/inbox/messages?$top=' . PAGE_SIZE
            . '&$select=id,subject,receivedDateTime,isRead,from'
            . '&$orderby=receivedDateTime%20desc'
        );
    } catch (\Throwable $e) {
        error_log('push-poll mail (user ' . $uid . '): ' . $e->getMessage());
        saveState($uid, 'mail', $state['last_item_id'] ?? null, $state['last_item_at'] ?? null);
        return false;
    }

    // Oldest first, so the queue reads in the order things happened.
    $messages = array_reverse((array) ($resp['value'] ?? []));
    $watermark = $state['last_item_at'] ?? null;
    $newest    = $watermark;
    $newestId  = $state['last_item_id'] ?? '';
    $queued    = false;

    foreach ($messages as $m) {
        $at = toDb((string) ($m['receivedDateTime'] ?? ''));
        if ($at === null) {
            continue;
        }
        if ($newest === null || $at > $newest) {
            $newest   = $at;
            $newestId = (string) ($m['id'] ?? '');
        }
        // First pass for this person: set the mark, announce nothing.
        if ($watermark === null || $at <= $watermark) {
            continue;
        }
        if (!empty($m['isRead'])) {
            continue;   // already read elsewhere, so not news
        }

        $from = (string) ($m['from']['emailAddress']['name'] ?? $m['from']['emailAddress']['address'] ?? 'Someone');
        PushService::enqueue(
            $uid,
            'mail',
            $from,
            (string) ($m['subject'] ?? '(no subject)'),
            '/mail.php'
        );
        $queued = true;
    }

    saveState($uid, 'mail', $newestId, $newest);

    return $queued;
}

// ----------------------------------------------------------- the discussions

function pollDiscussions(array $user): bool
{
    $uid    = (int) $user['id'];
    $queued = false;

    $courses = Database::run(
        'SELECT c.* FROM courses c JOIN course_teams ct ON ct.course_id = c.id ORDER BY c.id'
    )->fetchAll();

    $seen = 0;
    foreach ($courses as $course) {
        if ($seen >= MAX_CHANNELS) {
            break;
        }
        if (!CourseService::canViewContent($uid, $course)) {
            continue;
        }
        $seen++;

        $courseId = (int) $course['id'];
        $source   = 'teams:' . $courseId;
        $state    = pollState($uid, $source);
        if (!dueForCheck($state)) {
            continue;
        }

        try {
            $messages = TeamsService::listMessages($uid, $courseId, PAGE_SIZE);
        } catch (\Throwable $e) {
            error_log('push-poll teams (user ' . $uid . ', course ' . $courseId . '): ' . $e->getMessage());
            saveState($uid, $source, $state['last_item_id'] ?? null, $state['last_item_at'] ?? null);
            continue;
        }

        $messages  = array_reverse((array) $messages);
        $watermark = $state['last_item_at'] ?? null;
        $newest    = $watermark;
        $newestId  = $state['last_item_id'] ?? '';

        foreach ($messages as $m) {
            $at = toDb((string) ($m['createdDateTime'] ?? ''));
            if ($at === null || !empty($m['deletedDateTime'])) {
                continue;
            }
            if (($m['messageType'] ?? 'message') !== 'message') {
                continue;   // joins, renames and other channel housekeeping
            }
            if ($newest === null || $at > $newest) {
                $newest   = $at;
                $newestId = (string) ($m['id'] ?? '');
            }
            if ($watermark === null || $at <= $watermark) {
                continue;
            }

            $author = (string) ($m['from']['user']['displayName'] ?? 'Someone');
            // Nobody needs telling about their own message.
            if (strcasecmp($author, (string) ($user['full_name'] ?? '')) === 0) {
                continue;
            }

            PushService::enqueue(
                $uid,
                'discussion',
                $author . ' in ' . (string) $course['title'],
                preview((string) ($m['body']['content'] ?? '')),
                '/courses/discussion.php?c=' . TeamsService::tokenFor($courseId)
            );
            $queued = true;
        }

        saveState($uid, $source, $newestId, $newest);
    }

    return $queued;
}

// ------------------------------------------------------------------ the pass

$candidates = Database::run(
    // The preference columns are aliased so push_prefs.email (a flag) cannot
    // overwrite users.email. Longest-unchecked users go first, so everyone
    // gets a turn past MAX_USERS. No push_prefs row means the defaults apply.
    // Chat is pushed by the chat bridge, not here.
    'SELECT u.*,
            COALESCE(p.discussions, ' . (int) PushService::DEFAULT_DISCUSSIONS . ') AS pref_discussions,
            COALESCE(p.email, ' . (int) PushService::DEFAULT_EMAIL . ') AS pref_email
     FROM users u
     LEFT JOIN push_prefs p ON p.user_id = u.id
     LEFT JOIN (SELECT user_id, MIN(checked_at) AS at FROM push_poll_state GROUP BY user_id) ps ON ps.user_id = u.id
     WHERE u.is_active = 1
       AND (COALESCE(p.discussions, ' . (int) PushService::DEFAULT_DISCUSSIONS . ') = 1
            OR COALESCE(p.email, ' . (int) PushService::DEFAULT_EMAIL . ') = 1)
       AND EXISTS (SELECT 1 FROM push_subscriptions s WHERE s.user_id = u.id)
       AND EXISTS (SELECT 1 FROM user_graph_tokens g WHERE g.user_id = u.id)
     ORDER BY ps.at IS NOT NULL, ps.at, u.id
     LIMIT ' . MAX_USERS
)->fetchAll();

foreach ($candidates as $user) {
    // Narrow what they asked for to what this account can be offered.
    $allowed = PushService::sourcesFor($user);
    $queued  = false;

    try {
        if (!empty($user['pref_email']) && $allowed['email']) {
            $queued = pollMail($user) || $queued;
        }
        if (!empty($user['pref_discussions']) && $allowed['discussions']) {
            $queued = pollDiscussions($user) || $queued;
        }
        if ($queued) {
            PushService::notify((int) $user['id']);
        }
    } catch (\Throwable $e) {
        error_log('push-poll (user ' . (int) $user['id'] . '): ' . $e->getMessage());
    }
}

// Drop stale queued notifications.
PushService::pruneQueue();
// Expired "keep me signed in" rows.
\Lms\RememberDevice::prune();
