<?php
/**
 * Backup and restore: create a full database dump, download it, restore one, or
 * upload a dump from elsewhere and restore it. Administrators only.
 *
 * Every restore first takes an automatic pre-restore backup.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Acl;
use Lms\Security;
use Lms\AuditLog;
use Lms\BackupJob;
use Lms\BackupService;
use Lms\Config;

$user = Acl::requireAuth();
$uid  = (int) $user['id'];
if (!Acl::isAdmin($uid)) {
    http_response_code(403);
    exit('Administrators only.');
}

$dir = BackupJob::dir();

$validName    = static fn (string $name): bool => BackupJob::validName($name);
$stamp        = static fn (): string => date('Y-m-d_His');
/** True for a full archive backup (as opposed to a plain .sql dump). */
$isTgz        = static fn (string $name): bool => substr($name, -7) === '.tar.gz';
$validToken   = static fn (string $t): bool => BackupJob::validToken($t);
$progressFile = static fn (string $t): string => BackupJob::progressFile($t);

// --------------------------------------------------------------- download (raw)
if (isset($_GET['download'])) {
    $name = basename((string) $_GET['download']);
    $path = $dir . '/' . $name;
    if (!$validName($name) || !is_file($path)) {
        http_response_code(404);
        exit('Not found.');
    }
    AuditLog::record('backup_download', $uid, 'backup', null, $name);
    @set_time_limit(0);
    header('Content-Type: ' . ($isTgz($name) ? 'application/gzip' : 'application/sql'));
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Content-Length: ' . filesize($path));
    header('X-Content-Type-Options: nosniff');
    readfile($path);
    exit;
}

// ------------------------------------------------------- progress poll (AJAX)
// Polled by the browser while a create or restore runs.
if (isset($_GET['progress'])) {
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    $t  = (string) $_GET['progress'];
    $pf = $validToken($t) ? $progressFile($t) : '';
    if ($pf !== '' && is_file($pf)) {
        readfile($pf);
    } else {
        echo json_encode(['state' => 'unknown', 'percent' => 0, 'phase' => 'starting', 'detail' => '']);
    }
    exit;
}

$notice = $_SESSION['backup_notice'] ?? '';
$error  = $_SESSION['backup_error'] ?? '';
unset($_SESSION['backup_notice'], $_SESSION['backup_error']);

// ------------------------------------------------------------------- POST actions
// Create and restore run in the background worker (BackupJob).
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Security::requireCsrf();
    $action = (string) ($_POST['action'] ?? '');
    $token  = (string) ($_POST['progress_token'] ?? '');
    $ajax   = strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';
    $result = null;

    if ($action === 'delete') {
        $name = basename((string) ($_POST['file'] ?? ''));
        if ($validName($name) && is_file($dir . '/' . $name)) {
            @unlink($dir . '/' . $name);
            AuditLog::record('backup_delete', $uid, 'backup', null, $name);
            $_SESSION['backup_notice'] = 'Deleted ' . $name . '.';
        } else {
            $_SESSION['backup_error'] = 'That backup was not found.';
        }
        redirect('/admin/backup.php');
    } elseif ($action === 'create' || $action === 'create_full') {
        $result = BackupJob::queue($action, '', $uid, $token);
    } elseif ($action === 'restore') {
        $result = BackupJob::queue('restore', basename((string) ($_POST['file'] ?? '')), $uid, $token);
    } elseif ($action === 'upload_restore') {
        // Only the upload happens in this request; the restore is queued.
        @set_time_limit(0);
        $f     = $_FILES['backup_file'] ?? null;
        $lower = strtolower((string) ($f['name'] ?? ''));
        $ext   = (substr($lower, -7) === '.tar.gz' || substr($lower, -4) === '.tgz') ? 'tar.gz' : (substr($lower, -4) === '.sql' ? 'sql' : '');
        if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
            $result = ['status' => 'error', 'message' => 'No valid backup file was uploaded.', 'token' => ''];
        } elseif ($ext === '') {
            $result = ['status' => 'error', 'message' => 'Only .sql or .tar.gz backup files are accepted.', 'token' => ''];
        } elseif (BackupJob::activeToken() !== '') {
            $result = ['status' => 'error', 'message' => 'A backup or restore is already running. Wait for it to finish.', 'token' => ''];
        } else {
            $name = 'lms_upload_' . $stamp() . '.' . $ext;
            if (!move_uploaded_file($f['tmp_name'], $dir . '/' . $name)) {
                $result = ['status' => 'error', 'message' => 'Could not store the uploaded file.', 'token' => ''];
            } else {
                @chmod($dir . '/' . $name, 0600);
                $result = BackupJob::queue('restore', $name, $uid, $token);
            }
        }
    }

    if ($result !== null) {
        if ($result['status'] === 'queued') {
            AuditLog::record('backup_job_queued', $uid, 'backup', null, $action);
        }
        if ($ajax) {
            header('Content-Type: application/json');
            header('Cache-Control: no-store');
            Security::sendCsrfHeader();
            echo json_encode($result);
            exit;
        }
        $_SESSION[$result['status'] === 'queued' ? 'backup_notice' : 'backup_error'] = $result['status'] === 'queued'
            ? 'Started in the background. This page shows the result when it finishes.'
            : $result['message'];
        redirect('/admin/backup.php');
    }
}

// A waiting or running job reopens its progress ring.
$activeToken = BackupJob::activeToken();
if ($activeToken === '' && ($last = BackupJob::takeLastResult()) !== null) {
    if (!empty($last['ok'])) {
        $notice = (string) ($last['message'] ?? '');
    } else {
        $error = (string) ($last['message'] ?? '');
    }
}

// -------------------------------------------------------------------- list backups
// Drop stale progress files.
foreach (glob($dir . '/.progress_*.json') ?: [] as $stale) {
    if (is_file($stale) && (time() - (int) filemtime($stale)) > 3600) {
        @unlink($stale);
    }
}

$backups = [];
$listed = array_merge(glob($dir . '/*.sql') ?: [], glob($dir . '/*.tar.gz') ?: []);
foreach ($listed as $path) {
    $name = basename($path);
    if ($validName($name)) {
        $backups[] = ['name' => $name, 'size' => (int) filesize($path), 'mtime' => (int) filemtime($path)];
    }
}
usort($backups, static fn ($a, $b) => $b['mtime'] <=> $a['mtime']);

$fmtSize = static function (int $b): string {
    if ($b >= 1048576) { return round($b / 1048576, 2) . ' MB'; }
    return round($b / 1024, 1) . ' KB';
};

$pageTitle   = 'Backup & Restore';
$currentPage = 'backup';
require __DIR__ . '/../includes/layout/header.php';
?>

<?php if ($error !== ''): ?><div class="alert alert-error"><?= e($error) ?></div><?php endif; ?>
<?php if ($notice !== ''): ?><div class="alert alert-success"><?= e($notice) ?></div><?php endif; ?>

<div class="alert alert-warning">
    <i class="bi bi-exclamation-triangle"></i>
    A restore <strong>replaces all current data</strong> with the contents of the backup. This affects every user.
    Before anything is replaced, the backup is checked and a snapshot of the current data is saved and checked; if either check fails the restore does not start, and if the database cannot be loaded the snapshot is put back. Backups contain sensitive data
    (including encrypted secrets and password hashes); keep downloaded files secure. A database-only (.sql) backup
    does not include uploaded media; a full (.tar.gz) backup includes the media library and branding files.
</div>

<div class="card" style="margin-bottom:18px;">
    <h3><i class="bi bi-database-down"></i> Create a backup</h3>
    <p class="muted">
        <strong>Database only</strong> dumps the schema, data, routines, and triggers to a portable .sql file.
        <strong>Full backup</strong> adds the persistent media library and branding files and packages everything as
        a single .tar.gz archive, so it can be carried to another deployment and restored there in one step.
        Large media libraries make the full backup bigger and slower to build. Backups and restores run in the background: you can leave this page and come back, and the result is shown here when the job finishes.
    </p>
    <div style="display:flex; gap:10px; flex-wrap:wrap;">
        <form method="post" action="/admin/backup.php" data-bk="create" data-bk-title="Creating database backup">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="create">
            <button class="btn btn-secondary" type="submit"><i class="bi bi-filetype-sql"></i> Database only (.sql)</button>
        </form>
        <form method="post" action="/admin/backup.php" data-bk="create" data-bk-title="Creating full backup">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="create_full">
            <button class="btn" type="submit"><i class="bi bi-file-earmark-zip"></i> Full backup with media (.tar.gz)</button>
        </form>
    </div>
</div>

<div class="card" style="margin-bottom:18px;">
    <h3><i class="bi bi-collection"></i> Backups</h3>
    <?php if ($backups === []): ?>
        <p class="muted">No backups yet.</p>
    <?php else: ?>
        <table style="width:100%; border-collapse:collapse;">
            <tr style="text-align:left; border-bottom:2px solid var(--border);">
                <th>File</th><th>Type</th><th>Size</th><th>Created</th><th style="text-align:right;">Actions</th>
            </tr>
            <?php foreach ($backups as $b): ?>
                <tr style="border-bottom:1px solid #eee;">
                    <td style="padding:6px 0; font-family:Consolas,monospace; font-size:0.85rem;"><?= e($b['name']) ?></td>
                    <td><?= $isTgz($b['name']) ? 'Full (DB + media)' : 'Database' ?></td>
                    <td><?= e($fmtSize($b['size'])) ?></td>
                    <td class="muted"><?= e(date('M j, Y g:i A', $b['mtime'])) ?></td>
                    <td style="text-align:right; white-space:nowrap;">
                        <a class="btn btn-secondary btn-sm" href="/admin/backup.php?download=<?= e(rawurlencode($b['name'])) ?>"><i class="bi bi-download"></i></a>
                        <form method="post" action="/admin/backup.php" style="display:inline;" data-bk="restore" data-bk-title="Restoring backup"
                              data-confirm="Restore &quot;<?= e($b['name']) ?>&quot;? This replaces ALL current data. A pre-restore snapshot will be saved first."
                              data-confirm-title="Restore backup" data-confirm-button="Restore" data-confirm-danger>
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="restore">
                            <input type="hidden" name="file" value="<?= e($b['name']) ?>">
                            <button class="btn btn-sm" type="submit"><i class="bi bi-arrow-counterclockwise"></i> Restore</button>
                        </form>
                        <form method="post" action="/admin/backup.php" style="display:inline;"
                              data-confirm="Delete &quot;<?= e($b['name']) ?>&quot;?" data-confirm-title="Delete backup" data-confirm-button="Delete" data-confirm-danger>
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="file" value="<?= e($b['name']) ?>">
                            <button class="btn btn-secondary btn-sm" type="submit"><i class="bi bi-trash"></i></button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
        </table>
    <?php endif; ?>
</div>

<div class="card">
    <h3><i class="bi bi-database-up"></i> Upload and restore</h3>
    <p class="muted">
        Restore from a .sql dump or a full .tar.gz archive taken on this or another instance. Encrypted secrets
        (TOTP seeds, SAML keys, the SMTP password, Microsoft, OIDC and Turnstile secrets, and stored lab credentials) only decrypt when the target instance shares the source encryption key;
        a full archive records a key fingerprint and warns you on a mismatch. Local password logins always work.
    </p>
    <form method="post" action="/admin/backup.php" enctype="multipart/form-data" id="upload-restore-form" data-bk="upload" data-bk-title="Uploading and restoring"
          data-confirm="Upload and restore this file? This replaces ALL current data. A pre-restore snapshot will be saved first."
          data-confirm-title="Upload and restore" data-confirm-button="Restore" data-confirm-danger>
        <?= csrfField() ?>
        <input type="hidden" name="action" value="upload_restore">
        <div class="form-group">
            <input class="form-control" type="file" name="backup_file" accept=".sql,.tar.gz,.tgz" required>
        </div>
        <button class="btn" type="submit"><i class="bi bi-arrow-counterclockwise"></i> Upload and restore</button>
    </form>
</div>

<div class="card" style="margin-top:18px;">
    <details>
        <summary style="cursor:pointer; font-weight:600;">
            <i class="bi bi-signpost-2"></i> Migrating to a new instance
        </summary>
        <div style="margin-top:12px;">
            <p class="muted">
                A full (.tar.gz) backup is portable: it carries the database, the media library, and branding
                files. Use it to move this platform to a new deployment.
            </p>
            <ol style="line-height:1.7;">
                <li>
                    <strong>Match the encryption key first.</strong> On the new instance, copy the
                    <code>encryption.key</code> value from the source <code>config.php</code>
                    (at <code>/persistent/config/config.php</code>) into the new instance's <code>config.php</code>,
                    then restart its container. The key lives in the file, not the database, so encrypted secrets
                    (TOTP seeds, SAML keys, the SMTP password, Microsoft, OIDC and Turnstile secrets, and stored lab credentials) only decrypt when the keys match. If you skip this step, local
                    password logins still work, but those secrets will not.
                </li>
                <li>
                    <strong>Create the backup.</strong> On the source instance, choose
                    <em>Full backup with media (.tar.gz)</em> above, then download the archive.
                </li>
                <li>
                    <strong>Restore on the new instance.</strong> Open this page there, use
                    <em>Upload and restore</em>, and select the archive. A pre-restore snapshot is saved
                    automatically before anything is overwritten.
                </li>
                <li>
                    <strong>Let it finish.</strong> The restore replays the database, re-applies any pending
                    migrations, and copies the media and branding files into place. A key-fingerprint mismatch is
                    reported in the result message so you know if step 1 was missed.
                </li>
                <li>
                    <strong>Verify.</strong> Sign in on the new instance and confirm courses, media, and sign-in
                    (including TOTP or SSO) all work.
                </li>
            </ol>
            <p class="muted">
                Keep the archive secure in transit: it contains password hashes and encrypted secrets.
            </p>
        </div>
    </details>
</div>

<div id="bk-active" data-token="<?= e($activeToken) ?>" hidden></div>
<script src="<?= e(asset('/assets/js/backup-progress.js')) ?>"></script>

<?php require __DIR__ . '/../includes/layout/footer.php'; ?>
