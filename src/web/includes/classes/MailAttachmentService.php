<?php
/**
 * Files attached to a message sent from the group composer.
 *
 * Author: Tim Rice
 *
 * Stored outside the web root under random names and never served over HTTP.
 * One file is shared by every recipient's queued row; see pruneOrphans().
 */

declare(strict_types=1);

namespace Lms;

final class MailAttachmentService
{
    /** Ceilings for one message. */
    public const MAX_FILES       = 5;
    public const MAX_BYTES_EACH  = 10485760;   // 10 MB
    public const MAX_BYTES_TOTAL = 26214400;   // 25 MB

    /** Accepted MIME types and their stored extension. Nothing executable. */
    private const TYPES = [
        'application/pdf'  => '.pdf',
        'image/png'        => '.png',
        'image/jpeg'       => '.jpg',
        'image/gif'        => '.gif',
        'image/webp'       => '.webp',
        'text/plain'       => '.txt',
        'text/csv'         => '.csv',
        'application/zip'  => '.zip',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document'   => '.docx',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'         => '.xlsx',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation' => '.pptx',
        'application/msword'            => '.doc',
        'application/vnd.ms-excel'      => '.xls',
        'application/vnd.ms-powerpoint' => '.ppt',
    ];

    /** Where attachments are stored, beside the media directory by default. */
    public static function dir(): string
    {
        return rtrim((string) Config::get('app.mail_attachment_path', '/persistent/mail-attachments'), '/');
    }

    /** A human list of what may be attached, for the upload field's help text. */
    public static function acceptSummary(): string
    {
        return 'PDF, Word, Excel, PowerPoint, images, text, CSV, or ZIP';
    }

    /**
     * Store the files from one multi-file upload field.
     *
     * @param array<string, mixed> $field the $_FILES entry for a name="x[]" input
     * @return array{status: string, message: string, attachments: array<int, array<string, mixed>>}
     */
    public static function store(array $field, int $actorId): array
    {
        $names = (array) ($field['name'] ?? []);
        $out   = [];
        $total = 0;

        foreach (array_keys($names) as $i) {
            $error = (int) ($field['error'][$i] ?? UPLOAD_ERR_NO_FILE);
            if ($error === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            if ($error !== UPLOAD_ERR_OK) {
                return self::fail($out, $error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE
                    ? 'That file is larger than the server accepts.'
                    : 'Upload failed.');
            }
            if (count($out) >= self::MAX_FILES) {
                return self::fail($out, 'Attach at most ' . self::MAX_FILES . ' files.');
            }

            $tmp = (string) ($field['tmp_name'][$i] ?? '');
            if (!is_uploaded_file($tmp)) {
                return self::fail($out, 'Invalid upload.');
            }
            $size = (int) ($field['size'][$i] ?? 0);
            if ($size > self::MAX_BYTES_EACH) {
                return self::fail($out, 'Each file must be under '
                    . (int) round(self::MAX_BYTES_EACH / 1048576) . ' MB.');
            }
            $total += $size;
            if ($total > self::MAX_BYTES_TOTAL) {
                return self::fail($out, 'The attachments come to more than '
                    . (int) round(self::MAX_BYTES_TOTAL / 1048576) . ' MB in total.');
            }

            // The browser's content type is not evidence; read the file itself.
            $finfo = new \finfo(FILEINFO_MIME_TYPE);
            $mime  = (string) $finfo->file($tmp);
            if (!isset(self::TYPES[$mime])) {
                return self::fail($out, 'That kind of file cannot be attached (' . $mime . ').');
            }

            $dir = self::dir();
            if (!is_dir($dir)) {
                @mkdir($dir, 0755, true);
            }
            $stored = $dir . '/' . bin2hex(random_bytes(16)) . self::TYPES[$mime];
            if (!move_uploaded_file($tmp, $stored)) {
                return self::fail($out, 'Could not store the attachment.');
            }
            @chmod($stored, 0640);

            $out[] = [
                'path' => $stored,
                'name' => self::displayName((string) ($names[$i] ?? 'attachment')),
                'mime' => $mime,
                'size' => (int) filesize($stored),
            ];
        }

        if ($out !== []) {
            AuditLog::record('mail_attachments', $actorId, 'email', null, 'files=' . count($out));
        }
        return ['status' => 'ok', 'message' => '', 'attachments' => $out];
    }

    /**
     * Store an application-generated file for MailQueue::enqueue(). Null when
     * the type is not allowed or the write fails.
     *
     * @return array<string, mixed>|null
     */
    public static function storeBytes(string $bytes, string $name, string $mime): ?array
    {
        if (!isset(self::TYPES[$mime]) || $bytes === '' || strlen($bytes) > self::MAX_BYTES_EACH) {
            return null;
        }
        $dir = self::dir();
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        $stored = $dir . '/' . bin2hex(random_bytes(16)) . self::TYPES[$mime];
        if (@file_put_contents($stored, $bytes) === false) {
            return null;
        }
        @chmod($stored, 0640);
        return ['path' => $stored, 'name' => self::displayName($name), 'mime' => $mime, 'size' => strlen($bytes)];
    }

    /** Give up on this upload, discarding whatever was already stored. */
    private static function fail(array $stored, string $message): array
    {
        foreach ($stored as $a) {
            @unlink((string) $a['path']);
        }
        return ['status' => 'error', 'message' => $message, 'attachments' => []];
    }

    /** The name the recipient sees, without path separators or control characters. */
    private static function displayName(string $name): string
    {
        $name = str_replace(['/', '\\', "\0"], '', $name);
        $name = preg_replace('/[\x00-\x1F\x7F]/u', '', $name) ?? '';
        $name = trim(basename($name));
        return $name === '' ? 'attachment' : mb_substr($name, 0, 120);
    }

    /**
     * Delete stored files no queued message refers to.
     *
     * @return int how many files were removed
     */
    public static function pruneOrphans(): int
    {
        $dir = self::dir();
        if (!is_dir($dir)) {
            return 0;
        }

        // Every path still spoken for by a queued row.
        $live = [];
        foreach (Database::run(
            "SELECT attachments FROM email_queue WHERE attachments IS NOT NULL AND attachments <> ''"
        )->fetchAll(\PDO::FETCH_COLUMN) as $json) {
            foreach ((array) json_decode((string) $json, true) as $a) {
                if (is_array($a) && isset($a['path'])) {
                    $live[(string) $a['path']] = true;
                }
            }
        }

        $removed = 0;
        foreach ((array) glob($dir . '/*') as $path) {
            if (!is_file($path) || isset($live[$path])) {
                continue;
            }
            // Skip files under an hour old: a message may still be in the composer.
            if (time() - (int) filemtime($path) < 3600) {
                continue;
            }
            if (@unlink($path)) {
                $removed++;
            }
        }
        return $removed;
    }

    /**
     * Only the attachments still on disk.
     *
     * @param array<int, array<string, mixed>> $attachments
     * @return array<int, array<string, mixed>>
     */
    public static function readable(array $attachments): array
    {
        return array_values(array_filter($attachments, static function ($a): bool {
            return is_array($a) && isset($a['path']) && is_file((string) $a['path']);
        }));
    }
}
