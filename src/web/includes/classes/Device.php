<?php
/**
 * Shape of the device making the current request.
 *
 * Author: Tim Rice
 *
 * Used to keep live labs off phones; tablets are allowed. Detection is by
 * user agent and fails open: anything not clearly a phone is a computer.
 * Checked where a lab session is allocated (the lessons/*-launch.php and
 * *-start.php pages).
 */

declare(strict_types=1);

namespace Lms;

final class Device
{
    /** Tested first: some Android tablets otherwise look like phones. */
    private const TABLET_PATTERN = '/(iPad|Tablet|Silk|PlayBook|Nexus (?:7|9|10)|SM-T[0-9]|KFAPWI)/i';

    private const PHONE_PATTERN = '/(iPhone|iPod|Windows Phone|IEMobile|BlackBerry|BB10|Opera Mini|Mobile Safari|Android[^)]*Mobile)/i';

    public static function isPhone(): bool
    {
        $ua = trim((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
        if ($ua === '') {
            return false;
        }
        if (preg_match(self::TABLET_PATTERN, $ua) === 1) {
            return false;
        }

        return preg_match(self::PHONE_PATTERN, $ua) === 1;
    }
}
