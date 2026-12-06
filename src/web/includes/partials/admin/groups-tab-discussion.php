<?php
/**
 * Discussion tab: the group's private channel on the school chat server.
 * Expects $editId, $editing, $formUrl and $canAdminGroups.
 *
 * Author: Tim Rice
 *
 * A class instructor sees the link but not the controls; groups-handle.php
 * enforces that.
 */

declare(strict_types=1);
if (!defined('APP_ROOT')) { return; }

use Lms\ChatService;

$chatChannel = ChatService::forGroup($editId);
$chatLive    = $chatChannel !== null && $chatChannel['status'] === 'active';
$chatLink    = $chatLive ? ChatService::channelLink($chatChannel) : null;
?>

<div class="card">
    <h3><i class="bi bi-chat-dots"></i> Discussion channel</h3>
    <p class="muted">A private channel in <a href="<?= e(ChatService::url()) ?>" target="_blank" rel="noopener">the chat server</a>
        that only this group's members and class instructors can see. Instructors moderate it.
        Students sign in with their LMS email and password, and are never emailed about their account.
        When someone joins or leaves this group, chat follows within a minute.</p>

    <?php if (!ChatService::isEnabled()): ?>
        <p class="alert alert-error">Chat sync is off, so nothing here reaches chat yet. An admin can turn it on under Integrations, Chat.</p>
    <?php endif; ?>

    <?php if ($chatLive): ?>
        <p>
            <strong>Channel:</strong> <?= e((string) $chatChannel['name']) ?>
            &nbsp;&middot;&nbsp;
            <?php if ($chatLink !== null): ?>
                <a class="btn btn-secondary" href="<?= e($chatLink) ?>" target="_blank" rel="noopener"><i class="bi bi-box-arrow-up-right"></i> Open in chat</a>
            <?php else: ?>
                <span class="muted">waiting for the next sync</span>
            <?php endif; ?>
        </p>
        <?php if (!empty($chatChannel['last_error'])): ?>
            <p class="alert alert-error">Chat could not apply this channel: <?= e((string) $chatChannel['last_error']) ?></p>
        <?php endif; ?>
    <?php elseif (!$canAdminGroups): ?>
        <p class="muted">This group has no discussion channel yet.</p>
    <?php endif; ?>

    <?php if ($canAdminGroups): ?>
        <form method="post" action="<?= e($formUrl) ?>">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="chat_save">
            <input type="hidden" name="group_id" value="<?= e((string) $editId) ?>">
            <div class="form-group"><label for="channel_name">Channel name</label>
                <input class="form-control" type="text" id="channel_name" name="channel_name" required
                       maxlength="<?= e((string) ChatService::NAME_MAX) ?>"
                       value="<?= e((string) ($chatChannel['name'] ?? $editing['name'])) ?>"></div>
            <div class="form-group"><label for="channel_description">Description (optional)</label>
                <input class="form-control" type="text" id="channel_description" name="channel_description" maxlength="500"
                       value="<?= e((string) ($chatChannel['description'] ?? '')) ?>"></div>
            <button class="btn" type="submit"><?= $chatLive ? 'Save channel' : 'Create channel' ?></button>
        </form>

        <?php if ($chatLive): ?>
            <form method="post" action="<?= e($formUrl) ?>" style="margin-top:12px;"
                  data-confirm="The channel is archived in chat. Members lose access, and its history is kept so it can be brought back."
                  data-confirm-title="Remove discussion channel" data-confirm-button="Remove" data-confirm-danger>
                <?= csrfField() ?>
                <input type="hidden" name="action" value="chat_remove">
                <input type="hidden" name="group_id" value="<?= e((string) $editId) ?>">
                <button class="btn btn-secondary" type="submit">Remove channel</button>
            </form>
        <?php elseif ($chatChannel !== null): ?>
            <p class="muted" style="margin-top:12px;">This group had a channel that was removed. Creating it again brings back its history.</p>
        <?php endif; ?>
    <?php endif; ?>
</div>
