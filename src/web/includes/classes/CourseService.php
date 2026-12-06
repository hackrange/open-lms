<?php
/**
 * Courses: creation, editing, and access decisions.
 *
 * Author: Tim Rice
 *
 * Callers must gate every course id with canManage() or canViewContent().
 */

declare(strict_types=1);

namespace Lms;

final class CourseService
{
    public static function getById(int $id): ?array
    {
        $row = Database::run('SELECT * FROM courses WHERE id = ?', [$id])->fetch();
        return $row ?: null;
    }

    public static function getBySlug(string $slug): ?array
    {
        $row = Database::run('SELECT * FROM courses WHERE slug = ?', [$slug])->fetch();
        return $row ?: null;
    }

    /** Resolve a course by its opaque public id, or null. */
    public static function getByPublicId(string $token): ?array
    {
        if (!preg_match('/^[0-9a-f]{32}$/', $token)) {
            return null;
        }
        $row = Database::run('SELECT * FROM courses WHERE public_id = ?', [$token])->fetch();
        return $row ?: null;
    }

    /** The course's opaque public id, generated on first use. Takes an id or a row. */
    public static function publicId(int|array $course): string
    {
        if (is_int($course)) {
            $course = self::getById($course);
            if ($course === null) {
                return '';
            }
        }
        $token = (string) ($course['public_id'] ?? '');
        if (!preg_match('/^[0-9a-f]{32}$/', $token)) {
            $token = bin2hex(random_bytes(16));
            Database::run('UPDATE courses SET public_id = ? WHERE id = ?', [$token, (int) $course['id']]);
        }
        return $token;
    }

    /**
     * Published courses for the catalog.
     *
     * @return array<int, array>
     */
    public static function listCatalog(): array
    {
        return Database::run(
            "SELECT * FROM courses WHERE status = 'published' ORDER BY sort_order, title"
        )->fetchAll();
    }

    /**
     * Every course, any status. Admin pickers only.
     *
     * @return array<int, array>
     */
    public static function listAll(): array
    {
        return Database::run('SELECT * FROM courses ORDER BY sort_order, title')->fetchAll();
    }

    /**
     * Courses the given user may manage.
     *
     * @return array<int, array>
     */
    public static function listManageable(int $userId): array
    {
        if (Acl::isAdmin($userId)) {
            return Database::run('SELECT * FROM courses ORDER BY sort_order, updated_at DESC')->fetchAll();
        }
        return Database::run(
            'SELECT c.* FROM courses c
             LEFT JOIN course_instructors ci ON ci.course_id = c.id AND ci.user_id = ?
             WHERE c.created_by = ? OR ci.user_id IS NOT NULL
             GROUP BY c.id
             ORDER BY c.sort_order, c.updated_at DESC',
            [$userId, $userId]
        )->fetchAll();
    }

    /**
     * Give every course a distinct rank, keeping the current display order.
     * updated_at is set to itself so re-ranking does not count as an edit.
     */
    private static function normalizeOrder(): void
    {
        $rows = Database::run('SELECT id, sort_order FROM courses ORDER BY sort_order, title')->fetchAll();
        $rank = 0;
        foreach ($rows as $row) {
            $rank++;
            if ((int) $row['sort_order'] === $rank) {
                continue;
            }
            Database::run(
                'UPDATE courses SET sort_order = ?, updated_at = updated_at WHERE id = ?',
                [$rank, (int) $row['id']]
            );
        }
    }

    /**
     * Move a course one place up or down within the list this user sees.
     * Caller must check canManage() first.
     */
    public static function move(int $userId, int $courseId, string $direction): void
    {
        if ($direction !== 'up' && $direction !== 'down') {
            return;
        }
        self::normalizeOrder();

        $list  = self::listManageable($userId);
        $index = null;
        foreach ($list as $i => $course) {
            if ((int) $course['id'] === $courseId) {
                $index = $i;
                break;
            }
        }
        if ($index === null) {
            return;
        }
        $swapWith = $direction === 'up' ? $index - 1 : $index + 1;
        if ($swapWith < 0 || $swapWith >= count($list)) {
            return;   // already at the end of the list
        }

        $a = $list[$index];
        $b = $list[$swapWith];
        Database::run(
            'UPDATE courses SET sort_order = ?, updated_at = updated_at WHERE id = ?',
            [(int) $b['sort_order'], (int) $a['id']]
        );
        Database::run(
            'UPDATE courses SET sort_order = ?, updated_at = updated_at WHERE id = ?',
            [(int) $a['sort_order'], (int) $b['id']]
        );
    }

    /** The course id showcased on the dashboard, or 0 when none is set. */
    public static function featuredId(): int
    {
        return (int) Settings::get('dashboard_featured_course', '0');
    }

    /** Showcase a course on the dashboard, or pass 0 to clear the banner. */
    public static function setFeatured(int $courseId): void
    {
        Settings::set('dashboard_featured_course', (string) max(0, $courseId));
    }

    /** Shown when a course has no closed-enrollment message of its own. */
    public const ENROLLMENT_CLOSED_DEFAULT =
        'Classes are full.  Open Enrollment will begin in the future.  Check back!';

    /** Whether the course is taking new people. A closed course stays in the catalog. */
    public static function enrollmentOpen(array $course): bool
    {
        return (int) ($course['enrollment_open'] ?? 1) === 1;
    }

    public static function enrollmentClosedMessage(array $course): string
    {
        $own = trim((string) ($course['enrollment_closed_message'] ?? ''));
        return $own !== '' ? $own : self::ENROLLMENT_CLOSED_DEFAULT;
    }

    public static function canManage(int $userId, array $course): bool
    {
        if (Acl::isAdmin($userId)) {
            return true;
        }
        if (!Acl::hasPermission($userId, 'course.edit')) {
            return false;
        }
        // Non-admins manage only courses they are assigned to; course.edit
        // alone grants nothing.
        $assigned = Database::run(
            'SELECT 1 FROM course_instructors WHERE course_id = ? AND user_id = ?',
            [(int) $course['id'], $userId]
        )->fetchColumn();
        return (bool) $assigned;
    }

    /**
     * Course ids a user may see in reports. Null = unrestricted (admins);
     * [] = nothing.
     *
     * @return int[]|null
     */
    public static function reportScope(int $userId): ?array
    {
        if (Acl::isAdmin($userId)) {
            return null;
        }
        return array_map(
            'intval',
            Database::run('SELECT course_id FROM course_instructors WHERE user_id = ?', [$userId])
                ->fetchAll(\PDO::FETCH_COLUMN)
        );
    }

    public static function canViewContent(int $userId, array $course): bool
    {
        // An instructor viewing as a student sees only courses the instructor
        // teaches, not the student's other courses.
        if (PHP_SAPI !== 'cli' && Impersonation::isReadOnly()
            && $userId === (int) ($_SESSION['user_id'] ?? 0)) {
            $actorId = (int) Impersonation::originalUserId();
            if (!self::canManage($actorId, $course)) {
                return false;
            }
        }
        if (self::canManage($userId, $course)) {
            return true;
        }
        // Drafts are for managers only, even if a learner is enrolled.
        if (($course['status'] ?? '') === 'draft') {
            return false;
        }
        // A published course open to all signed-in users needs no enrollment.
        if (($course['visibility'] ?? 'restricted') === 'all_users'
            && ($course['status'] ?? '') === 'published') {
            return true;
        }
        $courseId = (int) $course['id'];
        return EnrollmentService::isEnrolled($userId, $courseId)
            || GroupService::userInCourse($userId, $courseId);
    }

    public static function canPublish(int $userId): bool
    {
        return Acl::isAdmin($userId) || Acl::hasPermission($userId, 'course.publish');
    }

    public const TITLE_MAX = 255;
    public const SUMMARY_MAX = 500;
    /** TEXT columns hold 65,535 bytes. */
    public const TEXT_MAX_BYTES = 65535;

    /** The first problem with the course fields given, or null when they are valid. */
    public static function fieldsError(array $fields): ?string
    {
        foreach (['title', 'summary', 'description', 'enrollment_closed_message'] as $key) {
            if (isset($fields[$key]) && !is_string($fields[$key])) {
                return 'The course details must be text.';
            }
        }
        if (array_key_exists('title', $fields)) {
            $title = (string) $fields['title'];
            if (trim($title) === '') {
                return 'Enter a course title.';
            }
            if (mb_strlen($title) > self::TITLE_MAX) {
                return 'The course title is too long (' . self::TITLE_MAX . ' characters at most).';
            }
        }
        if (mb_strlen((string) ($fields['summary'] ?? '')) > self::SUMMARY_MAX) {
            return 'The summary is too long (' . self::SUMMARY_MAX . ' characters at most).';
        }
        if (strlen((string) ($fields['description'] ?? '')) > self::TEXT_MAX_BYTES) {
            return 'The description is too long (' . number_format(self::TEXT_MAX_BYTES) . ' bytes at most).';
        }
        if (strlen(trim((string) ($fields['enrollment_closed_message'] ?? ''))) > self::TEXT_MAX_BYTES) {
            return 'The enrollment closed message is too long (' . number_format(self::TEXT_MAX_BYTES) . ' bytes at most).';
        }
        return null;
    }

    /** A copy's title: the suffix is kept and the original shortened to fit. */
    public static function copyTitle(string $title, int $max = self::TITLE_MAX): string
    {
        $suffix = ' (copy)';
        return mb_substr($title, 0, $max - mb_strlen($suffix)) . $suffix;
    }

    public static function create(int $userId, string $title, string $summary): int
    {
        $problem = self::fieldsError(['title' => $title, 'summary' => $summary]);
        if ($problem !== null) {
            throw new \InvalidArgumentException($problem);
        }
        $slug = self::uniqueSlug($title);
        Database::run(
            'INSERT INTO courses (title, slug, summary, status, created_by) VALUES (?, ?, ?, "draft", ?)',
            [$title, $slug, $summary, $userId]
        );
        $id = (int) Database::pdo()->lastInsertId();
        // canManage() is assignment-only, so assign the creator.
        Database::run(
            'INSERT IGNORE INTO course_instructors (course_id, user_id, assigned_by) VALUES (?, ?, ?)',
            [$id, $userId, $userId]
        );
        AuditLog::record('course_create', $userId, 'course', $id, $title);
        return $id;
    }

    public static function update(int $userId, int $courseId, array $fields): void
    {
        $problem = self::fieldsError($fields + ['title' => '']);
        if ($problem !== null) {
            throw new \InvalidArgumentException($problem);
        }

        // Read before writing, to detect enrollment reopening below.
        $before  = self::getById($courseId) ?? [];
        $wasOpen = self::enrollmentOpen($before);

        // Publishing needs its own permission; without it the status is left
        // as it was. Unpublishing is always allowed.
        if (($fields['status'] ?? 'draft') === 'published'
            && ($before['status'] ?? 'draft') !== 'published'
            && !self::canPublish($userId)) {
            $fields['status'] = (string) ($before['status'] ?? 'draft');
            AuditLog::record('course_publish_refused', $userId, 'course', $courseId);
        }

        Database::run(
            'UPDATE courses SET title = ?, summary = ?, description = ?, status = ?, visibility = ?,
                    issues_certificate = ?, certificate_hours = ?, require_assessment_pass = ?,
                    allow_self_enroll = ?, allow_access_request = ?,
                    enrollment_open = ?, enrollment_closed_message = ?
             WHERE id = ?',
            [
                (string) $fields['title'],
                (string) ($fields['summary'] ?? ''),
                (string) ($fields['description'] ?? ''),
                in_array($fields['status'] ?? 'draft', ['draft', 'published', 'archived'], true)
                    ? $fields['status'] : 'draft',
                in_array($fields['visibility'] ?? 'restricted', ['restricted', 'all_users'], true)
                    ? $fields['visibility'] : 'restricted',
                !empty($fields['issues_certificate']) ? 1 : 0,
                self::normalizeHours($fields['certificate_hours'] ?? null),
                !empty($fields['require_assessment_pass']) ? 1 : 0,
                !empty($fields['allow_self_enroll']) ? 1 : 0,
                !empty($fields['allow_access_request']) ? 1 : 0,
                !empty($fields['enrollment_open']) ? 1 : 0,
                // Blank is stored as NULL: use the default wording.
                trim((string) ($fields['enrollment_closed_message'] ?? '')) === ''
                    ? null : trim((string) $fields['enrollment_closed_message']),
                $courseId,
            ]
        );
        AuditLog::record('course_update', $userId, 'course', $courseId);

        if (!$wasOpen && !empty($fields['enrollment_open'])) {
            $fresh = self::getById($courseId);
            if ($fresh !== null) {
                EnrollmentAlertService::notifyOpened($fresh);
            }
        }
    }

    /**
     * Credit hours as stored: a positive number with one decimal place, or
     * null when blank, unparseable, or out of range.
     */
    private static function normalizeHours(mixed $value): ?string
    {
        $raw = trim((string) ($value ?? ''));
        if ($raw === '' || !is_numeric($raw)) {
            return null;
        }
        $hours = round((float) $raw, 1);
        if ($hours <= 0 || $hours > 99999.9) {
            return null;
        }
        return number_format($hours, 1, '.', '');
    }

    /** Certificate hours for display, e.g. "8" or "1.5"; null when none. */
    public static function formatHours(mixed $value): ?string
    {
        $hours = self::normalizeHours($value);
        if ($hours === null) {
            return null;
        }
        return rtrim(rtrim($hours, '0'), '.');
    }

    public static function delete(int $userId, int $courseId): void
    {
        Database::run('DELETE FROM courses WHERE id = ?', [$courseId]);
        AuditLog::record('course_delete', $userId, 'course', $courseId);
    }

    /**
     * Media asset ids a course references: its cover plus lesson files.
     *
     * @return array<int, int>
     */
    public static function courseMediaIds(int $courseId): array
    {
        $ids = [];
        $cover = Database::run('SELECT cover_media_id FROM courses WHERE id = ?', [$courseId])->fetchColumn();
        if ($cover) {
            $ids[] = (int) $cover;
        }
        $assets = Database::run(
            'SELECT DISTINCT la.media_asset_id
             FROM lesson_assets la JOIN lessons l ON l.id = la.lesson_id
             WHERE l.course_id = ?',
            [$courseId]
        )->fetchAll(\PDO::FETCH_COLUMN);
        foreach ($assets as $m) {
            $ids[] = (int) $m;
        }
        return array_values(array_unique($ids));
    }

    private static function mediaReferencedElsewhere(int $mediaId): bool
    {
        if (Database::run('SELECT 1 FROM courses WHERE cover_media_id = ? LIMIT 1', [$mediaId])->fetchColumn()) {
            return true;
        }
        if (Database::run('SELECT 1 FROM lesson_assets WHERE media_asset_id = ? LIMIT 1', [$mediaId])->fetchColumn()) {
            return true;
        }
        // Media embedded in another lesson's text.
        return (bool) Database::run(
            'SELECT 1 FROM lesson_media_refs WHERE media_asset_id = ? LIMIT 1',
            [$mediaId]
        )->fetchColumn();
    }

    /** Delete a course and any media no other course still uses. */
    public static function deleteWithMedia(int $userId, int $courseId): void
    {
        $mediaIds = self::courseMediaIds($courseId);
        Database::run('DELETE FROM courses WHERE id = ?', [$courseId]); // cascades
        foreach ($mediaIds as $mid) {
            if (!self::mediaReferencedElsewhere($mid)) {
                MediaService::delete($mid, $userId);
            }
        }
        AuditLog::record('course_delete', $userId, 'course', $courseId, 'with media');
    }

    /**
     * Duplicate a course as a draft, with its own copies of every media asset.
     * Returns the new course id.
     */
    public static function duplicateWithMedia(int $userId, int $courseId): int
    {
        $course = self::getById($courseId);
        if ($course === null) {
            throw new \RuntimeException('Course not found.');
        }

        $newId = self::create($userId, self::copyTitle((string) $course['title']), (string) ($course['summary'] ?? ''));
        Database::run(
            'UPDATE courses SET description = ?, visibility = ?, issues_certificate = ?,
                    certificate_hours = ?, require_assessment_pass = ?, allow_self_enroll = ?,
                    allow_access_request = ?, enrollment_open = ?, enrollment_closed_message = ?
             WHERE id = ?',
            [
                (string) ($course['description'] ?? ''),
                $course['visibility'] ?? 'restricted',
                (int) ($course['issues_certificate'] ?? 1),
                self::normalizeHours($course['certificate_hours'] ?? null),
                (int) ($course['require_assessment_pass'] ?? 0),
                (int) ($course['allow_self_enroll'] ?? 0),
                (int) ($course['allow_access_request'] ?? 0),
                (int) ($course['enrollment_open'] ?? 1),
                $course['enrollment_closed_message'] ?? null,
                $newId,
            ]
        );

        AccessFormService::copyForm($course, $newId);

        // Copy each source asset once and reuse the copy.
        $map = [];
        $dup = static function (?int $mid) use (&$map, $userId): ?int {
            $mid = (int) $mid;
            if ($mid <= 0) {
                return null;
            }
            if (!array_key_exists($mid, $map)) {
                $map[$mid] = MediaService::duplicate($mid, $userId);
            }
            return $map[$mid];
        };

        if (!empty($course['cover_media_id'])) {
            $newCover = $dup((int) $course['cover_media_id']);
            if ($newCover !== null) {
                self::setCover($newId, $newCover);
            }
        }

        $lessonMap = [];
        foreach (ChapterService::listByCourse($courseId) as $chapter) {
            $newChId = ChapterService::create($newId, (string) $chapter['title']);
            ChapterService::setDrip($newChId, (int) ($chapter['drip_days'] ?? 0));

            foreach (LessonService::listByChapter((int) $chapter['id']) as $lesson) {
                $content = json_decode((string) ($lesson['content'] ?? ''), true);
                $content = is_array($content) ? $content : [];
                if (isset($content['media_id'])) {
                    $content['media_id'] = $dup((int) $content['media_id']) ?? 0;
                }
                if (!empty($content['captions_media_id'])) {
                    $content['captions_media_id'] = $dup((int) $content['captions_media_id']) ?? 0;
                }
                if (isset($content['media_ids']) && is_array($content['media_ids'])) {
                    $content['media_ids'] = array_values(array_filter(
                        array_map(static fn ($m) => $dup((int) $m), $content['media_ids'])
                    ));
                }
                $newLessonId = LessonService::createWithContent(
                    $newChId, $newId, trim((string) $lesson['title']) === '' ? 'Untitled lesson' : (string) $lesson['title'], (string) $lesson['lesson_type'], $content
                );
                $lessonMap[(int) $lesson['id']] = $newLessonId;
                AssessmentService::copyQuestions((int) $lesson['id'], $newLessonId);
                $assets = Database::run(
                    'SELECT la.media_asset_id FROM lesson_assets la
                       JOIN media_assets m ON m.id = la.media_asset_id
                      WHERE la.lesson_id = ? AND m.lesson_pdf_for IS NULL
                      ORDER BY la.position',
                    [(int) $lesson['id']]
                )->fetchAll(\PDO::FETCH_COLUMN);
                $newAssets = [];
                foreach ($assets as $a) {
                    $na = $dup((int) $a);
                    if ($na !== null) {
                        $newAssets[] = $na;
                    }
                }
                if ($newAssets !== []) {
                    MediaService::setLessonMedia($newLessonId, $newAssets);
                }
            }
        }

        AssessmentService::remapStudyLinks($lessonMap);

        Database::run(
            'INSERT INTO course_glossary (course_id, term, aliases, definition, created_by)
             SELECT ?, term, aliases, definition, ? FROM course_glossary WHERE course_id = ?',
            [$newId, $userId, $courseId]
        );

        AuditLog::record('course_duplicate', $userId, 'course', $newId, 'from ' . $courseId);
        return $newId;
    }

    public static function setCover(int $courseId, ?int $mediaId): void
    {
        Database::run('UPDATE courses SET cover_media_id = ? WHERE id = ?', [$mediaId, $courseId]);
    }

    private static function uniqueSlug(string $title): string
    {
        $base = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($title)) ?? '', '-');
        if ($base === '') {
            $base = 'course';
        }
        // Leaves room in the 255-character column for the numeric suffix.
        $base = substr($base, 0, 240);
        $slug = $base;
        $n = 1;
        while (Database::run('SELECT 1 FROM courses WHERE slug = ?', [$slug])->fetchColumn()) {
            $slug = $base . '-' . (++$n);
        }
        return $slug;
    }
}
