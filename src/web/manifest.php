<?php
/**
 * Web app manifest, built from this instance's branding settings. Public on
 * purpose: browsers fetch it before sign-in.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

// No session: each fetch would otherwise leave an empty session file behind.
define('LMS_NO_SESSION', true);
require_once __DIR__ . '/includes/init.php';

$theme = theme();
$name  = appName();

// Home screen labels truncate at about 12 characters: first word, else cut.
$parts = preg_split('/\s+/', trim($name)) ?: [];
$short = (string) ($parts[0] ?? '');
if ($short === '' || mb_strlen($short) > 12) {
    $short = mb_substr($name, 0, 12);
}

/** One icons[] entry. Sizes must stay in step with Lms\PwaIcon::SIZES. */
$icon = static function (int $size, bool $maskable = false): array {
    return [
        'src'     => '/branding.php?asset=pwa-icon&size=' . $size . ($maskable ? '&maskable=1' : ''),
        'sizes'   => $size . 'x' . $size,
        'type'    => 'image/png',
        'purpose' => $maskable ? 'maskable' : 'any',
    ];
};

header('Content-Type: application/manifest+json; charset=utf-8');
header('Cache-Control: public, max-age=3600');

echo json_encode(
    [
        'id'               => '/',
        'name'             => $name,
        'short_name'       => $short,
        'start_url'        => '/index.php',
        'scope'            => '/',
        'display'          => 'standalone',
        'background_color' => (string) ($theme['body_bg_color'] ?? '#ffffff'),
        'theme_color'      => (string) ($theme['header_color'] ?? '#1d1d1d'),
        'icons'            => [$icon(192), $icon(512), $icon(512, true)],
    ],
    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT
);
