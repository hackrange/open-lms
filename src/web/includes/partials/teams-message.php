<?php
/**
 * One message bubble in a course Teams discussion, used for both a thread
 * starter and a reply.
 *
 * Expects: $m (a display-ready message from TeamsService::threads), $tToken
 * (the discussion token, for the owner's edit and delete forms).
 * Optional: $tIsReply (bool) to draw it indented under its thread,
 * $teamsPopout (bool) to return to the pop-out window after a post.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);
if (!defined('APP_ROOT')) { return; }

$tIsReply    = $tIsReply ?? false;
$teamsPopout = $teamsPopout ?? false;
$tWhen    = (string) $m['created'];
$tInitial = mb_strtoupper(mb_substr((string) $m['author'], 0, 1));
?>
<div class="chat-msg<?= $tIsReply ? ' chat-reply' : '' ?>" data-msg-id="<?= e((string) $m['id']) ?>" data-created="<?= e($tWhen) ?>">
    <div class="chat-avatar" aria-hidden="true"><?= e($tInitial) ?><?php if ($m['authorId'] !== ''): ?><img class="chat-avatar-img" src="/courses/teams-avatar.php?user=<?= e((string) $m['authorId']) ?>" alt=""><?php endif; ?></div>
    <div class="chat-bubble">
        <div class="chat-meta"><span class="chat-author"><?= e((string) $m['author']) ?></span>
            <span class="chat-time"><?= e($tWhen !== '' ? date('M j, g:i A', strtotime($tWhen)) : '') ?></span></div>
        <?php if ($m['subject'] !== ''): ?><div class="chat-subject"><?= e((string) $m['subject']) ?></div><?php endif; ?>
        <div class="chat-body lesson-text"><?= $m['body'] ?></div>
        <?php if (!empty($m['edited'])): ?><span class="chat-edited muted">edited</span><?php endif; ?>
        <?php if (!empty($m['mine']) && \Lms\TeamsService::canEditMessages()): ?>
            <div class="chat-own-actions">
                <button type="button" class="chat-link chat-edit-btn">Edit</button>
                <form method="post" action="/courses/teams-post.php" style="display:inline;"
                      data-confirm="Delete this message? It disappears for everyone in the channel."
                      data-confirm-title="Delete message" data-confirm-button="Delete" data-confirm-danger>
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="delete_message">
                    <input type="hidden" name="course_token" value="<?= e($tToken) ?>">
                    <?php if ($teamsPopout): ?><input type="hidden" name="return" value="/courses/discussion.php?c=<?= e($tToken) ?>"><?php endif; ?>
                    <input type="hidden" name="message_id" value="<?= e((string) $m['id']) ?>">
                    <input type="hidden" name="parent_id" value="<?= e((string) ($m['parentId'] ?? '')) ?>">
                    <button type="submit" class="chat-link chat-link-danger">Delete</button>
                </form>
            </div>
        <?php endif; ?>
    </div>
</div>
