<?php
/**
 * JSON backend for the in-LMS mail client (mail.php). Reads folders and message
 * lists through Microsoft Graph with the signed-in user's delegated token.
 *
 * Actions (GET):
 *   ?action=folders                       top-level mail folders + unread counts
 *   ?action=list&folder=<id>&skip=N       messages in a folder (25 per page)
 *   ?action=list&search=<q>               search across the mailbox
 *   ?action=message&id=<id>               one message's headers (for reply/forward)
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

// The mail client stays open for a long time; every read hands it the live
// CSRF token and keeps that token from lapsing.
Security::sendCsrfHeader();

$action = (string) ($_GET['action'] ?? '');

/** Flatten a Graph recipient collection to a "Name <addr>" display string. */
$fmtRecipients = static function (array $list): string {
    $out = [];
    foreach ($list as $r) {
        $ea = $r['emailAddress'] ?? [];
        $out[] = (string) ($ea['name'] ?? ($ea['address'] ?? ''));
    }
    return implode(', ', array_filter($out));
};

try {
    if ($action === 'folders') {
        $q = http_build_query([
            '$top'     => 60,
            '$select'  => 'id,displayName,unreadItemCount,totalItemCount',
            '$orderby' => 'displayName',
        ], '', '&', PHP_QUERY_RFC3986);
        $resp    = GraphService::getAs($uid, 'me/mailFolders?' . $q);
        $folders = [];
        foreach (($resp['value'] ?? []) as $f) {
            $folders[] = [
                'id'     => (string) ($f['id'] ?? ''),
                'name'   => (string) ($f['displayName'] ?? ''),
                'unread' => (int) ($f['unreadItemCount'] ?? 0),
                'total'  => (int) ($f['totalItemCount'] ?? 0),
            ];
        }
        echo json_encode(['folders' => $folders]);
        exit;
    }

    if ($action === 'list') {
        $search = trim((string) ($_GET['search'] ?? ''));
        $skip   = max(0, (int) ($_GET['skip'] ?? 0));
        $folder = trim((string) ($_GET['folder'] ?? 'inbox'));
        $pageSize = 50;
        $select = 'id,subject,from,toRecipients,receivedDateTime,bodyPreview,isRead,hasAttachments';

        if ($search !== '') {
            // Graph search cannot be combined with $orderby.
            $q = http_build_query([
                '$top'    => $pageSize,
                '$select' => $select,
                '$search' => '"' . str_replace('"', '', $search) . '"',
            ], '', '&', PHP_QUERY_RFC3986);
            $path = 'me/messages?' . $q;
        } else {
            $q = http_build_query([
                '$top'     => $pageSize,
                '$skip'    => $skip,
                '$select'  => $select,
                '$orderby' => 'receivedDateTime desc',
            ], '', '&', PHP_QUERY_RFC3986);
            // Allow a raw folder id or a well-known name (inbox, sentitems, ...).
            $path = 'me/mailFolders/' . rawurlencode($folder) . '/messages?' . $q;
        }

        $resp     = GraphService::getAs($uid, $path);
        $messages = [];
        foreach (($resp['value'] ?? []) as $m) {
            $ea = $m['from']['emailAddress'] ?? [];
            // First recipient plus "+N", for Sent/Drafts rows.
            $toList  = $m['toRecipients'] ?? [];
            $firstTo = $toList[0]['emailAddress'] ?? [];
            $to      = (string) ($firstTo['name'] ?? ($firstTo['address'] ?? ''));
            if (count($toList) > 1) {
                $to .= ' +' . (count($toList) - 1);
            }
            $messages[] = [
                'id'         => (string) ($m['id'] ?? ''),
                'subject'    => (string) ($m['subject'] ?? ''),
                'from'       => (string) ($ea['name'] ?? ($ea['address'] ?? 'Unknown')),
                'fromAddr'   => (string) ($ea['address'] ?? ''),
                'to'         => $to !== '' ? $to : 'Recipients',
                'date'       => (string) ($m['receivedDateTime'] ?? ''),
                'preview'    => (string) ($m['bodyPreview'] ?? ''),
                'unread'     => empty($m['isRead']),
                'hasAttach'  => !empty($m['hasAttachments']),
            ];
        }
        echo json_encode(['messages' => $messages, 'more' => count($messages) === $pageSize && $search === '']);
        exit;
    }

    if ($action === 'message') {
        $id = trim((string) ($_GET['id'] ?? ''));
        if ($id === '') {
            http_response_code(400);
            echo json_encode(['error' => 'Missing id.']);
            exit;
        }
        $q = http_build_query([
            '$select' => 'subject,from,toRecipients,ccRecipients,receivedDateTime,webLink',
        ], '', '&', PHP_QUERY_RFC3986);
        $m  = GraphService::getAs($uid, 'me/messages/' . rawurlencode($id) . '?' . $q);
        $ea = $m['from']['emailAddress'] ?? [];
        echo json_encode([
            'subject'  => (string) ($m['subject'] ?? ''),
            'from'     => (string) ($ea['name'] ?? ''),
            'fromAddr' => (string) ($ea['address'] ?? ''),
            'to'       => $fmtRecipients($m['toRecipients'] ?? []),
            'toAddrs'  => implode(', ', array_map(static fn ($r) => (string) ($r['emailAddress']['address'] ?? ''), $m['toRecipients'] ?? [])),
            'ccAddrs'  => implode(', ', array_map(static fn ($r) => (string) ($r['emailAddress']['address'] ?? ''), $m['ccRecipients'] ?? [])),
            'date'     => (string) ($m['receivedDateTime'] ?? ''),
            'webLink'  => (string) ($m['webLink'] ?? ''),
        ]);
        exit;
    }

    // A draft for the composer to reopen. Anything that is not a draft is refused.
    if ($action === 'draft') {
        $id = trim((string) ($_GET['id'] ?? ''));
        if ($id === '') {
            http_response_code(400);
            echo json_encode(['error' => 'Missing id.']);
            exit;
        }
        $q = http_build_query([
            '$select' => 'subject,body,toRecipients,ccRecipients,isDraft',
        ], '', '&', PHP_QUERY_RFC3986);
        $m = GraphService::getAs($uid, 'me/messages/' . rawurlencode($id) . '?' . $q);
        if (empty($m['isDraft'])) {
            http_response_code(409);
            echo json_encode(['error' => 'That message is not a draft.']);
            exit;
        }
        $addrs = static fn (array $list): string => implode(', ', array_filter(array_map(
            static fn ($r) => (string) ($r['emailAddress']['address'] ?? ''),
            $list
        )));
        echo json_encode([
            'id'      => (string) ($m['id'] ?? $id),
            'subject' => (string) ($m['subject'] ?? ''),
            'to'      => $addrs($m['toRecipients'] ?? []),
            'cc'      => $addrs($m['ccRecipients'] ?? []),
            'body'    => \Lms\HtmlSanitizer::clean((string) ($m['body']['content'] ?? '')),
        ]);
        exit;
    }

    // Raw internet headers (routing, SPF, DKIM).
    if ($action === 'headers') {
        $id = trim((string) ($_GET['id'] ?? ''));
        if ($id === '') {
            http_response_code(400);
            echo json_encode(['error' => 'Missing message id.']);
            exit;
        }
        $q    = http_build_query(['$select' => 'internetMessageHeaders'], '', '&', PHP_QUERY_RFC3986);
        $resp = GraphService::getAs($uid, 'me/messages/' . rawurlencode($id) . '?' . $q);
        $headers = [];
        foreach (($resp['internetMessageHeaders'] ?? []) as $h) {
            $headers[] = [
                'name'  => (string) ($h['name'] ?? ''),
                'value' => (string) ($h['value'] ?? ''),
            ];
        }
        echo json_encode(['headers' => $headers]);
        exit;
    }

    if ($action === 'attachments') {
        $id = trim((string) ($_GET['id'] ?? ''));
        if ($id === '') {
            http_response_code(400);
            echo json_encode(['error' => 'Missing id.']);
            exit;
        }
        $q = http_build_query([
            '$select' => 'id,name,size,contentType,isInline',
        ], '', '&', PHP_QUERY_RFC3986);
        $resp = GraphService::getAs($uid, 'me/messages/' . rawurlencode($id) . '/attachments?' . $q);
        $out = [];
        foreach (($resp['value'] ?? []) as $a) {
            if (!empty($a['isInline'])) {
                continue; // inline images already render in the body
            }
            $out[] = [
                'id'   => (string) ($a['id'] ?? ''),
                'name' => (string) ($a['name'] ?? 'attachment'),
                'size' => (int) ($a['size'] ?? 0),
                'type' => (string) ($a['contentType'] ?? ''),
            ];
        }
        echo json_encode(['attachments' => $out]);
        exit;
    }

    http_response_code(400);
    echo json_encode(['error' => 'Unknown action.']);
} catch (\Throwable $e) {
    http_response_code(502);
    echo json_encode(['error' => \Lms\Security::publicError($e, 'The mail service could not complete that.')]);
}
