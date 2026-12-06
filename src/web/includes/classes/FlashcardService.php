<?php
/**
 * A learner's own flashcards, made from course glossary terms.
 *
 * Author: Tim Rice
 *
 * Every query is scoped to the owner's user id.
 */

declare(strict_types=1);

namespace Lms;

final class FlashcardService
{
    public const MAX_NOTES = 2000;

    /**
     * Save a glossary term as a flashcard. Caller must check course access first.
     *
     * @return bool true when a new card was created
     */
    public static function add(int $userId, int $courseId, int $glossaryId): bool
    {
        $entry = GlossaryService::getById($courseId, $glossaryId);
        if ($entry === null) {
            return false;
        }
        $existing = self::findByTerm($userId, $courseId, (string) $entry['term']);
        if ($existing !== null) {
            // Re-point an old card at the current entry if it lost its link.
            if ($existing['glossary_id'] === null) {
                Database::run(
                    'UPDATE user_flashcards SET glossary_id = ? WHERE id = ? AND user_id = ?',
                    [$glossaryId, (int) $existing['id'], $userId]
                );
            }
            return false;
        }
        Database::run(
            'INSERT INTO user_flashcards (user_id, course_id, glossary_id, term, notes)
             VALUES (?, ?, ?, ?, ?)',
            [$userId, $courseId, $glossaryId, (string) $entry['term'], '']
        );
        return true;
    }

    public static function remove(int $userId, int $cardId): void
    {
        Database::run(
            'DELETE FROM user_flashcards WHERE id = ? AND user_id = ?',
            [$cardId, $userId]
        );
    }

    /** Notes are stored as plain text. */
    public static function setNotes(int $userId, int $cardId, string $notes): void
    {
        Database::run(
            'UPDATE user_flashcards SET notes = ? WHERE id = ? AND user_id = ?',
            [self::cleanNotes($notes), $cardId, $userId]
        );
    }

    public static function markReviewed(int $userId, int $cardId): void
    {
        Database::run(
            'UPDATE user_flashcards SET reviewed_at = UTC_TIMESTAMP() WHERE id = ? AND user_id = ?',
            [$cardId, $userId]
        );
    }

    /** Strip tags and control characters, collapse blank lines, cap the length. */
    public static function cleanNotes(string $notes): string
    {
        $clean = strip_tags($notes);
        // A stray "<" stays as text; output escaping handles it.
        $clean = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $clean);
        $clean = (string) preg_replace("/\n{3,}/", "\n\n", str_replace("\r\n", "\n", $clean));
        $clean = trim($clean);
        return mb_strlen($clean) > self::MAX_NOTES ? mb_substr($clean, 0, self::MAX_NOTES) : $clean;
    }

    /** One card, only if this learner owns it. */
    public static function getById(int $userId, int $cardId): ?array
    {
        $row = Database::run(
            'SELECT * FROM user_flashcards WHERE id = ? AND user_id = ?',
            [$cardId, $userId]
        )->fetch();
        return $row ?: null;
    }

    private static function findByTerm(int $userId, int $courseId, string $term): ?array
    {
        $row = Database::run(
            'SELECT * FROM user_flashcards WHERE user_id = ? AND course_id = ? AND term = ?',
            [$userId, $courseId, $term]
        )->fetch();
        return $row ?: null;
    }

    /**
     * A card whose glossary entry was deleted comes back with a null definition.
     *
     * @return array<int, array>
     */
    public static function listForUser(int $userId, ?int $courseId = null): array
    {
        $sql = 'SELECT f.*, c.title AS course_title, c.public_id AS course_token,
                       g.definition AS definition
                FROM user_flashcards f
                JOIN courses c ON c.id = f.course_id
                LEFT JOIN course_glossary g ON g.id = f.glossary_id
                WHERE f.user_id = ?';
        $params = [$userId];
        if ($courseId !== null) {
            $sql .= ' AND f.course_id = ?';
            $params[] = $courseId;
        }
        $sql .= ' ORDER BY c.title, f.term';
        return Database::run($sql, $params)->fetchAll();
    }

    /**
     * Courses this learner has cards in, with a count for each.
     *
     * @return array<int, array>
     */
    public static function coursesForUser(int $userId): array
    {
        return Database::run(
            'SELECT c.id, c.title, COUNT(*) AS cards
             FROM user_flashcards f
             JOIN courses c ON c.id = f.course_id
             WHERE f.user_id = ?
             GROUP BY c.id, c.title
             ORDER BY c.title',
            [$userId]
        )->fetchAll();
    }

    public static function countForUser(int $userId): int
    {
        return (int) Database::run(
            'SELECT COUNT(*) FROM user_flashcards WHERE user_id = ?',
            [$userId]
        )->fetchColumn();
    }

    // ------------------------------------------------------------- clean up

    /**
     * Drop a learner's cards for one course once they can no longer open it.
     * Access is re-checked: a group or an open course may still grant it.
     *
     * @return int cards removed
     */
    public static function purgeIfNoAccess(int $userId, int $courseId): int
    {
        $course = CourseService::getById($courseId);
        if ($course !== null && CourseService::canViewContent($userId, $course)) {
            return 0;
        }
        return Database::run(
            'DELETE FROM user_flashcards WHERE user_id = ? AND course_id = ?',
            [$userId, $courseId]
        )->rowCount();
    }

    /**
     * Sweep for cards left behind by learners who lost access some other way
     * (group removal, audience change).
     *
     * @return int cards removed
     */
    public static function purgeOrphans(int $limit = 200): int
    {
        $rows = Database::run(
            'SELECT f.user_id, f.course_id
             FROM user_flashcards f
             LEFT JOIN enrollments e
                    ON e.user_id = f.user_id AND e.course_id = f.course_id AND e.status = \'active\'
             WHERE e.user_id IS NULL
             GROUP BY f.user_id, f.course_id
             LIMIT ' . max(1, $limit)
        )->fetchAll();

        $removed = 0;
        foreach ($rows as $row) {
            $removed += self::purgeIfNoAccess((int) $row['user_id'], (int) $row['course_id']);
        }
        return $removed;
    }

    /**
     * Glossary entry ids this learner has already saved in one course.
     *
     * @return array<int, true>
     */
    public static function savedGlossaryIds(int $userId, int $courseId): array
    {
        $rows = Database::run(
            'SELECT glossary_id FROM user_flashcards
             WHERE user_id = ? AND course_id = ? AND glossary_id IS NOT NULL',
            [$userId, $courseId]
        )->fetchAll();
        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row['glossary_id']] = true;
        }
        return $out;
    }
}
