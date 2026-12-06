<?php
/**
 * PDF lesson renderer. Expects $content.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);
if (!defined('APP_ROOT')) { return; }

$embedMedia = \Lms\MediaService::getById((int) ($content['media_id'] ?? 0));
if ($embedMedia !== null && $embedMedia['kind'] === 'pdf') {
    require APP_ROOT . '/includes/partials/media-embed.php';
} else {
    echo '<div class="alert alert-info">No PDF has been added to this lesson yet.</div>';
}
