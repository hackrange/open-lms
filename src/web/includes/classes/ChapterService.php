<?php
/**
 * Chapters within a course.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

namespace Lms;

final class ChapterService
{
    /**
     * @return array<int, array>
     */
    public static function listByCourse(int $courseId): array
    {
        return Database::run(
            'SELECT * FROM course_chapters WHERE course_id = ? ORDER BY position, id',
            [$courseId]
        )->fetchAll();
    }

    public static function getById(int $id): ?array
    {
        $row = Database::run('SELECT * FROM course_chapters WHERE id = ?', [$id])->fetch();
        return $row ?: null;
    }

    public const TITLE_MAX = 255;
    public const DRIP_MAX_DAYS = 3650;

    /** The problem with a chapter title, or null when it is valid. */
    public static function titleError(string $title): ?string
    {
        if (trim($title) === '') {
            return 'Enter a chapter title.';
        }
        if (mb_strlen($title) > self::TITLE_MAX) {
            return 'The chapter title is too long (' . self::TITLE_MAX . ' characters at most).';
        }
        return null;
    }

    /** The problem with a drip delay, or null when it is valid. */
    public static function dripError(mixed $days): ?string
    {
        if (filter_var($days, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => self::DRIP_MAX_DAYS]]) === false) {
            return 'The drip delay must be a whole number of days from 0 to ' . self::DRIP_MAX_DAYS . '.';
        }
        return null;
    }

    public static function create(int $courseId, string $title): int
    {
        $problem = self::titleError($title);
        if ($problem !== null) {
            throw new \InvalidArgumentException($problem);
        }
        $pos = (int) Database::run(
            'SELECT COALESCE(MAX(position), 0) + 1 FROM course_chapters WHERE course_id = ?',
            [$courseId]
        )->fetchColumn();
        Database::run(
            'INSERT INTO course_chapters (course_id, title, position) VALUES (?, ?, ?)',
            [$courseId, $title, $pos]
        );
        return (int) Database::pdo()->lastInsertId();
    }

    public static function rename(int $id, string $title): void
    {
        $problem = self::titleError($title);
        if ($problem !== null) {
            throw new \InvalidArgumentException($problem);
        }
        Database::run('UPDATE course_chapters SET title = ? WHERE id = ?', [$title, $id]);
    }

    public static function delete(int $id): void
    {
        Database::run('DELETE FROM course_chapters WHERE id = ?', [$id]);
    }

    /** Set the drip delay (days after course access) before this chapter unlocks. */
    public static function setDrip(int $id, int $days): void
    {
        $problem = self::dripError($days);
        if ($problem !== null) {
            throw new \InvalidArgumentException($problem);
        }
        Database::run('UPDATE course_chapters SET drip_days = ? WHERE id = ?', [$days, $id]);
    }

    /**
     * Save a new chapter order. Ids from another course are ignored.
     *
     * @param array<int, int> $orderedIds chapter ids in the desired order
     */
    public static function reorder(int $courseId, array $orderedIds): void
    {
        $pos = 1;
        foreach ($orderedIds as $chapterId) {
            Database::run(
                'UPDATE course_chapters SET position = ? WHERE id = ? AND course_id = ?',
                [$pos, (int) $chapterId, $courseId]
            );
            $pos++;
        }
    }

    /** Duplicate a chapter and its lessons (copied as drafts). Returns the new id. */
    public static function duplicate(int $id): ?int
    {
        $chapter = self::getById($id);
        if ($chapter === null) {
            return null;
        }
        $newId = self::create((int) $chapter['course_id'], CourseService::copyTitle((string) $chapter['title'], self::TITLE_MAX));
        $lessonMap = [];
        foreach (LessonService::listByChapter($id) as $lesson) {
            $copyId = LessonService::copyToChapter((int) $lesson['id'], $newId);
            if ($copyId !== null) {
                $lessonMap[(int) $lesson['id']] = $copyId;
            }
        }
        AssessmentService::remapStudyLinks($lessonMap);
        return $newId;
    }
}
