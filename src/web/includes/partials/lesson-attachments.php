<?php
/**
 * Attached files panel for the lesson editor: the handouts that appear in the
 * lesson's Downloads strip, or wherever the author places [[downloads]].
 * Available on every lesson type. Expects $lesson and $uid in scope.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);
if (!defined('APP_ROOT') || !isset($lesson)) { return; }

$attachments = \Lms\MediaService::lessonDownloads((int) $lesson['id']);

// The picker offers only files not attached yet.
$attachedIds = array_map(static fn (array $a): int => (int) $a['id'], $attachments);
$library = array_filter(
    \Lms\MediaService::listByKinds(\Lms\MediaService::ATTACHMENT_KINDS, (int) ($user['id'] ?? 0)),
    static fn (array $m): bool => !in_array((int) $m['id'], $attachedIds, true)
);

$humanSize = static function (int $bytes): string {
    if ($bytes >= 1048576) { return number_format($bytes / 1048576, 1) . ' MB'; }
    if ($bytes >= 1024) { return (string) (int) round($bytes / 1024) . ' KB'; }
    return $bytes . ' B';
};
?>
<details class="card" style="margin:14px 0; padding:12px;" <?= $attachments !== [] ? 'open' : '' ?>>
    <summary style="cursor:pointer; font-weight:600;">
        <i class="bi bi-paperclip"></i> Attached files (Downloads)<?= $attachments !== [] ? ' &mdash; ' . count($attachments) : '' ?>
    </summary>
    <p class="muted" style="font-size:0.85rem; margin-top:8px;">
        Handouts learners can download: PDFs, documents, spreadsheets, or zip archives.
        They are listed automatically at the end of the lesson, or exactly where you
        type <code>[[downloads]]</code> in the lesson text.
    </p>

    <?php if ($attachments !== []): ?>
        <table class="table" style="margin-bottom:12px;">
            <thead>
                <tr><th>File</th><th>Size</th><th>Remove</th></tr>
            </thead>
            <tbody>
                <?php foreach ($attachments as $a): ?>
                    <tr>
                        <td>
                            <i class="bi <?= ($a['kind'] ?? '') === 'pdf' ? 'bi-file-earmark-pdf' : 'bi-file-earmark-arrow-down' ?>"></i>
                            <a href="<?= e(mediaUrl($a, true)) ?>"><?= e((string) $a['original_name']) ?></a>
                        </td>
                        <td class="muted"><?= e($humanSize((int) $a['size_bytes'])) ?></td>
                        <td>
                            <label>
                                <input type="checkbox" name="attachment_remove[]" value="<?= (int) $a['id'] ?>">
                                Remove
                            </label>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <p class="muted" style="font-size:0.85rem;">
            Removing takes the file off this lesson. It stays in the media library.
        </p>
    <?php endif; ?>

    <div class="form-group">
        <label for="attachment_files">Upload files (you can select several)</label>
        <input class="form-control" type="file" id="attachment_files" name="attachment_files[]" multiple>
    </div>

    <?php if ($library !== []): ?>
        <div class="form-group">
            <label for="attachment_ids">or attach files already in the library</label>
            <select class="form-control" id="attachment_ids" name="attachment_ids[]" multiple size="5">
                <?php foreach ($library as $m): ?>
                    <option value="<?= (int) $m['id'] ?>">
                        <?= e($m['original_name'] . ' [' . $m['kind'] . ' #' . $m['id'] . ']') ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <p class="muted" style="font-size:0.85rem; margin:4px 0 0;">
                Hold Ctrl (Cmd on a Mac) to pick more than one.
            </p>
        </div>
    <?php endif; ?>
</details>
