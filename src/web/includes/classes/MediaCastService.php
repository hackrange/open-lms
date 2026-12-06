<?php
/**
 * Signed, short-lived links that let a TV play a lesson video.
 *
 * Author: Tim Rice
 *
 * The TV has no session cookie, so the link carries a signed video id, learner
 * and expiry. Every request re-checks that the account is active and may
 * still view the video.
 */

declare(strict_types=1);

namespace Lms;

final class MediaCastService
{
    public const TTL_SECONDS = 6 * 3600;

    private const PURPOSE = 'media-cast-v1';

    /** Media kinds a cast link may carry. */
    public const CASTABLE_KINDS = ['video', 'caption'];

    /** Where Google's Cast sender SDK is served from; lesson pages allow it. */
    public const SDK_HOST = 'https://www.gstatic.com';

    /** Parts of an HLS cast (see MediaHlsService). Empty = the media file itself. */
    public const PARTS = ['', 'hls', 'vpl', 'vfile', 'subs', 'vtt'];

    /**
     * An absolute cast URL for one asset and one learner, and its expiry.
     * Signed $extra fields: p part, t caption public id, l language, n segment.
     *
     * @param array<string, string> $extra
     * @return array{url: string, expires: int}
     */
    public static function issue(array $media, int $userId, array $extra = []): array
    {
        $expires = time() + self::TTL_SECONDS;
        $params = self::signedParams(MediaService::publicId($media), $userId, $expires, $extra);
        return ['url' => self::origin() . '/media-cast.php?' . http_build_query($params), 'expires' => $expires];
    }

    /**
     * A relative link to another part of the same cast, with the same expiry.
     *
     * @param array<string, mixed> $cast  a resolve() result
     */
    public static function partUrl(array $cast, string $part, string $n = ''): string
    {
        $extra = ['p' => $part, 't' => $cast['caption_id'], 'l' => $cast['lang'], 'n' => $n];
        $params = self::signedParams((string) $cast['media']['public_id'], (int) $cast['user_id'], (int) $cast['expires'], $extra);
        return '/media-cast.php?' . http_build_query($params);
    }

    /**
     * Resolve a cast request, or null. Checks shape, signature, expiry,
     * account, then access to the video and any caption.
     *
     * @return array{media: array, caption: ?array, caption_id: string, part: string, lang: string, n: string, user_id: int, expires: int}|null
     */
    public static function resolve(array $query): ?array
    {
        $v = [];
        foreach (['c', 'u', 'x', 's', 'p', 't', 'l', 'n'] as $k) {
            if (isset($query[$k]) && !is_string($query[$k])) {
                return null;
            }
            $v[$k] = (string) ($query[$k] ?? '');
        }
        if (!preg_match('/^[0-9a-f]{32}$/', $v['c']) || !ctype_digit($v['u']) || !ctype_digit($v['x'])
            || !preg_match('/^[0-9a-f]{64}$/', $v['s']) || !in_array($v['p'], self::PARTS, true)
            || !preg_match('/^([0-9a-f]{32})?$/', $v['t']) || !preg_match('/^([a-z]{2,3}(-[A-Za-z]{2,4})?)?$/', $v['l'])
            || !preg_match('/^(\d{1,6})?$/', $v['n'])) {
            return null;
        }
        $userId  = (int) $v['u'];
        $expires = (int) $v['x'];
        $expected = self::signedParams($v['c'], $userId, $expires, ['p' => $v['p'], 't' => $v['t'], 'l' => $v['l'], 'n' => $v['n']]);
        if (!hash_equals($expected['s'], $v['s'])) {
            return null;
        }
        if ($expires < time() || $expires > time() + self::TTL_SECONDS) {
            return null;
        }
        $active = Database::run('SELECT 1 FROM users WHERE id = ? AND is_active = 1', [$userId])->fetchColumn();
        if (!$active) {
            return null;
        }
        $media = MediaService::getByPublicId($v['c']);
        if ($media === null || !in_array($media['kind'] ?? '', self::CASTABLE_KINDS, true)
            || !MediaService::canAccess($userId, $media)) {
            return null;
        }
        // HLS parts need a video; subtitle parts need the link's caption track.
        if ($v['p'] !== '' && $media['kind'] !== 'video') {
            return null;
        }
        $caption = null;
        if ($v['t'] !== '') {
            $caption = MediaService::getByPublicId($v['t']);
            if ($caption === null || $caption['kind'] !== 'caption' || !MediaService::canAccess($userId, $caption)) {
                return null;
            }
        }
        if (in_array($v['p'], ['subs', 'vtt'], true) && $caption === null) {
            return null;
        }
        return [
            'media' => $media, 'caption' => $caption, 'caption_id' => $v['t'], 'part' => $v['p'],
            'lang' => $v['l'], 'n' => $v['n'], 'user_id' => $userId, 'expires' => $expires,
        ];
    }

    /**
     * The signed query for a cast link. Empty fields are neither sent nor signed.
     *
     * @param array<string, string> $extra
     * @return array<string, string|int>
     */
    private static function signedParams(string $publicId, int $userId, int $expires, array $extra): array
    {
        $params = ['c' => $publicId, 'u' => $userId, 'x' => $expires];
        foreach (['p', 't', 'l', 'n'] as $k) {
            if (($extra[$k] ?? '') !== '') {
                $params[$k] = (string) $extra[$k];
            }
        }
        $canonical = [];
        foreach ($params as $k => $val) {
            $canonical[] = $k . '=' . $val;
        }
        $params['s'] = hash_hmac('sha256', implode('|', $canonical), Encryption::subkey(self::PURPOSE));
        return $params;
    }

    /**
     * The host the learner is on, or the configured app URL when the Host
     * header is not a plain host name.
     */
    private static function origin(): string
    {
        $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
        if (preg_match('/^[A-Za-z0-9.-]+(:\d+)?$/', $host)) {
            return (Security::isHttps() ? 'https://' : 'http://') . $host;
        }
        return rtrim((string) Config::get('app.url', ''), '/');
    }
}
