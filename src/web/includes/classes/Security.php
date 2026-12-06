<?php
/**
 * Request security: CSRF tokens, response headers, CSP nonce, client IP.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

namespace Lms;

final class Security
{
    private static ?string $cspNonce = null;

    /** @var array<int, string> Script hosts a page added with allowScriptHost(). */
    private static array $extraScriptHosts = [];

    // ------------------------------------------------------------------ csrf
    /**
     * The session's CSRF token. Issuing counts as use: the lifetime is an idle
     * window, and a lapsed token is replaced here.
     */
    public static function csrfToken(): string
    {
        $name = (string) Config::get('security.csrf_token_name', 'csrf_token');
        if (empty($_SESSION[$name]) || empty($_SESSION[$name . '_time']) || self::csrfLapsed()) {
            self::rotateCsrfToken();
            return $_SESSION[$name];
        }
        $_SESSION[$name . '_time'] = time();
        return $_SESSION[$name];
    }

    /** True when the token went the whole idle window unused. */
    private static function csrfLapsed(): bool
    {
        $name     = (string) Config::get('security.csrf_token_name', 'csrf_token');
        $lifetime = (int) Config::get('security.csrf_token_lifetime', 7200);

        return time() - (int) ($_SESSION[$name . '_time'] ?? 0) > $lifetime;
    }

    public static function rotateCsrfToken(): void
    {
        $name = (string) Config::get('security.csrf_token_name', 'csrf_token');
        $_SESSION[$name]           = bin2hex(random_bytes(32));
        $_SESSION[$name . '_time'] = time();
    }

    /**
     * Put the live token on a response so a long-open page can pick it up.
     * Call only after validating the submitted token, never before.
     */
    public static function sendCsrfHeader(): void
    {
        if (!headers_sent()) {
            header('X-CSRF-Token: ' . self::csrfToken());
        }
    }

    /**
     * Validate a submitted token. Rotates it on success unless consume=false;
     * either way the idle window restarts.
     */
    public static function validateCsrf(?string $token, bool $consume = true): bool
    {
        $name = (string) Config::get('security.csrf_token_name', 'csrf_token');

        if (empty($_SESSION[$name]) || empty($_SESSION[$name . '_time']) || $token === null) {
            return false;
        }
        if (self::csrfLapsed()) {
            return false;
        }
        if (!hash_equals($_SESSION[$name], $token)) {
            return false;
        }
        if ($consume) {
            self::rotateCsrfToken();
        } else {
            $_SESSION[$name . '_time'] = time();
        }
        return true;
    }

    /** Reject a POST with no valid CSRF token. */
    public static function requireCsrf(bool $consume = true): void
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            return;
        }
        $name  = (string) Config::get('security.csrf_token_name', 'csrf_token');
        $token = $_POST[$name] ?? null;
        if (!self::validateCsrf(is_string($token) ? $token : null, $consume)) {
            http_response_code(403);
            exit('Invalid or missing security token.');
        }
    }

    /** The word a person must type to carry out an irreversible action. */
    public const CONFIRM_PHRASE = 'CONFIRM';

    /** Server-side check of the typed confirmation; holds even if the modal never ran. */
    public static function confirmedByPhrase(): bool
    {
        $typed = $_POST['confirm_phrase'] ?? '';
        return is_string($typed) && trim($typed) === self::CONFIRM_PHRASE;
    }

    // ------------------------------------------------------------------ csp
    public static function cspNonce(): string
    {
        if (self::$cspNonce === null) {
            self::$cspNonce = base64_encode(random_bytes(16));
        }
        return self::$cspNonce;
    }

    // -------------------------------------------------------------- headers
    /**
     * Let this page alone load scripts from one more host. Re-sends the policy,
     * so it must run before any output.
     */
    public static function allowScriptHost(string $host): void
    {
        if (!preg_match('#^https://[a-z0-9.-]+$#', $host) || in_array($host, self::$extraScriptHosts, true)) {
            return;
        }
        self::$extraScriptHosts[] = $host;
        if (!headers_sent()) {
            header('Content-Security-Policy: ' . self::buildCsp());
        }
    }

    private static function buildCsp(): string
    {
        $nonce = self::cspNonce();

        // Cloudflare's host only when Turnstile is on. A settings failure must
        // not stop the headers going out.
        $cfScript = '';
        $cfFrame  = '';
        try {
            if (Turnstile::enabled()) {
                $cfScript = ' ' . Turnstile::HOST;
                // Keep 'self' or same-origin iframes (the mail body) stop loading.
                $cfFrame  = "frame-src 'self' " . Turnstile::HOST . '; ';
            }
        } catch (\Throwable $e) {
            // leave Turnstile out of the CSP
        }

        $extra = self::$extraScriptHosts === [] ? '' : ' ' . implode(' ', self::$extraScriptHosts);

        $csp = "default-src 'self'; "
             . "script-src 'self' 'nonce-{$nonce}'{$cfScript}{$extra}; "
             . "style-src 'self' 'unsafe-inline'; "
             . "img-src 'self' data:; "
             . "font-src 'self'; "
             . $cfFrame
             . "object-src 'none'; "
             . "base-uri 'self'; "
             . "frame-ancestors 'none'; "
             . "form-action 'self'";
        return $csp;
    }

    public static function sendSecurityHeaders(): void
    {
        header_remove('X-Powered-By');

        header('Content-Security-Policy: ' . self::buildCsp());

        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header('Referrer-Policy: strict-origin-when-cross-origin');
        header('Permissions-Policy: geolocation=(), microphone=(), camera=()');

        if (self::isHttps()) {
            $hsts = (string) Config::get('security.hsts', 'max-age=31536000; includeSubDomains');
            header("Strict-Transport-Security: {$hsts}");
        }
    }

    // -------------------------------------------------------------- exports
    /**
     * Neutralize spreadsheet formulas in a CSV row. Every export goes through here.
     *
     * @param array<int|string, mixed> $row
     * @return array<int, string>
     */
    public static function csvRow(array $row): array
    {
        $out = [];
        foreach ($row as $cell) {
            $cell = (string) ($cell ?? '');
            if ($cell !== '' && strpbrk($cell[0], "=+-@\t\r") !== false) {
                $cell = "'" . $cell;
            }
            $out[] = $cell;
        }
        return $out;
    }

    // ---------------------------------------------------------------- errors
    /**
     * What to tell the browser about a failure: our own messages pass through,
     * driver and PHP errors are logged and replaced by a reference.
     */
    public static function publicError(\Throwable $e, string $generic = 'Something went wrong.'): string
    {
        if ($e instanceof \RuntimeException && !($e instanceof \PDOException)
            || $e instanceof \InvalidArgumentException) {
            return $e->getMessage();
        }
        $ref = bin2hex(random_bytes(4));
        error_log('[' . $ref . '] ' . get_class($e) . ': ' . $e->getMessage()
            . ' at ' . $e->getFile() . ':' . $e->getLine());
        return $generic . ' (reference ' . $ref . ')';
    }

    // -------------------------------------------------------------- helpers
    /**
     * Refuse a request made for an embedded resource (image, script, frame),
     * so a link that acts on GET cannot be fired from an image tag.
     */
    public static function refuseEmbeddedRequest(): void
    {
        $dest = strtolower((string) ($_SERVER['HTTP_SEC_FETCH_DEST'] ?? ''));
        if ($dest === '' || $dest === 'document' || $dest === 'empty') {
            return;
        }
        http_response_code(403);
        exit('This address cannot be loaded as an embedded resource.');
    }

    /**
     * True when the request was started by another site or a sibling host.
     * Falls back to Origin/Referer when Sec-Fetch-Site is absent.
     */
    public static function isCrossSiteRequest(): bool
    {
        $site = strtolower((string) ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? ''));
        if ($site !== '') {
            return $site === 'cross-site' || $site === 'same-site';
        }
        $from = (string) ($_SERVER['HTTP_ORIGIN'] ?? ($_SERVER['HTTP_REFERER'] ?? ''));
        if ($from === '' || $from === 'null') {
            return $from === 'null';
        }
        $fromHost = strtolower((string) parse_url($from, PHP_URL_HOST));
        $ownHost  = strtolower((string) preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? '')));
        return $fromHost === '' || $fromHost !== $ownHost;
    }

    /**
     * The separate origin lab screens are served from, or '' when they share
     * the LMS address. Set by the web server from LAB_URL.
     */
    public static function labOrigin(): string
    {
        $o = (string) ($_SERVER['LMS_LAB_ORIGIN'] ?? ($_SERVER['REDIRECT_LMS_LAB_ORIGIN'] ?? ''));
        return preg_match('#^https?://[A-Za-z0-9]([A-Za-z0-9.-]{0,251}[A-Za-z0-9])?(:[0-9]{1,5})?$#', $o) === 1 ? $o : '';
    }

    /** True when this request arrived on the lab-screen address. */
    public static function onLabHost(): bool
    {
        $o = self::labOrigin();
        if ($o === '') {
            return false;
        }
        $labHost = strtolower((string) parse_url($o, PHP_URL_HOST));
        $host    = strtolower((string) preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? '')));
        return $labHost !== '' && $host === $labHost;
    }

    /** True only when the request provably came from one of our own pages. */
    public static function isSameOriginRequest(): bool
    {
        $site = strtolower((string) ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? ''));
        if ($site !== '') {
            return $site === 'same-origin';
        }
        $from = (string) ($_SERVER['HTTP_ORIGIN'] ?? ($_SERVER['HTTP_REFERER'] ?? ''));
        return $from !== '' && !self::isCrossSiteRequest();
    }

    public static function isHttps(): bool
    {
        if (($_SERVER['HTTPS'] ?? '') === 'on') {
            return true;
        }
        return strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    }

    /**
     * Trusted client IP. mod_remoteip sets REMOTE_ADDR; never read client
     * headers here.
     */
    public static function clientIp(): string
    {
        return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    }

    /**
     * The network a session is bound to: the /24 for IPv4, the /64 for IPv6.
     * An unparseable value is returned unchanged.
     */
    public static function ipBindKey(string $ip): string
    {
        if ($ip === '') {
            return '';
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $parts = explode('.', $ip);
            return $parts[0] . '.' . $parts[1] . '.' . $parts[2] . '.0/24';
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $packed = @inet_pton($ip);
            return $packed === false ? $ip : bin2hex(substr($packed, 0, 8)) . '/64';
        }
        return $ip;
    }

    /**
     * A user-supplied redirect target as a safe same-site path, or the fallback.
     * Every "return"/"RelayState" target must pass through here.
     */
    public static function localPath(mixed $path, string $fallback = '/index.php'): string
    {
        if (!is_string($path)) {
            return $fallback;
        }
        if ($path === '' || $path[0] !== '/') {
            return $fallback;
        }
        if ((isset($path[1]) && $path[1] === '/')      // protocol-relative //host
            || str_contains($path, '\\')                // backslash normalization /\host
            || preg_match('/[\x00-\x1f\x7f]/', $path)) { // control characters
            return $fallback;
        }
        return $path;
    }
}
