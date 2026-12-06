<?php
/**
 * Standalone single-message window for the mail client: headers, the sandboxed
 * body, and reply / reply-all / forward through the shared compose overlay.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/init.php';

use Lms\Acl;
use Lms\GraphService;
use Lms\OidcService;

$user = Acl::requireAuth();
$uid  = (int) $user['id'];

if (!OidcService::mailEnabled() || !GraphService::hasUserToken($uid)) {
    http_response_code(404);
    exit('Email is not available.');
}

$msgId = trim((string) ($_GET['m'] ?? ''));
if ($msgId === '') {
    http_response_code(400);
    exit('Missing message.');
}

try {
    $q = http_build_query([
        '$select' => 'subject,from,toRecipients,ccRecipients,receivedDateTime,webLink',
    ], '', '&', PHP_QUERY_RFC3986);
    $m = GraphService::getAs($uid, 'me/messages/' . rawurlencode($msgId) . '?' . $q);
} catch (\Throwable $e) {
    http_response_code(502);
    exit('Could not load this message.');
}

$addrList = static function (array $list): string {
    return implode(', ', array_filter(array_map(
        static fn ($r) => (string) ($r['emailAddress']['address'] ?? ''),
        $list
    )));
};
$displayList = static function (array $list): string {
    return implode(', ', array_filter(array_map(
        static fn ($r) => (string) ($r['emailAddress']['name'] ?? ($r['emailAddress']['address'] ?? '')),
        $list
    )));
};

// Downloadable (non-inline) attachments.
$attachments = [];
try {
    $aq = http_build_query(['$select' => 'id,name,size,contentType,isInline'], '', '&', PHP_QUERY_RFC3986);
    $ar = GraphService::getAs($uid, 'me/messages/' . rawurlencode($msgId) . '/attachments?' . $aq);
    foreach (($ar['value'] ?? []) as $a) {
        if (!empty($a['isInline'])) {
            continue;
        }
        $attachments[] = [
            'id'   => (string) ($a['id'] ?? ''),
            'name' => (string) ($a['name'] ?? 'attachment'),
            'size' => (int) ($a['size'] ?? 0),
        ];
    }
} catch (\Throwable $e) {
    // Non-fatal: show the message without the attachment list.
}

$fmtSize = static function (int $n): string {
    if ($n <= 0) { return ''; }
    if ($n < 1024) { return $n . ' B'; }
    if ($n < 1048576) { return round($n / 1024) . ' KB'; }
    return round($n / 1048576, 1) . ' MB';
};

$subject  = (string) ($m['subject'] ?? '(no subject)');
$fromName = (string) ($m['from']['emailAddress']['name'] ?? '');
$fromAddr = (string) ($m['from']['emailAddress']['address'] ?? '');
$toAddrs  = $addrList($m['toRecipients'] ?? []);
$ccAddrs  = $addrList($m['ccRecipients'] ?? []);
$toShown  = $displayList($m['toRecipients'] ?? []);
$when     = (string) ($m['receivedDateTime'] ?? '');
$webLink  = (string) ($m['webLink'] ?? '');
$nonce    = e(cspNonce());
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($subject) ?></title>
<link rel="stylesheet" href="<?= e(asset('/assets/css/bootstrap-icons.min.css')) ?>">
<link rel="stylesheet" href="<?= e(asset('/assets/css/app.css')) ?>">
<link rel="stylesheet" href="<?= e(asset('/assets/css/mail.css')) ?>">
</head>
<body class="mail-view-window" style="background:#fff; margin:0;">
<div class="mailview" id="mailview"
     data-id="<?= e($msgId) ?>"
     data-subject="<?= e($subject) ?>"
     data-from="<?= e($fromAddr) ?>"
     data-to="<?= e($toAddrs) ?>"
     data-cc="<?= e($ccAddrs) ?>">
    <div class="mail-msg">
        <div class="mail-msg-head">
            <h2><?= e($subject) ?></h2>
            <div class="mail-msg-meta">
                <div><strong><?= e($fromName !== '' ? $fromName : $fromAddr) ?></strong> <span class="muted"><?= $fromAddr !== '' ? e('<' . $fromAddr . '>') : '' ?></span></div>
                <?php if ($toShown !== ''): ?><div class="muted">To: <?= e($toShown) ?></div><?php endif; ?>
                <?php if ($when !== ''): ?><div class="muted"><?= e(date('M j, Y g:i A', strtotime($when))) ?></div><?php endif; ?>
            </div>
            <?php if ($attachments !== []): ?>
                <ul class="mail-attachments">
                    <?php foreach ($attachments as $a): ?>
                        <li>
                            <a href="/mail-attachment.php?m=<?= e(rawurlencode($msgId)) ?>&a=<?= e(rawurlencode($a['id'])) ?>" download="<?= e($a['name']) ?>">
                                <i class="bi bi-paperclip"></i> <?= e($a['name']) ?><?= $a['size'] > 0 ? ' (' . e($fmtSize($a['size'])) . ')' : '' ?>
                            </a>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
            <div class="mail-msg-actions">
                <button type="button" class="btn btn-sm" data-reply="reply"><i class="bi bi-reply"></i> Reply</button>
                <button type="button" class="btn btn-sm" data-reply="replyAll"><i class="bi bi-reply-all"></i> Reply all</button>
                <button type="button" class="btn btn-sm" data-reply="forward"><i class="bi bi-forward"></i> Forward</button>
                <button type="button" class="btn btn-secondary btn-sm" id="mv-delete"><i class="bi bi-trash"></i> Delete</button>
                <?php if ($webLink !== ''): ?>
                    <a class="btn btn-secondary btn-sm" href="<?= e($webLink) ?>" target="_blank" rel="noopener noreferrer"><i class="bi bi-microsoft"></i> Outlook</a>
                <?php endif; ?>
            </div>
        </div>
        <iframe class="mail-frame" title="Message body"
                sandbox="allow-popups allow-popups-to-escape-sandbox"
                referrerpolicy="no-referrer"
                src="/mail-body.php?m=<?= e(rawurlencode($msgId)) ?>"></iframe>
    </div>

    <?php require __DIR__ . '/includes/partials/mail-compose.php'; ?>
</div>

<script src="<?= e(asset('/assets/js/mail-compose.js')) ?>"></script>
<script nonce="<?= $nonce ?>">
(function () {
    'use strict';
    var v = document.getElementById('mailview');
    var subject = v.getAttribute('data-subject') || '';
    var from = v.getAttribute('data-from') || '';
    var to = v.getAttribute('data-to') || '';
    var cc = v.getAttribute('data-cc') || '';
    var id = v.getAttribute('data-id') || '';

    function prefix(mode) {
        if (mode === 'forward') {
            return { title: 'Forward', subject: /^fw:/i.test(subject) ? subject : 'FW: ' + subject, to: '', cc: '', id: id };
        }
        var re = /^re:/i.test(subject) ? subject : 'RE: ' + subject;
        if (mode === 'replyAll') {
            var allTo = from;
            if (to) { allTo = allTo ? allTo + ', ' + to : to; }
            return { title: 'Reply all', subject: re, to: allTo, cc: cc, id: id };
        }
        return { title: 'Reply', subject: re, to: from, cc: '', id: id };
    }

    Array.prototype.forEach.call(document.querySelectorAll('[data-reply]'), function (btn) {
        btn.addEventListener('click', function () {
            if (window.LmsMailCompose) { window.LmsMailCompose.open(btn.getAttribute('data-reply'), prefix(btn.getAttribute('data-reply'))); }
        });
    });

    var del = document.getElementById('mv-delete');
    if (del) {
        del.addEventListener('click', function () {
            if (!window.confirm('Delete this message? It will move to Deleted Items.')) { return; }
            var overlay = document.getElementById('mail-compose-overlay');
            var csrf = overlay ? (overlay.getAttribute('data-csrf') || '') : '';
            var fd = new FormData();
            fd.append('csrf_token', csrf);
            fd.append('id', id);
            fetch('/mail-delete.php', { method: 'POST', credentials: 'same-origin', body: fd })
                .then(function (r) { return r.json().then(function (j) { return { ok: r.ok, body: j }; }); })
                .then(function (res) {
                    if (res.ok && res.body.ok) {
                        if (window.opener) { try { window.opener.postMessage({ lmsMailDeleted: id }, '*'); } catch (e) {} }
                        window.close();
                    } else {
                        window.alert((res.body && res.body.error) ? res.body.error : 'Could not delete the message.');
                    }
                })
                .catch(function () { window.alert('Could not delete the message.'); });
        });
    }
})();
</script>
</body>
</html>
