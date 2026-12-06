<?php
/**
 * Presentation lesson renderer. A PDF deck is shown inline; other formats
 * (PPTX, ODP) are offered as a download. Expects $content.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);
if (!defined('APP_ROOT')) { return; }

$embedMedia = \Lms\MediaService::getById((int) ($content['media_id'] ?? 0));
if ($embedMedia !== null) {
    // media-embed renders a PDF inline and other kinds as a download button.
    require APP_ROOT . '/includes/partials/media-embed.php';
} else {
    echo '<div class="alert alert-info">No presentation has been added to this lesson yet.</div>';
}
