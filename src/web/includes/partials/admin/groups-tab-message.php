<?php
/**
 * Message tab: write to this group, to named members of it, or to both, with
 * formatting and attachments. Expects $editId, $editing and $formUrl.
 *
 * Author: Tim Rice
 *
 * groups-handle.php re-checks every posted recipient against this group
 * and its roster.
 */

declare(strict_types=1);
if (!defined('APP_ROOT')) { return; }

use Lms\GroupService;

$members     = GroupService::listMembers($editId);
$memberCount = count($members);

$recipientGroups = [[
    'id'           => $editId,
    'name'         => (string) ($editing['name'] ?? 'This group'),
    'member_count' => $memberCount,
]];
$recipientPeople = $members;
$recipientPreset = ['group:' . $editId];

$composeAction = $formUrl;
$composeFields = '<input type="hidden" name="action" value="message_group">'
    . '<input type="hidden" name="group_id" value="' . e((string) $editId) . '">';
?>

<div class="card">
    <h3><i class="bi bi-envelope"></i> Message this group</h3>
    <p class="muted">Email the whole group (<?= e((string) $memberCount) ?>
        member<?= $memberCount === 1 ? '' : 's' ?>) or just the people you name.</p>

    <?php require __DIR__ . '/../message-compose.php'; ?>
</div>
