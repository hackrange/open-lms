<?php
/**
 * Renders one email's HTML body as its own document for mail.php's sandboxed
 * iframe, under a strict script-free Content-Security-Policy. Opening a
 * message also marks it read.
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
    exit('Not found.');
}

$msgId = trim((string) ($_GET['m'] ?? ''));
if ($msgId === '') {
    http_response_code(400);
    exit('Missing message.');
}

// Untrusted email HTML: no scripts, images and inline styles only.
header("Content-Security-Policy: default-src 'none'; img-src data: https: http: cid:; style-src 'unsafe-inline'; font-src data: https:; frame-ancestors 'self'; base-uri 'none'; form-action 'none'");
// Framed same-origin by the mail client, so relax the global DENY.
header('X-Frame-Options: SAMEORIGIN');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('Content-Type: text/html; charset=utf-8');

try {
    $q = http_build_query(['$select' => 'subject,body,hasAttachments'], '', '&', PHP_QUERY_RFC3986);
    $m = GraphService::getAs($uid, 'me/messages/' . rawurlencode($msgId) . '?' . $q);
} catch (\Throwable $e) {
    echo '<!doctype html><meta charset="utf-8"><p style="font:14px system-ui;color:#b00;padding:16px;">Could not load this message.</p>';
    exit;
}

$contentType = strtolower((string) ($m['body']['contentType'] ?? 'html'));
$content     = (string) ($m['body']['content'] ?? '');

if ($contentType !== 'html') {
    $content = '<pre style="white-space:pre-wrap;word-wrap:break-word;font:14px system-ui;">'
             . htmlspecialchars($content, ENT_QUOTES, 'UTF-8') . '</pre>';
}

// Resolve inline images (src="cid:...") to data URIs from the attachments.
if (!empty($m['hasAttachments']) && stripos($content, 'cid:') !== false) {
    try {
        $att = GraphService::getAs(
            $uid,
            'me/messages/' . rawurlencode($msgId) . '/attachments?'
                . http_build_query(['$select' => 'name,contentType,contentId,isInline,contentBytes'], '', '&', PHP_QUERY_RFC3986)
        );
        foreach (($att['value'] ?? []) as $a) {
            $cid   = trim((string) ($a['contentId'] ?? ''), '<>');
            $bytes = (string) ($a['contentBytes'] ?? '');
            $type  = (string) ($a['contentType'] ?? 'application/octet-stream');
            if ($cid === '' || $bytes === '') {
                continue;
            }
            $data = 'data:' . $type . ';base64,' . $bytes;
            $content = str_replace(
                ['cid:' . $cid, 'cid:' . rawurlencode($cid)],
                [$data, $data],
                $content
            );
        }
    } catch (\Throwable $e) {
        // Unresolved cid: images stay broken; the body still renders.
    }
}

// Strip <script>, and <meta>/<base>/<link>, which the CSP does not govern.
// Loop until stable: removing one tag can join its neighbors into another.
for ($pass = 0; $pass < 20; $pass++) {
    $before  = $content;
    $content = preg_replace('#<script\b[^>]*>.*?</script>#is', '', $content) ?? $content;
    $content = preg_replace('#<(?:meta|base|link)\b[^>]*>#i', '', $content) ?? $content;
    if ($content === $before) {
        break;
    }
}

echo '<!doctype html><html><head><meta charset="utf-8">'
   . '<meta name="viewport" content="width=device-width, initial-scale=1">'
   . '<base target="_blank">'
   . '<style>'
   . 'html,body{margin:0;padding:0;}'
   . 'body{font:14px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;color:#222;padding:16px;word-wrap:break-word;}'
   . 'img{max-width:100%;height:auto;}'
   . 'table{max-width:100%;}'
   . 'a{color:#0a6ed1;}'
   . '</style></head><body>'
   . $content
   . '</body></html>';

// Mark read, best effort.
try {
    GraphService::patchAs($uid, 'me/messages/' . rawurlencode($msgId), ['isRead' => true]);
} catch (\Throwable $e) {
}
