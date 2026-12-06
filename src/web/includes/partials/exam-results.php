<?php
/**
 * Read-only results of a hands-on exam lesson, for the people who manage its
 * course. Included by lessons/gradebook.php after its permission check.
 * Expects $lessonId.
 *
 * Author: Tim Rice
 */

use Lms\RhelExamService;

/** @var int $lessonId */

$examResults = RhelExamService::resultsForLesson($lessonId);
$examStateLabel = static function (array $r): string {
    if ((string) $r['state'] === 'active') {
        return (int) $r['time_up'] === 1 ? 'Time up, closing' : 'In progress';
    }
    return [
        'pending' => 'Starting',
        'graded'  => 'Graded',
        'ended'   => 'Ended by the learner',
        'expired' => 'Time ran out',
    ][(string) $r['state']] ?? (string) $r['state'];
};
?>
<div class="card">
    <h3><i class="bi bi-hdd-network"></i> Hands-on exam results</h3>
    <p class="muted">
        Every attempt, newest first. The score is the last grade recorded for that attempt;
        an attempt with no score was never graded. This list cannot be edited.
    </p>
    <?php if ($examResults === []): ?>
        <p class="muted">No attempts yet.</p>
    <?php else: ?>
        <div style="overflow-x:auto;">
        <table style="width:100%; border-collapse:collapse;">
            <tr style="text-align:left; border-bottom:2px solid var(--border);">
                <th>Student</th><th>Started</th><th>Graded</th><th>Score</th><th>Result</th><th>State</th>
            </tr>
            <?php foreach ($examResults as $r): ?>
                <tr style="border-bottom:1px solid #eee;">
                    <td style="padding:6px 0;"><?= e((string) ($r['full_name'] ?: $r['username'])) ?></td>
                    <td class="muted"><?= e(fmtDateTime($r['started_at'] ?? null)) ?></td>
                    <td class="muted"><?= e(fmtDateTime($r['graded_at'] ?? null)) ?: '-' ?></td>
                    <td><?= $r['score_percent'] !== null ? e((string) (int) $r['score_percent']) . '%' : '<span class="muted">-</span>' ?></td>
                    <td>
                        <?php if ($r['passed'] === null): ?>
                            <span class="muted">-</span>
                        <?php elseif ((int) $r['passed'] === 1): ?>
                            <span style="color:var(--success);"><i class="bi bi-check-circle-fill"></i> Passed</span>
                        <?php else: ?>
                            <span style="color:#8b0500;"><i class="bi bi-x-circle-fill"></i> Not passed</span>
                        <?php endif; ?>
                    </td>
                    <td class="muted"><?= e($examStateLabel($r)) ?></td>
                </tr>
            <?php endforeach; ?>
        </table>
        </div>
    <?php endif; ?>
</div>
