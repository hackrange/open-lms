<?php
// Apply a simple .sql migration (statements split on ';', -- comments stripped).
// Author: Tim Rice
declare(strict_types=1);
require '/tmp/cli_boot.php';

$sql = (string) file_get_contents($argv[1] ?? '/tmp/mig.sql');
$sql = preg_replace('/^\s*--.*$/m', '', $sql);
foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) {
    \Lms\Database::run($stmt);
    echo 'ok: ' . substr(preg_replace('/\s+/', ' ', $stmt), 0, 64) . " ...\n";
}
echo "migration applied\n";
