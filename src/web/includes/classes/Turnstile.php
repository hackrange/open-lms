<?php
/**
 * Cloudflare Turnstile (CAPTCHA) on the signup and password-reset forms.
 * Off until an admin enables it and sets both keys in Lockdown.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

namespace Lms;

final class Turnstile
{
    public const HOST = 'https://challenges.cloudflare.com';

    /** Switched on and both keys present. */
    public static function enabled(): bool
    {
        return Settings::get('turnstile_enabled', '0') === '1'
            && self::siteKey() !== ''
            && trim((string) Settings::get('turnstile_secret_key', '')) !== '';
    }

    public static function siteKey(): string
    {
        return trim((string) Settings::get('turnstile_site_key', ''));
    }

    /** The widget element to place inside a form (empty when disabled). */
    public static function widget(): string
    {
        if (!self::enabled()) {
            return '';
        }
        return '<div class="cf-turnstile" data-sitekey="' . e(self::siteKey()) . '" style="margin:14px 0;"></div>';
    }

    /** The api.js loader (empty when disabled). The CSP allows the host, so no nonce. */
    public static function scriptTag(): string
    {
        if (!self::enabled()) {
            return '';
        }
        return '<script src="' . self::HOST . '/turnstile/v0/api.js" async defer></script>';
    }

    /**
     * Verify a submitted token with Cloudflare. True when disabled; fails
     * closed on a network error.
     */
    public static function verify(string $token, string $ip): bool
    {
        if (!self::enabled()) {
            return true;
        }
        $token = trim($token);
        if ($token === '') {
            return false;
        }
        $secret = trim((string) Settings::get('turnstile_secret_key', ''));

        $ch = curl_init(self::HOST . '/turnstile/v0/siteverify');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 5,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => http_build_query([
                'secret'   => $secret,
                'response' => $token,
                'remoteip' => $ip,
            ]),
        ]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($body === false || $code !== 200) {
            return false; // fail closed
        }
        $json = json_decode((string) $body, true);
        return is_array($json) && !empty($json['success']);
    }
}
