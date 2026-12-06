<?php
/**
 * Access-controlled media handler. Streams an asset by public id after
 * verifying the signed-in user may view a course it belongs to.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/init.php';

use Lms\Acl;
use Lms\MediaService;

$user = Acl::requireAuth();

// Addressed by opaque public id, not the sequential media id.
$media = MediaService::getByPublicId((string) ($_GET['c'] ?? ''));
if ($media === null) {
    http_response_code(404);
    exit('Not found.');
}
if (!MediaService::canAccess((int) $user['id'], $media)) {
    http_response_code(403);
    exit('You do not have access to this file.');
}

// A link asset has no file on disk: redirect to its target URL.
if (($media['kind'] ?? '') === 'link') {
    $url = MediaService::externalUrl($media);
    if ($url === null) {
        http_response_code(404);
        exit('Not found.');
    }
    header('Location: ' . $url, true, 302);
    exit;
}

MediaService::stream($media, isset($_GET['download']));
