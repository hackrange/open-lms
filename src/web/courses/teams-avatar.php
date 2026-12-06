<?php
/**
 * Proxy a Teams message author's Microsoft profile photo, cached on disk.
 * Returns 404 when there is no photo, so the chat falls back to initials.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Acl;
use Lms\GraphService;
use Lms\TeamsService;

$user = Acl::requireAuth();

$entraId = (string) ($_GET['user'] ?? '');
// GUIDs only, which also keeps the cache path safe. Teams participants only,
// so ordinary LMS accounts cannot probe directory photos.
if (!TeamsService::isEnabled()
    || !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $entraId)
    || !GraphService::hasUserToken((int) $user['id'])) {
    http_response_code(404);
    exit;
}

$cacheDir = '/persistent/cache/avatars';
@mkdir($cacheDir, 0775, true);
$hit  = $cacheDir . '/' . strtolower($entraId) . '.img';
$miss = $cacheDir . '/' . strtolower($entraId) . '.none';
$ttl  = 86400;      // cache a photo for a day
$negTtl = 3600;     // remember "no photo" for an hour to avoid re-hammering Graph

$serve = static function (string $file): void {
    $type = 'image/jpeg';
    $meta = @file_get_contents($file . '.type');
    if (is_string($meta) && $meta !== '') { $type = $meta; }
    header('Content-Type: ' . $type);
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, max-age=86400');
    readfile($file);
};

if (is_file($hit) && (time() - filemtime($hit)) < $ttl) {
    $serve($hit);
    exit;
}
if (is_file($miss) && (time() - filemtime($miss)) < $negTtl) {
    http_response_code(404);
    exit;
}

$photo = GraphService::getPhotoBytes($entraId);
if ($photo === null) {
    @file_put_contents($miss, '1');
    http_response_code(404);
    exit;
}
// Best-effort cache; always stream from memory so an unwritable cache
// directory never breaks avatars.
@file_put_contents($hit, $photo['body']);
@file_put_contents($hit . '.type', $photo['type']);
header('Content-Type: ' . $photo['type']);
header('Cache-Control: private, max-age=86400');
echo $photo['body'];
