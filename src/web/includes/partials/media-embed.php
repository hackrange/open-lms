<?php
/**
 * Render one media asset inline according to its kind.
 *
 * Author: Tim Rice
 *
 * Expects $embedMedia (a media_assets row). All media is served through the
 * access-controlled /media.php handler, never as a static file.
 */

declare(strict_types=1);

if (!defined('APP_ROOT') || !isset($embedMedia)) {
    return;
}
$m    = $embedMedia;
// Consumed once, so the next asset in a loop does not inherit these tracks.
$tracks = (array) ($embedTracks ?? []);
unset($embedTracks);
$src  = mediaUrl($m);
$mime = (string) $m['mime_type'];
$name = (string) $m['original_name'];

switch ($m['kind']) {
    case 'image':
        echo '<img src="' . e($src) . '" alt="' . e($name) . '" style="max-width:100%; border-radius:var(--radius);">';
        break;

    case 'video':
        // $embedTracks: [['src' => url, 'label' => 'English', 'lang' => 'en', 'default' => bool], ...]
        $trackHtml = '';
        $castCaptions = '';
        foreach ($tracks as $t) {
            if (empty($t['src'])) {
                continue;
            }
            $trackHtml .= '<track kind="captions" src="' . e((string) $t['src'])
                        . '" srclang="' . e((string) ($t['lang'] ?? 'en'))
                        . '" label="' . e((string) ($t['label'] ?? 'Captions')) . '"'
                        . (!empty($t['default']) ? ' default' : '') . '>';
            // The first track is the one sent to a Chromecast.
            if ($castCaptions === '' && !empty($t['id'])) {
                $castCaptions = (string) $t['id'];
            }
        }
        // The cast bar stays hidden until video-cast.js finds a TV.
        echo '<div class="video-cast">'
           . '<video controls preload="metadata" data-cast-id="' . e(\Lms\MediaService::publicId($m)) . '"'
           . ($castCaptions !== '' ? ' data-cast-captions="' . e($castCaptions) . '"' : '')
           . ' style="max-width:100%; border-radius:var(--radius);">'
           . '<source src="' . e($src) . '" type="' . e($mime) . '">'
           . $trackHtml
           . 'Your browser cannot play this video.</video>'
           . '<p class="video-cast-bar" hidden style="margin:8px 0 0;">'
           . '<button type="button" class="btn btn-sm btn-secondary" data-cast-button aria-pressed="false"'
           . ' data-csrf="' . e(csrfToken()) . '"><i class="bi bi-cast"></i> Cast to TV</button> '
           . '<span class="muted" data-cast-status aria-live="polite"></span>'
           . '</p></div>';
        // Once per page.
        if (empty($GLOBALS['__videoCastScript'])) {
            $GLOBALS['__videoCastScript'] = true;
            echo '<script src="' . e(asset('/assets/js/video-cast.js')) . '" defer></script>';
        }
        break;

    case 'audio':
        echo '<audio controls preload="metadata" style="width:100%;">'
           . '<source src="' . e($src) . '" type="' . e($mime) . '">'
           . 'Your browser cannot play this audio.</audio>';
        break;

    case 'pdf':
        echo '<iframe src="' . e($src) . '" title="' . e($name) . '" '
           . 'style="width:100%; height:640px; border:1px solid var(--border); border-radius:var(--radius);"></iframe>'
           . '<p><a href="' . e($src) . '" target="_blank" rel="noopener">Open the PDF in a new tab</a></p>';
        break;

    case 'link':
        // The handler checks access, then redirects to the external target.
        echo '<a class="btn" href="' . e($src) . '" target="_blank" rel="noopener noreferrer">'
           . '<i class="bi bi-box-arrow-up-right"></i> Open ' . e($name) . '</a>';
        break;

    default: // presentation (non-pdf), file
        echo '<a class="btn" href="' . e($src) . '&download=1">'
           . '<i class="bi bi-download"></i> Download ' . e($name) . '</a>';
        break;
}
