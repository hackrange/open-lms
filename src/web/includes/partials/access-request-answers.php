<?php
/**
 * The answers a student gave on a course access request, as a two column table.
 * Shared by the pending queue and the reviewed applications.
 *
 * Expects: $req (a hydrated request row from AccessRequestService).
 *
 * Author: Tim Rice
 */

declare(strict_types=1);
if (!defined('APP_ROOT')) { return; }

use Lms\AccessFormService;

$answerRows = AccessFormService::displayRows((array) $req['answers'], $req['form_snapshot'] ?? null);
?>
<?php if ($answerRows === []): ?>
    <p class="muted" style="margin:10px 0;">This application was sent with no questions to answer.</p>
<?php else: ?>
<table style="width:100%; border-collapse:collapse; margin:10px 0;">
    <?php $shownSection = ''; ?>
    <?php foreach ($answerRows as $answerRow): ?>
        <?php if ($answerRow['section'] !== $shownSection): ?>
            <?php $shownSection = $answerRow['section']; ?>
            <?php if ($shownSection !== ''): ?>
                <tr><td colspan="2" style="padding:12px 0 4px;"><strong><?= e($shownSection) ?></strong></td></tr>
            <?php endif; ?>
        <?php endif; ?>
        <tr style="border-bottom:1px solid #f2f2f2;">
            <td class="muted" style="padding:6px 14px 6px 0; width:45%; vertical-align:top;"><?= e($answerRow['label']) ?></td>
            <td style="padding:6px 0;"><?= $answerRow['answer'] !== '' ? nl2br(e($answerRow['answer'])) : '<span class="muted">No answer</span>' ?></td>
        </tr>
    <?php endforeach; ?>
</table>
<?php endif; ?>
