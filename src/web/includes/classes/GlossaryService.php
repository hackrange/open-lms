<?php
/**
 * Per-course glossary, and the linking of term mentions inside lesson HTML.
 *
 * Author: Tim Rice
 *
 * Every query is scoped to a course id. Definitions are plain text, escaped on output.
 */

declare(strict_types=1);

namespace Lms;

final class GlossaryService
{
    /** Matches the column width. */
    public const MAX_TERM = 120;

    public const MAX_DEFINITION = 8000;

    private const MIN_TERM = 2;

    private const MAX_LINKS_PER_PAGE = 60;

    /** Elements whose text is never turned into a glossary link. */
    private const SKIP_ANCESTORS = ['a', 'code', 'pre', 'button', 'kbd', 'samp'];

    /** Per-request cache, keyed by course id. */
    private static array $cache = [];

    // --------------------------------------------------------------- reading

    /**
     * @return array<int, array>
     */
    public static function listByCourse(int $courseId): array
    {
        if (!isset(self::$cache[$courseId])) {
            self::$cache[$courseId] = Database::run(
                'SELECT * FROM course_glossary WHERE course_id = ? ORDER BY term',
                [$courseId]
            )->fetchAll();
        }
        return self::$cache[$courseId];
    }

    public static function countForCourse(int $courseId): int
    {
        return (int) Database::run(
            'SELECT COUNT(*) FROM course_glossary WHERE course_id = ?',
            [$courseId]
        )->fetchColumn();
    }

    public static function getById(int $courseId, int $id): ?array
    {
        $row = Database::run(
            'SELECT * FROM course_glossary WHERE id = ? AND course_id = ?',
            [$id, $courseId]
        )->fetch();
        return $row ?: null;
    }

    /** URL-safe id used as the page anchor and modal key. */
    public static function slug(string $term): string
    {
        $slug = strtolower(trim($term));
        $slug = (string) preg_replace('/[^a-z0-9]+/', '-', $slug);
        $slug = trim($slug, '-');
        return $slug === '' ? 'term' : $slug;
    }

    // --------------------------------------------------------------- writing

    /** Create or update a term. Returns '' on success, or the rejection message. */
    public static function save(
        int $courseId,
        ?int $id,
        string $term,
        string $aliases,
        string $definition,
        int $actorId
    ): string {
        $term       = self::tidy($term);
        $aliases    = self::tidyAliases($aliases);
        $definition = trim($definition);

        if (mb_strlen($term) < self::MIN_TERM) {
            return 'A term needs at least two characters.';
        }
        if (mb_strlen($term) > self::MAX_TERM) {
            return 'That term is too long (' . self::MAX_TERM . ' characters maximum).';
        }
        if ($definition === '') {
            return 'Write a definition for "' . $term . '".';
        }
        if (mb_strlen($definition) > self::MAX_DEFINITION) {
            return 'That definition is too long (' . self::MAX_DEFINITION . ' characters maximum).';
        }

        $clash = Database::run(
            'SELECT id FROM course_glossary WHERE course_id = ? AND term = ?',
            [$courseId, $term]
        )->fetchColumn();
        if ($clash !== false && (int) $clash !== (int) $id) {
            return '"' . $term . '" is already in this glossary.';
        }

        $existing = $id !== null && $id > 0 ? self::getById($courseId, $id) : null;
        if ($existing !== null) {
            Database::run(
                'UPDATE course_glossary SET term = ?, aliases = ?, definition = ?
                 WHERE id = ? AND course_id = ?',
                [$term, $aliases, $definition, (int) $existing['id'], $courseId]
            );
            AuditLog::record('glossary_update', $actorId, 'course', $courseId);
        } else {
            Database::run(
                'INSERT INTO course_glossary (course_id, term, aliases, definition, created_by)
                 VALUES (?, ?, ?, ?, ?)',
                [$courseId, $term, $aliases, $definition, $actorId]
            );
            AuditLog::record('glossary_create', $actorId, 'course', $courseId);
        }
        unset(self::$cache[$courseId]);
        return '';
    }

    public static function delete(int $courseId, int $id, int $actorId): void
    {
        Database::run(
            'DELETE FROM course_glossary WHERE id = ? AND course_id = ?',
            [$id, $courseId]
        );
        AuditLog::record('glossary_delete', $actorId, 'course', $courseId);
        unset(self::$cache[$courseId]);
    }

    /**
     * Bulk load from pasted text, one term per line:
     *
     *   term | definition
     *   term | alias, alias | definition
     *
     * An existing term is updated, not duplicated.
     *
     * @return array{saved: int, failed: int, errors: array<int, string>}
     */
    public static function importText(int $courseId, string $text, int $actorId): array
    {
        $saved = 0;
        $failed = 0;
        $errors = [];

        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            $parts = array_map('trim', explode('|', $line));
            if (count($parts) === 2) {
                [$term, $definition] = $parts;
                $aliases = '';
            } elseif (count($parts) >= 3) {
                $term       = $parts[0];
                $aliases    = $parts[1];
                $definition = implode(' | ', array_slice($parts, 2));
            } else {
                $failed++;
                if (count($errors) < 10) {
                    $errors[] = 'Skipped a line with no "|" separator: ' . mb_substr($line, 0, 60);
                }
                continue;
            }

            $existingId = Database::run(
                'SELECT id FROM course_glossary WHERE course_id = ? AND term = ?',
                [$courseId, self::tidy($term)]
            )->fetchColumn();

            $error = self::save(
                $courseId,
                $existingId === false ? null : (int) $existingId,
                $term,
                $aliases,
                $definition,
                $actorId
            );
            if ($error === '') {
                $saved++;
            } else {
                $failed++;
                if (count($errors) < 10) {
                    $errors[] = $error;
                }
            }
        }

        return ['saved' => $saved, 'failed' => $failed, 'errors' => $errors];
    }

    // -------------------------------------------------------------- matching

    /**
     * Link the first mention of each known term in a block of lesson HTML.
     * Text inside links and code samples is left alone.
     *
     * @param array<string, mixed>            $course a course row
     * @param array<string, array>            $used   filled with the entries linked, keyed by slug
     */
    public static function annotate(string $html, array $course, array &$used): string
    {
        $courseId = (int) ($course['id'] ?? 0);
        $terms    = $courseId > 0 ? self::listByCourse($courseId) : [];
        if ($terms === [] || trim($html) === '') {
            return $html;
        }

        // Longest spelling first, so "attack surface" wins over "attack".
        $lookup = [];
        foreach ($terms as $entry) {
            foreach (self::spellings($entry) as $spelling) {
                $key = mb_strtolower($spelling);
                if (mb_strlen($key) >= self::MIN_TERM && !isset($lookup[$key])) {
                    $lookup[$key] = $entry;
                }
            }
        }
        if ($lookup === []) {
            return $html;
        }
        $spellings = array_keys($lookup);
        usort($spellings, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));

        // Unicode-aware word boundary; allows a simple plural ("controls", "addresses").
        $pattern = '/(?<![\p{L}\p{N}_-])('
                 . implode('|', array_map(static fn (string $s): string => preg_quote($s, '/'), $spellings))
                 . ')(e?s)?(?![\p{L}\p{N}_-])/iu';

        $dom = new \DOMDocument('1.0', 'UTF-8');
        libxml_use_internal_errors(true);
        $dom->loadHTML(
            '<?xml encoding="UTF-8"><div id="__glossary__">' . $html . '</div>',
            LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD
        );
        libxml_clear_errors();
        $root = $dom->getElementById('__glossary__');
        if ($root === null) {
            return $html;
        }

        $skip  = implode(' and ', array_map(
            static fn (string $tag): string => 'not(ancestor::' . $tag . ')',
            self::SKIP_ANCESTORS
        ));
        $xpath = new \DOMXPath($dom);
        $nodes = $xpath->query('.//text()[' . $skip . ']', $root);
        if ($nodes === false) {
            return $html;
        }

        $courseToken = CourseService::publicId($course);
        foreach (iterator_to_array($nodes) as $node) {
            if (count($used) >= self::MAX_LINKS_PER_PAGE) {
                break;
            }
            self::linkTextNode($node, $pattern, $lookup, $courseToken, $used);
        }

        $out = '';
        foreach (iterator_to_array($root->childNodes) as $child) {
            $out .= $dom->saveHTML($child);
        }
        return $out;
    }

    /**
     * Replace matches inside one text node with glossary links.
     *
     * @param array<string, array> $lookup lowercase spelling => entry
     * @param array<string, array> $used
     */
    private static function linkTextNode(
        \DOMText $node,
        string $pattern,
        array $lookup,
        string $courseToken,
        array &$used
    ): void {
        $text = $node->nodeValue ?? '';
        if (trim($text) === '') {
            return;
        }
        if (!preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE)) {
            return;
        }

        $doc      = $node->ownerDocument;
        $fragment = $doc->createDocumentFragment();
        $cursor   = 0;
        $changed  = false;

        foreach ($matches[0] as $i => $match) {
            [$whole, $offset] = $match;
            $base  = (string) $matches[1][$i][0];
            $entry = $lookup[mb_strtolower($base)] ?? null;
            if ($entry === null) {
                continue;
            }
            $slug = self::slug((string) $entry['term']);
            if (isset($used[$slug]) || count($used) >= self::MAX_LINKS_PER_PAGE) {
                continue;
            }
            $used[$slug] = $entry;

            if ($offset > $cursor) {
                $fragment->appendChild($doc->createTextNode(substr($text, $cursor, $offset - $cursor)));
            }

            // Plain link to the glossary page; JavaScript turns it into the modal.
            $link = $doc->createElement('a');
            $link->setAttribute('class', 'glossary-term');
            $link->setAttribute('href', '/courses/glossary.php?c=' . $courseToken . '#g-' . $slug);
            $link->setAttribute('data-glossary', $slug);
            $link->setAttribute('title', 'What does "' . (string) $entry['term'] . '" mean?');
            $link->appendChild($doc->createTextNode($whole));
            $fragment->appendChild($link);

            $cursor  = $offset + strlen($whole);
            $changed = true;
        }

        if (!$changed) {
            return;
        }
        if ($cursor < strlen($text)) {
            $fragment->appendChild($doc->createTextNode(substr($text, $cursor)));
        }
        $node->parentNode?->replaceChild($fragment, $node);
    }

    /**
     * Entries matching every query word, shaped like a search result.
     * Caller must check course access first.
     *
     * @param array<int, string> $words lowercase query words
     * @return array<int, array{score:int, result:array}>
     */
    public static function search(array $course, array $words): array
    {
        if ($words === []) {
            return [];
        }
        $courseToken = CourseService::publicId($course);
        $scored = [];

        foreach (self::listByCourse((int) $course['id']) as $entry) {
            $term    = (string) $entry['term'];
            $names   = mb_strtolower($term . ' ' . (string) $entry['aliases']);
            $body    = mb_strtolower((string) $entry['definition']);
            $inTitle = false;
            $score   = 0;

            foreach ($words as $word) {
                $nameHits = substr_count($names, $word);
                $bodyHits = substr_count($body, $word);
                if ($nameHits === 0 && $bodyHits === 0) {
                    continue 2; // every word must appear somewhere
                }
                if ($nameHits > 0) {
                    $inTitle = true;
                }
                // Weighted so a matching term outranks a lesson that mentions the word.
                $score += $nameHits * 20 + $bodyHits;
            }

            $definition = (string) preg_replace('/\s+/u', ' ', (string) $entry['definition']);
            $scored[] = [
                'score'  => $score,
                'result' => [
                    'title'    => $term,
                    'chapter'  => 'Glossary',
                    'type'     => 'Glossary',
                    'icon'     => 'bi-book',
                    'url'      => '/courses/glossary.php?c=' . $courseToken
                                . '#g-' . self::slug($term),
                    'snippet'  => mb_strlen($definition) > 200
                        ? mb_substr($definition, 0, 200) . "\u{2026}"
                        : $definition,
                    'in_title' => $inTitle,
                ],
            ];
        }

        return $scored;
    }

    // --------------------------------------------------------------- helpers

    /**
     * The term plus its aliases.
     *
     * @return array<int, string>
     */
    private static function spellings(array $entry): array
    {
        $out = [self::tidy((string) $entry['term'])];
        foreach (explode(',', (string) ($entry['aliases'] ?? '')) as $alias) {
            $alias = self::tidy($alias);
            if ($alias !== '') {
                $out[] = $alias;
            }
        }
        return $out;
    }

    /** Collapse whitespace and trim. */
    private static function tidy(string $value): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $value));
    }

    private static function tidyAliases(string $value): string
    {
        $parts = [];
        foreach (explode(',', $value) as $part) {
            $part = self::tidy($part);
            if ($part !== '') {
                $parts[] = $part;
            }
        }
        $joined = implode(', ', $parts);
        return mb_strlen($joined) > 255 ? mb_substr($joined, 0, 255) : $joined;
    }
}
