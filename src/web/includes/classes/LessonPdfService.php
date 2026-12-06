<?php
/**
 * Printable lesson PDFs, built and kept current automatically.
 *
 * Author: Tim Rice
 *
 * PHP never runs the renderer (exec is disabled). Cron runs plan(), the
 * renderer, then ingestQueue().
 */

declare(strict_types=1);

namespace Lms;

final class LessonPdfService
{
    /** Lesson types that get a printable PDF. */
    public const TYPES = ['text'];

    /** Bump when build_pdf.py's template changes; every lesson then re-renders. */
    private const TEMPLATE_VERSION = 1;

    private const RENDERER     = '/usr/local/lib/lms/build_pdf.py';
    private const LOGO_BUNDLED = '/usr/local/lib/lms/default-logo.png';

    /** A lesson that fails this many times is left alone until its text changes. */
    private const MAX_ATTEMPTS = 3;

    /** Whether automatic building is switched on and the renderer is present. */
    public static function enabled(): bool
    {
        return (int) Config::get('pdf.auto_build', 1) === 1 && is_file(self::RENDERER);
    }

    /** The uploaded branding logo, or the one shipped in the image. */
    private static function logoPath(): string
    {
        $branded = Branding::path('logo');
        return $branded !== null ? $branded : self::LOGO_BUNDLED;
    }

    /** Hash of everything the PDF renders from: titles, body, template version. */
    public static function signature(array $row): string
    {
        $content = json_decode((string) ($row['content'] ?? ''), true);
        $body    = is_array($content) ? (string) ($content['body'] ?? '') : '';
        return hash('sha256', implode("\0", [
            'v' . self::TEMPLATE_VERSION,
            (string) ($row['course_title'] ?? ''),
            (string) ($row['chapter_title'] ?? ''),
            (string) ($row['title'] ?? ''),
            $body,
        ]));
    }

    /**
     * Lessons eligible for a PDF, with their build state joined on.
     *
     * @return array<int, array>
     */
    private static function eligible(?int $courseId = null, ?int $lessonId = null): array
    {
        $types  = implode(',', array_fill(0, count(self::TYPES), '?'));
        $params = self::TYPES;
        $sql = "SELECT l.id, l.title, l.content, l.course_id,
                       c.title AS course_title,
                       ch.title AS chapter_title,
                       p.content_hash, p.media_asset_id, p.status, p.attempts
                  FROM lessons l
                  JOIN courses c ON c.id = l.course_id
             LEFT JOIN course_chapters ch ON ch.id = l.chapter_id
             LEFT JOIN lesson_pdfs p ON p.lesson_id = l.id
                 WHERE l.lesson_type IN ({$types})";
        if ($courseId !== null) {
            $sql .= ' AND l.course_id = ?';
            $params[] = $courseId;
        }
        if ($lessonId !== null) {
            $sql .= ' AND l.id = ?';
            $params[] = $lessonId;
        }
        $sql .= ' ORDER BY l.course_id, l.position, l.id';
        return Database::run($sql, $params)->fetchAll();
    }

    /** Whether this lesson already has a PDF among its attachments. */
    private static function attachedPdfId(int $lessonId): int
    {
        $row = Database::run(
            "SELECT m.id FROM lesson_assets la
               JOIN media_assets m ON m.id = la.media_asset_id
              WHERE la.lesson_id = ? AND m.kind = 'pdf'
              ORDER BY la.position, m.id LIMIT 1",
            [$lessonId]
        )->fetch();
        return $row ? (int) $row['id'] : 0;
    }

    /**
     * Decide what needs rendering and write it to a queue directory.
     *
     * @param int  $limit  most lessons to queue in this pass
     * @param bool $force  rebuild even when the hash matches
     * @return array{queue:?string, queued:int, adopted:int, skipped:int, messages:array<int,string>}
     */
    public static function plan(int $limit = 10, bool $force = false, ?int $courseId = null, ?int $lessonId = null): array
    {
        $result = ['queue' => null, 'queued' => 0, 'adopted' => 0, 'skipped' => 0, 'messages' => []];
        if (!self::enabled()) {
            $result['messages'][] = 'PDF building is switched off or the renderer is missing.';
            return $result;
        }

        $queueDir = null;
        $entries  = [];

        foreach (self::eligible($courseId, $lessonId) as $row) {
            if ($result['queued'] >= $limit) {
                break;
            }
            $id        = (int) $row['id'];
            $signature = self::signature($row);
            $tracked   = $row['content_hash'] !== null;

            // Nothing changed since the last successful build.
            if (!$force && $tracked && (string) $row['content_hash'] === $signature
                && (string) $row['status'] === 'ok') {
                $result['skipped']++;
                continue;
            }

            // Back off a lesson that keeps failing until its text changes.
            if (!$force && $tracked && (string) $row['content_hash'] === $signature
                && (int) $row['attempts'] >= self::MAX_ATTEMPTS) {
                $result['skipped']++;
                continue;
            }

            // Already has a PDF but no build record: adopt it, do not re-render.
            if (!$force && !$tracked) {
                $existing = self::attachedPdfId($id);
                if ($existing > 0) {
                    self::record($id, $existing, $signature, 'ok', null, 0);
                    $result['adopted']++;
                    continue;
                }
            }

            // Nothing to print; record it so it is not reconsidered every pass.
            $content = json_decode((string) ($row['content'] ?? ''), true);
            $body    = is_array($content) ? trim((string) ($content['body'] ?? '')) : '';
            if ($body === '') {
                self::record($id, $row['media_asset_id'] !== null ? (int) $row['media_asset_id'] : null,
                    $signature, 'ok', null, 0);
                $result['skipped']++;
                continue;
            }

            if ($queueDir === null) {
                $queueDir = sys_get_temp_dir() . '/lms-pdf-' . bin2hex(random_bytes(8));
                if (!@mkdir($queueDir, 0700) && !is_dir($queueDir)) {
                    $result['messages'][] = 'Could not create a queue directory.';
                    return $result;
                }
            }

            $lessonDir = $queueDir . '/' . $id;
            if (!@mkdir($lessonDir, 0700) && !is_dir($lessonDir)) {
                $result['messages'][] = 'Lesson ' . $id . ': could not create a working directory.';
                continue;
            }
            $htmlPath = $lessonDir . '/lesson.html';
            if (@file_put_contents($htmlPath, $body) === false) {
                $result['messages'][] = 'Lesson ' . $id . ': could not write the lesson body.';
                continue;
            }

            $entries[] = [
                'lesson_id' => $id,
                'title'     => (string) $row['title'],
                'chapter'   => (string) ($row['chapter_title'] ?? '') !== ''
                                    ? (string) $row['chapter_title']
                                    : (string) ($row['course_title'] ?? ''),
                'course'    => (string) ($row['course_title'] ?? ''),
                'html'      => $htmlPath,
                'out'       => $lessonDir . '/lesson.pdf',
                'hash'      => $signature,
                'name'      => self::fileName((string) $row['title']),
                'media_id'  => $row['media_asset_id'] !== null ? (int) $row['media_asset_id'] : 0,
            ];
            $result['queued']++;
        }

        if ($entries !== [] && $queueDir !== null) {
            file_put_contents(
                $queueDir . '/manifest.json',
                (string) json_encode(['logo' => self::logoPath(), 'lessons' => $entries], JSON_UNESCAPED_SLASHES)
            );
            $result['queue'] = $queueDir;
        } elseif ($queueDir !== null) {
            @rmdir($queueDir);
        }

        return $result;
    }

    /**
     * Store and attach what the renderer produced. The caller removes the
     * queue directory.
     *
     * @return array{built:int, failed:int, messages:array<int,string>}
     */
    public static function ingestQueue(string $queueDir): array
    {
        $result = ['built' => 0, 'failed' => 0, 'messages' => []];

        $manifest = json_decode((string) @file_get_contents($queueDir . '/manifest.json'), true);
        if (!is_array($manifest) || !is_array($manifest['lessons'] ?? null)) {
            $result['messages'][] = 'Queue ' . $queueDir . ' has no manifest.';
            return $result;
        }
        $rendered = json_decode((string) @file_get_contents($queueDir . '/result.json'), true);
        $outcome  = [];
        foreach ((array) ($rendered['results'] ?? []) as $r) {
            $outcome[(int) ($r['lesson_id'] ?? 0)] = $r;
        }

        foreach ($manifest['lessons'] as $entry) {
            $id   = (int) ($entry['lesson_id'] ?? 0);
            $hash = (string) ($entry['hash'] ?? '');
            if ($id <= 0 || $hash === '') {
                continue;
            }

            $said = $outcome[$id] ?? null;
            if ($said !== null && (string) ($said['status'] ?? '') !== 'ok') {
                $result['failed']++;
                $why = (string) ($said['message'] ?? 'the renderer reported a failure');
                self::recordFailure($id, $hash, $why);
                $result['messages'][] = 'Lesson ' . $id . ': ' . $why;
                continue;
            }

            $pdfPath = (string) ($entry['out'] ?? '');
            if ($pdfPath === '' || !is_file($pdfPath) || filesize($pdfPath) === 0) {
                $result['failed']++;
                self::recordFailure($id, $hash, 'The renderer produced no PDF.');
                $result['messages'][] = 'Lesson ' . $id . ': the renderer produced no PDF.';
                continue;
            }

            $mediaId = self::ingest($pdfPath, (string) ($entry['name'] ?? 'Lesson.pdf'), (int) ($entry['media_id'] ?? 0));
            if ($mediaId === 0) {
                $result['failed']++;
                self::recordFailure($id, $hash, 'Could not store the rendered PDF.');
                $result['messages'][] = 'Lesson ' . $id . ': could not store the rendered PDF.';
                continue;
            }

            MediaService::attachToLesson($id, $mediaId);
            self::record($id, $mediaId, $hash, 'ok', null, 0);
            $result['built']++;
        }

        return $result;
    }

    /** The download name a learner sees. */
    private static function fileName(string $title): string
    {
        $title = trim($title) !== '' ? trim($title) : 'Lesson';
        // Drop characters unsafe in a Content-Disposition header.
        $title = str_replace(['/', '\\', '"', "\r", "\n", "\t"], ' ', $title);
        return mb_substr(preg_replace('/\s+/', ' ', $title) ?? $title, 0, 200) . '.pdf';
    }

    /** Store the PDF. An existing asset is refreshed in place, keeping its id. */
    private static function ingest(string $src, string $name, int $existingId): int
    {
        $dir = rtrim((string) Config::get('app.media_path', '/persistent/images'), '/');
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return 0;
        }
        $size = (int) filesize($src);
        $sha  = (string) hash_file('sha256', $src);

        $existing = $existingId > 0
            ? Database::run("SELECT id, stored_name FROM media_assets WHERE id = ? AND kind = 'pdf'", [$existingId])->fetch()
            : false;

        if ($existing) {
            $dest = $dir . '/' . (string) $existing['stored_name'];
            if (!@copy($src, $dest)) {
                return 0;
            }
            @chmod($dest, 0640);
            Database::run(
                'UPDATE media_assets SET original_name = ?, size_bytes = ?, sha256 = ? WHERE id = ?',
                [$name, $size, $sha, (int) $existing['id']]
            );
            return (int) $existing['id'];
        }

        $stored = bin2hex(random_bytes(16)) . '.pdf';
        $dest   = $dir . '/' . $stored;
        if (!@copy($src, $dest)) {
            return 0;
        }
        @chmod($dest, 0640);
        Database::run(
            "INSERT INTO media_assets (stored_name, original_name, mime_type, kind, size_bytes, sha256, uploaded_by)
             VALUES (?, ?, 'application/pdf', 'pdf', ?, ?, NULL)",
            [$stored, $name, $size, $sha]
        );
        return (int) Database::pdo()->lastInsertId();
    }

    /** Upsert this lesson's build state. */
    private static function record(
        int $lessonId,
        ?int $mediaId,
        string $hash,
        string $status,
        ?string $error,
        int $attempts
    ): void {
        Database::run(
            'INSERT INTO lesson_pdfs (lesson_id, media_asset_id, content_hash, status, attempts, last_error, built_at)
             VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE
                media_asset_id = VALUES(media_asset_id),
                content_hash   = VALUES(content_hash),
                status         = VALUES(status),
                attempts       = VALUES(attempts),
                last_error     = VALUES(last_error),
                built_at       = VALUES(built_at)',
            [$lessonId, $mediaId, $hash, $status, $attempts, $error !== null ? mb_substr($error, 0, 500) : null]
        );
    }

    /** Record a failure, counting attempts so a broken lesson backs off. */
    private static function recordFailure(int $lessonId, string $hash, string $message): void
    {
        $prior = Database::run(
            'SELECT content_hash, attempts, media_asset_id FROM lesson_pdfs WHERE lesson_id = ?',
            [$lessonId]
        )->fetch();
        // Attempts count per content hash; an edit resets them.
        $attempts = ($prior && (string) $prior['content_hash'] === $hash)
            ? (int) $prior['attempts'] + 1
            : 1;
        $mediaId = $prior && $prior['media_asset_id'] !== null ? (int) $prior['media_asset_id'] : null;
        self::record($lessonId, $mediaId, $hash, 'error', $message, $attempts);
    }

    /**
     * Counts for the admin view.
     *
     * @return array{total:int, current:int, pending:int, failed:int}
     */
    public static function status(): array
    {
        $out = ['total' => 0, 'current' => 0, 'pending' => 0, 'failed' => 0];
        foreach (self::eligible() as $row) {
            $out['total']++;
            if ((string) ($row['status'] ?? '') === 'error') {
                $out['failed']++;
            } elseif ($row['content_hash'] !== null && (string) $row['content_hash'] === self::signature($row)) {
                $out['current']++;
            } else {
                $out['pending']++;
            }
        }
        return $out;
    }
}
