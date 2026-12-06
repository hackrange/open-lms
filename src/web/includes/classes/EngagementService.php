<?php
/**
 * Engagement reporting: how long users are signed in and where from, read
 * from login_sessions.
 *
 * Author: Tim Rice
 *
 * Time counted is active time, accumulated by heartbeat.php.
 */

declare(strict_types=1);

namespace Lms;

final class EngagementService
{
    private const DURATION = 'active_seconds';

    /**
     * SQL fragment limiting to users enrolled in the scoped courses.
     * Null = unrestricted (admins); [] matches nothing.
     *
     * @param int[]|null $courseScope
     */
    private static function scope(?array $courseScope, string $userCol): string
    {
        if ($courseScope === null) {
            return '';
        }
        $ids = array_map('intval', $courseScope);
        $in  = $ids === [] ? '0' : implode(',', $ids);
        return " AND {$userCol} IN (SELECT user_id FROM enrollments WHERE course_id IN ({$in}))";
    }

    /**
     * SQL fragment limiting to these user ids, ANDed with the course scope.
     * Null = no filter.
     *
     * @param int[]|null $userIds
     */
    private static function userFilter(?array $userIds, string $userCol): string
    {
        if ($userIds === null) {
            return '';
        }
        $ids = array_map('intval', $userIds);
        $in  = $ids === [] ? '0' : implode(',', $ids);
        return " AND {$userCol} IN ({$in})";
    }

    /**
     * Totals across all users within the last $days days.
     *
     * @param int[]|null $courseScope null = all users; else limit to enrolled users.
     * @return array{sessions:int, users:int, minutes:int, locations:int}
     */
    public static function overview(int $days = 30, ?array $courseScope = null, ?array $userIds = null): array
    {
        $row = Database::run(
            'SELECT COUNT(*) AS sessions,
                    COUNT(DISTINCT user_id) AS users,
                    COALESCE(SUM(' . self::DURATION . '),0) AS seconds,
                    COUNT(DISTINCT ip_address) AS locations
             FROM login_sessions
             WHERE started_at >= DATE_SUB(NOW(), INTERVAL ? DAY)'
                . self::scope($courseScope, 'user_id')
                . self::userFilter($userIds, 'user_id'),
            [$days]
        )->fetch() ?: [];

        return [
            'sessions'  => (int) ($row['sessions'] ?? 0),
            'users'     => (int) ($row['users'] ?? 0),
            'minutes'   => (int) round(((int) ($row['seconds'] ?? 0)) / 60),
            'locations' => (int) ($row['locations'] ?? 0),
        ];
    }

    /**
     * Sign-ins per day for the last $days days, oldest first. Fills gaps with 0.
     *
     * @param int[]|null $courseScope null = all users; else limit to enrolled users.
     * @return array<int, array{day:string, logins:int, minutes:int}>
     */
    public static function dailyActivity(int $days = 14, ?array $courseScope = null, ?array $userIds = null): array
    {
        $rows = Database::run(
            'SELECT DATE(started_at) AS day, COUNT(*) AS logins,
                    COALESCE(SUM(' . self::DURATION . '),0) AS seconds
             FROM login_sessions
             WHERE started_at >= DATE_SUB(CURDATE(), INTERVAL ? DAY)'
                . self::scope($courseScope, 'user_id')
                . self::userFilter($userIds, 'user_id') . '
             GROUP BY DATE(started_at)',
            [$days - 1]
        )->fetchAll();

        $byDay = [];
        foreach ($rows as $r) {
            $byDay[(string) $r['day']] = [
                'logins'  => (int) $r['logins'],
                'minutes' => (int) round(((int) $r['seconds']) / 60),
            ];
        }

        $series = [];
        $start  = new \DateTimeImmutable('today');
        for ($i = $days - 1; $i >= 0; $i--) {
            $d   = $start->sub(new \DateInterval('P' . $i . 'D'))->format('Y-m-d');
            $hit = $byDay[$d] ?? ['logins' => 0, 'minutes' => 0];
            $series[] = ['day' => $d, 'logins' => $hit['logins'], 'minutes' => $hit['minutes']];
        }
        return $series;
    }

    /**
     * Per-user engagement within the last $days days, most active first.
     *
     * @param int[]|null $courseScope null = all users; else limit to enrolled users.
     * @return array<int, array>
     */
    public static function perUser(int $days = 30, int $limit = 100, ?array $courseScope = null, ?array $userIds = null): array
    {
        return Database::run(
            'SELECT l.user_id, u.username, u.full_name,
                    COUNT(*) AS sessions,
                    COALESCE(SUM(' . self::DURATION . '),0) AS seconds,
                    COUNT(DISTINCT l.ip_address) AS locations,
                    MAX(l.last_seen_at) AS last_seen
             FROM login_sessions l
             JOIN users u ON u.id = l.user_id
             WHERE l.started_at >= DATE_SUB(NOW(), INTERVAL ? DAY)'
                . self::scope($courseScope, 'l.user_id')
                . self::userFilter($userIds, 'l.user_id') . '
             GROUP BY l.user_id, u.username, u.full_name
             ORDER BY seconds DESC
             LIMIT ?',
            [$days, $limit]
        )->fetchAll();
    }

    /**
     * Distinct sign-in locations (by IP) within the last $days days.
     *
     * @param int[]|null $courseScope null = all users; else limit to enrolled users.
     * @return array<int, array{ip_address:string, sessions:int, users:int, last_seen:string}>
     */
    public static function locations(int $days = 30, int $limit = 20, ?array $courseScope = null, ?array $userIds = null): array
    {
        return Database::run(
            'SELECT ip_address,
                    COUNT(*) AS sessions,
                    COUNT(DISTINCT user_id) AS users,
                    MAX(last_seen_at) AS last_seen
             FROM login_sessions
             WHERE started_at >= DATE_SUB(NOW(), INTERVAL ? DAY) AND ip_address IS NOT NULL'
             . self::scope($courseScope, 'user_id')
             . self::userFilter($userIds, 'user_id') . '
             GROUP BY ip_address
             ORDER BY sessions DESC
             LIMIT ?',
            [$days, $limit]
        )->fetchAll();
    }

    /** Compact duration such as "45s", "12m" or "2h 5m". */
    public static function humanDuration(int $seconds): string
    {
        if ($seconds < 60) {
            return $seconds . 's';
        }
        $minutes = intdiv($seconds, 60);
        if ($minutes < 60) {
            return $minutes . 'm';
        }
        $hours = intdiv($minutes, 60);
        $mins  = $minutes % 60;
        return $mins > 0 ? $hours . 'h ' . $mins . 'm' : $hours . 'h';
    }
}
