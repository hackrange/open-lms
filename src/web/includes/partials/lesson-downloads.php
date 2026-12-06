<?php
/**
 * "Downloads" strip below the lesson content. Skipped when the body places it
 * with the [[downloads]] shortcode. Expects $lesson in scope.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);
if (!defined('APP_ROOT')) { return; }

$content = \Lms\LessonService::content($lesson);
if (str_contains((string) ($content['body'] ?? ''), '[[downloads]]')) {
    return; // rendered inline by the shortcode
}

echo labDownloadsHtml($lesson);
