<?php
/**
 * Public branding assets (logo, footer logo, favicon), served by fixed key.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

// No LMS session on the separate lab address, and none must be created.
$labHostName = strtolower((string) parse_url((string) ($_SERVER['LMS_LAB_ORIGIN'] ?? ($_SERVER['REDIRECT_LMS_LAB_ORIGIN'] ?? '')), PHP_URL_HOST));
if ($labHostName !== ''
    && strtolower((string) preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? ''))) === $labHostName) {
    define('LMS_NO_SESSION', true);
}

require_once __DIR__ . '/includes/init.php';

use Lms\Branding;

$asset = (string) ($_GET['asset'] ?? '');

// Rendered, not stored, so not one of the uploadable assets.
if ($asset === 'pwa-icon') {
    \Lms\PwaIcon::serve((int) ($_GET['size'] ?? 192), ($_GET['maskable'] ?? '') === '1');
}

Branding::serve($asset);
