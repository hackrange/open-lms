<?php
/**
 * Handles a posted message: filters the "group:N" / "user:N" recipients to
 * those the sender may write to, stores the attachments and queues the mail.
 *
 * Expects from the caller:
 *   $msgAllowedGroups array<int, int>  group ids this sender may write to
 *   $msgAllowedUsers  array<int, int>  user ids this sender may write to
 *   $msgActorId       int
 * Produces $msgResult: ['status' => 'ok'|'error', 'message' => string].
 *
 * Author: Tim Rice
 *
 * Posted ids are never trusted; they are intersected with the allowed lists.
 */

declare(strict_types=1);
if (!defined('APP_ROOT')) { return; }

use Lms\MailAttachmentService;
use Lms\NotificationService;

$msgGroupIds = [];
$msgUserIds  = [];
foreach ((array) ($_POST['recipients'] ?? []) as $key) {
    $parts = explode(':', (string) $key, 2);
    $id    = (int) ($parts[1] ?? 0);
    if ($id <= 0) {
        continue;
    }
    if ($parts[0] === 'group' && in_array($id, $msgAllowedGroups, true)) {
        $msgGroupIds[$id] = $id;
    } elseif ($parts[0] === 'user' && in_array($id, $msgAllowedUsers, true)) {
        $msgUserIds[$id] = $id;
    }
}

if ($msgGroupIds === [] && $msgUserIds === []) {
    $msgResult = ['status' => 'error', 'message' => 'Choose at least one group or person to write to.'];
} else {
    $stored = MailAttachmentService::store((array) ($_FILES['attachments'] ?? []), $msgActorId);
    if ($stored['status'] !== 'ok') {
        $msgResult = ['status' => 'error', 'message' => $stored['message']];
    } else {
        $n = NotificationService::messageAudience(
            array_values($msgGroupIds),
            array_values($msgUserIds),
            (string) ($_POST['subject'] ?? ''),
            (string) ($_POST['body'] ?? ''),
            $msgActorId,
            $stored['attachments']
        );
        if ($n > 0) {
            $msgResult = [
                'status'  => 'ok',
                'message' => 'Message queued to ' . $n . ' recipient' . ($n === 1 ? '' : 's') . '.'
                    . ($stored['attachments'] !== []
                        ? ' ' . count($stored['attachments']) . ' file'
                            . (count($stored['attachments']) === 1 ? '' : 's') . ' attached.'
                        : ''),
            ];
        } else {
            // Nothing queued, so remove the stored files.
            foreach ($stored['attachments'] as $a) {
                @unlink((string) $a['path']);
            }
            $msgResult = [
                'status'  => 'error',
                'message' => 'Nothing sent (check email is configured, the recipients have addresses,'
                    . ' and the subject and message are filled in).',
            ];
        }
    }
}
