<?php
/**
 * Resumable uploads: the server half.
 *
 * Author: Tim Rice
 *
 * A large file arrives in pieces into a part file outside the web root, and
 * becomes a media asset only through MediaService::adoptFile(), which applies
 * the same type and size checks as a direct upload.
 */

declare(strict_types=1);

namespace Lms;

final class ChunkedUploadService
{
    /** Bytes the client sends per request (8 MB); must fit post_max_size. */
    public const CHUNK_BYTES = 8388608;

    /** Unfinished uploads one author may hold at once. */
    private const MAX_OPEN_PER_USER = 5;

    /** An unfinished upload nobody has touched for this long is abandoned. */
    private const STALE_HOURS = 24;

    /** Keep this much room on the volume beyond the file being received. */
    private const FREE_SPACE_HEADROOM = 1073741824;

    private static function dir(): string
    {
        $dir = rtrim((string) Config::get('app.upload_parts_path', '/persistent/uploads/parts'), '/');
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        return $dir;
    }

    /** The part file for a session row, or null if the stored name is not one we wrote. */
    private static function partPath(array $session): ?string
    {
        $name = (string) ($session['stored_name'] ?? '');
        if (!preg_match('/^[a-f0-9]{32}\.part$/', $name)) {
            return null;
        }
        return self::dir() . '/' . $name;
    }

    /** Bytes on disk. Trust this, not the row's counter, when resuming. */
    private static function onDisk(array $session): int
    {
        $path = self::partPath($session);
        if ($path === null || !is_file($path)) {
            return 0;
        }
        clearstatcache(true, $path);
        return (int) filesize($path);
    }

    /**
     * Start an upload, or pick up one already in progress. The fingerprint is
     * only a per-user lookup key for finding the same file again.
     *
     * @return array{status:string, message?:string, session?:array, received?:int, chunk_bytes?:int}
     */
    public static function begin(
        int $userId,
        string $name,
        int $size,
        string $fingerprint,
        ?int $maxBytes = null
    ): array {
        $maxBytes ??= MediaService::MAX_UPLOAD_BYTES;
        $name = trim($name);
        if ($name === '') {
            return ['status' => 'error', 'message' => 'The file has no name.'];
        }
        if (!preg_match('/^[A-Za-z0-9]{16,64}$/', $fingerprint)) {
            return ['status' => 'error', 'message' => 'Could not identify the file.'];
        }
        if ($size <= 0) {
            return ['status' => 'error', 'message' => 'That file is empty.'];
        }
        if ($size > $maxBytes) {
            return [
                'status'  => 'error',
                'message' => 'File is too large (limit ' . (int) round($maxBytes / 1048576) . ' MB).',
            ];
        }

        self::purgeStale();

        $dir = self::dir();
        if (!is_dir($dir) || !is_writable($dir)) {
            return ['status' => 'error', 'message' => 'The server has nowhere to put the upload.'];
        }
        // Fail early on disk space, not mid-transfer.
        $free = @disk_free_space($dir);
        if ($free !== false && $free < $size + self::FREE_SPACE_HEADROOM) {
            return ['status' => 'error', 'message' => 'The server is out of disk space for an upload this size.'];
        }

        $row = Database::run(
            'SELECT * FROM media_upload_sessions WHERE user_id = ? AND fingerprint = ?',
            [$userId, $fingerprint]
        )->fetch();

        if ($row && (int) $row['size_bytes'] === $size && self::partPath($row) !== null) {
            $received = self::onDisk($row);
            Database::run(
                'UPDATE media_upload_sessions SET received_bytes = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?',
                [$received, (int) $row['id']]
            );
            $row['received_bytes'] = $received;
            return [
                'status'      => 'ok',
                'session'     => $row,
                'received'    => $received,
                'chunk_bytes' => self::CHUNK_BYTES,
            ];
        }
        // Same fingerprint, different size: a different file. Start over.
        if ($row) {
            self::discard($row);
        }

        self::enforceOpenLimit($userId);

        $publicId = bin2hex(random_bytes(16));
        $stored   = $publicId . '.part';
        if (@file_put_contents($dir . '/' . $stored, '') === false) {
            return ['status' => 'error', 'message' => 'The server could not open the upload.'];
        }
        @chmod($dir . '/' . $stored, 0600);

        Database::run(
            'INSERT INTO media_upload_sessions
                (public_id, user_id, fingerprint, original_name, size_bytes, received_bytes, stored_name)
             VALUES (?, ?, ?, ?, ?, 0, ?)',
            [$publicId, $userId, $fingerprint, substr($name, 0, 255), $size, $stored]
        );

        return [
            'status'      => 'ok',
            'session'     => self::find($userId, $publicId),
            'received'    => 0,
            'chunk_bytes' => self::CHUNK_BYTES,
        ];
    }

    /** One author's session by its public id. Never returns another author's row. */
    public static function find(int $userId, string $publicId): ?array
    {
        if (!preg_match('/^[a-f0-9]{32}$/', $publicId)) {
            return null;
        }
        $row = Database::run(
            'SELECT * FROM media_upload_sessions WHERE public_id = ? AND user_id = ?',
            [$publicId, $userId]
        )->fetch();

        return $row ?: null;
    }

    /**
     * Append one piece, which must start exactly where the file ends. On a
     * mismatch the client is told the real offset.
     *
     * @return array{status:string, message?:string, received?:int}
     */
    public static function append(array $session, string $chunkPath, int $offset): array
    {
        $path = self::partPath($session);
        if ($path === null || !is_file($path)) {
            return ['status' => 'error', 'message' => 'That upload is no longer open.', 'received' => 0];
        }
        if (!is_uploaded_file($chunkPath)) {
            return ['status' => 'error', 'message' => 'Invalid chunk.'];
        }
        $size  = (int) $session['size_bytes'];
        $chunk = (int) filesize($chunkPath);
        if ($chunk <= 0) {
            return ['status' => 'error', 'message' => 'That piece of the file was empty.', 'received' => self::onDisk($session)];
        }

        $fh = @fopen($path, 'c+b');
        if ($fh === false) {
            return ['status' => 'error', 'message' => 'The server could not write the upload.'];
        }
        try {
            // Serializes concurrent chunks; the loser fails the offset check.
            if (!flock($fh, LOCK_EX)) {
                return ['status' => 'error', 'message' => 'The upload is busy. Try again.'];
            }
            clearstatcache(true, $path);
            $have = (int) filesize($path);
            if ($offset !== $have) {
                return [
                    'status'   => 'error',
                    'message'  => 'That piece did not line up with what the server has.',
                    'received' => $have,
                ];
            }
            if ($have + $chunk > $size) {
                return [
                    'status'   => 'error',
                    'message'  => 'That would be more than the file said it was.',
                    'received' => $have,
                ];
            }

            $in = @fopen($chunkPath, 'rb');
            if ($in === false) {
                return ['status' => 'error', 'message' => 'Could not read the piece that was sent.'];
            }
            fseek($fh, 0, SEEK_END);
            $written = (int) stream_copy_to_stream($in, $fh);
            fclose($in);
            fflush($fh);
            clearstatcache(true, $path);
            $have = (int) filesize($path);

            if ($written !== $chunk) {
                // Short write: the volume is full. Keep what arrived for a retry.
                Database::run(
                    'UPDATE media_upload_sessions SET received_bytes = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?',
                    [$have, (int) $session['id']]
                );
                return [
                    'status'   => 'error',
                    'message'  => 'The server ran out of room part way through that piece.',
                    'received' => $have,
                ];
            }
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }

        Database::run(
            'UPDATE media_upload_sessions SET received_bytes = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?',
            [$have, (int) $session['id']]
        );

        return ['status' => 'ok', 'received' => $have];
    }

    /**
     * Turn a complete part file into a media asset.
     *
     * @param array<int,string>|null $allowedKinds
     * @return array{status:string, message?:string, id?:int, received?:int}
     */
    public static function finish(array $session, ?array $allowedKinds = null, ?int $maxBytes = null): array
    {
        $path = self::partPath($session);
        if ($path === null || !is_file($path)) {
            return ['status' => 'error', 'message' => 'That upload is no longer open.'];
        }
        $have = self::onDisk($session);
        $size = (int) $session['size_bytes'];
        if ($have !== $size) {
            // Keep the session so the client can carry on.
            return [
                'status'   => 'error',
                'message'  => 'The upload is not complete yet.',
                'received' => $have,
            ];
        }

        $r = MediaService::adoptFile(
            (int) $session['user_id'],
            $path,
            (string) $session['original_name'],
            $maxBytes,
            $allowedKinds
        );

        // Adopted or refused, the session is done either way.
        self::discard($session);

        return $r['status'] === 'ok'
            ? ['status' => 'ok', 'id' => (int) $r['id']]
            : ['status' => 'error', 'message' => $r['message']];
    }

    /** Give up on an upload and free its space. */
    public static function abort(array $session): void
    {
        self::discard($session);
    }

    public static function received(array $session): int
    {
        return self::onDisk($session);
    }

    private static function discard(array $session): void
    {
        $path = self::partPath($session);
        if ($path !== null && is_file($path)) {
            @unlink($path);
        }
        Database::run('DELETE FROM media_upload_sessions WHERE id = ?', [(int) $session['id']]);
    }

    /** Drop abandoned uploads. Runs whenever a new one begins. */
    public static function purgeStale(): void
    {
        // Constant inlined: MariaDB takes no placeholder inside INTERVAL.
        $rows = Database::run(
            'SELECT * FROM media_upload_sessions
              WHERE updated_at < UTC_TIMESTAMP() - INTERVAL ' . self::STALE_HOURS . ' HOUR'
        )->fetchAll();
        foreach ($rows as $row) {
            self::discard($row);
        }
    }

    private static function enforceOpenLimit(int $userId): void
    {
        $rows = Database::run(
            'SELECT * FROM media_upload_sessions WHERE user_id = ? ORDER BY updated_at DESC',
            [$userId]
        )->fetchAll();
        foreach (array_slice($rows, self::MAX_OPEN_PER_USER - 1) as $row) {
            self::discard($row);
        }
    }
}
