<?php
/**
 * Group Details tab: rename the group, change its description, or delete it.
 * Expects $editId, $editing and $formUrl.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);
if (!defined('APP_ROOT')) { return; }
?>

<div class="card" style="margin-bottom:18px;">
    <h3><i class="bi bi-pencil"></i> Group details</h3>
    <form method="post" action="<?= e($formUrl) ?>">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="update_group">
        <input type="hidden" name="group_id" value="<?= e((string) $editId) ?>">
        <div class="form-group"><label for="name">Name</label>
            <input class="form-control" type="text" id="name" name="name" value="<?= e((string) $editing['name']) ?>" required></div>
        <div class="form-group"><label for="description">Description</label>
            <input class="form-control" type="text" id="description" name="description" value="<?= e((string) ($editing['description'] ?? '')) ?>"></div>
        <button class="btn" type="submit">Save</button>
    </form>
</div>

<div class="card">
    <h3><i class="bi bi-trash"></i> Delete group</h3>
    <p class="muted">Members lose any course access granted through this group. The users themselves are not deleted.</p>
    <form method="post" action="/admin/groups.php"
          data-confirm="Delete this group? Members lose any access granted through it."
          data-confirm-title="Delete group" data-confirm-button="Delete">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="delete_group">
        <input type="hidden" name="group_id" value="<?= e((string) $editId) ?>">
        <button class="btn btn-secondary" type="submit">Delete this group</button>
    </form>
</div>
