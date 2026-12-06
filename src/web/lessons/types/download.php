<?php
/**
 * Download lesson renderer. Offers a file as an attachment. Expects $content.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);
if (!defined('APP_ROOT')) { return; }

$embedMedia = \Lms\MediaService::getById((int) ($content['media_id'] ?? 0));
if (!empty($content['note'])) {
    echo '<p>' . nl2br(e((string) $content['note'])) . '</p>';
}
if ($embedMedia !== null) {
    $src = mediaUrl($embedMedia, true);
    echo '<a class="btn" href="' . e($src) . '"><i class="bi bi-download"></i> Download '
       . e((string) $embedMedia['original_name']) . '</a>';
} else {
    echo '<div class="alert alert-info">No file has been added to this lesson yet.</div>';
}
