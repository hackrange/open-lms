<?php
/**
 * Settings behind the session clock and the time the reports credit.
 * Edited in Lockdown -> Time counted; see heartbeat.php and
 * assets/js/activity.js for where they are used.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

namespace Lms;

final class ActivitySettings
{
    /** How often a browser that is being used reports in. */
    public const BEAT_SECONDS = 60;

    /** How long a person may be silent and still be counted as present. */
    public const WINDOW_SECONDS = 300;

    /** The same, while the keyboard is inside a lab console we cannot see into. */
    public const CONSOLE_SECONDS = 900;

    public static function beatSeconds(): int
    {
        return self::read('activity_beat_seconds', self::BEAT_SECONDS, 15, 300);
    }

    public static function windowSeconds(): int
    {
        return self::read('activity_window_minutes', (int) (self::WINDOW_SECONDS / 60), 1, 60) * 60;
    }

    public static function consoleSeconds(): int
    {
        return self::read('activity_console_minutes', (int) (self::CONSOLE_SECONDS / 60), 1, 120) * 60;
    }

    /** Does a playing video or recording count on its own? */
    public static function countMedia(): bool
    {
        try {
            return Settings::get('activity_count_media', '1') === '1';
        } catch (\Throwable $e) {
            return true;
        }
    }

    /** The most one beat may add: three reporting intervals. */
    public static function gapCapSeconds(): int
    {
        return min(900, max(60, self::beatSeconds() * 3));
    }

    private static function read(string $key, int $fallback, int $min, int $max): int
    {
        try {
            $value = (int) Settings::get($key, (string) $fallback);
        } catch (\Throwable $e) {
            return $fallback;
        }
        if ($value <= 0) {
            $value = $fallback;
        }
        return max($min, min($max, $value));
    }
}
