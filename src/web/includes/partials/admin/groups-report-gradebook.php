<?php
/**
 * Group gradebook: the group's members against every published graded
 * assessment of one assigned course. Read only.
 *
 * Expects $editId, $groupCourses and $canAdminGroups.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);
if (!defined('APP_ROOT')) { return; }

use Lms\GroupReportService;
use Lms\LessonService;

if ($groupCourses === []) {
    echo '<div class="alert alert-info">No course is assigned to this group yet.</div>';
    return;
}

// Anything not assigned to this group falls back to the first course (anti-IDOR).
$courseIds  = array_map(static fn ($c) => (int) $c['id'], $groupCourses);
$gbCourseId = (int) ($_GET['course'] ?? 0);
if (!in_array($gbCourseId, $courseIds, true)) {
    $gbCourseId = $courseIds[0];
}
$gbCourse = $groupCourses[array_search($gbCourseId, $courseIds, true)];

$book    = GroupReportService::gradebook($editId, $gbCourseId);
$lessons = $book['lessons'];

/** Colour a percentage cell by how it landed against the pass mark. */
$cellStyle = static function (array $item): string {
    if ($item['state'] !== 'graded') {
        return 'color:var(--muted);';
    }
    return $item['passed'] === false ? 'color:var(--brand); font-weight:600;' : 'font-weight:600;';
};
?>

<?php if (count($groupCourses) > 1): ?>
    <nav class="subnav" aria-label="Course">
        <?php foreach ($groupCourses as $c): ?>
            <a class="subnav-link<?= (int) $c['id'] === $gbCourseId ? ' active' : '' ?>"
               href="/admin/groups.php?edit=<?= e((string) $editId) ?>&tab=reports&view=gradebook&course=<?= e((string) $c['id']) ?>">
                <?= e($c['title']) ?>
            </a>
        <?php endforeach; ?>
    </nav>
<?php endif; ?>

<div class="card">
    <h3><i class="bi bi-table"></i> <?= e($gbCourse['title']) ?></h3>

    <?php if ($lessons === []): ?>
        <p class="muted">This course has no published quiz, exam, or assignment to grade.</p>
    <?php else: ?>
        <p class="muted">Best graded attempt per learner. A score under the pass mark is highlighted.
            Blank means the assessment has not been taken.</p>
        <div style="overflow-x:auto;">
        <table class="table" style="width:100%;">
            <thead>
                <tr>
                    <th style="text-align:left;">Member</th>
                    <?php foreach ($lessons as $l): ?>
                        <th style="text-align:center;" title="<?= e((string) $l['chapter_title']) ?>">
                            <?= e(mb_strimwidth((string) $l['title'], 0, 28, '...')) ?>
                            <span class="muted" style="font-weight:normal; display:block; font-size:0.8rem;">
                                <?= e((string) $l['lesson_type']) ?></span>
                        </th>
                    <?php endforeach; ?>
                    <th style="text-align:center;">Overall</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($book['rows'] as $row): ?>
                <tr>
                    <td><?= e($row['name']) ?> <span class="muted">(<?= e($row['username']) ?>)</span></td>
                    <?php foreach ($lessons as $l): ?>
                        <?php $item = $row['items'][(int) $l['id']]; ?>
                        <td style="text-align:center; <?= e($cellStyle($item)) ?>">
                            <?php if ($item['state'] === 'graded'): ?>
                                <?= e((string) $item['percent']) ?>%
                            <?php elseif ($item['state'] === 'awaiting'): ?>
                                <span title="Submitted, waiting to be graded"><i class="bi bi-hourglass-split"></i></span>
                            <?php elseif ($item['state'] === 'attempted'): ?>
                                <span title="Started, not submitted"><i class="bi bi-pencil"></i></span>
                            <?php else: ?>
                                <span title="Not started">&ndash;</span>
                            <?php endif; ?>
                        </td>
                    <?php endforeach; ?>
                    <td style="text-align:center; font-weight:600;">
                        <?= $row['percent'] !== null ? e((string) $row['percent']) . '%' : '<span class="muted">&ndash;</span>' ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>

        <?php if ($canAdminGroups): ?>
            <p class="muted" style="margin-top:12px;">
                <i class="bi bi-pencil-square"></i> To grade an essay or assignment answer, open its own gradebook:
                <?php foreach ($lessons as $i => $l): ?>
                    <a href="/lessons/gradebook.php?c=<?= e(LessonService::publicId($l)) ?>"><?= e((string) $l['title']) ?></a><?= $i < count($lessons) - 1 ? ', ' : '' ?>
                <?php endforeach; ?>
            </p>
        <?php endif; ?>
    <?php endif; ?>
</div>
