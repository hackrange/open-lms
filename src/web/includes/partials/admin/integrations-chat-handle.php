<?php
/**
 * Chat tab: request handling. POSTs answer with a redirect, except a new bridge
 * token, which is shown on this one response and never stored in clear.
 * Included by admin/integrations.php before any output.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);
if (!defined('APP_ROOT')) { exit; }

use Lms\Acl;
use Lms\AuditLog;
use Lms\ChatService;
use Lms\Security;
use Lms\Settings;

Acl::requirePermission('scim.manage');

$back = '/admin/integrations.php?tab=chat';
$chatNewToken = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Security::requireCsrf();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'new_token') {
        $chatNewToken = ChatService::newBridgeToken($actorId);
    } else {
        if ($action === 'save_settings') {
            $url = rtrim(trim((string) ($_POST['chat_url'] ?? '')), '/');
            if (!preg_match('#^https://[a-z0-9.\-]+(:\d+)?$#i', $url)) {
                flash('error', 'The chat address must be an https:// address with no path.');
            } else {
                Settings::set('chat_url', $url);
                Settings::set('chat_course_channels', ($_POST['course_channels'] ?? '0') === '1' ? '1' : '0');
                AuditLog::record('chat_settings_update', $actorId, 'setting', null, $url);
                flash('notice', 'Chat settings saved.');
            }
        }

        if ($action === 'set_enabled') {
            $on = ($_POST['is_enabled'] ?? '0') === '1';
            if ($on && (string) Settings::get('chat_bridge_token_hash', '') === '') {
                flash('error', 'Generate a bridge token and give it to the chat server first.');
            } else {
                Settings::set('chat_sync_enabled', $on ? '1' : '0');
                AuditLog::record($on ? 'chat_sync_enable' : 'chat_sync_disable', $actorId, 'setting');
                flash('notice', $on ? 'Chat sync is on. The next pass runs within a minute.' : 'Chat sync is off. Chat keeps its accounts and channels as they are.');
            }
        }
        redirect($back);
    }
}

$chatFlash    = takeFlash();
$error        = $chatFlash['error'];
$notice       = $chatFlash['notice'];
$chatEnabled  = ChatService::isEnabled();
$chatUrl      = ChatService::url();
$chatCourses  = ChatService::courseChannelsEnabled();
$chatHasToken = (string) Settings::get('chat_bridge_token_hash', '') !== '';
$chatAge      = ChatService::bridgeAge();
$chatHealthy  = ChatService::bridgeHealthy();
$chatChannels = ChatService::listChannels();
$chatSummary  = ChatService::accountSummary();
$chatErrors   = ChatService::accountErrors();
