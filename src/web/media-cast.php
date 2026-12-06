<?php
/**
 * Streams a video to a TV that is casting it.
 *
 * Author: Tim Rice
 *
 * The TV has no session: the signed link from /media-cast-link.php is the
 * credential, and account and access are re-checked on every request.
 *
 * A plain link streams the video or caption file (Chromecast). A link with a
 * part streams one piece of the HLS copy (AirPlay); see MediaHlsService.
 *
 * Any origin is allowed because cast receivers run on their own origin. That
 * exposes nothing the signed URL does not already carry.
 */

declare(strict_types=1);

define('LMS_NO_SESSION', true);
require_once __DIR__ . '/includes/init.php';

use Lms\MediaCastService;
use Lms\MediaHlsService;
use Lms\MediaService;

header('Access-Control-Allow-Origin: *');
header('Access-Control-Expose-Headers: Content-Length, Content-Range, Accept-Ranges');
header('Cross-Origin-Resource-Policy: cross-origin');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    header('Access-Control-Allow-Methods: GET, HEAD, OPTIONS');
    header('Access-Control-Allow-Headers: Range');
    header('Access-Control-Max-Age: 3600');
    http_response_code(204);
    exit;
}

$cast = MediaCastService::resolve($_GET);
if ($cast === null) {
    // Expired, tampered with, or access since withdrawn: all look the same.
    http_response_code(403);
    header('Cache-Control: no-store');
    exit('This cast link is not valid. Start casting again from the lesson.');
}

header('Cache-Control: private, no-store');
if ($cast['part'] === '') {
    MediaService::stream($cast['media']);
}

$row = MediaHlsService::ready($cast['media']);
if ($row === null) {
    http_response_code(404);
    exit('Not found.');
}

$url = static fn (string $part, string $n): string => MediaCastService::partUrl($cast, $part, $n);
$playlist = static function (?string $body): never {
    if ($body === null) {
        http_response_code(404);
        exit('Not found.');
    }
    header('Content-Type: application/vnd.apple.mpegurl');
    header('Content-Length: ' . strlen($body));
    echo $_SERVER['REQUEST_METHOD'] === 'HEAD' ? '' : $body;
    exit;
};

switch ($cast['part']) {
    case 'hls':
        $playlist(MediaHlsService::masterPlaylist($row, $cast['caption'] !== null, $cast['lang'] ?: 'en', $url));
        // no break: $playlist() exits
    case 'vpl':
        $playlist(MediaHlsService::videoPlaylist($cast['media'], $url));
        // no break
    case 'vfile':
        MediaService::streamPath(MediaHlsService::mediaPath($cast['media']), 'video/mp4', 'video.mp4');
        // no break
    case 'subs':
        $playlist(MediaHlsService::subtitlePlaylist($row, $url));
        // no break
    case 'vtt':
        $n = (int) $cast['n'];
        $body = $cast['n'] !== '' && $n < MediaHlsService::segmentCount($row)
            ? MediaHlsService::vttSegment($cast['caption'], $row, $n) : null;
        if ($body === null) {
            http_response_code(404);
            exit('Not found.');
        }
        header('Content-Type: text/vtt; charset=utf-8');
        header('Content-Length: ' . strlen($body));
        echo $_SERVER['REQUEST_METHOD'] === 'HEAD' ? '' : $body;
        exit;
}
http_response_code(404);
