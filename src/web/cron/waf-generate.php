<?php
/**
 * Render the ModSecurity LMS rule files from the database. Run by the
 * entrypoint on boot and callable on demand. Writes to /persistent and
 * requests a reload; it never reloads Apache itself.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

ob_start();
require __DIR__ . '/../includes/init.php';
ob_end_clean();

// Keep the stored allowlist in step with the code before writing the rules.
try {
    \Lms\WafService::syncBaseline();
} catch (\Throwable $e) {
    fwrite(STDERR, '[' . date('Y-m-d H:i:s') . "] waf-generate: baseline sync skipped\n");
}

$ok = \Lms\WafService::generate();
fwrite(STDOUT, '[' . date('Y-m-d H:i:s') . '] waf-generate: ' . ($ok ? 'wrote rule files' : 'skipped (dir not writable)') . "\n");
