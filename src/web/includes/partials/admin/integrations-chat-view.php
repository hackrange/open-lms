<?php
/**
 * Chat tab: view. Uses the $chat* values prepared by integrations-chat-handle.php.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);
if (!defined('APP_ROOT')) { exit; }

use Lms\ChatService;

$chatAction = '/admin/integrations.php?tab=chat';
?>

<?php if ($chatNewToken !== null): ?>
    <div class="card" style="margin-bottom:18px;">
        <h3><i class="bi bi-key"></i> New bridge token</h3>
        <p class="muted">Copy it now: it is shown only once. Put it in <code>OPENLMS_BRIDGE_TOKEN</code> in
            <code>deploy/zulip/.env</code> on the chat host and recreate the Zulip container. The old token stops working now.</p>
        <p><code style="user-select:all; word-break:break-all;"><?= e($chatNewToken) ?></code></p>
    </div>
<?php endif; ?>

<div class="card" style="margin-bottom:18px;">
    <h3><i class="bi bi-chat-dots"></i> Chat</h3>
    <div class="alert alert-info"><strong>What this shares.</strong> So that one password works in both places, turning this on sends each person's password <em>hash</em> (Argon2id, never the password itself) from the LMS to the chat server. Anyone who controls that server can then try to guess weak passwords offline. Use it only with a server you run and trust, keep its token secret, and prefer single sign-on where the other system supports it.</div>
    <p class="muted">Course chat runs on <a href="<?= e($chatUrl) ?>" target="_blank" rel="noopener"><?= e($chatUrl) ?></a>.
        A bridge on the chat server reads this LMS about every 20 seconds and makes chat match it.
        Every user in a channel gets a chat account that signs in with their LMS email and LMS password, and no one is emailed about it.
        Students only see the people in their own channels. Class instructors, course instructors and admins are moderators.</p>
    <p class="muted">Each student group gets a channel from its Discussion tab under Student Groups.
        Students meet in a channel for each course they are enrolled in, unless their student group for that course has its own channel.</p>
    <p>
        <strong>Bridge:</strong>
        <?php if ($chatAge === null): ?>
            <span style="color:var(--brand);">has never connected</span>
        <?php elseif ($chatHealthy): ?>
            last seen <?= e((string) $chatAge) ?> seconds ago
        <?php else: ?>
            <span style="color:var(--brand);">not seen for <?= e((string) round($chatAge / 60)) ?> minutes</span>
        <?php endif; ?>
        &nbsp;&middot;&nbsp; <strong>Sync:</strong> <?= $chatEnabled ? 'on' : 'off' ?>
        &nbsp;&middot;&nbsp; <strong>Accounts:</strong>
        <?php if ($chatSummary === []): ?>none yet<?php endif; ?>
        <?php foreach ($chatSummary as $k => $n): ?>
            <?= e(ucfirst($k)) ?> <?= e((string) $n) ?> &nbsp;
        <?php endforeach; ?>
    </p>
    <div style="display:flex; gap:8px; flex-wrap:wrap;">
        <form method="post" action="<?= e($chatAction) ?>"
              <?php if (!$chatEnabled): ?>data-confirm="Chat accounts are created for everyone in a channel, with their LMS password. Nobody is emailed."
              data-confirm-title="Turn on chat sync" data-confirm-button="Turn on"<?php endif; ?>>
            <?= csrfField() ?>
            <input type="hidden" name="action" value="set_enabled">
            <input type="hidden" name="is_enabled" value="<?= $chatEnabled ? '0' : '1' ?>">
            <button class="btn<?= $chatEnabled ? ' btn-secondary' : '' ?>" type="submit">
                <?= $chatEnabled ? 'Turn sync off' : 'Turn sync on' ?>
            </button>
        </form>
        <form method="post" action="<?= e($chatAction) ?>"
              <?php if ($chatHasToken): ?>data-confirm="The chat server stops syncing until it is given the new token."
              data-confirm-title="Replace bridge token" data-confirm-button="Replace" data-confirm-danger<?php endif; ?>>
            <?= csrfField() ?>
            <input type="hidden" name="action" value="new_token">
            <button class="btn btn-secondary" type="submit"><?= $chatHasToken ? 'Replace bridge token' : 'Generate bridge token' ?></button>
        </form>
    </div>
</div>

<div class="card" style="margin-bottom:18px;">
    <h3><i class="bi bi-gear"></i> Settings</h3>
    <form method="post" action="<?= e($chatAction) ?>">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="save_settings">
        <div class="form-group"><label for="chat_url">Chat address</label>
            <input class="form-control" type="url" id="chat_url" name="chat_url" required value="<?= e($chatUrl) ?>"></div>
        <div class="form-group">
            <label><input type="checkbox" name="course_channels" value="1" <?= $chatCourses ? 'checked' : '' ?>>
                Course channels for students without a group channel for that course</label>
            <p class="muted" style="margin:4px 0 0;">Unchecking archives the course channels in chat. Group channels are not affected.</p>
        </div>
        <button class="btn" type="submit">Save settings</button>
    </form>
</div>

<div class="card" style="margin-bottom:18px;">
    <h3><i class="bi bi-list-ul"></i> Channels (<?= e((string) count($chatChannels)) ?>)</h3>
    <?php if ($chatChannels === []): ?>
        <p class="muted">No channels yet.</p>
    <?php else: ?>
        <table style="width:100%; border-collapse:collapse;">
            <tr style="text-align:left; border-bottom:2px solid var(--border);">
                <th>Channel</th><th>For</th><th>State</th>
            </tr>
            <?php foreach ($chatChannels as $ch): ?>
                <?php
                $chLink = ChatService::channelLink($ch);
                $for = $ch['kind'] === 'group'
                    ? 'Group: ' . ($ch['group_name'] ?? 'deleted')
                    : 'Course: ' . ($ch['course_title'] ?? 'deleted');
                $state = $ch['status'] === 'removed' || ($ch['kind'] === 'group' ? $ch['group_id'] === null : $ch['course_id'] === null)
                    ? 'Archived'
                    : ($ch['last_error'] ? 'Error: ' . $ch['last_error'] : ($ch['zulip_stream_id'] ? 'In chat' : 'Waiting for sync'));
                ?>
                <tr style="border-bottom:1px solid #eee;">
                    <td style="padding:6px 0;">
                        <?php if ($chLink !== null): ?>
                            <a href="<?= e($chLink) ?>" target="_blank" rel="noopener"><?= e((string) $ch['name']) ?></a>
                        <?php else: ?>
                            <?= e((string) $ch['name']) ?>
                        <?php endif; ?>
                    </td>
                    <td class="muted"><?= e($for) ?></td>
                    <td class="muted"><?= e($state) ?></td>
                </tr>
            <?php endforeach; ?>
        </table>
    <?php endif; ?>
</div>

<?php if ($chatErrors !== []): ?>
    <div class="card" style="margin-bottom:18px;">
        <h3><i class="bi bi-exclamation-triangle"></i> Accounts chat could not sync (<?= e((string) count($chatErrors)) ?>)</h3>
        <table style="width:100%; border-collapse:collapse;">
            <tr style="text-align:left; border-bottom:2px solid var(--border);"><th>User</th><th>Email</th><th>Problem</th></tr>
            <?php foreach ($chatErrors as $er): ?>
                <tr style="border-bottom:1px solid #eee;">
                    <td style="padding:6px 0;"><?= e((string) ($er['username'] ?? ('#' . $er['user_id']))) ?></td>
                    <td class="muted"><?= e((string) $er['email']) ?></td>
                    <td class="muted"><?= e((string) $er['last_error']) ?></td>
                </tr>
            <?php endforeach; ?>
        </table>
    </div>
<?php endif; ?>
