<?php
/**
 * Keep every text lesson's printable PDF current. Driven by cron as www-data,
 * through lms-build-lesson-pdfs.sh.
 *
 * Author: Tim Rice
 *
 * A lesson is rebuilt when its content hash differs from the one recorded at
 * the last build. PHP cannot run the renderer (exec is off), so this script
 * plans the work, the shell driver renders it with WeasyPrint, and this
 * script ingests the result.
 *
 * Usage:
 *   php build-lesson-pdfs.php --plan [--limit=N] [--force] [--course=ID] [--lesson=ID]
 *       Queue the work. Prints the queue directory on stdout, nothing else.
 *   php build-lesson-pdfs.php --ingest=DIR
 *       Store and attach what the renderer produced for that queue.
 *   php build-lesson-pdfs.php --status
 *       Print how many lessons are current, waiting, or failing.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// Bootstrap without session or header output.
ob_start();
require __DIR__ . '/../includes/init.php';
ob_end_clean();

use Lms\LessonPdfService;

$opts = getopt('', ['plan', 'ingest::', 'limit::', 'force', 'course::', 'lesson::', 'status']);

/** Progress goes to stderr so --plan's stdout carries only the queue path. */
function pdf_log(string $msg): void
{
    fwrite(STDERR, '[' . date('Y-m-d H:i:s') . '] lesson-pdf: ' . $msg . "\n");
}

if (isset($opts['status'])) {
    $s = LessonPdfService::status();
    pdf_log(sprintf(
        '%d eligible lessons: %d current, %d waiting, %d failing.',
        $s['total'],
        $s['current'],
        $s['pending'],
        $s['failed']
    ));
    exit(0);
}

if (isset($opts['ingest'])) {
    $dir = (string) $opts['ingest'];
    if ($dir === '' || !is_dir($dir)) {
        pdf_log('Nothing to ingest.');
        exit(0);
    }
    $r = LessonPdfService::ingestQueue($dir);
    if ($r['built'] > 0 || $r['failed'] > 0) {
        pdf_log(sprintf('built %d, failed %d.', $r['built'], $r['failed']));
    }
    foreach ($r['messages'] as $m) {
        pdf_log($m);
    }
    exit($r['failed'] > 0 ? 1 : 0);
}

$limit    = max(1, (int) ($opts['limit'] ?? 10));
$force    = isset($opts['force']);
$courseId = isset($opts['course']) && (int) $opts['course'] > 0 ? (int) $opts['course'] : null;
$lessonId = isset($opts['lesson']) && (int) $opts['lesson'] > 0 ? (int) $opts['lesson'] : null;

$r = LessonPdfService::plan($limit, $force, $courseId, $lessonId);

if ($r['adopted'] > 0 || $r['queued'] > 0) {
    pdf_log(sprintf('queued %d, adopted %d, up to date %d.', $r['queued'], $r['adopted'], $r['skipped']));
}
foreach ($r['messages'] as $m) {
    pdf_log($m);
}

// The only thing on stdout: the queue path, if there is work.
if ($r['queue'] !== null) {
    fwrite(STDOUT, $r['queue'] . "\n");
}
exit(0);
