<?php
/**
 * Audio lesson renderer. Expects $content.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);
if (!defined('APP_ROOT')) { return; }

$embedMedia = \Lms\MediaService::getById((int) ($content['media_id'] ?? 0));
if ($embedMedia !== null && $embedMedia['kind'] === 'audio') {
    require APP_ROOT . '/includes/partials/media-embed.php';
} else {
    echo '<div class="alert alert-info">No audio has been added to this lesson yet.</div>';
}
if (!empty($content['caption'])) {
    echo '<p class="muted">' . nl2br(e((string) $content['caption'])) . '</p>';
}
