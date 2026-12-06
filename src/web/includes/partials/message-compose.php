<?php
/**
 * The message composer shared by the group Message tab and the course People
 * page: who it goes to, a subject, a rich text body, and file attachments.
 *
 * Expects from the caller:
 *   $composeAction    string  form action URL
 *   $composeFields    string  extra hidden inputs (action, ids), already escaped
 *   $recipientGroups  array   groups the sender may write to
 *   $recipientPeople  array   people the sender may write to
 *   $recipientPreset  array   chips to start with, e.g. ['group:4']
 *
 * Author: Tim Rice
 *
 * The HTML body is sanitized when it becomes an email (NotificationService).
 */

declare(strict_types=1);
if (!defined('APP_ROOT')) { return; }

use Lms\MailAttachmentService;
?>

<form method="post" action="<?= e($composeAction) ?>" enctype="multipart/form-data" data-message-compose
      data-confirm="Send this message?" data-confirm-title="Send message" data-confirm-button="Send">
    <?= csrfField() ?>
    <?= $composeFields ?>

    <?php require __DIR__ . '/recipient-picker.php'; ?>

    <div class="form-group">
        <label for="msg_subject">Subject</label>
        <input class="form-control" type="text" id="msg_subject" name="subject" maxlength="200" required>
    </div>

    <div class="form-group">
        <label for="msg_body">Message</label>
        <?php // No `required`: the editor hides this textarea and the browser
              // could not focus it. The script below checks the body instead. ?>
        <textarea class="form-control" id="msg_body" name="body" rows="8" data-richtext></textarea>
        <p class="alert alert-error" data-compose-error hidden style="margin:8px 0 0;"></p>
    </div>

    <div class="form-group">
        <label for="msg_files">Attachments</label>
        <input class="form-control" type="file" id="msg_files" name="attachments[]" multiple>
        <p class="muted" style="margin:6px 0 0; font-size:0.85rem;">
            Up to <?= e((string) MailAttachmentService::MAX_FILES) ?> files,
            <?= e((string) (int) round(MailAttachmentService::MAX_BYTES_EACH / 1048576)) ?> MB each and
            <?= e((string) (int) round(MailAttachmentService::MAX_BYTES_TOTAL / 1048576)) ?> MB in total.
            <?= e(MailAttachmentService::acceptSummary()) ?>.
        </p>
    </div>

    <button class="btn" type="submit"><i class="bi bi-send"></i> Send</button>
</form>

<script nonce="<?= e(cspNonce()) ?>">
// Registered at parse time so it runs before the confirm dialog's capture listener.
document.addEventListener('submit', function (ev) {
    var form = ev.target;
    if (!form.matches || !form.matches('[data-message-compose]')) { return; }

    var note = form.querySelector('[data-compose-error]');
    var surface = form.querySelector('.rt-surface');
    var textarea = form.querySelector('textarea[name="body"]');
    // The editing surface is the live copy; the textarea is only synced on blur.
    var text = (surface ? surface.textContent : (textarea ? textarea.value : '')) || '';
    var hasContent = text.trim() !== '' || (surface && surface.querySelector('img'));
    var hasRecipient = form.querySelector('input[name="recipients[]"]') !== null;

    var problem = '';
    if (!hasRecipient) {
        problem = 'Choose at least one group or person to write to.';
    } else if (!hasContent) {
        problem = 'Write a message before sending.';
    }
    if (problem === '') {
        if (note) { note.hidden = true; }
        return;
    }
    ev.preventDefault();
    ev.stopImmediatePropagation();
    if (note) {
        note.textContent = problem;
        note.hidden = false;
    }
}, true);
</script>
<script src="<?= e(asset('/assets/js/recipient-picker.js')) ?>"></script>
<script src="<?= e(asset('/assets/js/rich-text.js')) ?>"></script>
