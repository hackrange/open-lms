<?php
/**
 * Student groups landing view: create a group and list every group. A class
 * instructor sees only the groups they are assigned to.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);
if (!defined('APP_ROOT')) { return; }

use Lms\GroupService;

$groups = $canAdminGroups
    ? GroupService::listGroups()
    : GroupService::listInstructorGroups($actorId);
?>

<?php if ($canAdminGroups): ?>
<div class="card" style="margin-bottom:18px;">
    <h3><i class="bi bi-plus-lg"></i> New group</h3>
    <form method="post" action="/admin/groups.php">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="create_group">
        <div class="form-group"><label for="name">Name</label>
            <input class="form-control" type="text" id="name" name="name" placeholder="For example Autumn 2026 Cohort" required></div>
        <div class="form-group"><label for="description">Description (optional)</label>
            <input class="form-control" type="text" id="description" name="description"></div>
        <button class="btn" type="submit">Create group</button>
    </form>
</div>
<?php endif; ?>

<div class="card">
    <h3><i class="bi bi-people"></i> <?= $canAdminGroups ? 'All groups' : 'Your classes' ?></h3>
    <?php if ($groups === []): ?>
        <p class="muted"><?= $canAdminGroups
            ? 'No groups yet.'
            : 'You are not assigned to any student group yet. An administrator adds you to one from its Members tab.' ?></p>
    <?php else: ?>
        <table style="width:100%; border-collapse:collapse;">
            <tr style="text-align:left; border-bottom:2px solid var(--border);">
                <th>Name</th><th>Members</th><th>Courses</th><th></th>
            </tr>
            <?php foreach ($groups as $g): ?>
                <tr style="border-bottom:1px solid #eee;">
                    <td style="padding:6px 0;"><?= e($g['name']) ?></td>
                    <td><?= e((string) $g['member_count']) ?></td>
                    <td><?= e((string) $g['course_count']) ?></td>
                    <td style="text-align:right;">
                        <a href="/admin/groups.php?edit=<?= e((string) $g['id']) ?>"><?= $canAdminGroups ? 'Manage' : 'Open' ?></a>
                        <?php if ($canAdminGroups): ?>
                            <form method="post" action="/admin/groups.php" style="display:inline; margin-left:8px;"
                                  data-confirm="Delete this group? Members lose any access granted through it."
                                  data-confirm-title="Delete group" data-confirm-button="Delete">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="delete_group">
                                <input type="hidden" name="group_id" value="<?= e((string) $g['id']) ?>">
                                <button class="btn btn-secondary" type="submit">Delete</button>
                            </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
        </table>
    <?php endif; ?>
</div>
