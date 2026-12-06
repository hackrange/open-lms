<?php
/**
 * Per-course editors for the enrollment and application decision emails.
 *
 * Expects $courseId and $courseToken from the caller.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);
if (!defined('APP_ROOT')) { return; }

use Lms\EmailTemplateService;

$templateFormUrl = '/courses/people.php?c=' . $courseToken;
?>

<details style="margin-top:14px; border-top:1px solid #eee; padding-top:12px;">
    <summary class="btn btn-secondary" style="display:inline-block; cursor:pointer; list-style:none;">
        <i class="bi bi-envelope-paper-heart"></i> Email templates
    </summary>

    <p class="muted" style="margin:10px 0 4px;">What this course says when someone is enrolled, and when their
        application is approved or declined. Leave a field blank to fall back to the default wording.</p>
    <p class="muted" style="margin:0 0 12px; font-size:0.85rem;">
        Placeholders:
        <?php $first = true; foreach (EmailTemplateService::PLACEHOLDERS as $token => $help): ?>
            <?= $first ? '' : ', ' ?><code title="<?= e($help) ?>"><?= e($token) ?></code>
            <?php $first = false; ?>
        <?php endforeach; ?>.
        A paragraph whose placeholder has nothing behind it is left out, so the class start line
        disappears by itself once the class has begun.
    </p>

    <?php foreach (EmailTemplateService::KINDS as $kind => $label): ?>
        <?php $tpl = EmailTemplateService::get($courseId, $kind); ?>
        <div style="border:1px solid #eee; border-radius:6px; padding:12px; margin-bottom:12px;">
            <form method="post" action="<?= e($templateFormUrl) ?>">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="save_email_template">
                <input type="hidden" name="template_key" value="<?= e($kind) ?>">

                <div style="display:flex; gap:10px; align-items:baseline; flex-wrap:wrap;">
                    <strong style="flex:1; min-width:160px;"><?= e($label) ?></strong>
                    <?php if ($tpl['is_custom']): ?>
                        <span class="muted" style="font-size:0.8rem;">edited for this course</span>
                    <?php else: ?>
                        <span class="muted" style="font-size:0.8rem;">default wording</span>
                    <?php endif; ?>
                </div>

                <label class="muted" style="display:block; font-weight:normal; margin:8px 0;">
                    <input type="checkbox" name="is_enabled" value="1" <?= $tpl['is_enabled'] ? 'checked' : '' ?>>
                    Send this email
                </label>

                <div class="form-group" style="margin-bottom:8px;">
                    <label for="tpl_subject_<?= e($kind) ?>">Subject</label>
                    <input class="form-control" type="text" id="tpl_subject_<?= e($kind) ?>" name="subject"
                           maxlength="200" value="<?= e((string) $tpl['subject']) ?>">
                </div>
                <div class="form-group" style="margin-bottom:8px;">
                    <label for="tpl_heading_<?= e($kind) ?>">Heading</label>
                    <input class="form-control" type="text" id="tpl_heading_<?= e($kind) ?>" name="heading"
                           maxlength="120" value="<?= e((string) $tpl['heading']) ?>">
                </div>
                <div class="form-group" style="margin-bottom:8px;">
                    <label for="tpl_body_<?= e($kind) ?>">Message</label>
                    <textarea class="form-control" id="tpl_body_<?= e($kind) ?>" name="body"
                              rows="10"><?= e((string) $tpl['body']) ?></textarea>
                </div>
                <div class="form-group" style="margin-bottom:8px;">
                    <label for="tpl_button_<?= e($kind) ?>">Button label</label>
                    <input class="form-control" type="text" id="tpl_button_<?= e($kind) ?>" name="button_label"
                           maxlength="60" style="max-width:260px;" value="<?= e((string) $tpl['button_label']) ?>">
                </div>

                <div style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
                    <button class="btn" type="submit"><i class="bi bi-save"></i> Save</button>
                    <a class="btn btn-secondary" target="_blank" rel="noopener"
                       href="/courses/email-preview.php?c=<?= e($courseToken) ?>&t=<?= e($kind) ?>">
                        <i class="bi bi-eye"></i> Preview</a>
                </div>
            </form>

            <?php if ($tpl['is_custom']): ?>
                <form method="post" action="<?= e($templateFormUrl) ?>" style="margin-top:8px;"
                      data-confirm="Put this email back to the default wording?"
                      data-confirm-title="Reset template" data-confirm-button="Reset">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="reset_email_template">
                    <input type="hidden" name="template_key" value="<?= e($kind) ?>">
                    <button class="btn btn-secondary" type="submit">
                        <i class="bi bi-arrow-counterclockwise"></i> Reset to default</button>
                </form>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>
</details>
