<?php
/**
 * The questions on a course's application form, with reorder, edit and delete.
 *
 * Expects: $questions (every question from AccessFormService), $selfUrl.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);
if (!defined('APP_ROOT')) { return; }

use Lms\AccessFormService;

$lastIndex = count($questions) - 1;
?>
<div class="card" style="margin-bottom:18px;">
    <h3><i class="bi bi-list-ol"></i> Questions on this form (<?= e((string) count($questions)) ?>)</h3>
    <?php if ($questions === []): ?>
        <p class="muted">No questions. An applicant sends a request without answering anything.
            Add a question above, or load a template below.</p>
    <?php else: ?>
        <table class="table" style="width:100%;">
            <thead>
                <tr>
                    <th style="width:40px;">#</th>
                    <th>Question</th>
                    <th style="width:150px;">Type</th>
                    <th style="width:170px;">Status</th>
                    <th style="width:190px;"></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($questions as $i => $q): ?>
                    <?php $moves = ['up' => $i > 0, 'down' => $i < $lastIndex]; ?>
                    <tr>
                        <td><?= e((string) ($i + 1)) ?></td>
                        <td>
                            <?php if ((string) $q['section'] !== ''): ?>
                                <div class="muted" style="font-size:0.8rem;"><?= e((string) $q['section']) ?></div>
                            <?php endif; ?>
                            <strong><?= e((string) $q['label']) ?></strong>
                            <?php if ((string) $q['help'] !== ''): ?>
                                <div class="muted" style="font-size:0.85rem;"><?= e((string) $q['help']) ?></div>
                            <?php endif; ?>
                            <?php if ($q['choices'] !== []): ?>
                                <div class="muted" style="font-size:0.85rem;"><?= e(implode(' / ', $q['choices'])) ?></div>
                            <?php endif; ?>
                        </td>
                        <td><?= e(AccessFormService::TYPES[(string) $q['type']] ?? '') ?></td>
                        <td>
                            <span class="pill <?= $q['enabled'] ? 'pill-ok' : 'pill-risk' ?>"><?= $q['enabled'] ? 'Enabled' : 'Disabled' ?></span>
                            <span class="muted"><?= $q['required'] ? 'Required' : 'Optional' ?></span>
                        </td>
                        <td>
                            <div style="display:flex; gap:6px;">
                                <?php foreach ($moves as $dir => $possible): ?>
                                    <form method="post" action="<?= e($selfUrl) ?>" style="margin:0;">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="move_question">
                                        <input type="hidden" name="dir" value="<?= e($dir) ?>">
                                        <input type="hidden" name="question_key" value="<?= e((string) $q['key']) ?>">
                                        <button class="btn btn-secondary" type="submit" title="Move <?= e($dir) ?>"
                                                <?= $possible ? '' : 'disabled' ?>><i class="bi bi-arrow-<?= e($dir) ?>"></i></button>
                                    </form>
                                <?php endforeach; ?>
                                <a class="btn btn-secondary" title="Edit this question"
                                   href="<?= e($selfUrl) ?>&amp;edit=<?= e((string) $q['key']) ?>#question"><i class="bi bi-pencil"></i></a>
                                <form method="post" action="<?= e($selfUrl) ?>" style="margin:0;"
                                      data-confirm="Delete this question from the form? Applications already sent keep their answers to it."
                                      data-confirm-title="Delete question" data-confirm-button="Delete" data-confirm-danger>
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="delete_question">
                                    <input type="hidden" name="question_key" value="<?= e((string) $q['key']) ?>">
                                    <button class="btn btn-secondary" type="submit" title="Delete this question"><i class="bi bi-trash"></i></button>
                                </form>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>
