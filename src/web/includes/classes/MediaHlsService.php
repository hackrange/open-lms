<?php
/**
 * HLS copies of captioned lesson videos, so AirPlay can carry the captions.
 *
 * Author: Tim Rice
 *
 * Apple TV shows captions only as an HLS subtitle rendition, so each captioned
 * video gets a remuxed fragmented-MP4 copy. PHP cannot run ffmpeg: plan()
 * picks the work, lms-build-hls.sh runs it, ingest() checks the result.
 * Playlists are built per request, since every URL in them is a signed cast link.
 */

declare(strict_types=1);

namespace Lms;

final class MediaHlsService
{
    /** Source formats the MP4/QuickTime reader in the worker's ffmpeg can open. */
    private const SOURCE_MIMES = ['video/mp4', 'video/quicktime', 'video/x-m4v'];

    /** A video ffmpeg keeps failing on is left alone after this many tries. */
    private const MAX_ATTEMPTS = 3;

    /** The only file name ffmpeg is told to write, and so the only one served. */
    public const MEDIA_FILE = 'video.m4s';

    public static function root(): string
    {
        return rtrim((string) Config::get('app.hls_path', '/persistent/hls'), '/');
    }

    private static function dirFor(int $mediaId): string
    {
        return self::root() . '/' . $mediaId;
    }

    public static function mediaPath(array $video): string
    {
        return self::dirFor((int) $video['id']) . '/' . self::MEDIA_FILE;
    }

    /** The HLS record when the copy is current for the file on disk, else null. */
    public static function ready(array $video): ?array
    {
        $row = Database::run(
            "SELECT * FROM media_hls WHERE media_id = ? AND status = 'ready'",
            [(int) $video['id']]
        )->fetch();
        if (!$row) {
            return null;
        }
        $src = MediaService::path($video);
        clearstatcache(true, $src);
        if (!is_file($src) || (int) $row['src_size'] !== (int) filesize($src)
            || (int) $row['src_mtime'] !== (int) filemtime($src)
            || !is_file(self::mediaPath($video)) || !is_file(self::dirFor((int) $video['id']) . '/video.m3u8')) {
            return null;
        }
        return $row;
    }

    // ------------------------------------------------------------ the worker

    /**
     * Pick up to $limit videos whose HLS copy is missing or stale, each with a
     * fresh work directory.
     *
     * @return array<int, array{id: int, src: string, work: string, size: int, mtime: int}>
     */
    public static function plan(int $limit): array
    {
        self::sweep();
        $ids = Database::run(
            "SELECT DISTINCT CAST(JSON_UNQUOTE(JSON_EXTRACT(content, '$.media_id')) AS UNSIGNED)
               FROM lessons
              WHERE lesson_type = 'video'
                AND CAST(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(content, '$.captions_media_id')), '0') AS UNSIGNED) > 0"
        )->fetchAll(\PDO::FETCH_COLUMN);

        $jobs = [];
        foreach ($ids as $id) {
            if (count($jobs) >= $limit) {
                break;
            }
            $video = MediaService::getById((int) $id);
            if ($video === null || $video['kind'] !== 'video'
                || !in_array((string) $video['mime_type'], self::SOURCE_MIMES, true)) {
                continue;
            }
            $src = MediaService::path($video);
            if (!is_file($src)) {
                continue;
            }
            if (self::ready($video) !== null) {
                continue;
            }
            $size  = (int) filesize($src);
            $mtime = (int) filemtime($src);
            $row = Database::run('SELECT * FROM media_hls WHERE media_id = ?', [(int) $id])->fetch();
            if ($row && $row['status'] === 'failed' && (int) $row['src_size'] === $size
                && (int) $row['src_mtime'] === $mtime && (int) $row['attempts'] >= self::MAX_ATTEMPTS) {
                continue;
            }
            $work = self::root() . '/.work/' . (int) $id . '-' . bin2hex(random_bytes(6));
            if (!@mkdir($work, 0750, true)) {
                continue;
            }
            $jobs[] = ['id' => (int) $id, 'src' => $src, 'work' => $work, 'size' => $size, 'mtime' => $mtime];
        }
        return $jobs;
    }

    /** Record one ffmpeg run and remove the work directory. True when the copy is ready. */
    public static function ingest(int $mediaId, string $work, int $exitCode, int $size, int $mtime): bool
    {
        $workReal = realpath($work);
        $base = realpath(self::root() . '/.work');
        if ($workReal === false || $base === false || !str_starts_with($workReal, $base . '/')) {
            return false;
        }

        $error = null;
        $parsed = null;
        if ($exitCode !== 0) {
            $error = 'ffmpeg exited ' . $exitCode . ': ' . self::logTail($workReal . '/ffmpeg.log');
        } else {
            $parsed = self::parseOutput($workReal);
            if (is_string($parsed)) {
                $error = $parsed;
                $parsed = null;
            }
        }

        if ($parsed === null) {
            Database::run(
                "INSERT INTO media_hls (media_id, src_size, src_mtime, status, attempts, error)
                 VALUES (?, ?, ?, 'failed', 1, ?)
                 ON DUPLICATE KEY UPDATE
                    attempts  = IF(src_size = VALUES(src_size) AND src_mtime = VALUES(src_mtime), attempts + 1, 1),
                    src_size  = VALUES(src_size), src_mtime = VALUES(src_mtime),
                    status    = 'failed', error = VALUES(error)",
                [$mediaId, $size, $mtime, mb_substr((string) $error, 0, 500)]
            );
            self::removeTree($workReal);
            return false;
        }

        // Only the three files ffmpeg was asked for are kept.
        @unlink($workReal . '/ffmpeg.log');
        foreach ([self::MEDIA_FILE, 'video.m3u8', 'master.m3u8'] as $f) {
            @chmod($workReal . '/' . $f, 0640);
        }
        $final = self::dirFor($mediaId);
        $old = null;
        if (is_dir($final)) {
            $old = $final . '.old-' . bin2hex(random_bytes(4));
            rename($final, $old);
        }
        if (!rename($workReal, $final)) {
            if ($old !== null) {
                rename($old, $final);
            }
            self::removeTree($workReal);
            return false;
        }
        if ($old !== null) {
            self::removeTree($old);
        }

        Database::run(
            "INSERT INTO media_hls (media_id, src_size, src_mtime, status, attempts, duration, target_duration, stream_inf, error)
             VALUES (?, ?, ?, 'ready', 0, ?, ?, ?, NULL)
             ON DUPLICATE KEY UPDATE
                src_size = VALUES(src_size), src_mtime = VALUES(src_mtime), status = 'ready', attempts = 0,
                duration = VALUES(duration), target_duration = VALUES(target_duration),
                stream_inf = VALUES(stream_inf), error = NULL",
            [$mediaId, $size, $mtime, $parsed['duration'], $parsed['target'], $parsed['inf']]
        );
        return true;
    }

    /** @return array{total: int, ready: int, failed: int} */
    public static function status(): array
    {
        $r = Database::run(
            "SELECT COUNT(*) AS total, SUM(status = 'ready') AS ready, SUM(status = 'failed') AS failed FROM media_hls"
        )->fetch();
        return ['total' => (int) $r['total'], 'ready' => (int) $r['ready'], 'failed' => (int) $r['failed']];
    }

    /**
     * Validate ffmpeg's playlists: the media playlist may name only MEDIA_FILE,
     * and the stream description must be plain attributes.
     *
     * @return array{duration: float, target: int, inf: string}|string  the facts, or why not
     */
    private static function parseOutput(string $work): array|string
    {
        $media = @file_get_contents($work . '/video.m3u8');
        $master = @file_get_contents($work . '/master.m3u8');
        if (!is_string($media) || !is_string($master) || !is_file($work . '/' . self::MEDIA_FILE)) {
            return 'ffmpeg did not write the expected files';
        }
        $duration = 0.0;
        $target = 0;
        foreach (preg_split('/\R/', $media) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (preg_match('/^#EXTINF:([0-9.]+)/', $line, $m)) {
                $duration += (float) $m[1];
            } elseif (preg_match('/^#EXT-X-TARGETDURATION:(\d+)$/', $line, $m)) {
                $target = (int) $m[1];
            } elseif (preg_match('/URI="([^"]*)"/', $line, $m) && $m[1] !== self::MEDIA_FILE) {
                return 'unexpected file in playlist';
            } elseif ($line[0] !== '#' && $line !== self::MEDIA_FILE) {
                return 'unexpected file in playlist';
            }
        }
        if ($duration <= 0 || $target <= 0) {
            return 'playlist has no duration';
        }
        if (!preg_match('/^#EXT-X-STREAM-INF:([A-Za-z0-9=,."_\-]+)$/m', $master, $m)) {
            return 'master playlist has no usable stream description';
        }
        return ['duration' => round($duration, 3), 'target' => $target, 'inf' => $m[1]];
    }

    /** The last line or two of ffmpeg's error output, for the failure record. */
    private static function logTail(string $path): string
    {
        $log = trim((string) @file_get_contents($path, false, null, max(0, (int) @filesize($path) - 400)));
        return $log === '' ? 'no output' : (preg_replace('/\s+/', ' ', $log) ?? '');
    }

    /** Remove copies whose video is gone, and work left by a run that died. */
    private static function sweep(): void
    {
        $root = self::root();
        foreach (glob($root . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
            $name = basename($dir);
            if (ctype_digit($name) && MediaService::getById((int) $name) === null) {
                self::removeTree($dir);
            } elseif (preg_match('/^\d+\.old-[0-9a-f]+$/', $name)) {
                self::removeTree($dir);
            }
        }
        foreach (glob($root . '/.work/*', GLOB_ONLYDIR) ?: [] as $dir) {
            if (filemtime($dir) < time() - 86400) {
                self::removeTree($dir);
            }
        }
    }

    private static function removeTree(string $dir): void
    {
        if (!is_dir($dir) || is_link($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $f) {
            if ($f === '.' || $f === '..') {
                continue;
            }
            $p = $dir . '/' . $f;
            is_dir($p) && !is_link($p) ? self::removeTree($p) : @unlink($p);
        }
        @rmdir($dir);
    }

    // ------------------------------------------------------------- playlists

    /**
     * The master playlist: the video, plus the caption track as a subtitle
     * rendition marked as captions.
     *
     * @param callable(string $part, string $n): string $url  signed link for one part
     */
    public static function masterPlaylist(array $row, bool $withCaptions, string $lang, callable $url): string
    {
        $out = ["#EXTM3U", "#EXT-X-VERSION:7", "#EXT-X-INDEPENDENT-SEGMENTS"];
        $inf = (string) $row['stream_inf'];
        if ($withCaptions) {
            $name = MediaService::CAPTION_LANGUAGES[$lang] ?? 'Captions';
            $out[] = '#EXT-X-MEDIA:TYPE=SUBTITLES,GROUP-ID="cc",NAME="' . self::attr($name) . '",'
                   . 'LANGUAGE="' . self::attr($lang) . '",DEFAULT=NO,AUTOSELECT=YES,FORCED=NO,'
                   . 'CHARACTERISTICS="public.accessibility.transcribes-spoken-dialog,public.accessibility.describes-music-and-sound",'
                   . 'URI="' . $url('subs', '') . '"';
            $inf .= ',SUBTITLES="cc"';
        }
        $out[] = '#EXT-X-STREAM-INF:' . $inf;
        $out[] = $url('vpl', '');
        return implode("\n", $out) . "\n";
    }

    /**
     * ffmpeg's media playlist with its one file name swapped for a signed link.
     *
     * @param callable(string $part, string $n): string $url
     */
    public static function videoPlaylist(array $video, callable $url): ?string
    {
        $text = @file_get_contents(self::dirFor((int) $video['id']) . '/video.m3u8');
        if (!is_string($text)) {
            return null;
        }
        $file = $url('vfile', '');
        $out = [];
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if ($line[0] !== '#') {
                $line = $file;
            } elseif (str_contains($line, 'URI="')) {
                $line = (string) preg_replace('/URI="[^"]*"/', 'URI="' . $file . '"', $line);
            }
            $out[] = $line;
        }
        return implode("\n", $out) . "\n";
    }

    /**
     * The subtitle playlist: the caption file in segments as long as the video's.
     *
     * @param callable(string $part, string $n): string $url
     */
    public static function subtitlePlaylist(array $row, callable $url): string
    {
        $target = max(1, (int) $row['target_duration']);
        $duration = (float) $row['duration'];
        $count = max(1, (int) ceil($duration / $target));
        $out = [
            '#EXTM3U', '#EXT-X-VERSION:3', '#EXT-X-TARGETDURATION:' . $target,
            '#EXT-X-MEDIA-SEQUENCE:0', '#EXT-X-PLAYLIST-TYPE:VOD',
        ];
        for ($i = 0; $i < $count; $i++) {
            $len = min((float) $target, $duration - $i * $target);
            $out[] = sprintf('#EXTINF:%.3f,', max(0.001, $len));
            $out[] = $url('vtt', (string) $i);
        }
        $out[] = '#EXT-X-ENDLIST';
        return implode("\n", $out) . "\n";
    }

    /** How many subtitle segments a video's playlist lists. */
    public static function segmentCount(array $row): int
    {
        return max(1, (int) ceil((float) $row['duration'] / max(1, (int) $row['target_duration'])));
    }

    /** One subtitle segment: every cue that shows during it, cue times unchanged. */
    public static function vttSegment(array $caption, array $row, int $n): ?string
    {
        $text = @file_get_contents(MediaService::path($caption));
        if (!is_string($text)) {
            return null;
        }
        $target = max(1, (int) $row['target_duration']);
        $from = $n * $target;
        $to = $from + $target;

        $out = "WEBVTT\nX-TIMESTAMP-MAP=MPEGTS:0,LOCAL:00:00:00.000\n";
        $text = str_replace(["\r\n", "\r"], "\n", preg_replace('/^\xEF\xBB\xBF/', '', $text) ?? '');
        foreach (preg_split('/\n{2,}/', $text) ?: [] as $block) {
            $lines = explode("\n", trim($block, "\n"));
            // The timing line is the first line, or the second after a cue id.
            $t = null;
            foreach ([0, 1] as $i) {
                if (isset($lines[$i]) && str_contains($lines[$i], '-->')) {
                    $t = $i;
                    break;
                }
            }
            if ($t === null || !preg_match('/^\s*(\S+)\s+-->\s+(\S+)/', $lines[$t], $m)) {
                continue; // the header, a NOTE, STYLE or REGION block
            }
            $start = self::vttTime($m[1]);
            $end = self::vttTime($m[2]);
            if ($start === null || $end === null || $start >= $to || $end <= $from) {
                continue;
            }
            $out .= "\n" . implode("\n", $lines) . "\n";
        }
        return $out;
    }

    /** Seconds for a WebVTT timestamp, (hh:)mm:ss.ttt. */
    private static function vttTime(string $ts): ?float
    {
        if (!preg_match('/^(?:(\d+):)?(\d{2}):(\d{2})\.(\d{3})$/', $ts, $m)) {
            return null;
        }
        return (int) $m[1] * 3600 + (int) $m[2] * 60 + (int) $m[3] + (int) $m[4] / 1000;
    }

    /** A quoted-string attribute value may not hold a quote or a line break. */
    private static function attr(string $v): string
    {
        return str_replace(['"', "\n", "\r"], '', $v);
    }
}
