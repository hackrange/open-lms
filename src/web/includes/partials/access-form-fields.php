<?php
/**
 * The questions of a course's application form, as form fields.
 *
 * Expects: $questions (the enabled questions from AccessFormService),
 *          $answers (question key => stored answer, to re-display),
 *          $errors (question key => message).
 *
 * Every field posts under answer[<key>]; a choice posts its place in the list.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);
if (!defined('APP_ROOT')) { return; }

use Lms\AccessFormService;

$shownSection = '';
?>
<?php foreach ($questions as $q): ?>
    <?php
    $key      = (string) $q['key'];
    $type     = (string) $q['type'];
    $name     = 'answer[' . $key . ']';
    $fieldId  = 'q_' . $key;
    $required = !empty($q['required']);
    $given    = $answers[$key] ?? '';
    $value    = is_string($given) ? $given : '';
    $picked   = is_array($given) ? $given : [];
    // A set of radios or checkboxes is a group with a legend, not one labeled input.
    $isGroup  = $type === 'yesno' || $type === 'multi';
    $caption  = e((string) $q['label']) . ($required ? '' : ' <span class="muted">(optional)</span>');
    ?>

    <?php if ((string) $q['section'] !== $shownSection): ?>
        <?php $shownSection = (string) $q['section']; ?>
        <?php if ($shownSection !== ''): ?>
            <h4 style="margin:22px 0 4px;"><?= e($shownSection) ?></h4>
        <?php endif; ?>
    <?php endif; ?>

    <?php if ($isGroup): ?>
    <fieldset class="form-group">
        <legend><?= $caption ?></legend>
    <?php else: ?>
    <div class="form-group">
        <label for="<?= e($fieldId) ?>"><?= $caption ?></label>
    <?php endif; ?>

        <?php if ($type === 'textarea'): ?>
            <textarea class="form-control" id="<?= e($fieldId) ?>" name="<?= e($name) ?>" rows="4"
                      maxlength="<?= e((string) AccessFormService::TEXTAREA_CHARS) ?>"
                      <?= $required ? 'required' : '' ?>><?= e($value) ?></textarea>

        <?php elseif ($type === 'text'): ?>
            <input class="form-control" type="text" id="<?= e($fieldId) ?>" name="<?= e($name) ?>"
                   maxlength="<?= e((string) AccessFormService::TEXT_CHARS) ?>" value="<?= e($value) ?>"
                   <?= $required ? 'required' : '' ?>>

        <?php elseif ($type === 'yesno'): ?>
            <div style="display:flex; gap:18px; margin-top:4px;">
                <?php foreach (['yes' => 'Yes', 'no' => 'No'] as $optValue => $optLabel): ?>
                    <label style="font-weight:normal;">
                        <input type="radio" name="<?= e($name) ?>" value="<?= e($optValue) ?>"
                               <?= $value === $optValue ? 'checked' : '' ?>
                               <?= $required ? 'required' : '' ?>>
                        <?= e($optLabel) ?>
                    </label>
                <?php endforeach; ?>
            </div>

        <?php elseif ($type === 'multi'): ?>
            <div style="margin-top:4px;">
                <?php foreach ((array) $q['choices'] as $i => $choice): ?>
                    <label style="font-weight:normal; display:block;">
                        <input type="checkbox" name="<?= e($name) ?>[]" value="<?= e((string) $i) ?>"
                               <?= in_array((string) $choice, $picked, true) ? 'checked' : '' ?>>
                        <?= e((string) $choice) ?>
                    </label>
                <?php endforeach; ?>
            </div>

        <?php elseif ($type === 'scale'): ?>
            <select class="form-control" id="<?= e($fieldId) ?>" name="<?= e($name) ?>" <?= $required ? 'required' : '' ?>>
                <option value="">Choose a number</option>
                <?php for ($i = AccessFormService::SCALE_MIN; $i <= AccessFormService::SCALE_MAX; $i++): ?>
                    <option value="<?= e((string) $i) ?>" <?= $value === (string) $i ? 'selected' : '' ?>><?= e((string) $i) ?></option>
                <?php endfor; ?>
            </select>

        <?php else: ?>
            <select class="form-control" id="<?= e($fieldId) ?>" name="<?= e($name) ?>" <?= $required ? 'required' : '' ?>>
                <option value="">Choose one</option>
                <?php foreach ((array) $q['choices'] as $i => $choice): ?>
                    <option value="<?= e((string) $i) ?>" <?= $value === (string) $choice ? 'selected' : '' ?>><?= e((string) $choice) ?></option>
                <?php endforeach; ?>
            </select>
        <?php endif; ?>

        <?php if ((string) ($q['help'] ?? '') !== ''): ?>
            <small class="muted"><?= e((string) $q['help']) ?></small>
        <?php endif; ?>
        <?php if (isset($errors[$key])): ?>
            <small style="color:#8b0500; display:block;"><?= e($errors[$key]) ?></small>
        <?php endif; ?>
    <?= $isGroup ? '</fieldset>' : '</div>' ?>

<?php endforeach; ?>
