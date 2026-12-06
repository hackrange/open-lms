<?php
/**
 * Members tab: add a user to the group by username or email, remove one, and
 * name the class instructors who look after this group. Expects $editId and
 * $formUrl. Rendered for group administrators only.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);
if (!defined('APP_ROOT')) { return; }

use Lms\Acl;
use Lms\Database;
use Lms\GroupService;
use Lms\Impersonation;

$members     = GroupService::listMembers($editId);
$instructors = GroupService::listInstructors($editId);
$memberIds   = array_map(static fn ($m) => (int) $m['user_id'], $members);

$activeUsers = Database::run(
    'SELECT id, username, full_name, email FROM users WHERE is_active = 1 ORDER BY username'
)->fetchAll();
// Users already in the group are not offered as add-member suggestions.
$suggestUsers = array_values(array_filter(
    $activeUsers,
    static fn ($u) => !in_array((int) $u['id'], $memberIds, true)
));
// Instructors need not be members: offer every active user not already assigned.
$instructorIds = array_map(static fn ($i) => (int) $i['user_id'], $instructors);
$suggestInstructors = array_values(array_filter(
    $activeUsers,
    static fn ($u) => !in_array((int) $u['id'], $instructorIds, true)
));
?>

<div class="card" style="margin-bottom:18px;">
    <h3><i class="bi bi-people"></i> Members (<?= e((string) count($members)) ?>)</h3>
    <form method="post" action="<?= e($formUrl) ?>" style="display:flex; gap:8px; align-items:end;">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="add_member">
        <input type="hidden" name="group_id" value="<?= e((string) $editId) ?>">
        <div class="form-group" style="flex:1; margin:0;">
            <input class="form-control" type="text" name="identifier" placeholder="Start typing a name, username, or email"
                   list="member-search" autocomplete="off" required>
            <datalist id="member-search">
                <?php foreach ($suggestUsers as $u): ?>
                    <option value="<?= e((string) $u['username']) ?>">
                        <?= e(trim((string) ($u['full_name'] ?? ''))) ?> &middot; <?= e((string) $u['email']) ?>
                    </option>
                <?php endforeach; ?>
            </datalist>
        </div>
        <button class="btn" type="submit">Add member</button>
    </form>
    <table style="width:100%; margin-top:12px; border-collapse:collapse;">
        <?php foreach ($members as $m): ?>
            <tr style="border-bottom:1px solid #eee;">
                <td style="padding:6px 0;"><?= e($m['full_name'] ?: $m['username']) ?></td>
                <td class="muted"><?= e($m['email']) ?></td>
                <td style="text-align:right;">
                    <div style="display:inline-flex; gap:8px; justify-content:flex-end;">
                        <?php // Impersonation decides for itself who may step into whom. ?>
                        <?php if (Impersonation::canImpersonate($actorId, (int) $m['user_id'])): ?>
                            <form method="post" action="/impersonate.php">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="start">
                                <input type="hidden" name="user_id" value="<?= e((string) $m['user_id']) ?>">
                                <button class="btn btn-secondary" type="submit" title="View the site as this member">
                                    <i class="bi bi-incognito"></i> Impersonate
                                </button>
                            </form>
                        <?php endif; ?>
                        <form method="post" action="<?= e($formUrl) ?>">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="remove_member">
                            <input type="hidden" name="group_id" value="<?= e((string) $editId) ?>">
                            <input type="hidden" name="user_id" value="<?= e((string) $m['user_id']) ?>">
                            <button class="btn btn-secondary" type="submit">Remove</button>
                        </form>
                    </div>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php if ($members === []): ?><tr><td class="muted" style="padding:6px 0;">No members yet.</td></tr><?php endif; ?>
    </table>
</div>

<div class="card">
    <h3><i class="bi bi-mortarboard"></i> Class instructors (<?= e((string) count($instructors)) ?>)</h3>
    <p class="muted">A class instructor looks after this group only. They can message it, set its
        scheduled meeting, and read its Reports tab for these members. They need the
        <strong>Class Instructor</strong> role as well as an assignment here.</p>
    <form method="post" action="<?= e($formUrl) ?>" style="display:flex; gap:8px; align-items:end;">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="add_instructor">
        <input type="hidden" name="group_id" value="<?= e((string) $editId) ?>">
        <div class="form-group" style="flex:1; margin:0;">
            <input class="form-control" type="text" name="identifier" placeholder="Start typing a name, username, or email"
                   list="instructor-search" autocomplete="off" required>
            <datalist id="instructor-search">
                <?php foreach ($suggestInstructors as $u): ?>
                    <option value="<?= e((string) $u['username']) ?>">
                        <?= e(trim((string) ($u['full_name'] ?? ''))) ?> &middot; <?= e((string) $u['email']) ?>
                    </option>
                <?php endforeach; ?>
            </datalist>
        </div>
        <button class="btn" type="submit">Add class instructor</button>
    </form>
    <table style="width:100%; margin-top:12px; border-collapse:collapse;">
        <?php foreach ($instructors as $ins): ?>
            <?php $hasRole = Acl::hasPermission((int) $ins['user_id'], 'group.instruct'); ?>
            <tr style="border-bottom:1px solid #eee;">
                <td style="padding:6px 0;"><?= e($ins['full_name'] ?: $ins['username']) ?></td>
                <td class="muted"><?= e($ins['email']) ?></td>
                <td>
                    <?php if (!$hasRole): ?>
                        <?php
                        // Name the missing permission and the roles that carry it, read from the ACL.
                        $granting = Acl::rolesGranting('group.instruct');
                        $has      = Acl::roleLabels((int) $ins['user_id']);
                        $tip = 'Missing the group.instruct permission, so this assignment does nothing yet.'
                             . ($granting !== [] ? "\nGranted by: " . implode(', ', $granting) . '.' : '')
                             . ($has !== [] ? "\nCurrently has: " . implode(', ', $has) . '.' : "\nHas no roles.")
                             . "\nAdd the role on the Users page.";
                        ?>
                        <span class="muted" title="<?= e($tip) ?>" style="cursor:help;">
                            <i class="bi bi-exclamation-triangle"></i> role missing</span>
                    <?php endif; ?>
                </td>
                <td style="text-align:right;">
                    <form method="post" action="<?= e($formUrl) ?>">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="remove_instructor">
                        <input type="hidden" name="group_id" value="<?= e((string) $editId) ?>">
                        <input type="hidden" name="user_id" value="<?= e((string) $ins['user_id']) ?>">
                        <button class="btn btn-secondary" type="submit">Remove</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php if ($instructors === []): ?><tr><td class="muted" style="padding:6px 0;">No class instructors yet.</td></tr><?php endif; ?>
    </table>
</div>
