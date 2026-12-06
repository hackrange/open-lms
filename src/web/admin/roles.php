<?php
/**
 * Roles and permissions administration.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Acl;
use Lms\Security;
use Lms\RoleService;

$actor   = Acl::requirePermission('role.manage');
$actorId = (int) $actor['id'];

$error = '';
$notice = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Security::requireCsrf();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'save_permissions') {
        $r = RoleService::setGroupPermissions(
            $actorId,
            (int) ($_POST['group_id'] ?? 0),
            array_map('intval', (array) ($_POST['permissions'] ?? []))
        );
        $r['status'] === 'ok' ? $notice = $r['message'] : $error = $r['message'];
    }
    if ($action === 'create_group') {
        $r = RoleService::createGroup($actorId, (string) ($_POST['name'] ?? ''), trim((string) ($_POST['label'] ?? '')));
        $r['status'] === 'ok' ? $notice = $r['message'] : $error = $r['message'];
    }
    if ($action === 'delete_group') {
        $r = RoleService::deleteGroup($actorId, (int) ($_POST['group_id'] ?? 0));
        $r['status'] === 'ok' ? $notice = $r['message'] : $error = $r['message'];
    }
}

$groups      = RoleService::listGroups();
$permissions = RoleService::listPermissions();

$pageTitle   = 'Roles and Permissions';
$currentPage = 'roles';
require __DIR__ . '/../includes/layout/header.php';
?>

<?php if ($error !== ''): ?><div class="alert alert-error"><?= e($error) ?></div><?php endif; ?>
<?php if ($notice !== ''): ?><div class="alert alert-success"><?= e($notice) ?></div><?php endif; ?>

<div class="card" style="margin-bottom:18px;">
    <h3><i class="bi bi-plus-lg"></i> New custom group</h3>
    <form method="post" action="/admin/roles.php" style="display:flex; gap:8px; align-items:end; flex-wrap:wrap;">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="create_group">
        <div class="form-group" style="margin:0;"><label>Machine name</label>
            <input class="form-control" type="text" name="name" placeholder="course_authors" required></div>
        <div class="form-group" style="margin:0;"><label>Label</label>
            <input class="form-control" type="text" name="label" placeholder="Course Authors"></div>
        <button class="btn" type="submit">Create</button>
    </form>
</div>

<?php foreach ($groups as $group): ?>
    <?php
    $isAdminGroup = $group['name'] === 'admin';
    $groupPerms   = RoleService::groupPermissionIds((int) $group['id']);
    ?>
    <div class="card" style="margin-bottom:16px;">
        <div style="display:flex; justify-content:space-between; align-items:center;">
            <h3 style="margin:0;">
                <?= e($group['label']) ?>
                <span class="muted" style="font-size:0.8rem;"><?= e($group['name']) ?><?= (int) $group['is_system'] === 1 ? ' &middot; system' : '' ?></span>
            </h3>
            <?php if ((int) $group['is_system'] === 0): ?>
                <form method="post" action="/admin/roles.php" data-confirm="Delete this group?" data-confirm-danger>
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="delete_group">
                    <input type="hidden" name="group_id" value="<?= e((string) $group['id']) ?>">
                    <button class="btn btn-secondary" type="submit"><i class="bi bi-trash"></i></button>
                </form>
            <?php endif; ?>
        </div>

        <?php if ($isAdminGroup): ?>
            <p class="muted">The admin role always has every permission.</p>
        <?php else: ?>
            <form method="post" action="/admin/roles.php">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="save_permissions">
                <input type="hidden" name="group_id" value="<?= e((string) $group['id']) ?>">
                <div class="card-grid" style="margin:10px 0;">
                    <?php foreach ($permissions as $perm): ?>
                        <label style="font-weight:normal;">
                            <input type="checkbox" name="permissions[]" value="<?= e((string) $perm['id']) ?>"
                                <?= in_array((int) $perm['id'], $groupPerms, true) ? 'checked' : '' ?>>
                            <?= e($perm['code']) ?>
                            <span class="muted" style="font-size:0.8rem;">(<?= e($perm['module']) ?>)</span>
                        </label>
                    <?php endforeach; ?>
                </div>
                <button class="btn" type="submit">Save permissions</button>
            </form>
        <?php endif; ?>
    </div>
<?php endforeach; ?>

<?php require __DIR__ . '/../includes/layout/footer.php'; ?>
