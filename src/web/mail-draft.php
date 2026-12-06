<?php
/**
 * Saves and discards drafts for the in-LMS mail client. Drafts live in the
 * mailbox itself and hold the finished message, quote and signature included.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/init.php';

use Lms\Acl;
use Lms\GraphService;
use Lms\HtmlSanitizer;
use Lms\MailPrefsService;
use Lms\OidcService;
use Lms\Security;

header('Content-Type: application/json');
header('Cache-Control: no-store');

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

$action  = (string) ($_POST['action'] ?? 'save');
$draftId = trim((string) ($_POST['draft_id'] ?? ''));

// Discard deletes for good, so it only touches a message that is still a draft.
if ($action === 'discard') {
    if ($draftId === '') {
        echo json_encode(['ok' => true]);
        exit;
    }
    try {
        $m = GraphService::getAs($uid, 'me/messages/' . rawurlencode($draftId) . '?$select=isDraft');
        if (empty($m['isDraft'])) {
            http_response_code(409);
            echo json_encode(['error' => 'That message is not a draft.']);
            exit;
        }
        GraphService::deleteAs($uid, 'me/messages/' . rawurlencode($draftId));
    } catch (\Throwable $e) {
        http_response_code(502);
        echo json_encode(['error' => \Lms\Security::publicError($e, 'The mail service could not complete that.')]);
        exit;
    }
    echo json_encode(['ok' => true]);
    exit;
}

$mode    = (string) ($_POST['mode'] ?? 'new');
$origId  = trim((string) ($_POST['id'] ?? ''));
$subject = trim((string) ($_POST['subject'] ?? ''));

/** Comma/semicolon separated address list to Graph recipient objects. */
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

$body = HtmlSanitizer::clean((string) ($_POST['body'] ?? ''));

if (empty($_POST['sig_included'])) {
    $body .= MailPrefsService::blockFor($uid, $mode === 'new' ? 'new' : 'reply');
}

// Fold the quoted original in, the same way sending does.
if (in_array($mode, ['reply', 'replyAll', 'forward'], true) && $origId !== '') {
    try {
        $q = http_build_query(['$select' => 'subject,from,receivedDateTime,body'], '', '&', PHP_QUERY_RFC3986);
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
        $body .= '<br><br><hr><div style="color:#555;font-size:0.9em;">' . $header
               . '</div><blockquote style="margin:8px 0 0;padding-left:12px;border-left:2px solid #ccc;">'
               . $obody . '</blockquote>';
    } catch (\Throwable $e) {
        // Save the draft without the quote rather than lose the writing.
    }
}

// An empty subject stays empty in a draft; "(no subject)" is added on send.
$message = [
    'subject'      => $subject,
    'body'         => ['contentType' => 'HTML', 'content' => $body !== '' ? $body : '&nbsp;'],
    'toRecipients' => $recipients((string) ($_POST['to'] ?? '')),
    'ccRecipients' => $recipients((string) ($_POST['cc'] ?? '')),
];

try {
    if ($draftId === '') {
        $saved   = GraphService::postAs($uid, 'me/messages', $message);
        $draftId = (string) ($saved['id'] ?? '');
    } else {
        // Exchange can return a new id after an update; keep it, or the next
        // save creates a second draft.
        $saved = GraphService::patchAs($uid, 'me/messages/' . rawurlencode($draftId), $message);
        $draftId = (string) ($saved['id'] ?? $draftId);
    }
} catch (\Throwable $e) {
    http_response_code(502);
    echo json_encode(['error' => \Lms\Security::publicError($e, 'The mail service could not complete that.')]);
    exit;
}

echo json_encode(['ok' => true, 'id' => $draftId]);
