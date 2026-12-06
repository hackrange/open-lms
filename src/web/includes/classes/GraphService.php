<?php
/**
 * Microsoft Graph client (application / app-only).
 *
 * Author: Tim Rice
 *
 * Uses the Entra app configured for OIDC sign-in (oidc_config). The app needs
 * the relevant Graph APPLICATION permissions with admin consent.
 */

declare(strict_types=1);

namespace Lms;

final class GraphService
{
    private const BASE = 'https://graph.microsoft.com/v1.0';

    /** Per-request memo of the app token. */
    private static ?string $token = null;

    private static function creds(): array
    {
        return OidcService::config();
    }

    public static function isConfigured(): bool
    {
        $c = self::creds();
        return !empty($c['tenant_id']) && !empty($c['client_id']) && !empty($c['client_secret_enc']);
    }

    /** App-only access token, cached encrypted until shortly before expiry; null on failure. */
    public static function appToken(): ?string
    {
        if (self::$token !== null) {
            return self::$token;
        }
        if (!self::isConfigured()) {
            return null;
        }

        $exp = (int) Settings::get('graph_token_exp', '0');
        if ($exp > time() + 120) {
            $cached = Encryption::decrypt((string) Settings::get('graph_token_enc', ''));
            if (is_string($cached) && $cached !== '') {
                return self::$token = $cached;
            }
        }

        $c = self::creds();
        $secret = (string) (Encryption::decrypt((string) ($c['client_secret_enc'] ?? '')) ?? '');
        $body = http_build_query([
            'client_id'     => (string) $c['client_id'],
            'client_secret' => $secret,
            'grant_type'    => 'client_credentials',
            'scope'         => 'https://graph.microsoft.com/.default',
        ]);
        try {
            $resp = self::http(
                'https://login.microsoftonline.com/' . rawurlencode((string) $c['tenant_id']) . '/oauth2/v2.0/token',
                $body
            );
        } catch (\Throwable $e) {
            AuditLog::record('graph_error', null, null, null, 'token: ' . $e->getMessage());
            return null;
        }
        $json = json_decode($resp, true);
        $token = is_array($json) ? (string) ($json['access_token'] ?? '') : '';
        if ($token === '') {
            return null;
        }
        $ttl = (int) ($json['expires_in'] ?? 3600);
        Settings::set('graph_token_enc', Encryption::encrypt($token));
        Settings::set('graph_token_exp', (string) (time() + $ttl));
        return self::$token = $token;
    }

    /**
     * A user's profile photo, or null. Needs User.ReadBasic.All or User.Read.All.
     *
     * @return array{type:string, body:string}|null
     */
    public static function getPhotoBytes(string $userId): ?array
    {
        $token = self::appToken();
        if ($token === null || $userId === '') {
            return null;
        }
        $ch = curl_init(self::BASE . '/users/' . rawurlencode($userId) . '/photo/$value');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 10,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $token],
        ]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $type = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        curl_close($ch);
        if ($body === false || $code !== 200
            || !in_array(strtolower(trim(explode(';', $type)[0])), ['image/png', 'image/jpeg', 'image/gif', 'image/webp'], true)) {
            return null;
        }
        return ['type' => $type, 'body' => (string) $body];
    }

    public static function forgetAppToken(): void
    {
        self::$token = null;
        Settings::set('graph_token_enc', '');
        Settings::set('graph_token_exp', '0');
    }

    // ------------------------------------------------- delegated (per-user) token
    /**
     * Store the delegated Graph tokens captured for a user at OIDC sign-in.
     *
     * @param array<string, mixed> $tokens the token endpoint response
     */
    public static function storeUserToken(int $userId, array $tokens): void
    {
        $access  = (string) ($tokens['access_token'] ?? '');
        $refresh = (string) ($tokens['refresh_token'] ?? '');
        if ($access === '') {
            return;
        }
        $ttl = (int) ($tokens['expires_in'] ?? 3600);
        Database::run(
            'INSERT INTO user_graph_tokens (user_id, access_token_enc, refresh_token_enc, expires_at, scopes)
             VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL ? SECOND), ?)
             ON DUPLICATE KEY UPDATE access_token_enc = VALUES(access_token_enc),
                 refresh_token_enc = IF(VALUES(refresh_token_enc) = "", refresh_token_enc, VALUES(refresh_token_enc)),
                 expires_at = VALUES(expires_at), scopes = VALUES(scopes)',
            [$userId, Encryption::encrypt($access), $refresh === '' ? '' : Encryption::encrypt($refresh),
             $ttl, (string) ($tokens['scope'] ?? '')]
        );
    }

    /**
     * True while somebody is viewing the LMS as another user. "View as" must
     * never lend out the learner's Microsoft token.
     */
    private static function lentSession(): bool
    {
        return PHP_SAPI !== 'cli' && Impersonation::isActive();
    }

    public static function hasUserToken(int $userId): bool
    {
        if (self::lentSession()) {
            return false;
        }
        return (bool) Database::run('SELECT 1 FROM user_graph_tokens WHERE user_id = ?', [$userId])->fetchColumn();
    }

    /** Delegated access token for the user, refreshed if expired; null when unavailable. */
    public static function userToken(int $userId): ?string
    {
        if (self::lentSession()) {
            return null;
        }
        $row = Database::run('SELECT * FROM user_graph_tokens WHERE user_id = ?', [$userId])->fetch();
        if (!$row) {
            return null;
        }
        if ((Database::epoch((string) $row['expires_at']) ?? 0) > time() + 120) {
            $tok = Encryption::decrypt((string) $row['access_token_enc']);
            if (is_string($tok) && $tok !== '') {
                return $tok;
            }
        }
        return self::refreshUserToken($userId, $row);
    }

    /** @param array<string,mixed> $row */
    private static function refreshUserToken(int $userId, array $row): ?string
    {
        $refresh = (string) (Encryption::decrypt((string) ($row['refresh_token_enc'] ?? '')) ?? '');
        if ($refresh === '') {
            return null;
        }
        $c = self::creds();
        $secret = (string) (Encryption::decrypt((string) ($c['client_secret_enc'] ?? '')) ?? '');
        $body = http_build_query([
            'client_id'     => (string) $c['client_id'],
            'client_secret' => $secret,
            'grant_type'    => 'refresh_token',
            'refresh_token' => $refresh,
            'scope'         => (string) ($row['scopes'] ?: 'openid profile offline_access'),
        ]);
        try {
            $resp = self::http(
                'https://login.microsoftonline.com/' . rawurlencode((string) $c['tenant_id']) . '/oauth2/v2.0/token',
                $body
            );
        } catch (\Throwable $e) {
            AuditLog::record('graph_error', $userId, 'user', $userId, 'refresh: ' . $e->getMessage());
            return null;
        }
        $json = json_decode($resp, true);
        if (!is_array($json) || empty($json['access_token'])) {
            return null;
        }
        self::storeUserToken($userId, $json);
        return (string) $json['access_token'];
    }

    /**
     * GET a Graph resource as the user (delegated).
     *
     * @return array<string, mixed>
     */
    public static function getAs(int $userId, string $path): array
    {
        $tok = self::userToken($userId);
        if ($tok === null) {
            throw new \RuntimeException('This account is not connected to Microsoft. Sign in with Office 365 to use Teams.');
        }
        return self::callWithToken('GET', $path, null, $tok);
    }

    /**
     * POST JSON to a Graph resource as the user (delegated).
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public static function postAs(int $userId, string $path, array $body): array
    {
        $tok = self::userToken($userId);
        if ($tok === null) {
            throw new \RuntimeException('This account is not connected to Microsoft. Sign in with Office 365 to use Teams.');
        }
        return self::callWithToken('POST', $path, $body, $tok);
    }

    /**
     * Bodyless POST as the user, e.g. me/messages/{id}/send.
     *
     * @return array<string, mixed>
     */
    public static function postAsEmpty(int $userId, string $path): array
    {
        $tok = self::userToken($userId);
        if ($tok === null) {
            throw new \RuntimeException('This account is not connected to Microsoft.');
        }
        return self::callWithToken('POST', $path, null, $tok);
    }

    /** Under this size an attachment is sent inline; larger uses an upload session. */
    private const ATTACH_INLINE_MAX = 3145728;      // 3 MB
    /** Upload-session chunk size: must be a multiple of 320 KiB. */
    private const ATTACH_CHUNK = 3932160;           // 12 * 320 KiB

    /** Attach a file to a draft message: inline when small, upload session otherwise. */
    public static function addMailAttachment(int $userId, string $messageId, string $name, string $contentType, string $bytes): void
    {
        $size = strlen($bytes);
        $msgPath = 'me/messages/' . rawurlencode($messageId);

        if ($size <= self::ATTACH_INLINE_MAX) {
            self::postAs($userId, $msgPath . '/attachments', [
                '@odata.type'  => '#microsoft.graph.fileAttachment',
                'name'         => $name,
                'contentType'  => $contentType !== '' ? $contentType : 'application/octet-stream',
                'contentBytes' => base64_encode($bytes),
            ]);
            return;
        }

        $session = self::postAs($userId, $msgPath . '/attachments/createUploadSession', [
            'AttachmentItem' => [
                'attachmentType' => 'file',
                'name'           => $name,
                'size'           => $size,
                'contentType'    => $contentType !== '' ? $contentType : 'application/octet-stream',
            ],
        ]);
        $uploadUrl = (string) ($session['uploadUrl'] ?? '');
        if ($uploadUrl === '') {
            throw new \RuntimeException('Could not start the attachment upload.');
        }

        for ($start = 0; $start < $size; $start += self::ATTACH_CHUNK) {
            $chunk = substr($bytes, $start, self::ATTACH_CHUNK);
            $end   = $start + strlen($chunk) - 1;
            $ch = curl_init($uploadUrl);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 60,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_CUSTOMREQUEST  => 'PUT',
                CURLOPT_POSTFIELDS     => $chunk,
                CURLOPT_HTTPHEADER     => [
                    'Content-Length: ' . strlen($chunk),
                    'Content-Range: bytes ' . $start . '-' . $end . '/' . $size,
                ],
            ]);
            $resp = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err  = curl_error($ch);
            curl_close($ch);
            if ($resp === false || $code >= 400) {
                throw new \RuntimeException('Attachment upload failed: ' . ($err !== '' ? $err : ('HTTP ' . $code)));
            }
        }
    }

    /**
     * PATCH JSON to a Graph resource as the user (delegated).
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public static function patchAs(int $userId, string $path, array $body): array
    {
        $tok = self::userToken($userId);
        if ($tok === null) {
            throw new \RuntimeException('This account is not connected to Microsoft.');
        }
        return self::callWithToken('PATCH', $path, $body, $tok);
    }

    /**
     * DELETE a Graph resource as the user (delegated).
     *
     * @return array<string, mixed>
     */
    public static function deleteAs(int $userId, string $path): array
    {
        $tok = self::userToken($userId);
        if ($tok === null) {
            throw new \RuntimeException('This account is not connected to Microsoft.');
        }
        return self::callWithToken('DELETE', $path, null, $tok);
    }

    /**
     * GET a Graph resource with the app-only token.
     *
     * @return array<string, mixed>
     */
    public static function get(string $path): array
    {
        $token = self::appToken();
        if ($token === null) {
            throw new \RuntimeException('Microsoft Graph is not configured or the token could not be obtained.');
        }
        return self::callWithToken('GET', $path, null, $token);
    }

    /**
     * GET raw image bytes as the user (a message's inline image). Null on any
     * failure or a non-image response.
     *
     * @return array{type:string, body:string}|null
     */
    public static function getBytesAs(int $userId, string $path): ?array
    {
        $tok = self::userToken($userId);
        if ($tok === null) {
            return null;
        }
        $ch = curl_init(str_starts_with($path, 'http') ? $path : self::BASE . '/' . ltrim($path, '/'));
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            // No redirects: never send the bearer token to another host.
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $tok, 'Accept: */*'],
        ]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $type = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        $err  = curl_error($ch);
        curl_close($ch);
        if ($body === false || $code !== 200) {
            error_log('Graph binary read failed (' . ($err !== '' ? $err : 'HTTP ' . $code) . '): ' . $path);
            return null;
        }
        $type = trim(explode(';', $type)[0]);
        // Raster types only: this is served from our origin and SVG can carry script.
        if (!in_array(strtolower($type), ['image/png', 'image/jpeg', 'image/gif', 'image/webp'], true)) {
            return null;
        }
        return ['type' => $type, 'body' => (string) $body];
    }

    /**
     * POST JSON to a Graph resource with the app-only token.
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public static function post(string $path, array $body): array
    {
        $token = self::appToken();
        if ($token === null) {
            throw new \RuntimeException('Microsoft Graph is not configured or the token could not be obtained.');
        }
        return self::callWithToken('POST', $path, $body, $token);
    }

    /**
     * @param array<string, mixed>|null $body
     * @return array<string, mixed>
     */
    private static function callWithToken(string $method, string $path, ?array $body, string $token): array
    {
        $url = str_starts_with($path, 'http') ? $path : self::BASE . '/' . ltrim($path, '/');

        $ch = curl_init($url);
        $headers = ['Authorization: Bearer ' . $token, 'Accept: application/json'];
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 12,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CUSTOMREQUEST  => $method,
        ]);
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            curl_setopt($ch, CURLOPT_POSTFIELDS, (string) json_encode($body));
        } elseif ($method !== 'GET') {
            // Bodyless writes must declare a length or Graph answers 411.
            $headers[] = 'Content-Length: 0';
        }
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        $resp = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);

        if ($resp === false) {
            throw new \RuntimeException('Graph request failed: ' . $err);
        }
        $json = json_decode((string) $resp, true);
        if ($code >= 400) {
            $msg = is_array($json) ? (string) ($json['error']['message'] ?? $resp) : (string) $resp;
            throw new \RuntimeException('Graph ' . $code . ': ' . $msg);
        }
        return is_array($json) ? $json : [];
    }

    private static function http(string $url, string $postBody): string
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 10,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $postBody,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/x-www-form-urlencoded'],
        ]);
        $resp = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);
        if ($resp === false || $code >= 400) {
            throw new \RuntimeException($err !== '' ? $err : ('HTTP ' . $code . ': ' . (string) $resp));
        }
        return (string) $resp;
    }
}
