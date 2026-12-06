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

use Lms\AccessRequestService;
?>
<table style="width:100%; border-collapse:collapse; margin:10px 0;">
    <?php $shownSection = null; ?>
    <?php foreach (AccessRequestService::questionsFor((array) $req['answers']) as $q): ?>
        <?php $answer = AccessRequestService::answerLabel($q, $req['answers']); ?>
        <?php $section = (string) ($q['section'] ?? ''); ?>
        <?php if ($section !== $shownSection && isset(AccessRequestService::SECTIONS[$section])): ?>
            <?php $shownSection = $section; ?>
            <tr><td colspan="2" style="padding:12px 0 4px;"><strong><?= e(AccessRequestService::SECTIONS[$section]) ?></strong></td></tr>
        <?php endif; ?>
        <tr style="border-bottom:1px solid #f2f2f2;">
            <td class="muted" style="padding:6px 14px 6px 0; width:45%; vertical-align:top;"><?= e((string) $q['label']) ?></td>
            <td style="padding:6px 0;"><?= $answer !== '' ? nl2br(e($answer)) : '<span class="muted">No answer</span>' ?></td>
        </tr>
    <?php endforeach; ?>
</table>
