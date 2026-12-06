<?php
/**
 * Audit log viewer (read-only, paginated) with filtering and CSV export.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Acl;
use Lms\Database;

Acl::requirePermission('audit.view');

// ---------------------------------------------------------------- filters
$filterAction = trim((string) ($_GET['action'] ?? ''));
$search       = trim((string) ($_GET['q'] ?? ''));
$fromDate     = trim((string) ($_GET['from'] ?? ''));
$toDate       = trim((string) ($_GET['to'] ?? ''));

// WHERE shared by the count, page, and export queries.
$conds  = [];
$params = [];
if ($filterAction !== '') {
    $conds[]  = 'a.action = ?';
    $params[] = $filterAction;
}
if ($search !== '') {
    $conds[]  = '(a.action LIKE ? OR a.detail LIKE ? OR a.ip_address LIKE ? OR a.entity_type LIKE ? OR u.username LIKE ?)';
    $like     = '%' . $search . '%';
    array_push($params, $like, $like, $like, $like, $like);
}
// From and To are calendar days in the display zone; stored times are UTC.
$zoneName  = date_default_timezone_get();
$dateError = '';
$dayStart  = static function (string $day, bool $nextDay) use ($zoneName): ?string {
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $day, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
        return null;
    }
    $dt = new DateTimeImmutable($day . ' 00:00:00', new DateTimeZone($zoneName));
    if ($nextDay) {
        $dt = $dt->modify('+1 day');
    }
    return $dt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
};
if ($fromDate !== '') {
    $bound = $dayStart($fromDate, false);
    if ($bound === null) {
        $dateError = 'The From date was not a valid date and was ignored.';
        $fromDate  = '';
    } else {
        $conds[]  = 'a.created_at >= ?';
        $params[] = $bound;
    }
}
if ($toDate !== '') {
    // The To day is covered whole: everything before the next local midnight.
    $bound = $dayStart($toDate, true);
    if ($bound === null) {
        $dateError = 'The To date was not a valid date and was ignored.';
        $toDate    = '';
    } else {
        $conds[]  = 'a.created_at < ?';
        $params[] = $bound;
    }
}
$where = $conds === [] ? '' : ('WHERE ' . implode(' AND ', $conds));

// ---------------------------------------------------------------- CSV export
if (($_GET['export'] ?? '') === 'csv') {
    $rows = Database::run(
        "SELECT a.created_at, a.action, u.username, a.ip_address, a.entity_type, a.entity_id, a.detail
         FROM audit_log a LEFT JOIN users u ON u.id = a.user_id
         {$where}
         ORDER BY a.id DESC",
        $params
    );

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="audit-log-' . date('Ymd-His') . '.csv"');
    header('Cache-Control: private, no-store');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Time (' . $zoneName . ')', 'Time (UTC)', 'Action', 'User', 'IP', 'Entity type', 'Entity id', 'Detail']);
    foreach ($rows as $r) {
        fputcsv($out, \Lms\Security::csvRow([
            fmtDateTime((string) $r['created_at'], 'Y-m-d H:i:s'), $r['created_at'], $r['action'], $r['username'] ?? 'system',
            $r['ip_address'] ?? '', $r['entity_type'] ?? '', $r['entity_id'] ?? '', $r['detail'] ?? '',
        ]));
    }
    fclose($out);
    exit;
}

// ---------------------------------------------------------------- page data
$perPage = 50;
$page    = max(1, min(1000000, (int) (is_scalar($_GET['page'] ?? 1) ? ($_GET['page'] ?? 1) : 1)));
$offset  = ($page - 1) * $perPage;

$total = (int) Database::run(
    "SELECT COUNT(*) FROM audit_log a LEFT JOIN users u ON u.id = a.user_id {$where}",
    $params
)->fetchColumn();

// perPage and offset are integers, never user text.
$rows = Database::run(
    "SELECT a.*, u.username
     FROM audit_log a
     LEFT JOIN users u ON u.id = a.user_id
     {$where}
     ORDER BY a.id DESC
     LIMIT {$perPage} OFFSET {$offset}",
    $params
)->fetchAll();

$actions = Database::run('SELECT DISTINCT action FROM audit_log ORDER BY action')->fetchAll(\PDO::FETCH_COLUMN);
$pages   = (int) ceil($total / $perPage);

// Active filters, for pagination and the export link.
$filterQs = array_filter([
    'action' => $filterAction,
    'q'      => $search,
    'from'   => $fromDate,
    'to'     => $toDate,
]);

$pageTitle   = 'Audit Log';
$currentPage = 'audit';
require __DIR__ . '/../includes/layout/header.php';
?>

<?php if ($dateError !== ''): ?><div class="alert alert-error"><?= e($dateError) ?></div><?php endif; ?>

<form method="get" action="/admin/audit.php" id="auditFilters" style="margin-bottom:16px; display:flex; gap:10px; flex-wrap:wrap; align-items:end;">
    <div class="form-group" style="margin:0;">
        <label for="q">Search</label>
        <input class="form-control" type="search" id="q" name="q" value="<?= e($search) ?>"
               placeholder="action, user, IP, or detail" style="min-width:240px;">
    </div>
    <div class="form-group" style="margin:0;">
        <label for="action">Action</label>
        <select class="form-control" id="action" name="action" style="min-width:200px;">
            <option value="">All actions</option>
            <?php foreach ($actions as $a): ?>
                <option value="<?= e((string) $a) ?>" <?= $filterAction === $a ? 'selected' : '' ?>><?= e((string) $a) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="form-group" style="margin:0;">
        <label for="from">From</label>
        <input class="form-control" type="date" id="from" name="from" value="<?= e($fromDate) ?>">
    </div>
    <div class="form-group" style="margin:0;">
        <label for="to">To</label>
        <input class="form-control" type="date" id="to" name="to" value="<?= e($toDate) ?>">
    </div>
    <button class="btn" type="submit"><i class="bi bi-funnel"></i> Apply</button>
    <?php if ($filterQs !== []): ?>
        <a class="btn btn-secondary" href="/admin/audit.php">Clear</a>
    <?php endif; ?>
    <a class="btn btn-secondary" href="/admin/audit.php?<?= e(http_build_query(array_merge($filterQs, ['export' => 'csv']))) ?>">
        <i class="bi bi-download"></i> Export CSV
    </a>
</form>

<div class="card">
    <p class="muted"><?= e((string) $total) ?> events<?= $filterQs !== [] ? ' (filtered)' : '' ?>.
        Times and the From and To dates are in <?= e($zoneName) ?>.</p>
    <div style="overflow-x:auto;">
    <table style="width:100%; border-collapse:collapse;">
        <tr style="text-align:left; border-bottom:2px solid var(--border);">
            <th>Time</th><th>Action</th><th>User</th><th>IP</th><th>Entity</th><th>Detail</th>
        </tr>
        <?php foreach ($rows as $r): ?>
            <tr style="border-bottom:1px solid #eee;">
                <td style="padding:6px 6px 6px 0; white-space:nowrap;"><?= e(fmtDateTime((string) $r['created_at'], 'Y-m-d H:i:s T')) ?></td>
                <td><?= e((string) $r['action']) ?></td>
                <td><?= e((string) ($r['username'] ?? 'system')) ?></td>
                <td class="muted"><?= e((string) ($r['ip_address'] ?? '')) ?></td>
                <td class="muted"><?= e(trim(($r['entity_type'] ?? '') . ' ' . ($r['entity_id'] ?? ''))) ?></td>
                <td class="muted"><?= e((string) ($r['detail'] ?? '')) ?></td>
            </tr>
        <?php endforeach; ?>
        <?php if ($rows === []): ?>
            <tr><td colspan="6" class="muted" style="padding:12px 0;">No events match these filters.</td></tr>
        <?php endif; ?>
    </table>
    </div>

    <?php if ($pages > 1): ?>
        <p style="margin-top:12px;">
            <?php $gap = false; ?>
            <?php for ($p = 1; $p <= $pages; $p++): ?>
                <?php
                // First, last, and a window around the current page.
                if ($p !== 1 && $p !== $pages && abs($p - $page) > 3) {
                    if (!$gap) { echo '<span class="muted" style="margin:0 4px;">&hellip;</span>'; $gap = true; }
                    continue;
                }
                $gap = false;
                $q = http_build_query(array_merge($filterQs, ['page' => $p]));
                ?>
                <?php if ($p === $page): ?>
                    <strong style="margin:0 4px;"><?= e((string) $p) ?></strong>
                <?php else: ?>
                    <a href="/admin/audit.php?<?= e($q) ?>" style="margin:0 4px;"><?= e((string) $p) ?></a>
                <?php endif; ?>
            <?php endfor; ?>
        </p>
    <?php endif; ?>
</div>

<script nonce="<?= e(cspNonce()) ?>">
    // Inline onchange is blocked by the CSP, so submit from a listener.
    document.getElementById('action').addEventListener('change', function () {
        document.getElementById('auditFilters').submit();
    });
</script>

<?php require __DIR__ . '/../includes/layout/footer.php'; ?>
