<?php
/**
 * Media library: upload assets and review what has been uploaded.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Acl;
use Lms\Security;
use Lms\MediaService;
use Lms\CourseService;

$user = Acl::requirePermission('media.manage');
$uid  = (int) $user['id'];

// Whatever the redirect below left for this render.
$flash  = takeFlash();
$error  = $flash['error'];
$notice = $flash['notice'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // A POST over post_max_size arrives with empty $_POST/$_FILES; catch it
    // so the user gets a clear message, not a CSRF failure.
    $tooLarge = $_POST === [] && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0;

    // Answer with a redirect so the browser never holds a repeatable POST.
    Security::requireCsrf();
    if (($_POST['action'] ?? '') === 'upload' && !empty($_FILES['file']['name'])) {
        $r = MediaService::upload($uid, $_FILES['file']);
        if ($r['status'] === 'ok') {
            flash('notice', 'Uploaded (asset #' . $r['id'] . ').');
        } else {
            flash('error', $r['message']);
        }
    } elseif (($_POST['action'] ?? '') === 'add_link') {
        $r = MediaService::addLink($uid, (string) ($_POST['url'] ?? ''), (string) ($_POST['title'] ?? ''));
        if ($r['status'] === 'ok') {
            flash('notice', 'Link added (asset #' . $r['id'] . ').');
        } else {
            flash('error', $r['message']);
        }
    } elseif (in_array($_POST['action'] ?? '', ['rename_media', 'delete_media'], true)
        && !MediaService::canManage($uid, (int) ($_POST['media_id'] ?? 0))) {
        // Same answer whether the asset is someone else's or does not exist.
        \Lms\AuditLog::record('media_change_refused', $uid, 'media', (int) ($_POST['media_id'] ?? 0));
        flash('error', 'You can only rename or delete media that you uploaded.');
    } elseif (($_POST['action'] ?? '') === 'rename_media') {
        MediaService::rename((int) ($_POST['media_id'] ?? 0), (string) ($_POST['name'] ?? ''), $uid);
        flash('notice', 'Renamed.');
    } elseif (($_POST['action'] ?? '') === 'delete_media') {
        MediaService::delete((int) ($_POST['media_id'] ?? 0), $uid);
        flash('notice', 'Deleted from the library.');
    } elseif ($tooLarge) {
        flash('error', 'That file exceeds the maximum allowed upload size.');
    }
    redirect('/admin/media.php', 303);
}

$courseFilter = (int) ($_GET['course'] ?? 0);
$courses      = CourseService::listAll();
$courseName   = '';
foreach ($courses as $c) {
    if ((int) $c['id'] === $courseFilter) { $courseName = (string) $c['title']; break; }
}
if ($courseFilter > 0 && $courseName === '') { $courseFilter = 0; } // unknown id
// Fallback when the datalist id was not set (no JS): match the typed name.
if ($courseFilter === 0 && trim((string) ($_GET['course_name'] ?? '')) !== '') {
    $typed = trim((string) $_GET['course_name']);
    foreach ($courses as $c) {
        if (strcasecmp((string) $c['title'], $typed) === 0) {
            $courseFilter = (int) $c['id'];
            $courseName   = (string) $c['title'];
            break;
        }
    }
}
// Everyone but an administrator sees their own uploads and their courses'
// media, never the whole library.
$media = MediaService::listFor($uid);
if ($courseFilter > 0) {
    $inCourse = array_column(MediaService::listByCourse($courseFilter), 'id');
    $media = array_values(array_filter($media, static fn (array $m): bool => in_array($m['id'], $inCourse, false)));
}
$usage = MediaService::usageCounts();

$pageTitle   = 'Media Library';
$currentPage = 'media';
require __DIR__ . '/../includes/layout/header.php';

$fmtSize = static function (int $bytes): string {
    $units = ['B', 'KB', 'MB', 'GB'];
    $i = 0;
    $n = (float) $bytes;
    while ($n >= 1024 && $i < count($units) - 1) { $n /= 1024; $i++; }
    return round($n, 1) . ' ' . $units[$i];
};
?>

<?php if ($error !== ''): ?>
    <div class="alert alert-error"><?= e($error) ?></div>
<?php endif; ?>
<?php if ($notice !== ''): ?>
    <div class="alert alert-success"><?= e($notice) ?></div>
<?php endif; ?>

<div class="card" style="margin-bottom:18px;">
    <h3><i class="bi bi-upload"></i> Upload media</h3>
    <form method="post" action="/admin/media.php" enctype="multipart/form-data" id="media-upload-form">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="upload">
        <div class="form-group">
            <input class="form-control" type="file" name="file" id="media-file" required>
            <small class="muted">Video, audio, PDF, images, presentations, and common document types. Up to 3 GB.
                Large files are sent in pieces: if the connection drops, choose the same file again within a day
                and the upload carries on from where it stopped.</small>
        </div>
        <div id="upload-progress" hidden style="margin:12px 0;">
            <div style="height:16px; background:#eee; border-radius:8px; overflow:hidden;">
                <div id="upload-bar" style="height:100%; width:0%; background:var(--brand,#d71105); transition:width .12s ease;"></div>
            </div>
            <div id="upload-pct" class="muted" style="font-size:0.85rem; margin-top:5px;">0%</div>
            <div id="upload-note" class="muted" style="font-size:0.85rem; margin-top:3px;"></div>
        </div>
        <div id="upload-msg"></div>
        <button class="btn" type="submit" id="media-upload-btn"><i class="bi bi-upload"></i> Upload</button>
        <button class="btn btn-secondary" type="button" id="upload-cancel" hidden>Cancel</button>
    </form>
</div>
<script src="<?= e(asset('/assets/js/chunked-upload.js')) ?>"></script>
<script src="<?= e(asset('/assets/js/media-upload.js')) ?>"></script>

<div class="card" style="margin-bottom:18px;">
    <h3><i class="bi bi-link-45deg"></i> Add a link</h3>
    <p class="muted">Store a hyperlink to an external document or video. Signed-in learners open it through the
        access-controlled handler, and you can add it to a multimedia lesson like any other asset.</p>
    <form method="post" action="/admin/media.php">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="add_link">
        <div class="form-group">
            <label for="link-title">Title</label>
            <input class="form-control" type="text" id="link-title" name="title" maxlength="255"
                   placeholder="e.g. Onboarding handbook (PDF)">
        </div>
        <div class="form-group">
            <label for="link-url">URL</label>
            <input class="form-control" type="url" id="link-url" name="url" required
                   placeholder="https://example.com/document.pdf">
            <small class="muted">Must be a full http or https link.</small>
        </div>
        <button class="btn" type="submit"><i class="bi bi-link-45deg"></i> Add link</button>
    </form>
</div>

<div class="card">
    <h3><i class="bi bi-collection"></i> Library</h3>

    <div style="display:flex; gap:14px; flex-wrap:wrap; align-items:flex-end; margin-bottom:14px;">
        <form method="get" action="/admin/media.php" style="margin:0;">
            <label for="course-filter" style="display:block; font-size:0.85rem; margin-bottom:4px;">Show files used in a course</label>
            <div style="display:flex; gap:6px;">
                <input class="form-control" list="course-list" id="course-filter" name="course_name"
                       placeholder="Type a course name..." value="<?= e($courseName) ?>" style="min-width:260px;">
                <datalist id="course-list">
                    <?php foreach ($courses as $c): ?>
                        <option data-id="<?= (int) $c['id'] ?>" value="<?= e((string) $c['title']) ?>"></option>
                    <?php endforeach; ?>
                </datalist>
                <input type="hidden" name="course" id="course-id" value="<?= (int) $courseFilter ?>">
                <button class="btn" type="submit">Filter</button>
                <?php if ($courseFilter > 0): ?>
                    <a class="btn btn-secondary" href="/admin/media.php">Clear</a>
                <?php endif; ?>
            </div>
        </form>
        <div style="flex:1; min-width:220px;">
            <label for="name-filter" style="display:block; font-size:0.85rem; margin-bottom:4px;">Find by file name</label>
            <input class="form-control" type="search" id="name-filter" placeholder="Type to filter the list below...">
        </div>
    </div>

    <?php if ($courseFilter > 0): ?>
        <p class="muted" style="font-size:0.88rem;">Showing <?= count($media) ?> file(s) used in
            <strong><?= e($courseName) ?></strong>. <a href="/admin/media.php">Show all</a></p>
    <?php endif; ?>

    <?php if ($media === []): ?>
        <p class="muted"><?= $courseFilter > 0 ? 'No library files are used in that course.' : 'No media uploaded yet.' ?></p>
    <?php else: ?>
        <table style="width:100%; border-collapse:collapse;" id="media-table">
            <tr style="text-align:left; border-bottom:2px solid var(--border);">
                <th>#</th><th>Name</th><th>Kind</th><th>Size</th><th>Used by</th><th style="text-align:right;">Actions</th>
            </tr>
            <?php foreach ($media as $m): ?>
                <?php
                    $isLink = ($m['kind'] ?? '') === 'link';
                    $uses   = $usage[(int) $m['id']] ?? 0;
                    $delMsg = $uses > 0
                        ? 'This file is attached to ' . $uses . ' lesson(s). Deleting it removes it from them and cannot be undone. Continue?'
                        : 'Delete this file from the library? This cannot be undone.';
                ?>
                <tr class="media-row" data-name="<?= e(mb_strtolower((string) $m['original_name'])) ?>" style="border-bottom:1px solid #eee;">
                    <td style="padding:6px 0;"><?= e((string) $m['id']) ?></td>
                    <td>
                        <?= e($m['original_name']) ?>
                        <?php if ($isLink && !empty($m['external_url'])): ?>
                            <br><small class="muted" style="word-break:break-all;"><?= e((string) $m['external_url']) ?></small>
                        <?php endif; ?>
                        <details style="margin-top:4px;">
                            <summary style="cursor:pointer; font-size:0.8rem; color:var(--brand);">Rename</summary>
                            <form method="post" action="/admin/media.php" style="display:flex; gap:6px; margin-top:6px; max-width:520px;">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="rename_media">
                                <input type="hidden" name="media_id" value="<?= (int) $m['id'] ?>">
                                <input class="form-control" type="text" name="name" required maxlength="255"
                                       value="<?= e((string) $m['original_name']) ?>" style="flex:1;">
                                <button class="btn btn-secondary" type="submit">Save</button>
                            </form>
                        </details>
                    </td>
                    <td><?= e((string) $m['kind']) ?></td>
                    <td><?= $isLink ? '<span class="muted">&mdash;</span>' : e($fmtSize((int) $m['size_bytes'])) ?></td>
                    <td><?= $uses > 0 ? (int) $uses . ' lesson' . ($uses === 1 ? '' : 's') : '<span class="muted">&mdash;</span>' ?></td>
                    <td style="text-align:right; white-space:nowrap;">
                        <?php if ($isLink): ?>
                            <a href="<?= e(mediaUrl($m)) ?>" target="_blank" rel="noopener noreferrer">Open link <i class="bi bi-box-arrow-up-right"></i></a>
                        <?php else: ?>
                            <a href="<?= e(mediaUrl($m, true)) ?>">Download</a>
                        <?php endif; ?>
                        <form method="post" action="/admin/media.php" style="display:inline; margin-left:8px;"
                              data-confirm="<?= e($delMsg) ?>" data-confirm-danger>
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="delete_media">
                            <input type="hidden" name="media_id" value="<?= (int) $m['id'] ?>">
                            <button class="btn btn-secondary" type="submit"><i class="bi bi-trash"></i> Delete</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
        </table>
    <?php endif; ?>
</div>

<script nonce="<?= e(cspNonce()) ?>">
(function () {
    // Course type-ahead: map the chosen datalist option back to its course id.
    var courseInput = document.getElementById('course-filter');
    var courseId    = document.getElementById('course-id');
    var courseList  = document.getElementById('course-list');
    if (courseInput && courseId && courseList) {
        var sync = function () {
            var id = '0';
            var opts = courseList.options;
            for (var i = 0; i < opts.length; i++) {
                if (opts[i].value === courseInput.value) { id = opts[i].getAttribute('data-id') || '0'; break; }
            }
            courseId.value = id;
        };
        courseInput.addEventListener('input', sync);
        courseInput.addEventListener('change', sync);
    }

    // Instant client-side filter of the library by file name.
    var nameFilter = document.getElementById('name-filter');
    if (nameFilter) {
        nameFilter.addEventListener('input', function () {
            var q = nameFilter.value.trim().toLowerCase();
            document.querySelectorAll('#media-table .media-row').forEach(function (row) {
                var name = row.getAttribute('data-name') || '';
                row.hidden = q !== '' && name.indexOf(q) === -1;
            });
        });
    }
})();
</script>

<?php require __DIR__ . '/../includes/layout/footer.php'; ?>
