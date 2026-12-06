<?php
/**
 * Student Mailboxes tab: view. Uses the $mb* values prepared by
 * integrations-mailbox-handle.php.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);
if (!defined('APP_ROOT')) { exit; }

$mbAction = '/admin/integrations.php?tab=mailbox';
?>

<div class="card" style="margin-bottom:18px;">
    <h3><i class="bi bi-envelope-at"></i> Student mailboxes</h3>
    <div class="alert alert-info"><strong>What this shares.</strong> So that one password works in both places, turning this on sends each person's password <em>hash</em> (Argon2id, never the password itself) from the LMS to the mail server. Anyone who controls that server can then try to guess weak passwords offline. Use it only with a server you run and trust, keep its token secret, and prefer single sign-on where the other system supports it.</div>
    <p class="muted">Every user gets an address on <strong><?= e($mbDomain) ?></strong> whose password is their LMS password.
        A verified <?= e((string) \Lms\Settings::get('mailbox_org_domain', '')) ?> address keeps its name and links an existing mailbox.
        Anyone else gets first.last; a name that matches a mailbox the LMS does not manage waits below for you to decide.
        Mailboxes are disabled, never deleted, when a user is deactivated or removed. No one is emailed about their mailbox; the address appears on their profile.</p>
    <p>
        <strong>Broker:</strong>
        <?php if ($mbHealth === null): ?>
            <span style="color:var(--brand);">not reachable or not configured</span>
        <?php else: ?>
            reachable, <?= e((string) (int) ($mbHealth['mailboxes'] ?? 0)) ?> mailboxes on <?= e((string) ($mbHealth['domain'] ?? '')) ?>
        <?php endif; ?>
        &nbsp;&middot;&nbsp; <strong>Sync:</strong> <?= $mbEnabled ? 'on' : 'off' ?>
    </p>
    <p class="muted">
        <?php foreach ($mbSummary as $k => $n): ?>
            <?= e(ucfirst($k)) ?>: <?= e((string) $n) ?> &nbsp;
        <?php endforeach; ?>
    </p>
    <div style="display:flex; gap:8px; flex-wrap:wrap;">
        <form method="post" action="<?= e($mbAction) ?>"
              <?php if (!$mbEnabled): ?>data-confirm="Linked mailboxes get the LMS password on the first pass, replacing their current one. Students are not emailed."
              data-confirm-title="Turn on mailbox sync" data-confirm-button="Turn on" data-confirm-danger<?php endif; ?>>
            <?= csrfField() ?>
            <input type="hidden" name="action" value="set_enabled">
            <input type="hidden" name="is_enabled" value="<?= $mbEnabled ? '0' : '1' ?>">
            <button class="btn<?= $mbEnabled ? ' btn-secondary' : '' ?>" type="submit">
                <?= $mbEnabled ? 'Turn sync off' : 'Turn sync on' ?>
            </button>
        </form>
        <a class="btn btn-secondary" href="<?= e($mbAction) ?>&amp;preview=1">Preview new assignments</a>
    </div>
</div>

<?php if ($mbPreview !== null): ?>
    <div class="card" style="margin-bottom:18px;">
        <h3><i class="bi bi-eye"></i> Dry run</h3>
        <?php if ($mbPreview['error'] !== null): ?>
            <p class="muted"><?= e($mbPreview['error']) ?></p>
        <?php elseif ($mbPreview['decisions'] === []): ?>
            <p class="muted">Every user already has an address or is waiting below.</p>
        <?php else: ?>
            <p class="muted">Nothing has been changed. This is what the next pass would do for users with no address yet.</p>
            <table style="width:100%; border-collapse:collapse;">
                <tr style="text-align:left; border-bottom:2px solid var(--border);">
                    <th>User</th><th>Name</th><th>Action</th><th>Address / reason</th>
                </tr>
                <?php foreach ($mbPreview['decisions'] as $d): ?>
                    <tr style="border-bottom:1px solid #eee;">
                        <td style="padding:6px 0;"><?= e($d['username']) ?></td>
                        <td><?= e($d['name']) ?></td>
                        <td><?= e(['create' => 'Create', 'link' => 'Link existing', 'hold' => 'Hold'][$d['action']] ?? $d['action']) ?></td>
                        <td class="muted"><?= e((string) ($d['address'] ?? $d['reason'] ?? '')) ?></td>
                    </tr>
                <?php endforeach; ?>
            </table>
        <?php endif; ?>
    </div>
<?php endif; ?>

<?php if ($mbHeld !== []): ?>
    <div class="card" style="margin-bottom:18px;">
        <h3><i class="bi bi-hourglass-split"></i> Waiting for you (<?= e((string) count($mbHeld)) ?>)</h3>
        <p class="muted">Link a mailbox only when you know it belongs to that person: linking replaces its password with theirs.</p>
        <table style="width:100%; border-collapse:collapse;">
            <tr style="text-align:left; border-bottom:2px solid var(--border);">
                <th>User</th><th>Reason</th><th>Link existing</th><th></th>
            </tr>
            <?php foreach ($mbHeld as $h): ?>
                <tr style="border-bottom:1px solid #eee;">
                    <td style="padding:6px 0;"><?= e((string) $h['full_name']) ?><br><span class="muted"><?= e((string) $h['email']) ?></span></td>
                    <td class="muted"><?= e((string) $h['hold_reason']) ?></td>
                    <td>
                        <form method="post" action="<?= e($mbAction) ?>" style="display:flex; gap:6px;"
                      data-confirm="Linking replaces this mailbox's password with the user's LMS password." data-confirm-title="Link mailbox" data-confirm-button="Link">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="link_held">
                            <input type="hidden" name="user_id" value="<?= e((string) $h['user_id']) ?>">
                            <input class="form-control" type="email" name="address" placeholder="name@<?= e($mbDomain) ?>"
                                   value="<?= e((string) ($h['suggested_address'] ?? '')) ?>" required>
                            <button class="btn btn-secondary" type="submit">Link</button>
                        </form>
                    </td>
                    <td style="text-align:right;">
                        <form method="post" action="<?= e($mbAction) ?>">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="create_held">
                            <input type="hidden" name="user_id" value="<?= e((string) $h['user_id']) ?>">
                            <button class="btn" type="submit">New address</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
        </table>
    </div>
<?php endif; ?>

<div class="card" style="margin-bottom:18px;">
    <h3><i class="bi bi-pencil-square"></i> Rename a mailbox</h3>
    <p class="muted">For a name change. The next sync creates the new address with the user's LMS password.
        The old mailbox is not deleted or emptied: move any mail out of it, then delete it in iRedAdmin.</p>
    <form method="post" action="<?= e($mbAction) ?>" style="display:flex; gap:6px; flex-wrap:wrap;"
          data-confirm="The user signs in with the new address from the next sync. The old mailbox stays on the mail server until you delete it there."
          data-confirm-title="Rename mailbox" data-confirm-button="Rename">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="rename">
        <input class="form-control" style="flex:1; min-width:220px;" type="email" name="address"
               placeholder="Current: old.name@<?= e($mbDomain) ?>" aria-label="Current address" required>
        <input class="form-control" style="flex:1; min-width:220px;" type="email" name="new_address"
               placeholder="New: new.name@<?= e($mbDomain) ?>" aria-label="New address" required>
        <button class="btn" type="submit">Rename</button>
    </form>
</div>

<?php if ($mbErrors !== []): ?>
    <div class="card" style="margin-bottom:18px;">
        <h3><i class="bi bi-exclamation-triangle"></i> Sync errors</h3>
        <p class="muted">Retried on the next change or the hourly full pass.</p>
        <table style="width:100%; border-collapse:collapse;">
            <?php foreach ($mbErrors as $er): ?>
                <tr style="border-bottom:1px solid #eee;">
                    <td style="padding:6px 0;"><?= e((string) ($er['username'] ?? '(deleted user)')) ?></td>
                    <td><?= e((string) $er['address']) ?></td>
                    <td class="muted"><?= e((string) $er['last_error']) ?></td>
                </tr>
            <?php endforeach; ?>
        </table>
    </div>
<?php endif; ?>

<div class="card">
    <h3><i class="bi bi-gear"></i> Settings</h3>
    <form method="post" action="<?= e($mbAction) ?>">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="save_settings">
        <div class="form-group">
            <label for="mail_domain">Mail domain</label>
            <input class="form-control" type="text" id="mail_domain" name="mail_domain" value="<?= e($mbDomain) ?>" required>
        </div>
        <div class="form-group">
            <label for="broker_url">Broker URL</label>
            <input class="form-control" type="url" id="broker_url" name="broker_url" value="<?= e($mbUrl) ?>" required>
        </div>
        <div class="form-group">
            <label for="broker_token">Broker token</label>
            <input class="form-control" type="password" id="broker_token" name="broker_token" autocomplete="off"
                   placeholder="<?= $mbHasToken ? 'Stored. Leave blank to keep it.' : 'Printed once by deploy-mailbox-broker.sh' ?>">
        </div>
        <div class="form-group">
            <label for="webmail_url">Webmail URL shown to students</label>
            <input class="form-control" type="url" id="webmail_url" name="webmail_url" value="<?= e($mbWebmail) ?>">
        </div>
        <button class="btn" type="submit">Save</button>
    </form>
</div>
