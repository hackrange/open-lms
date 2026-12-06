<?php
/**
 * Text lesson renderer. HTML lessons are re-sanitized on output; plain-text
 * lessons are escaped. Expects $content.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);
if (!defined('APP_ROOT')) { return; }

$body = (string) ($content['body'] ?? '');
if (trim($body) === '') {
    echo '<div class="alert alert-info">This lesson has no content yet.</div>';
} elseif (($content['format'] ?? '') === 'html') {
    $html = \Lms\HtmlSanitizer::clean($body);
    // Link glossary terms on the cleaned HTML, before the shortcodes inject
    // trusted markup of their own.
    $glossaryUsed = $glossaryUsed ?? [];
    $html = \Lms\GlossaryService::annotate($html, $course, $glossaryUsed);
    // [[trylab]] becomes a launch button when a Live Lab is enabled, else nothing.
    if (str_contains($html, '[[trylab]]')) {
        $button = !empty($content['lab']['enabled'])
            ? '<p class="trylab-wrap">' . labLaunchButton((int) $lesson['id']) . '</p>'
            : '';
        $html = str_replace('[[trylab]]', $button, $html);
    }
    if (str_contains($html, '[[downloads]]')) {
        $html = str_replace('[[downloads]]', labDownloadsHtml($lesson), $html);
    }
    if (str_contains($html, '[[excelonline]]')) {
        $html = str_replace('[[excelonline]]', excelOnlineHtml(), $html);
    }
    echo '<div class="lesson-text">' . $html . '</div>';
} else {
    // Plain text: escape first, then link terms.
    $glossaryUsed = $glossaryUsed ?? [];
    echo '<div class="lesson-text">'
       . \Lms\GlossaryService::annotate(nl2br(e($body)), $course, $glossaryUsed)
       . '</div>';
}
