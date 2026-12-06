<?php
/**
 * Ingest new ModSecurity audit entries into the WAF detection tables.
 * Run every five minutes by cron; a large backlog drains over several runs.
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

$maxRounds = 20;   // twenty passes of 5000 lines is a generous single run
$lines     = 5000;

$size   = \Lms\WafService::auditLogSize();
$offset = (int) \Lms\Settings::get('waf_audit_offset', '0');
$events = 0;
$rounds = 0;

while ($rounds < $maxRounds && $offset < $size) {
    $events += \Lms\WafService::learnFromAudit($lines);
    $rounds++;
    // Settings::set() refreshes the request cache, so this reads the new value.
    $now = (int) \Lms\Settings::get('waf_audit_offset', '0');
    if ($now === $offset) {
        break;   // read nothing further; do not spin on a truncated tail
    }
    $offset = $now;
}

// Age out detection events past the retention window.
$pruned = \Lms\WafService::pruneEvents();

// Stay quiet when idle; cron.log is shared with other jobs.
if ($events > 0 || $rounds > 1 || $pruned > 0) {
    $behind = max(0, $size - $offset);
    fwrite(STDOUT, sprintf(
        "[%s] waf-ingest-audit: %d event(s) in %d pass(es); %s%s\n",
        date('Y-m-d H:i:s'),
        $events,
        $rounds,
        $behind > 0 ? round($behind / 1048576, 1) . ' MB still behind' : 'up to date',
        $pruned > 0 ? sprintf('; pruned %d expired', $pruned) : ''
    ));
}
