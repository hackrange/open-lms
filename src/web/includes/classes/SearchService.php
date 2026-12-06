<?php
/**
 * In-course topic search.
 *
 * Scoped to one course; the caller must access-check the course row first.
 * Learners get the outline's visibility rules (no drafts, no locked chapters).
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

namespace Lms;

final class SearchService
{
    private const MAX_RESULTS = 25;

    /** Characters of context shown around the first match. */
    private const SNIPPET_LEN = 180;

    private const MIN_QUERY = 2;
    private const MAX_QUERY = 100;

    /**
     * Content keys holding ids, URLs or settings, not prose. Skipped so a
     * snippet never leaks a media id or a lab secret.
     */
    private const SKIP_KEYS = [
        'url', 'src', 'href', 'poster', 'embed', 'iframe', 'link',
        'media_id', 'media_ids', 'asset_id', 'asset_ids', 'poster_id',
        'cover_media_id', 'id', 'public_id', 'uuid', 'token',
        'type', 'format', 'provider', 'connection', 'host', 'hostname',
        'port', 'protocol', 'username', 'password', 'secret', 'key',
        'image', 'file', 'filename', 'path', 'mime',
        // Live Lab and meeting settings
        'lab', 'base_url', 'auth_mode', 'guac_username', 'guac_password',
        'guac_totp_secret', 'conn_username', 'conn_password', 'conn_hostname',
        'conn_port', 'conn_protocol', 'join_url', 'passcode', 'meeting_id',
        'image_name', 'companion_image', 'net_mode', 'lab_pool', 'exam_id',
    ];

    /**
     * Lessons and glossary terms matching the query, best first.
     *
     * @param array<string, mixed> $course a course row (already access-checked)
     * @return array{
     *   query: string,
     *   words: array<int, string>,
     *   count: int,
     *   results: array<int, array{title:string,chapter:string,type:string,icon:string,url:string,snippet:string,in_title:bool}>
     * }
     */
    public static function inCourse(array $course, int $userId, string $rawQuery): array
    {
        $query = self::normalizeQuery($rawQuery);
        $words = self::queryWords($query);

        if ($words === []) {
            return ['query' => $query, 'words' => [], 'count' => 0, 'results' => []];
        }

        $courseId  = (int) $course['id'];
        $canManage = CourseService::canManage($userId, $course);

        // Learners: published lessons only, and no chapters still locked by drip.
        $lessons = LessonService::orderedForCourse($courseId, !$canManage);

        $chapterLock = $canManage ? [] : DripService::chapterStatus($userId, $courseId);

        $scored = [];
        foreach ($lessons as $lesson) {
            if (!$canManage) {
                $lock = $chapterLock[(int) $lesson['chapter_id']] ?? null;
                if ($lock !== null && !$lock['unlocked']) {
                    continue;
                }
            }

            $title = (string) $lesson['title'];
            $body  = self::searchableText(LessonService::content($lesson));

            $titleLc = mb_strtolower($title);
            $bodyLc  = mb_strtolower($body);

            // Every query word must appear in the title or body.
            $inTitle = false;
            $score   = 0;
            $missing = false;
            foreach ($words as $word) {
                $tHits = self::countOccurrences($titleLc, $word);
                $bHits = self::countOccurrences($bodyLc, $word);
                if ($tHits === 0 && $bHits === 0) {
                    $missing = true;
                    break;
                }
                if ($tHits > 0) {
                    $inTitle = true;
                }
                $score += $tHits * 10 + $bHits;
            }
            if ($missing) {
                continue;
            }

            // Highlight anchor: prefer a word found in the body.
            $anchor = '';
            foreach ($words as $word) {
                if (mb_strpos($bodyLc, $word) !== false) {
                    $anchor = $word;
                    break;
                }
            }
            if ($anchor === '') {
                $anchor = $words[0];
            }

            $url = '/lessons/view.php?c=' . LessonService::publicId($lesson)
                 . '&hl=' . rawurlencode($anchor);

            $scored[] = [
                'score'  => $score,
                'result' => [
                    'title'    => $title,
                    'chapter'  => (string) ($lesson['chapter_title'] ?? ''),
                    'type'     => LessonService::TYPES[$lesson['lesson_type']] ?? (string) $lesson['lesson_type'],
                    'icon'     => 'bi-journal-text',
                    'url'      => $url,
                    'snippet'  => self::snippet($body, $words),
                    'in_title' => $inTitle,
                ],
            ];
        }

        // Glossary entries are course-wide, so they are not chapter-gated.
        foreach (GlossaryService::search($course, $words) as $glossaryHit) {
            $scored[] = $glossaryHit;
        }

        // Ties sort by title.
        usort($scored, static function (array $a, array $b): int {
            return $b['score'] <=> $a['score']
                ?: strcasecmp($a['result']['title'], $b['result']['title']);
        });

        $results = array_map(
            static fn (array $row): array => $row['result'],
            array_slice($scored, 0, self::MAX_RESULTS)
        );

        return [
            'query'   => $query,
            'words'   => $words,
            'count'   => count($results),
            'results' => $results,
        ];
    }

    private static function normalizeQuery(string $raw): string
    {
        $q = trim($raw);
        $q = (string) preg_replace('/\s+/u', ' ', $q);
        if (mb_strlen($q) > self::MAX_QUERY) {
            $q = mb_substr($q, 0, self::MAX_QUERY);
        }
        return $q;
    }

    /**
     * Distinct lowercase words of a query, dropping ones that are too short.
     *
     * @return array<int, string>
     */
    private static function queryWords(string $query): array
    {
        if (mb_strlen($query) < self::MIN_QUERY) {
            return [];
        }
        $parts = preg_split('/\s+/u', mb_strtolower($query)) ?: [];
        $words = [];
        foreach ($parts as $part) {
            if ($part !== '' && mb_strlen($part) >= self::MIN_QUERY) {
                $words[$part] = true; // de-duplicate
            }
        }
        // Every token too short ("a b"): match the whole query instead.
        if ($words === []) {
            return [mb_strtolower($query)];
        }
        // A numeric word becomes an integer array key; hand back strings.
        return array_map('strval', array_keys($words));
    }

    /**
     * Plain text of a lesson's content, markup stripped.
     *
     * @param array<string, mixed> $content
     */
    private static function searchableText(array $content): string
    {
        $parts = [];
        self::collectText($content, $parts);
        $text = implode(' ', $parts);
        $text = strip_tags($text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = (string) preg_replace('/\s+/u', ' ', $text);
        return trim($text);
    }

    /**
     * Collect string values recursively, skipping SKIP_KEYS subtrees.
     *
     * @param mixed              $node
     * @param array<int, string> $parts
     */
    private static function collectText(mixed $node, array &$parts): void
    {
        if (is_string($node)) {
            if ($node !== '') {
                $parts[] = $node;
            }
            return;
        }
        if (!is_array($node)) {
            return; // ints, bools, null carry no searchable text
        }
        foreach ($node as $key => $value) {
            if (is_string($key) && in_array(strtolower($key), self::SKIP_KEYS, true)) {
                continue;
            }
            self::collectText($value, $parts);
        }
    }

    /**
     * Plain-text excerpt around the first match, or the opening of the body
     * for a title-only match. The client does the highlighting.
     *
     * @param array<int, string> $words lowercase query words
     */
    private static function snippet(string $body, array $words): string
    {
        if ($body === '') {
            return '';
        }
        $bodyLc = mb_strtolower($body);

        $pos = null;
        foreach ($words as $word) {
            $p = mb_strpos($bodyLc, $word);
            if ($p !== false && ($pos === null || $p < $pos)) {
                $pos = $p;
            }
        }

        $total = mb_strlen($body);
        if ($pos === null) {
            $excerpt = mb_substr($body, 0, self::SNIPPET_LEN);
            return $total > self::SNIPPET_LEN ? $excerpt . "\u{2026}" : $excerpt;
        }

        // A third of the window before the match, the rest after.
        $start = max(0, $pos - (int) (self::SNIPPET_LEN / 3));
        $excerpt = mb_substr($body, $start, self::SNIPPET_LEN);
        $prefix = $start > 0 ? "\u{2026}" : '';
        $suffix = ($start + self::SNIPPET_LEN) < $total ? "\u{2026}" : '';

        return $prefix . trim($excerpt) . $suffix;
    }

    /** Byte-wise count; safe because both sides are lowercased UTF-8. */
    private static function countOccurrences(string $haystack, string $needle): int
    {
        if ($needle === '') {
            return 0;
        }
        return substr_count($haystack, $needle);
    }
}
