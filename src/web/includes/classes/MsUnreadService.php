<?php
/**
 * Unread counts from Microsoft 365 for the sidebar bubbles: the Office 365
 * Inbox and each course's Teams discussion.
 *
 * Graph is read by cron/ms-unread.php, never during a page load; the numbers
 * are cached in ms_unread.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

namespace Lms;

final class MsUnreadService
{
    /** Users examined per pass. */
    private const MAX_USERS = 40;

    /** Leave a user alone if they were read this recently. */
    private const RECHECK_SECONDS = 100;

    /**
     * This user's cached counts.
     *
     * @return array{mail: int, teams: array<int, int>}
     */
    public static function forUser(int $userId): array
    {
        $out = ['mail' => 0, 'teams' => []];
        foreach (Database::run('SELECT source, course_id, unread FROM ms_unread WHERE user_id = ?', [$userId])->fetchAll() as $r) {
            if ($r['source'] === 'mail') {
                $out['mail'] = (int) $r['unread'];
            } else {
                $out['teams'][(int) $r['course_id']] = (int) $r['unread'];
            }
        }
        return $out;
    }

    public static function store(int $userId, string $source, int $courseId, int $unread): void
    {
        Database::run(
            'INSERT INTO ms_unread (user_id, source, course_id, unread, checked_at)
             VALUES (?, ?, ?, ?, UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE unread = VALUES(unread), checked_at = VALUES(checked_at)',
            [$userId, $source, $courseId, max(0, $unread)]
        );
    }

    /**
     * One pass, users checked longest ago first. Best effort: a failure only
     * costs that count this pass.
     *
     * @return array{users:int, failed:int}
     */
    public static function refreshPass(): array
    {
        $mailOn  = OidcService::mailEnabled();
        $teamsOn = TeamsService::isEnabled();
        $out = ['users' => 0, 'failed' => 0];
        if (!$mailOn && !$teamsOn) {
            return $out;
        }
        $users = Database::run(
            'SELECT u.* FROM users u
               LEFT JOIN (SELECT user_id, MIN(checked_at) AS at FROM ms_unread GROUP BY user_id) s ON s.user_id = u.id
              WHERE u.is_active = 1
                AND EXISTS (SELECT 1 FROM user_graph_tokens g WHERE g.user_id = u.id)
                AND (s.at IS NULL OR s.at < UTC_TIMESTAMP() - INTERVAL ? SECOND)
              ORDER BY s.at IS NOT NULL, s.at
              LIMIT ' . self::MAX_USERS,
            [self::RECHECK_SECONDS]
        )->fetchAll();
        $courses = $teamsOn
            ? Database::run('SELECT c.* FROM courses c JOIN course_teams ct ON ct.course_id = c.id')->fetchAll()
            : [];

        foreach ($users as $u) {
            $uid = (int) $u['id'];
            // Same gate as the sidebar: only users on this site's email domain.
            if (!OidcService::siteDomainMatches((string) $u['email'])) {
                continue;
            }
            $out['users']++;
            if ($mailOn) {
                try {
                    $r = GraphService::getAs($uid, 'me/mailFolders/inbox?$select=unreadItemCount');
                    self::store($uid, 'mail', 0, (int) ($r['unreadItemCount'] ?? 0));
                } catch (\Throwable $e) {
                    $out['failed']++;
                }
            }
            foreach ($courses as $c) {
                if (!CourseService::canViewContent($uid, $c)) {
                    continue;
                }
                try {
                    $threads = TeamsService::threads($uid, (int) $c['id']);
                    self::store($uid, 'teams', (int) $c['id'], TeamsService::unreadCount($uid, (int) $c['id'], $threads));
                } catch (\Throwable $e) {
                    $out['failed']++;
                }
            }
        }
        return $out;
    }
}
