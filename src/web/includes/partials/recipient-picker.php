<?php
/**
 * Recipient field of the message composer: a type-ahead over groups and
 * people, each pick shown as a removable chip.
 *
 * Expects from the caller:
 *   $recipientGroups  array<int, array>  groups: id, name, member_count
 *   $recipientPeople  array<int, array>  people: user_id (or id), full_name,
 *                                        username, email
 *   $recipientPreset  array<int, string> chips to start with, e.g. ['group:4']
 *
 * Author: Tim Rice
 *
 * Not an access control: the handler re-checks every posted id.
 */

declare(strict_types=1);
if (!defined('APP_ROOT')) { return; }

$recipientPreset = $recipientPreset ?? [];

// key is posted back in recipients[]; hint tells apart two identical names.
$recipientCandidates = [];
foreach ($recipientGroups as $g) {
    $count = (int) ($g['member_count'] ?? 0);
    $recipientCandidates[] = [
        'key'  => 'group:' . (int) $g['id'],
        'name' => (string) $g['name'],
        'hint' => $count . ($count === 1 ? ' member' : ' members'),
        'kind' => 'group',
    ];
}
foreach ($recipientPeople as $p) {
    $recipientCandidates[] = [
        'key'  => 'user:' . (int) ($p['user_id'] ?? $p['id'] ?? 0),
        'name' => (string) ($p['full_name'] ?: $p['username']),
        'hint' => (string) ($p['email'] ?? ''),
        'kind' => 'user',
    ];
}

$recipientJson = json_encode([
    'candidates' => $recipientCandidates,
    'preset'     => array_values($recipientPreset),
], JSON_UNESCAPED_SLASHES) ?: '{}';
?>

<div class="form-group" data-recipient-picker data-recipient-data="<?= e($recipientJson) ?>">
    <label for="msg_recipient">Send to</label>
    <div class="recipient-chips" data-recipient-chips></div>
    <input class="form-control" type="text" id="msg_recipient" data-recipient-input
           placeholder="Start typing a group or a person">
    <p class="muted" style="margin:6px 0 0; font-size:0.85rem;" data-recipient-summary></p>
</div>
