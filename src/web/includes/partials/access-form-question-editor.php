<?php
/**
 * Add or change one question of a course's application form.
 *
 * Expects: $editing (the question being edited; key '' for a new one),
 *          $selfUrl, $atLimit.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);
if (!defined('APP_ROOT')) { return; }

use Lms\AccessFormService;

$isNew = (string) $editing['key'] === '';
?>
<div class="card" style="margin-bottom:18px;" id="question">
    <h3><i class="bi bi-ui-checks"></i> <?= $isNew ? 'Add a question' : 'Edit question' ?></h3>
    <?php if ($isNew && $atLimit): ?>
        <p class="muted">This form holds the most questions it can
            (<?= e((string) AccessFormService::MAX_QUESTIONS) ?>). Delete one to add another.</p>
    <?php else: ?>
    <form method="post" action="<?= e($selfUrl) ?>">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="save_question">
        <input type="hidden" name="question_key" value="<?= e((string) $editing['key']) ?>">
        <div class="form-group">
            <label for="label">Question</label>
            <input class="form-control" type="text" id="label" name="label" required
                   maxlength="<?= e((string) AccessFormService::MAX_LABEL) ?>"
                   value="<?= e((string) $editing['label']) ?>"
                   placeholder="Why do you want to enroll in this course?">
        </div>
        <div class="form-group">
            <label for="help">Help text (optional)</label>
            <input class="form-control" type="text" id="help" name="help"
                   maxlength="<?= e((string) AccessFormService::MAX_HELP) ?>"
                   value="<?= e((string) $editing['help']) ?>">
            <small class="muted">A short hint shown under the question.</small>
        </div>
        <div style="display:flex; gap:14px; flex-wrap:wrap;">
            <div class="form-group" style="flex:1; min-width:220px;">
                <label for="qtype">Answer type</label>
                <select class="form-control" id="qtype" name="qtype">
                    <?php foreach (AccessFormService::TYPES as $typeId => $typeName): ?>
                        <option value="<?= e($typeId) ?>" <?= (string) $editing['type'] === $typeId ? 'selected' : '' ?>><?= e($typeName) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group" style="flex:1; min-width:220px;">
                <label for="section">Section heading (optional)</label>
                <input class="form-control" type="text" id="section" name="section"
                       maxlength="<?= e((string) AccessFormService::MAX_SECTION) ?>"
                       value="<?= e((string) $editing['section']) ?>" placeholder="Your background">
                <small class="muted">Questions next to each other with the same heading are grouped under it.</small>
            </div>
        </div>
        <div class="form-group">
            <label for="choices">Choices</label>
            <textarea class="form-control" id="choices" name="choices" rows="5"
                      placeholder="One choice per line"><?= e(implode("\n", (array) $editing['choices'])) ?></textarea>
            <small class="muted">For the single choice and multiple choice types only: one choice per line,
                2 to <?= e((string) AccessFormService::MAX_CHOICES) ?> of them. Other types ignore this box.</small>
        </div>
        <div class="form-group">
            <label>
                <input type="checkbox" name="required" value="1" <?= !empty($editing['required']) ? 'checked' : '' ?>>
                Required: the applicant must answer it
            </label>
            <small class="muted">Leave unticked to make the question optional.</small>
        </div>
        <div class="form-group">
            <label>
                <input type="checkbox" name="enabled" value="1" <?= !empty($editing['enabled']) ? 'checked' : '' ?>>
                Enabled: show it on the form
            </label>
            <small class="muted">A disabled question stays here for later but is not asked.</small>
        </div>
        <button class="btn" type="submit"><i class="bi bi-check-lg"></i> <?= $isNew ? 'Add question' : 'Save question' ?></button>
        <?php if (!$isNew): ?>
            <a class="btn btn-secondary" href="<?= e($selfUrl) ?>">Cancel</a>
        <?php endif; ?>
    </form>
    <?php endif; ?>
</div>
