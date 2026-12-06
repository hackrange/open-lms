<?php
/**
 * Keep an HLS copy of every captioned lesson video, so AirPlay can show the
 * captions on an Apple TV. Driven by cron as www-data, through lms-build-hls.sh.
 *
 * Author: Tim Rice
 *
 * PHP cannot run ffmpeg (exec is off), so this script plans the work, the
 * shell driver runs ffmpeg, and this script ingests each result.
 *
 * Usage:
 *   php build-hls.php --plan [--limit=N]
 *       Print one job per line: media id, source file, work directory, source
 *       size, source mtime, tab separated. Nothing else goes to stdout.
 *   php build-hls.php --ingest=ID --work=DIR --rc=N --size=N --mtime=N
 *       Record one ffmpeg run and move its output into place.
 *   php build-hls.php --status
 *       Print how many copies are ready or failing.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// Bootstrap without session or header output.
define('LMS_NO_SESSION', true);
ob_start();
require __DIR__ . '/../includes/init.php';
ob_end_clean();

use Lms\MediaHlsService;

$opts = getopt('', ['plan', 'limit::', 'ingest::', 'work::', 'rc::', 'size::', 'mtime::', 'status']);

/** Progress goes to stderr so --plan's stdout carries only the jobs. */
function hls_log(string $msg): void
{
    fwrite(STDERR, '[' . date('Y-m-d H:i:s') . '] video-hls: ' . $msg . "\n");
}

if (isset($opts['status'])) {
    $s = MediaHlsService::status();
    hls_log(sprintf('%d videos: %d ready, %d failing.', $s['total'], $s['ready'], $s['failed']));
    exit(0);
}

if (isset($opts['plan'])) {
    $limit = max(1, min(100, (int) ($opts['limit'] ?? 10)));
    foreach (MediaHlsService::plan($limit) as $job) {
        echo implode("\t", [$job['id'], $job['src'], $job['work'], $job['size'], $job['mtime']]), "\n";
    }
    exit(0);
}

if (isset($opts['ingest'])) {
    $id = (int) $opts['ingest'];
    $ok = MediaHlsService::ingest(
        $id,
        (string) ($opts['work'] ?? ''),
        (int) ($opts['rc'] ?? 1),
        (int) ($opts['size'] ?? 0),
        (int) ($opts['mtime'] ?? 0)
    );
    hls_log('video ' . $id . ($ok ? ' ready.' : ' failed; see media_hls.error.'));
    exit($ok ? 0 : 1);
}

fwrite(STDERR, "Usage: build-hls.php --plan [--limit=N] | --ingest=ID --work=DIR --rc=N --size=N --mtime=N | --status\n");
exit(2);
