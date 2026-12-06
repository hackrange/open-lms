<?php
/**
 * Time-based one-time passwords (RFC 6238).
 *
 * Wraps the otphp library. The caller must rate-limit verification.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

namespace Lms;

use OTPHP\TOTP as OtpHp;

final class Totp
{
    private static function build(string $secret): OtpHp
    {
        $totp = OtpHp::createFromSecret($secret);
        $totp->setDigits((int) Config::get('auth.totp.digits', 6));
        $totp->setPeriod((int) Config::get('auth.totp.period', 30));
        $totp->setLabel((string) Config::get('app.name', 'LMS Platform'));
        $totp->setIssuer((string) Config::get('auth.totp.issuer', 'LMS Platform'));
        return $totp;
    }

    public static function generateSecret(): string
    {
        return OtpHp::generate()->getSecret();
    }

    public static function provisioningUri(string $secret, string $accountName): string
    {
        $totp = self::build($secret);
        $totp->setLabel($accountName);
        return $totp->getProvisioningUri();
    }

    /** Verify a code, allowing one step of clock drift. */
    public static function verify(string $secret, string $code): bool
    {
        return self::matchedCounter($secret, $code) !== null;
    }

    /**
     * The time-step counter a code matches, or null. The caller stores it to
     * reject a replay of the same code.
     */
    public static function matchedCounter(string $secret, string $code, int $window = 1): ?int
    {
        $code = preg_replace('/\D/', '', $code) ?? '';
        if ($code === '') {
            return null;
        }
        $totp   = self::build($secret);
        $period = max(1, (int) Config::get('auth.totp.period', 30));
        $now    = time();
        $cur    = intdiv($now, $period);
        for ($c = $cur - $window; $c <= $cur + $window; $c++) {
            if (hash_equals((string) $totp->at($c * $period), $code)) {
                return $c;
            }
        }
        return null;
    }
}
