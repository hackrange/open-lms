<?php
/**
 * Courses tab: which courses the group holds, the cohort drip schedule for each,
 * and any chapters handed out manually. Expects $editId and $formUrl.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);
if (!defined('APP_ROOT')) { return; }

use Lms\GroupService;
use Lms\CourseService;
use Lms\ChapterService;
use Lms\DripService;

$groupCourses = GroupService::listGroupCourses($editId);
$assignedIds  = array_map(static fn ($c) => (int) $c['id'], $groupCourses);
$allCourses   = CourseService::listAll();
?>

<div class="card">
    <h3><i class="bi bi-journal-text"></i> Assigned courses</h3>
    <form method="post" action="<?= e($formUrl) ?>" style="display:flex; gap:8px; align-items:end;">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="assign_course">
        <input type="hidden" name="group_id" value="<?= e((string) $editId) ?>">
        <div class="form-group" style="flex:1; margin:0;">
            <select class="form-control" name="course_id" required>
                <option value="">Choose a course</option>
                <?php foreach ($allCourses as $c): ?>
                    <?php if (!in_array((int) $c['id'], $assignedIds, true)): ?>
                        <option value="<?= e((string) $c['id']) ?>"><?= e($c['title']) ?> (<?= e($c['status']) ?>)</option>
                    <?php endif; ?>
                <?php endforeach; ?>
            </select>
        </div>
        <button class="btn" type="submit">Assign</button>
    </form>
    <?php if ($groupCourses === []): ?>
        <p class="muted" style="margin-top:12px;">Not assigned to any course.</p>
    <?php endif; ?>

    <?php foreach ($groupCourses as $c): ?>
        <?php
        $cid       = (int) $c['id'];
        $dripStart = $c['drip_start_at'] !== null ? (string) $c['drip_start_at'] : null;
        // No class start date: each member runs from their own access date.
        $pos       = $dripStart !== null ? DripService::schedulePosition($cid, $dripStart) : null;
        $chapters  = ChapterService::listByCourse($cid);
        $handed    = GroupService::unlockedChapters($editId, $cid);
        $held      = GroupService::lockedChapters($editId, $cid);
        // The class has a start date but has not reached its first chapter yet.
        $notStarted = $pos !== null && $pos['position'] === 0;
        ?>
        <div style="border-top:1px solid #eee; padding:12px 0;">
            <div style="display:flex; gap:10px; align-items:baseline; flex-wrap:wrap;">
                <strong style="flex:1; min-width:180px;"><?= e($c['title']) ?></strong>
                <span class="muted"><?= e($c['status']) ?></span>
                <form method="post" action="<?= e($formUrl) ?>" style="margin:0;"
                      data-confirm="Remove this course from the group? Members lose access through this group."
                      data-confirm-title="Remove course" data-confirm-button="Remove">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="unassign_course">
                    <input type="hidden" name="group_id" value="<?= e((string) $editId) ?>">
                    <input type="hidden" name="course_id" value="<?= e((string) $cid) ?>">
                    <button class="btn btn-secondary" type="submit">Remove</button>
                </form>
            </div>

            <p class="muted" style="margin:6px 0 10px;">
                <?php if ($pos === null): ?>
                    <i class="bi bi-person-lines-fill"></i>
                    No class start date. Each member follows their own enrollment date.
                <?php elseif ($notStarted): ?>
                    <i class="bi bi-hourglass-split"></i>
                    Class has not started. Nothing is open yet.
                    <?php if ($pos['next'] !== null): ?>
                        First up: <?= e((string) $pos['next']['title']) ?>,
                        <?= e(strtolower(DripService::unlockLabel($pos['next_at'])) ?: 'available now') ?>.
                    <?php endif; ?>
                <?php else: ?>
                    <i class="bi bi-calendar-week"></i>
                    Class is on <strong><?= e((string) ($pos['current']['title'] ?? 'nothing yet')) ?></strong>
                    (<?= e((string) $pos['position']) ?> of <?= e((string) $pos['total']) ?>).
                    <?php if ($pos['next'] !== null && $pos['next_at'] !== null): ?>
                        Next: <?= e((string) $pos['next']['title']) ?>,
                        <?= e(strtolower(DripService::unlockLabel($pos['next_at'])) ?: 'available now') ?>.
                    <?php else: ?>
                        Everything is open.
                    <?php endif; ?>
                <?php endif; ?>
                <?php if ($held !== []): ?>
                    <br><i class="bi bi-lock-fill"></i>
                    <?= e((string) count($held)) ?> chapter<?= count($held) === 1 ? '' : 's' ?>
                    held shut by hand, whatever the schedule says.
                <?php endif; ?>
            </p>

            <div style="display:flex; gap:8px; align-items:end; flex-wrap:wrap;">
                <form method="post" action="<?= e($formUrl) ?>" style="display:flex; gap:6px; align-items:end; margin:0;">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="drip_set">
                    <input type="hidden" name="group_id" value="<?= e((string) $editId) ?>">
                    <input type="hidden" name="course_id" value="<?= e((string) $cid) ?>">
                    <div class="form-group" style="margin:0;">
                        <label for="drip_<?= e((string) $cid) ?>" style="font-size:0.85rem;">Class start date</label>
                        <input class="form-control" type="date" id="drip_<?= e((string) $cid) ?>" name="drip_start_at"
                               style="max-width:180px;" value="<?= e(fmtDateTime($dripStart, 'Y-m-d')) ?>">
                    </div>
                    <button class="btn btn-secondary" type="submit"><i class="bi bi-save"></i> Save</button>
                </form>

                <form method="post" action="<?= e($formUrl) ?>" style="margin:0;">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="drip_shift">
                    <input type="hidden" name="group_id" value="<?= e((string) $editId) ?>">
                    <input type="hidden" name="course_id" value="<?= e((string) $cid) ?>">
                    <input type="hidden" name="days" value="7">
                    <button class="btn btn-secondary" type="submit" title="Push the whole class back one week">
                        <i class="bi bi-rewind"></i> Hold 1 week</button>
                </form>

                <form method="post" action="<?= e($formUrl) ?>" style="margin:0;">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="drip_shift">
                    <input type="hidden" name="group_id" value="<?= e((string) $editId) ?>">
                    <input type="hidden" name="course_id" value="<?= e((string) $cid) ?>">
                    <input type="hidden" name="days" value="-7">
                    <button class="btn" type="submit" title="Open the next week for the whole class">
                        <i class="bi bi-fast-forward"></i> Fast forward 1 week</button>
                </form>

                <?php if ($chapters !== []): ?>
                    <form method="post" action="<?= e($formUrl) ?>" style="display:flex; gap:6px; align-items:end; margin:0;">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="drip_jump">
                        <input type="hidden" name="group_id" value="<?= e((string) $editId) ?>">
                        <input type="hidden" name="course_id" value="<?= e((string) $cid) ?>">
                        <div class="form-group" style="margin:0;">
                            <label for="jump_<?= e((string) $cid) ?>" style="font-size:0.85rem;">Jump the class to</label>
                            <select class="form-control" id="jump_<?= e((string) $cid) ?>" name="chapter_id" style="max-width:280px;">
                                <?php foreach ($chapters as $ch): ?>
                                    <option value="<?= e((string) $ch['id']) ?>"><?= e($ch['title']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <button class="btn btn-secondary" type="submit">Apply</button>
                    </form>
                <?php endif; ?>

                <?php if ($dripStart !== null): ?>
                    <form method="post" action="<?= e($formUrl) ?>" style="margin:0;">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="drip_clear">
                        <input type="hidden" name="group_id" value="<?= e((string) $editId) ?>">
                        <input type="hidden" name="course_id" value="<?= e((string) $cid) ?>">
                        <button class="btn btn-secondary" type="submit"
                                title="Members go back to their own enrollment dates">Clear</button>
                    </form>
                <?php endif; ?>
            </div>

            <?php if ($chapters !== []): ?>
                <details style="margin-top:10px;" <?= $handed !== [] ? 'open' : '' ?>>
                    <summary class="muted" style="cursor:pointer;">
                        Manually unlocked chapters<?= $handed !== [] ? ' (' . e((string) count($handed)) . ')' : '' ?>
                    </summary>
                    <p class="muted" style="margin:6px 0;">Ticked chapters are open to every member right now,
                        whatever the schedule says. Useful for handing out one week early without moving the class.</p>
                    <form method="post" action="<?= e($formUrl) ?>">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="set_unlocks">
                        <input type="hidden" name="group_id" value="<?= e((string) $editId) ?>">
                        <input type="hidden" name="course_id" value="<?= e((string) $cid) ?>">
                        <div style="display:grid; grid-template-columns:repeat(auto-fill, minmax(260px, 1fr)); gap:4px 14px;">
                            <?php foreach ($chapters as $ch): ?>
                                <label class="muted" style="font-weight:normal;">
                                    <input type="checkbox" name="chapters[]" value="<?= e((string) $ch['id']) ?>"
                                        <?= in_array((int) $ch['id'], $handed, true) ? 'checked' : '' ?>>
                                    <?= e($ch['title']) ?>
                                    <?php if (in_array((int) $ch['id'], $held, true)): ?>
                                        <i class="bi bi-lock-fill" title="Held shut below, so this hand-out has no effect"></i>
                                    <?php endif; ?>
                                </label>
                            <?php endforeach; ?>
                        </div>
                        <button class="btn btn-secondary" type="submit" style="margin-top:8px;">
                            <i class="bi bi-unlock"></i> Save unlocked chapters</button>
                    </form>
                </details>

                <details style="margin-top:6px;" <?= $held !== [] ? 'open' : '' ?>>
                    <summary class="muted" style="cursor:pointer;">
                        Manually locked chapters<?= $held !== [] ? ' (' . e((string) count($held)) . ')' : '' ?>
                    </summary>
                    <p class="muted" style="margin:6px 0;">Ticked chapters stay shut for every member, whatever the
                        schedule says. Useful for holding back a week that is not ready, or closing one the class has
                        already passed. A lock beats an early hand-out above, so a chapter ticked in both stays shut.
                        A member with a personal drip exemption still sees everything.</p>
                    <form method="post" action="<?= e($formUrl) ?>">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="set_locks">
                        <input type="hidden" name="group_id" value="<?= e((string) $editId) ?>">
                        <input type="hidden" name="course_id" value="<?= e((string) $cid) ?>">
                        <div style="display:grid; grid-template-columns:repeat(auto-fill, minmax(260px, 1fr)); gap:4px 14px;">
                            <?php foreach ($chapters as $ch): ?>
                                <label class="muted" style="font-weight:normal;">
                                    <input type="checkbox" name="chapters[]" value="<?= e((string) $ch['id']) ?>"
                                        <?= in_array((int) $ch['id'], $held, true) ? 'checked' : '' ?>>
                                    <?= e($ch['title']) ?>
                                </label>
                            <?php endforeach; ?>
                        </div>
                        <button class="btn btn-secondary" type="submit" style="margin-top:8px;">
                            <i class="bi bi-lock"></i> Save locked chapters</button>
                    </form>
                </details>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>
</div>
