<?php
/**
 * Sends mail as the signed-in user through Microsoft Graph (Mail.Send): new
 * message, reply, reply-all and forward. The original is quoted server-side.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/init.php';

use Lms\Acl;
use Lms\GraphService;
use Lms\OidcService;
use Lms\Security;

header('Content-Type: application/json');

$user = Acl::requireAuth();
$uid  = (int) $user['id'];

if (!OidcService::mailEnabled() || !GraphService::hasUserToken($uid)) {
    http_response_code(404);
    echo json_encode(['error' => 'Email is not available.']);
    exit;
}
// Always send the live token back, so a long-open window can retry with it.
$csrfOk = $_SERVER['REQUEST_METHOD'] === 'POST'
    && Security::validateCsrf($_POST['csrf_token'] ?? null, false);
Security::sendCsrfHeader();
if (!$csrfOk) {
    http_response_code(403);
    echo json_encode(['error' => 'The security token had expired. Try that again.']);
    exit;
}

$mode    = (string) ($_POST['mode'] ?? 'new');
$origId  = trim((string) ($_POST['id'] ?? ''));
$subject = trim((string) ($_POST['subject'] ?? ''));
$bodyIn  = (string) ($_POST['body'] ?? '');

/** Parse a comma/semicolon separated address list into Graph recipient objects. */
$recipients = static function (string $raw): array {
    $out = [];
    foreach (preg_split('/[,;]+/', $raw) ?: [] as $addr) {
        $addr = trim($addr);
        if ($addr !== '' && filter_var($addr, FILTER_VALIDATE_EMAIL)) {
            $out[] = ['emailAddress' => ['address' => $addr]];
        }
    }
    return $out;
};

$to  = $recipients((string) ($_POST['to'] ?? ''));
$cc  = $recipients((string) ($_POST['cc'] ?? ''));

if ($to === [] && $cc === []) {
    http_response_code(422);
    echo json_encode(['error' => 'Add at least one valid recipient.']);
    exit;
}

// Forwarding a selection: each message is forwarded on its own, attachments
// intact, with the same note.
if ($mode === 'forwardMany') {
    $ids = array_values(array_filter(array_map('trim', explode(',', $origId))));
    if ($ids === []) {
        http_response_code(400);
        echo json_encode(['error' => 'Nothing selected to forward.']);
        exit;
    }
    $comment = trim(strip_tags(\Lms\HtmlSanitizer::clean($bodyIn)));
    $sent = 0;
    $failed = 0;
    foreach (array_slice($ids, 0, 50) as $one) {
        try {
            GraphService::postAs($uid, 'me/messages/' . rawurlencode($one) . '/forward', [
                'comment'      => $comment,
                'toRecipients' => array_merge($to, $cc),
            ]);
            $sent++;
        } catch (\Throwable $e) {
            $failed++;
        }
    }
    echo json_encode([
        'ok'    => $failed === 0,
        'sent'  => $sent,
        'error' => $failed > 0 ? ($failed . ' of ' . ($sent + $failed) . ' could not be forwarded.') : null,
    ]);
    exit;
}

// Sanitize the outgoing body even though the user wrote it.
$body = \Lms\HtmlSanitizer::clean($bodyIn);
if (trim(strip_tags($body)) === '' && $mode === 'new') {
    $body = '&nbsp;';
}

// Signature goes above the quoted original. The compose window normally adds
// it and sets sig_included; this is the fallback.
if (empty($_POST['sig_included'])) {
    $body .= \Lms\MailPrefsService::blockFor($uid, $mode === 'new' ? 'new' : 'reply');
}

if (in_array($mode, ['reply', 'replyAll', 'forward'], true) && $origId !== '') {
    try {
        $q = http_build_query(['$select' => 'subject,from,toRecipients,receivedDateTime,body'], '', '&', PHP_QUERY_RFC3986);
        $orig = GraphService::getAs($uid, 'me/messages/' . rawurlencode($origId) . '?' . $q);
        $ofrom = (string) ($orig['from']['emailAddress']['name'] ?? ($orig['from']['emailAddress']['address'] ?? ''));
        $owhen = (string) ($orig['receivedDateTime'] ?? '');
        $obody = (string) ($orig['body']['content'] ?? '');
        if (strtolower((string) ($orig['body']['contentType'] ?? 'html')) !== 'html') {
            $obody = '<pre style="white-space:pre-wrap;">' . htmlspecialchars($obody, ENT_QUOTES, 'UTF-8') . '</pre>';
        }
        $header = 'From: ' . htmlspecialchars($ofrom, ENT_QUOTES, 'UTF-8')
                . ($owhen !== '' ? '<br>Sent: ' . htmlspecialchars(date('M j, Y g:i A', strtotime($owhen)), ENT_QUOTES, 'UTF-8') : '')
                . '<br>Subject: ' . htmlspecialchars((string) ($orig['subject'] ?? ''), ENT_QUOTES, 'UTF-8');
        $body .= '<br><br><hr><div style="color:#555;font-size:0.9em;">' . $header . '</div><blockquote style="margin:8px 0 0;padding-left:12px;border-left:2px solid #ccc;">'
               . $obody . '</blockquote>';
    } catch (\Throwable $e) {
        // Send without the quote rather than fail outright.
    }
}

if ($subject === '') {
    $subject = '(no subject)';
}

$message = [
    'subject'       => $subject,
    'body'          => ['contentType' => 'HTML', 'content' => $body],
    'toRecipients'  => $to,
];
if ($cc !== []) {
    $message['ccRecipients'] = $cc;
}

$attachments = [];
$totalBytes  = 0;
const MAIL_ATTACH_TOTAL_MAX = 26214400; // 25 MB, a typical mailbox send ceiling
if (!empty($_FILES['attachments']) && is_array($_FILES['attachments']['name'])) {
    $f = $_FILES['attachments'];
    $count = count($f['name']);
    for ($i = 0; $i < $count; $i++) {
        if ((int) $f['error'][$i] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'][$i])) {
            continue;
        }
        $bytes = (string) file_get_contents($f['tmp_name'][$i]);
        if ($bytes === '') {
            continue;
        }
        $totalBytes += strlen($bytes);
        if ($totalBytes > MAIL_ATTACH_TOTAL_MAX) {
            http_response_code(422);
            echo json_encode(['error' => 'Attachments exceed the 25 MB limit.']);
            exit;
        }
        $attachments[] = [
            'name' => (string) ($f['name'][$i] !== '' ? $f['name'][$i] : 'attachment'),
            'type' => (string) $f['type'][$i],
            'data' => $bytes,
        ];
    }
}

try {
    if ($attachments === []) {
        GraphService::postAs($uid, 'me/sendMail', ['message' => $message, 'saveToSentItems' => true]);
    } else {
        // With attachments: create a draft, attach each file, then send it.
        $draft = GraphService::postAs($uid, 'me/messages', $message);
        $draftId = (string) ($draft['id'] ?? '');
        if ($draftId === '') {
            throw new \RuntimeException('Could not create the draft message.');
        }
        foreach ($attachments as $a) {
            GraphService::addMailAttachment($uid, $draftId, $a['name'], $a['type'], $a['data']);
        }
        GraphService::postAsEmpty($uid, 'me/messages/' . rawurlencode($draftId) . '/send');
    }
} catch (\Throwable $e) {
    http_response_code(502);
    echo json_encode(['error' => \Lms\Security::publicError($e, 'The mail service could not complete that.')]);
    exit;
}

// Remove the draft the message was saved as. Best effort: the send succeeded.
$sentDraft = trim((string) ($_POST['draft_id'] ?? ''));
if ($sentDraft !== '') {
    try {
        GraphService::deleteAs($uid, 'me/messages/' . rawurlencode($sentDraft));
    } catch (\Throwable $e) {
        // ignore: the message went
    }
}

echo json_encode(['ok' => true]);
