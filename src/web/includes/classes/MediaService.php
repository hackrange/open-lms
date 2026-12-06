<?php
/**
 * Media assets: upload, listing, access control, and streaming.
 *
 * Author: Tim Rice
 *
 * Files live outside the web root under random names and are served only
 * through stream(), after the caller checks access. The client never supplies
 * a filename.
 */

declare(strict_types=1);

namespace Lms;

final class MediaService
{
    /** Accepted MIME types mapped to a storage kind. */
    private const KINDS = [
        'video/mp4'        => 'video',
        'video/webm'       => 'video',
        'video/ogg'        => 'video',
        'audio/mpeg'       => 'audio',
        'audio/mp4'        => 'audio',
        'audio/ogg'        => 'audio',
        'audio/wav'        => 'audio',
        'audio/x-wav'      => 'audio',
        'text/vtt'         => 'caption',
        'application/pdf'  => 'pdf',
        'image/png'        => 'image',
        'image/jpeg'       => 'image',
        'image/gif'        => 'image',
        'image/webp'       => 'image',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'presentation',
        'application/vnd.ms-powerpoint' => 'presentation',
        'application/vnd.oasis.opendocument.presentation' => 'presentation',
        'application/zip'  => 'file',
        'text/plain'       => 'file',
        'text/csv'         => 'file',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'file',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'file',
    ];

    /** Caption languages, BCP 47 tag => English name. The tag becomes the track's srclang. */
    public const CAPTION_LANGUAGES = [
        'en'      => 'English',
        'en-GB'   => 'English (United Kingdom)',
        'es'      => 'Spanish',
        'es-419'  => 'Spanish (Latin America)',
        'fr'      => 'French',
        'fr-CA'   => 'French (Canada)',
        'de'      => 'German',
        'it'      => 'Italian',
        'pt'      => 'Portuguese',
        'pt-BR'   => 'Portuguese (Brazil)',
        'nl'      => 'Dutch',
        'sv'      => 'Swedish',
        'no'      => 'Norwegian',
        'da'      => 'Danish',
        'fi'      => 'Finnish',
        'pl'      => 'Polish',
        'cs'      => 'Czech',
        'ro'      => 'Romanian',
        'hu'      => 'Hungarian',
        'el'      => 'Greek',
        'ru'      => 'Russian',
        'uk'      => 'Ukrainian',
        'tr'      => 'Turkish',
        'ar'      => 'Arabic',
        'he'      => 'Hebrew',
        'fa'      => 'Persian',
        'hi'      => 'Hindi',
        'bn'      => 'Bengali',
        'ur'      => 'Urdu',
        'zh-Hans' => 'Chinese (Simplified)',
        'zh-Hant' => 'Chinese (Traditional)',
        'ja'      => 'Japanese',
        'ko'      => 'Korean',
        'vi'      => 'Vietnamese',
        'th'      => 'Thai',
        'id'      => 'Indonesian',
        'ms'      => 'Malay',
        'tl'      => 'Tagalog',
        'sw'      => 'Swahili',
    ];

    /** Normalize a posted caption language to a listed tag; unknown falls back to English. */
    public static function captionLanguage(string $code): string
    {
        $code = trim($code);
        foreach (array_keys(self::CAPTION_LANGUAGES) as $tag) {
            if (strcasecmp($tag, $code) === 0) {
                return $tag;
            }
        }
        return 'en';
    }

    private static function dir(): string
    {
        return rtrim((string) Config::get('app.media_path', '/persistent/images'), '/');
    }

    public static function getById(int $id): ?array
    {
        $row = Database::run('SELECT * FROM media_assets WHERE id = ?', [$id])->fetch();
        return $row ?: null;
    }

    /** Resolve a media asset by its opaque public id, or null. */
    public static function getByPublicId(string $token): ?array
    {
        if (!preg_match('/^[0-9a-f]{32}$/', $token)) {
            return null;
        }
        $row = Database::run('SELECT * FROM media_assets WHERE public_id = ?', [$token])->fetch();
        return $row ?: null;
    }

    /** The asset's opaque public id, generated on first use. Takes an id or a row; '' for none. */
    public static function publicId(int|array $media): string
    {
        if (is_int($media)) {
            if ($media <= 0) {
                return '';
            }
            $media = self::getById($media);
            if ($media === null) {
                return '';
            }
        }
        $token = (string) ($media['public_id'] ?? '');
        if (!preg_match('/^[0-9a-f]{32}$/', $token)) {
            // The row passed in may be stale; never replace an id already issued.
            Database::run(
                "UPDATE media_assets SET public_id = ? WHERE id = ? AND (public_id IS NULL OR public_id = '')",
                [bin2hex(random_bytes(16)), (int) $media['id']]
            );
            $token = (string) Database::run('SELECT public_id FROM media_assets WHERE id = ?', [(int) $media['id']])->fetchColumn();
        }
        return $token;
    }

    /** Absolute path to the stored file for a media row. */
    public static function path(array $media): string
    {
        return self::dir() . '/' . (string) $media['stored_name'];
    }

    /**
     * Administrators and the uploader only. media.manage alone is not enough:
     * every instructor holds it.
     */
    public static function canManage(int $userId, int $mediaId): bool
    {
        if (Acl::isAdmin($userId)) {
            return true;
        }
        $owner = Database::run('SELECT uploaded_by FROM media_assets WHERE id = ?', [$mediaId])->fetchColumn();
        return $owner !== false && (int) $owner === $userId;
    }

    /**
     * The library as one user may see it: everything for an administrator,
     * otherwise their uploads plus media in the courses they teach.
     *
     * @return array<int, array>
     */
    public static function listFor(int $userId): array
    {
        if (Acl::isAdmin($userId)) {
            return self::listAll();
        }
        return Database::run(
            'SELECT DISTINCT m.* FROM media_assets m
             LEFT JOIN lesson_assets la ON la.media_asset_id = m.id
             LEFT JOIN lessons l ON l.id = la.lesson_id
             LEFT JOIN course_instructors ci ON ci.course_id = l.course_id AND ci.user_id = ?
             WHERE m.uploaded_by = ? OR ci.user_id IS NOT NULL
             ORDER BY m.created_at DESC',
            [$userId, $userId]
        )->fetchAll();
    }

    /** Delete the file and the database row. */
    public static function delete(int $id, int $actorId): void
    {
        $media = self::getById($id);
        if ($media === null) {
            return;
        }
        $path = self::path($media);
        if (is_file($path)) {
            @unlink($path);
        }
        Database::run('DELETE FROM media_assets WHERE id = ?', [$id]);
        AuditLog::record('media_delete', $actorId, 'media', $id, (string) $media['original_name']);
    }

    /** Change the display name, also used as the download filename. No-op on a blank name. */
    public static function rename(int $id, string $name, int $actorId): void
    {
        $name = trim($name);
        if ($name === '' || self::getById($id) === null) {
            return;
        }
        $name = mb_substr($name, 0, 255);
        Database::run('UPDATE media_assets SET original_name = ? WHERE id = ?', [$name, $id]);
        AuditLog::record('media_rename', $actorId, 'media', $id, $name);
    }

    /** How many distinct lessons currently attach this asset. */
    public static function usageCount(int $id): int
    {
        return (int) Database::run(
            'SELECT COUNT(DISTINCT lesson_id) FROM lesson_assets WHERE media_asset_id = ?',
            [$id]
        )->fetchColumn();
    }

    /**
     * Usage counts for the whole library in one query: media id => lesson count.
     *
     * @return array<int, int>
     */
    public static function usageCounts(): array
    {
        $map = [];
        foreach (Database::run(
            'SELECT media_asset_id, COUNT(DISTINCT lesson_id) c FROM lesson_assets GROUP BY media_asset_id'
        )->fetchAll() as $r) {
            $map[(int) $r['media_asset_id']] = (int) $r['c'];
        }
        return $map;
    }

    /**
     * Assets attached to any lesson in a course, newest first.
     *
     * @return array<int, array>
     */
    public static function listByCourse(int $courseId): array
    {
        return Database::run(
            'SELECT DISTINCT m.* FROM media_assets m
             JOIN lesson_assets la ON la.media_asset_id = m.id
             JOIN lessons l ON l.id = la.lesson_id
             WHERE l.course_id = ?
             ORDER BY m.created_at DESC',
            [$courseId]
        )->fetchAll();
    }

    /** Copy an asset to a new file and row. Returns the new id, or null on failure. */
    public static function duplicate(int $id, int $actorId): ?int
    {
        $media = self::getById($id);
        if ($media === null) {
            return null;
        }
        $src = self::path($media);
        if (!is_file($src)) {
            return null;
        }
        $dir = self::dir();
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        $ext    = (string) (strrchr((string) $media['stored_name'], '.') ?: '');
        $stored = bin2hex(random_bytes(16)) . $ext;
        $dest   = $dir . '/' . $stored;
        if (!@copy($src, $dest)) {
            return null;
        }
        @chmod($dest, 0640);
        Database::run(
            'INSERT INTO media_assets (stored_name, original_name, mime_type, kind, size_bytes, sha256, uploaded_by)
             VALUES (?, ?, ?, ?, ?, ?, ?)',
            [
                $stored,
                $media['original_name'],
                $media['mime_type'],
                $media['kind'],
                $media['size_bytes'],
                $media['sha256'],
                $actorId,
            ]
        );
        return (int) Database::pdo()->lastInsertId();
    }

    /**
     * @return array<int, array>
     */
    public static function listAll(): array
    {
        return Database::run('SELECT * FROM media_assets ORDER BY created_at DESC')->fetchAll();
    }

    /**
     * Add a link asset. It has no file; /media.php redirects an authorized
     * user to the URL.
     *
     * @return array{status:string, message:string, id?:int}
     */
    public static function addLink(int $userId, string $url, string $title): array
    {
        $url   = trim($url);
        $title = trim($title);
        if ($url === '') {
            return ['status' => 'error', 'message' => 'A URL is required.'];
        }
        if (mb_strlen($url) > 2048) {
            return ['status' => 'error', 'message' => 'That URL is too long.'];
        }
        $parts  = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if ($parts === false || !in_array($scheme, ['http', 'https'], true) || empty($parts['host'])) {
            return ['status' => 'error', 'message' => 'Enter a full http or https link, for example https://example.com/guide.pdf.'];
        }
        if ($title === '') {
            $title = (string) $parts['host'] . (string) ($parts['path'] ?? '');
        }
        $title  = mb_substr($title, 0, 255);
        $stored = bin2hex(random_bytes(16)) . '.link';
        $public = bin2hex(random_bytes(16));

        Database::run(
            'INSERT INTO media_assets
                 (stored_name, original_name, mime_type, kind, size_bytes, sha256, external_url, uploaded_by, public_id)
             VALUES (?, ?, ?, ?, 0, NULL, ?, ?, ?)',
            [$stored, $title, 'text/uri-list', 'link', $url, $userId, $public]
        );
        $id = (int) Database::pdo()->lastInsertId();
        AuditLog::record('media_link_add', $userId, 'media', $id, $url);
        return ['status' => 'ok', 'message' => 'Link added.', 'id' => $id];
    }

    /** The validated external URL for a link asset, or null if not a valid link. */
    public static function externalUrl(array $media): ?string
    {
        if (($media['kind'] ?? '') !== 'link') {
            return null;
        }
        $url    = trim((string) ($media['external_url'] ?? ''));
        $scheme = strtolower((string) (parse_url($url, PHP_URL_SCHEME) ?: ''));
        return in_array($scheme, ['http', 'https'], true) ? $url : null;
    }

    /** Default upload ceiling (3 GB). */
    public const MAX_UPLOAD_BYTES = 3221225472;

    /**
     * @param array{name?:string,type?:string,tmp_name?:string,error?:int,size?:int} $file
     * @param int|null        $maxBytes     reject uploads larger than this (null = default cap)
     * @param array<int,string>|null $allowedKinds  restrict to these media kinds (null = any allowed kind)
     * @return array{status:string, message:string, id?:int}
     */
    public static function upload(int $userId, array $file, ?int $maxBytes = null, ?array $allowedKinds = null): array
    {
        $maxBytes ??= self::MAX_UPLOAD_BYTES;
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            return ['status' => 'error', 'message' => 'Upload failed.'];
        }
        $tmp = (string) ($file['tmp_name'] ?? '');
        if (!is_uploaded_file($tmp)) {
            return ['status' => 'error', 'message' => 'Invalid upload.'];
        }
        // $file['size'] is the byte count PHP actually received.
        if ((int) ($file['size'] ?? 0) > $maxBytes) {
            return ['status' => 'error', 'message' => self::tooLargeMessage($maxBytes)];
        }

        return self::ingest($userId, $tmp, (string) ($file['name'] ?? 'file'), $maxBytes, $allowedKinds, true);
    }

    /**
     * Take a file the server itself assembled into the library, through the
     * same ingest() checks as an upload. $path must never be client-supplied.
     *
     * @param array<int,string>|null $allowedKinds
     * @return array{status:string, message:string, id?:int}
     */
    public static function adoptFile(
        int $userId,
        string $path,
        string $originalName,
        ?int $maxBytes = null,
        ?array $allowedKinds = null
    ): array {
        $maxBytes ??= self::MAX_UPLOAD_BYTES;
        if (!is_file($path)) {
            return ['status' => 'error', 'message' => 'The uploaded file is no longer on the server.'];
        }
        if ((int) filesize($path) > $maxBytes) {
            return ['status' => 'error', 'message' => self::tooLargeMessage($maxBytes)];
        }

        return self::ingest($userId, $path, $originalName, $maxBytes, $allowedKinds, false);
    }

    private static function tooLargeMessage(int $maxBytes): string
    {
        return 'File is too large (limit ' . (int) round($maxBytes / 1048576) . ' MB).';
    }

    /**
     * Sniff the type, accept only a known kind, store the file under a random
     * name, and register the row.
     *
     * @param bool $wasUploaded true for a PHP upload (move_uploaded_file), false
     *                          for a file this application assembled itself
     * @param array<int,string>|null $allowedKinds
     * @return array{status:string, message:string, id?:int}
     */
    private static function ingest(
        int $userId,
        string $tmp,
        string $name,
        int $maxBytes,
        ?array $allowedKinds,
        bool $wasUploaded
    ): array {
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime  = (string) $finfo->file($tmp);

        // libmagic reports a .vtt as text/vtt or text/plain; accept either only
        // after the WEBVTT signature is confirmed.
        if ($mime === 'text/vtt' || ($mime === 'text/plain' && preg_match('/\.vtt$/i', $name))) {
            if (!self::looksLikeWebVtt($tmp)) {
                return ['status' => 'error', 'message' => 'That is not a WebVTT file (it must start with WEBVTT).'];
            }
            $mime = 'text/vtt';
        }

        if (!isset(self::KINDS[$mime])) {
            return ['status' => 'error', 'message' => 'Unsupported file type (' . $mime . ').'];
        }
        $kind = self::KINDS[$mime];
        if ($allowedKinds !== null && !in_array($kind, $allowedKinds, true)) {
            return ['status' => 'error', 'message' => 'That kind of file is not allowed here.'];
        }

        $dir = self::dir();
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        $ext    = self::extensionFor($mime);
        $stored = bin2hex(random_bytes(16)) . $ext;
        $dest   = $dir . '/' . $stored;

        if ($wasUploaded) {
            $moved = move_uploaded_file($tmp, $dest);
        } else {
            // Normally a rename; the copy covers a part file on another filesystem.
            $moved = @rename($tmp, $dest);
            if (!$moved && @copy($tmp, $dest)) {
                @unlink($tmp);
                $moved = true;
            }
        }
        if (!$moved) {
            return ['status' => 'error', 'message' => 'Could not store the file.'];
        }
        @chmod($dest, 0640);
        // Defense in depth: recheck the stored size against the cap.
        if ((int) filesize($dest) > $maxBytes) {
            @unlink($dest);
            return ['status' => 'error', 'message' => self::tooLargeMessage($maxBytes)];
        }

        Database::run(
            'INSERT INTO media_assets (stored_name, original_name, mime_type, kind, size_bytes, sha256, uploaded_by)
             VALUES (?, ?, ?, ?, ?, ?, ?)',
            [
                $stored,
                substr($name !== '' ? $name : 'file', 0, 255),
                $mime,
                $kind,
                (int) filesize($dest),
                hash_file('sha256', $dest),
                $userId,
            ]
        );
        $id = (int) Database::pdo()->lastInsertId();
        AuditLog::record('media_upload', $userId, 'media', $id, $mime);
        return ['status' => 'ok', 'message' => 'Uploaded.', 'id' => $id];
    }

    /**
     * Whether a user may attach this asset to a lesson: it must be their own
     * upload or already used in a course they are assigned to.
     */
    public static function canAttach(int $userId, int $mediaId): bool
    {
        if ($mediaId <= 0) {
            return false;
        }
        // Check existence before the admin shortcut: a stale id would fail the
        // foreign key on insert.
        $row = Database::run('SELECT uploaded_by FROM media_assets WHERE id = ?', [$mediaId])->fetch();
        if (!$row) {
            return false;
        }
        if (Acl::isAdmin($userId)) {
            return true;
        }
        if ((int) ($row['uploaded_by'] ?? 0) === $userId) {
            return true;
        }
        // Already attached to a lesson in a course the user is an instructor of.
        return (bool) Database::run(
            'SELECT 1 FROM lesson_assets la
             JOIN lessons l ON l.id = la.lesson_id
             JOIN course_instructors ci ON ci.course_id = l.course_id AND ci.user_id = ?
             WHERE la.media_asset_id = ? LIMIT 1',
            [$userId, $mediaId]
        )->fetchColumn();
    }

    /**
     * Whether the user may view this asset: admin, uploader, or a member of a
     * course that references it.
     */
    public static function canAccess(int $userId, array $media): bool
    {
        if (Acl::isAdmin($userId)) {
            return true;
        }
        if ((int) ($media['uploaded_by'] ?? 0) === $userId) {
            return true;
        }
        $mediaId = (int) $media['id'];

        // Course cover images.
        $coverCourses = Database::run(
            'SELECT id, status FROM courses WHERE cover_media_id = ?',
            [$mediaId]
        )->fetchAll();
        foreach ($coverCourses as $c) {
            if ($c['status'] === 'published') {
                return true;
            }
            $course = CourseService::getById((int) $c['id']);
            if ($course && CourseService::canViewContent($userId, $course)) {
                return true;
            }
        }

        // Media attached to lessons, or referenced by a lesson's content. A
        // learner needs a published lesson they can open (chapter released);
        // draft or locked lessons are for managers.
        $links = Database::run(
            'SELECT l.id, l.course_id, l.chapter_id, l.status, 0 AS by_reference FROM lesson_assets la
             JOIN lessons l ON l.id = la.lesson_id
             WHERE la.media_asset_id = ?
             UNION ALL
             SELECT l.id, l.course_id, l.chapter_id, l.status, 1 AS by_reference FROM lesson_media_refs r
             JOIN lessons l ON l.id = r.lesson_id
             WHERE r.media_asset_id = ?
             ORDER BY by_reference, course_id',
            [$mediaId, $mediaId]
        )->fetchAll();
        $courses = [];
        foreach ($links as $link) {
            $cid = (int) $link['course_id'];
            if (!array_key_exists($cid, $courses)) {
                $course = CourseService::getById($cid);
                $courses[$cid] = $course ? [
                    'manage' => CourseService::canManage($userId, $course),
                    'view'   => CourseService::canViewContent($userId, $course),
                ] : null;
            }
            $acc = $courses[$cid];
            if ($acc === null) {
                continue;
            }
            $allowed = $acc['manage'] || ($acc['view'] && $link['status'] === 'published'
                && DripService::lessonUnlocked($userId, $link));
            if (!$allowed) {
                continue;
            }
            // The index can be stale: the lesson must still reference the file.
            if ((int) $link['by_reference'] === 1 && !self::lessonReferences((int) $link['id'], $media)) {
                continue;
            }
            return true;
        }

        // Assessment answers: only the submitter or a course manager.
        $answer = Database::run(
            'SELECT s.user_id, s.course_id FROM assessment_answers a
             JOIN assessment_submissions s ON s.id = a.submission_id
             WHERE a.answer_media_id = ? LIMIT 1',
            [$mediaId]
        )->fetch();
        if ($answer) {
            if ((int) $answer['user_id'] === $userId) {
                return true;
            }
            $course = CourseService::getById((int) $answer['course_id']);
            if ($course && CourseService::canManage($userId, $course)) {
                return true;
            }
        }

        return false;
    }

    /** How a lesson's content points at a media file: the /media.php address with its public id. */
    private const REFERENCE_PATTERN = '~media\.php\?c=([0-9a-f]{32})(?![0-9a-f])~';

    /** Most media references indexed for one lesson. */
    private const MAX_LESSON_REFS = 500;

    /** Whether the lesson's stored content references this asset right now. */
    private static function lessonReferences(int $lessonId, array $media): bool
    {
        $token = (string) ($media['public_id'] ?? '');
        if (!preg_match('/^[0-9a-f]{32}$/', $token)) {
            return false;
        }
        return (bool) Database::run(
            'SELECT 1 FROM lessons WHERE id = ? AND content LIKE ?',
            [$lessonId, '%media.php?c=' . $token . '%']
        )->fetchColumn();
    }

    /**
     * Refresh the index of media a lesson's content references. Call it where
     * a lesson is opened; $content is the lesson's stored content column.
     */
    public static function syncLessonRefs(int $lessonId, string $content): void
    {
        if ($lessonId <= 0) {
            return;
        }
        $want = [];
        if (preg_match_all(self::REFERENCE_PATTERN, $content, $m)) {
            $tokens = array_slice(array_values(array_unique($m[1])), 0, self::MAX_LESSON_REFS);
            $in     = implode(',', array_fill(0, count($tokens), '?'));
            $want   = array_map('intval', Database::run(
                "SELECT id FROM media_assets WHERE public_id IN ({$in})",
                $tokens
            )->fetchAll(\PDO::FETCH_COLUMN));
        }
        $have = array_map('intval', Database::run(
            'SELECT media_asset_id FROM lesson_media_refs WHERE lesson_id = ?',
            [$lessonId]
        )->fetchAll(\PDO::FETCH_COLUMN));

        foreach (array_diff($have, $want) as $mediaId) {
            Database::run(
                'DELETE FROM lesson_media_refs WHERE lesson_id = ? AND media_asset_id = ?',
                [$lessonId, $mediaId]
            );
        }
        foreach (array_diff($want, $have) as $mediaId) {
            Database::run(
                'INSERT IGNORE INTO lesson_media_refs (lesson_id, media_asset_id) VALUES (?, ?)',
                [$lessonId, $mediaId]
            );
        }
    }

    /** Stream an asset with byte-range support. The caller must check access first. */
    public static function stream(array $media, bool $forceDownload = false): void
    {
        self::streamPath(
            self::dir() . '/' . basename((string) $media['stored_name']),
            (string) $media['mime_type'],
            (string) $media['original_name'],
            $forceDownload
        );
    }

    /** Stream any file the caller has already authorized, with byte-range support. */
    public static function streamPath(string $path, string $mime, string $downloadName, bool $forceDownload = false): void
    {
        if (!is_file($path)) {
            http_response_code(404);
            exit;
        }
        // Release the session lock first, or a long video stream blocks every
        // other request from the same user.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        $size = filesize($path);

        // Allow same-origin embedding (a PDF in an iframe); overrides the app default.
        header("Content-Security-Policy: frame-ancestors 'self'");
        header('X-Frame-Options: SAMEORIGIN');

        header('Content-Type: ' . $mime);
        header('X-Content-Type-Options: nosniff');
        header('Accept-Ranges: bytes');
        $disposition = $forceDownload ? 'attachment' : 'inline';
        $name = preg_replace('/[^A-Za-z0-9._-]/', '_', $downloadName) ?? 'file';
        header('Content-Disposition: ' . $disposition . '; filename="' . $name . '"');

        $start = 0;
        $end   = $size - 1;
        if (isset($_SERVER['HTTP_RANGE']) && preg_match('/bytes=(\d*)-(\d*)/', $_SERVER['HTTP_RANGE'], $m)) {
            if ($m[1] !== '') {
                $start = (int) $m[1];
            }
            if ($m[2] !== '') {
                $end = (int) $m[2];
            }
            if ($start > $end || $start >= $size) {
                header('Content-Range: bytes */' . $size);
                http_response_code(416);
                exit;
            }
            http_response_code(206);
            header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
        }

        header('Content-Length: ' . (string) ($end - $start + 1));

        $fp = fopen($path, 'rb');
        if ($fp === false) {
            http_response_code(500);
            exit;
        }
        fseek($fp, $start);
        $remaining = $end - $start + 1;
        while ($remaining > 0 && !feof($fp)) {
            $chunk = fread($fp, (int) min(8192, $remaining));
            if ($chunk === false) {
                break;
            }
            echo $chunk;
            $remaining -= strlen($chunk);
            flush();
        }
        fclose($fp);
        exit;
    }

    /** Whether a file opens with the WEBVTT signature (a UTF-8 BOM is allowed). */
    private static function looksLikeWebVtt(string $path): bool
    {
        $head = (string) @file_get_contents($path, false, null, 0, 16);
        if (str_starts_with($head, "\xEF\xBB\xBF")) {
            $head = substr($head, 3);
        }
        return str_starts_with($head, 'WEBVTT');
    }

    /**
     * Library assets of the given kinds, newest first, for an editor picker.
     *
     * @param array<int,string> $kinds
     * @return array<int, array>
     */
    public static function listByKinds(array $kinds, int $userId): array
    {
        $kinds = array_values(array_intersect($kinds, array_values(self::KINDS)));
        if ($kinds === [] || $userId <= 0) {
            return [];
        }
        // Same visibility as the media library: own uploads and files in courses the user teaches.
        $rows = array_filter(
            self::listFor($userId),
            static fn (array $m): bool => in_array($m['kind'], $kinds, true)
        );
        usort($rows, static fn (array $x, array $y): int => (int) $y['id'] <=> (int) $x['id']);
        return $rows;
    }

    /**
     * Caption tracks in the library, newest first, for a lesson editor picker.
     *
     * @return array<int, array>
     */
    public static function listCaptions(int $userId): array
    {
        return self::listByKinds(['caption'], $userId);
    }

    /** The media kinds a lesson can carry as a downloadable attachment. */
    public const ATTACHMENT_KINDS = ['pdf', 'file'];

    private static function extensionFor(string $mime): string
    {
        $map = [
            'video/mp4' => '.mp4', 'video/webm' => '.webm', 'video/ogg' => '.ogv',
            'audio/mpeg' => '.mp3', 'audio/mp4' => '.m4a', 'audio/ogg' => '.oga',
            'audio/wav' => '.wav', 'audio/x-wav' => '.wav',
            'text/vtt' => '.vtt',
            'application/pdf' => '.pdf',
            'image/png' => '.png', 'image/jpeg' => '.jpg', 'image/gif' => '.gif', 'image/webp' => '.webp',
            'application/vnd.openxmlformats-officedocument.presentationml.presentation' => '.pptx',
            'application/vnd.ms-powerpoint' => '.ppt',
            'application/vnd.oasis.opendocument.presentation' => '.odp',
            'application/zip' => '.zip', 'text/plain' => '.txt', 'text/csv' => '.csv',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => '.docx',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => '.xlsx',
        ];
        return $map[$mime] ?? '';
    }

    /**
     * Whether a media asset still exists. Check before any lesson_assets write:
     * a stale id fails the foreign key.
     */
    public static function exists(int $mediaId): bool
    {
        if ($mediaId <= 0) {
            return false;
        }
        return (bool) Database::run('SELECT 1 FROM media_assets WHERE id = ?', [$mediaId])->fetchColumn();
    }

    /**
     * Replace the media attached to a lesson.
     *
     * @param int[] $mediaIds
     */
    public static function setLessonMedia(int $lessonId, array $mediaIds): void
    {
        Database::run('DELETE FROM lesson_assets WHERE lesson_id = ?', [$lessonId]);
        $pos = 0;
        foreach ($mediaIds as $mid) {
            if ((int) $mid <= 0 || !self::exists((int) $mid)) {
                continue;
            }
            Database::run(
                'INSERT INTO lesson_assets (lesson_id, media_asset_id, position) VALUES (?, ?, ?)',
                [$lessonId, (int) $mid, $pos++]
            );
        }
    }

    /** Add one asset to a lesson without disturbing what is already attached. */
    public static function attachToLesson(int $lessonId, int $mediaId): void
    {
        if ($lessonId <= 0 || $mediaId <= 0 || !self::exists($mediaId)) {
            return;
        }
        $already = Database::run(
            'SELECT 1 FROM lesson_assets WHERE lesson_id = ? AND media_asset_id = ? LIMIT 1',
            [$lessonId, $mediaId]
        )->fetchColumn();
        if ($already) {
            return;
        }
        $next = (int) Database::run(
            'SELECT COALESCE(MAX(position), -1) + 1 FROM lesson_assets WHERE lesson_id = ?',
            [$lessonId]
        )->fetchColumn();
        Database::run(
            'INSERT INTO lesson_assets (lesson_id, media_asset_id, position) VALUES (?, ?, ?)',
            [$lessonId, $mediaId, $next]
        );
    }

    /**
     * Downloadable resources attached to a lesson (PDFs and files) in attach
     * order, excluding its primary media.
     *
     * @return array<int, array>
     */
    public static function lessonDownloads(int $lessonId): array
    {
        return Database::run(
            "SELECT m.* FROM lesson_assets la
             JOIN media_assets m ON m.id = la.media_asset_id
             WHERE la.lesson_id = ? AND m.kind IN ('pdf', 'file')
             ORDER BY la.position, m.id",
            [$lessonId]
        )->fetchAll();
    }
}
