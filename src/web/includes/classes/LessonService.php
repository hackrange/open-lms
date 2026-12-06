<?php
/**
 * Lessons and per-user progress.
 *
 * Author: Tim Rice
 *
 * Type-specific data is stored as JSON in lessons.content.
 */

declare(strict_types=1);

namespace Lms;

final class LessonService
{
    /** All lesson types the platform models. */
    public const TYPES = [
        'video'        => 'Video',
        'text'         => 'Text',
        'pdf'          => 'PDF',
        'audio'        => 'Audio',
        'download'     => 'Download',
        'multimedia'   => 'Multimedia',
        'presentation' => 'Presentation',
        'quiz'         => 'Quiz',
        'survey'       => 'Survey',
        'assignment'   => 'Assignment',
        'exam'         => 'Exam',
        'guacamole'    => 'Live Lab',
        'rhel_exam'    => 'RHEL Exam',
        'meetup'       => 'Meetup',
    ];

    /** Types with a working editor and renderer. */
    public const AVAILABLE_TYPES = [
        'video', 'text', 'pdf', 'audio', 'download', 'multimedia', 'presentation',
        'quiz', 'survey', 'assignment', 'exam', 'guacamole', 'rhel_exam', 'meetup',
    ];

    public static function getById(int $id): ?array
    {
        $row = Database::run('SELECT * FROM lessons WHERE id = ?', [$id])->fetch();
        return $row ?: null;
    }

    /** Resolve a lesson by its opaque public id, or null. */
    public static function getByPublicId(string $token): ?array
    {
        if (!preg_match('/^[0-9a-f]{32}$/', $token)) {
            return null;
        }
        $row = Database::run('SELECT * FROM lessons WHERE public_id = ?', [$token])->fetch();
        return $row ?: null;
    }

    /** The lesson's opaque public id, generated on first use. Takes an id or a row. */
    public static function publicId(int|array $lesson): string
    {
        if (is_int($lesson)) {
            $lesson = self::getById($lesson);
            if ($lesson === null) {
                return '';
            }
        }
        $token = (string) ($lesson['public_id'] ?? '');
        if (!preg_match('/^[0-9a-f]{32}$/', $token)) {
            $token = bin2hex(random_bytes(16));
            Database::run('UPDATE lessons SET public_id = ? WHERE id = ?', [$token, (int) $lesson['id']]);
        }
        return $token;
    }

    /**
     * @return array<int, array>
     */
    public static function listByChapter(int $chapterId): array
    {
        return Database::run(
            'SELECT * FROM lessons WHERE chapter_id = ? ORDER BY position, id',
            [$chapterId]
        )->fetchAll();
    }

    public const TITLE_MAX = 255;

    /** The problem with a lesson title, or null when it is valid. */
    public static function titleError(string $title): ?string
    {
        if (trim($title) === '') {
            return 'Enter a lesson title.';
        }
        if (mb_strlen($title) > self::TITLE_MAX) {
            return 'The lesson title is too long (' . self::TITLE_MAX . ' characters at most).';
        }
        return null;
    }

    private static function requireTitle(string $title): void
    {
        $problem = self::titleError($title);
        if ($problem !== null) {
            throw new \InvalidArgumentException($problem);
        }
    }

    public static function create(int $courseId, int $chapterId, string $title, string $type): int
    {
        if (!isset(self::TYPES[$type])) {
            throw new \InvalidArgumentException('Unknown lesson type.');
        }
        self::requireTitle($title);
        $pos = (int) Database::run(
            'SELECT COALESCE(MAX(position), 0) + 1 FROM lessons WHERE chapter_id = ?',
            [$chapterId]
        )->fetchColumn();
        Database::run(
            'INSERT INTO lessons (chapter_id, course_id, title, lesson_type, position, content)
             VALUES (?, ?, ?, ?, ?, ?)',
            [$chapterId, $courseId, $title, $type, $pos, json_encode(new \stdClass())]
        );
        return (int) Database::pdo()->lastInsertId();
    }

    public static function update(int $id, string $title, array $content, string $status): void
    {
        self::requireTitle($title);
        Database::run(
            'UPDATE lessons SET title = ?, content = ?, status = ? WHERE id = ?',
            [
                $title,
                json_encode($content, JSON_UNESCAPED_SLASHES),
                $status === 'published' ? 'published' : 'draft',
                $id,
            ]
        );
    }

    public static function delete(int $id): void
    {
        Database::run('DELETE FROM lessons WHERE id = ?', [$id]);
    }

    /**
     * Save a new lesson order. Each UPDATE is scoped to the chapter, so ids
     * from another chapter are ignored.
     *
     * @param array<int, int> $orderedIds lesson ids in the desired order
     */
    public static function reorder(int $chapterId, array $orderedIds): void
    {
        $pos = 1;
        foreach ($orderedIds as $lessonId) {
            Database::run(
                'UPDATE lessons SET position = ? WHERE id = ? AND chapter_id = ?',
                [$pos, (int) $lessonId, $chapterId]
            );
            $pos++;
        }
    }

    /** Duplicate a lesson in its chapter as a draft at the end. Returns the new id. */
    public static function duplicate(int $id): ?int
    {
        $lesson = self::getById($id);
        if ($lesson === null) {
            return null;
        }
        $newId = self::insertCopy((int) $lesson['chapter_id'], $lesson, CourseService::copyTitle((string) $lesson['title'], self::TITLE_MAX));
        AssessmentService::remapStudyLinks([$id => $newId]);
        return $newId;
    }

    /**
     * Copy a lesson into another chapter, keeping its title. Returns the new
     * id; the caller settles study links once every lesson is copied.
     */
    public static function copyToChapter(int $lessonId, int $chapterId): ?int
    {
        $lesson = self::getById($lessonId);
        if ($lesson === null) {
            return null;
        }
        return self::insertCopy($chapterId, $lesson, (string) $lesson['title']);
    }

    /** Create a draft lesson with explicit content. */
    public static function createWithContent(int $chapterId, int $courseId, string $title, string $type, array $content): int
    {
        self::requireTitle($title);
        $pos = (int) Database::run(
            'SELECT COALESCE(MAX(position), 0) + 1 FROM lessons WHERE chapter_id = ?',
            [$chapterId]
        )->fetchColumn();
        Database::run(
            "INSERT INTO lessons (chapter_id, course_id, title, lesson_type, position, content, status)
             VALUES (?, ?, ?, ?, ?, ?, 'draft')",
            [$chapterId, $courseId, $title, $type, $pos, json_encode($content, JSON_UNESCAPED_SLASHES)]
        );
        return (int) Database::pdo()->lastInsertId();
    }

    /** Insert a draft copy at the end of a chapter. */
    private static function insertCopy(int $chapterId, array $lesson, string $title): int
    {
        $courseId = (int) Database::run(
            'SELECT course_id FROM course_chapters WHERE id = ?',
            [$chapterId]
        )->fetchColumn();
        $pos = (int) Database::run(
            'SELECT COALESCE(MAX(position), 0) + 1 FROM lessons WHERE chapter_id = ?',
            [$chapterId]
        )->fetchColumn();
        Database::run(
            "INSERT INTO lessons (chapter_id, course_id, title, lesson_type, position, content, status)
             VALUES (?, ?, ?, ?, ?, ?, 'draft')",
            [
                $chapterId,
                $courseId,
                $title,
                (string) $lesson['lesson_type'],
                $pos,
                (string) ($lesson['content'] ?? '{}'),
            ]
        );
        $newId = (int) Database::pdo()->lastInsertId();

        // The copy shares the source's media; a generated lesson PDF stays with its lesson.
        Database::run(
            'INSERT INTO lesson_assets (lesson_id, media_asset_id, position)
             SELECT ?, la.media_asset_id, la.position
               FROM lesson_assets la
               JOIN media_assets m ON m.id = la.media_asset_id
              WHERE la.lesson_id = ? AND m.lesson_pdf_for IS NULL',
            [$newId, (int) $lesson['id']]
        );
        AssessmentService::copyQuestions((int) $lesson['id'], $newId);
        return $newId;
    }

    /**
     * Decode a lesson's content JSON into an array.
     *
     * @return array<string, mixed>
     */
    public static function content(array $lesson): array
    {
        $data = json_decode((string) ($lesson['content'] ?? ''), true);
        return is_array($data) ? $data : [];
    }

    // ------------------------------------------------------ course navigation
    /**
     * All lessons in a course in learner order, each with its chapter title.
     *
     * @return array<int, array>
     */
    public static function orderedForCourse(int $courseId, bool $publishedOnly = false): array
    {
        $sql = 'SELECT l.*, ch.title AS chapter_title, ch.position AS chapter_position
                FROM lessons l
                JOIN course_chapters ch ON ch.id = l.chapter_id
                WHERE l.course_id = ?';
        if ($publishedOnly) {
            $sql .= " AND l.status = 'published'";
        }
        $sql .= ' ORDER BY ch.position, ch.id, l.position, l.id';
        return Database::run($sql, [$courseId])->fetchAll();
    }

    /**
     * Previous and next lesson ids around a given lesson in learner order.
     *
     * @return array{prev: ?int, next: ?int, index: int, total: int}
     */
    public static function neighbors(int $courseId, int $lessonId, bool $publishedOnly = false): array
    {
        $ordered = self::orderedForCourse($courseId, $publishedOnly);
        $ids     = array_map(static fn ($l) => (int) $l['id'], $ordered);
        $pos     = array_search($lessonId, $ids, true);
        if ($pos === false) {
            return ['prev' => null, 'next' => null, 'index' => 0, 'total' => count($ids)];
        }
        return [
            'prev'  => $pos > 0 ? $ids[$pos - 1] : null,
            'next'  => $pos < count($ids) - 1 ? $ids[$pos + 1] : null,
            'index' => (int) $pos,
            'total' => count($ids),
        ];
    }

    /**
     * Completion progress for a user in a course over published lessons.
     *
     * @return array{completed: int, total: int, percent: int}
     */
    public static function courseProgress(int $userId, int $courseId): array
    {
        $total = (int) Database::run(
            "SELECT COUNT(*) FROM lessons WHERE course_id = ? AND status = 'published'",
            [$courseId]
        )->fetchColumn();
        $completed = (int) Database::run(
            "SELECT COUNT(DISTINCT lp.lesson_id)
             FROM lesson_progress lp
             JOIN lessons l ON l.id = lp.lesson_id AND l.status = 'published'
             WHERE lp.user_id = ? AND lp.course_id = ? AND lp.status = 'completed'",
            [$userId, $courseId]
        )->fetchColumn();
        $percent = $total > 0 ? (int) round($completed / $total * 100) : 0;
        return ['completed' => $completed, 'total' => $total, 'percent' => $percent];
    }

    /** First published lesson the user has not completed, or the first lesson. */
    public static function firstIncomplete(int $userId, int $courseId): ?int
    {
        $ordered  = self::orderedForCourse($courseId, true);
        if ($ordered === []) {
            return null;
        }
        $progress = self::progressForCourse($userId, $courseId);
        foreach ($ordered as $l) {
            if (($progress[(int) $l['id']] ?? '') !== 'completed') {
                return (int) $l['id'];
            }
        }
        return (int) $ordered[0]['id'];
    }

    // ------------------------------------------------------------- progress
    /** Why this learner may not mark the lesson complete by hand, or null when they may. */
    public static function completionBlocker(int $userId, array $lesson): ?string
    {
        $type     = (string) ($lesson['lesson_type'] ?? '');
        $lessonId = (int) $lesson['id'];
        if ($type === 'rhel_exam') {
            $passed = Database::run(
                "SELECT 1 FROM exam_vm_assignments
                  WHERE user_id = ? AND lesson_id = ? AND mode = 'exam' AND passed = 1 LIMIT 1",
                [$userId, $lessonId]
            )->fetchColumn();
            return $passed ? null : 'This lesson is completed by passing the hands-on exam.';
        }
        if ($type === 'guacamole') {
            $launched = Database::run(
                "SELECT 1 FROM audit_log
                  WHERE user_id = ? AND action = 'lab_lesson_launch' AND entity_type = 'lesson' AND entity_id = ? LIMIT 1",
                [$userId, $lessonId]
            )->fetchColumn();
            return $launched ? null : 'Start the lab at least once before marking this lesson complete.';
        }
        return null;
    }

    public static function markProgress(int $userId, array $lesson, string $status): void
    {
        // Record nothing while an instructor is viewing as the student.
        if (PHP_SAPI !== 'cli' && Impersonation::isReadOnly()
            && $userId === (int) ($_SESSION['user_id'] ?? 0)) {
            return;
        }
        $completedAt = $status === 'completed' ? gmdate('Y-m-d H:i:s') : null;
        Database::run(
            'INSERT INTO lesson_progress (user_id, lesson_id, course_id, status, completed_at)
             VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE status = VALUES(status), completed_at = VALUES(completed_at)',
            [$userId, (int) $lesson['id'], (int) $lesson['course_id'], $status, $completedAt]
        );
    }

    /**
     * Map of lesson_id => status for a user in a course.
     *
     * @return array<int, string>
     */
    public static function progressForCourse(int $userId, int $courseId): array
    {
        $rows = Database::run(
            'SELECT lesson_id, status FROM lesson_progress WHERE user_id = ? AND course_id = ?',
            [$userId, $courseId]
        )->fetchAll();
        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row['lesson_id']] = (string) $row['status'];
        }
        return $map;
    }

    /**
     * Whether this person may open this lesson now. Anything that acts on a
     * lesson for a learner (labs, exams) must check here, not only the course.
     */
    public static function canOpen(int $userId, array $lesson, array $course): bool
    {
        if (!CourseService::canViewContent($userId, $course)) {
            return false;
        }
        if (CourseService::canManage($userId, $course)) {
            return true;
        }
        return (string) $lesson['status'] === 'published'
            && DripService::lessonUnlocked($userId, $lesson);
    }
}
