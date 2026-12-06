<?php
/**
 * Multimedia lesson renderer. Shows several media assets plus optional text.
 * Expects $content with media_ids (array) and optional body.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);
if (!defined('APP_ROOT')) { return; }

if (!empty($content['body'])) {
    echo '<div class="lesson-text" style="margin-bottom:16px;">' . nl2br(e((string) $content['body'])) . '</div>';
}

$mediaIds = is_array($content['media_ids'] ?? null) ? $content['media_ids'] : [];
$rendered = 0;
foreach ($mediaIds as $mid) {
    $embedMedia = \Lms\MediaService::getById((int) $mid);
    if ($embedMedia !== null) {
        echo '<div style="margin-bottom:18px;">';
        require APP_ROOT . '/includes/partials/media-embed.php';
        echo '</div>';
        $rendered++;
    }
}
if ($rendered === 0 && empty($content['body'])) {
    echo '<div class="alert alert-info">No media has been added to this lesson yet.</div>';
}
