<?php
/**
 * Student Mailboxes tab: request handling. Every POST answers with a redirect
 * (see flash() in init.php) and loads the data the view needs. Included by
 * admin/integrations.php before any output.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);
if (!defined('APP_ROOT')) { exit; }

use Lms\Acl;
use Lms\AuditLog;
use Lms\MailboxBrokerClient;
use Lms\MailboxService;
use Lms\Security;
use Lms\Settings;

Acl::requirePermission('scim.manage');

$back = '/admin/integrations.php?tab=mailbox';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Security::requireCsrf();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'save_settings') {
        $url     = trim((string) ($_POST['broker_url'] ?? ''));
        $webmail = trim((string) ($_POST['webmail_url'] ?? ''));
        $domain  = strtolower(trim((string) ($_POST['mail_domain'] ?? '')));
        $token   = trim((string) ($_POST['broker_token'] ?? ''));
        if (!preg_match('#^https://[a-z0-9.\-]+(:\d+)?(/[A-Za-z0-9._~/\-]*)?$#i', $url)) {
            flash('error', 'The broker URL must be an https:// address.');
        } elseif ($webmail !== '' && !preg_match('#^https://\S+$#i', $webmail)) {
            flash('error', 'The webmail URL must be an https:// address.');
        } elseif (!preg_match('/^[a-z0-9\-]+(\.[a-z0-9\-]+)+$/', $domain)) {
            flash('error', 'Enter a valid mail domain.');
        } else {
            Settings::set('mailbox_broker_url', $url);
            Settings::set('mailbox_webmail_url', $webmail);
            Settings::set('mailbox_domain', $domain);
            // Blank keeps the stored token; it is never echoed back to the page.
            if ($token !== '') {
                Settings::set('mailbox_broker_token', $token, true);
            }
            AuditLog::record('mailbox_settings_update', $actorId, 'setting', null, $domain);
            flash('notice', 'Mailbox settings saved.');
        }
    }

    if ($action === 'set_enabled') {
        $on = ($_POST['is_enabled'] ?? '0') === '1';
        if ($on && !MailboxBrokerClient::isConfigured()) {
            flash('error', 'Enter the broker URL and token first.');
        } else {
            Settings::set('mailbox_sync_enabled', $on ? '1' : '0');
            AuditLog::record($on ? 'mailbox_sync_enable' : 'mailbox_sync_disable', $actorId, 'setting');
            flash('notice', $on ? 'Mailbox sync is on. The next pass runs within fifteen seconds.' : 'Mailbox sync is off.');
        }
    }

    if ($action === 'link_held') {
        $r = MailboxService::linkHeld($actorId, (int) ($_POST['user_id'] ?? 0), (string) ($_POST['address'] ?? ''));
        flash($r['status'] === 'ok' ? 'notice' : 'error', $r['message']);
    }

    if ($action === 'create_held') {
        $r = MailboxService::createForHeld($actorId, (int) ($_POST['user_id'] ?? 0));
        flash($r['status'] === 'ok' ? 'notice' : 'error', $r['message']);
    }

    if ($action === 'rename') {
        $r = MailboxService::rename($actorId, (string) ($_POST['address'] ?? ''), (string) ($_POST['new_address'] ?? ''));
        flash($r['status'] === 'ok' ? 'notice' : 'error', $r['message']);
    }

    redirect($back);
}

$mbFlash      = takeFlash();
$error        = $mbFlash['error'];
$notice       = $mbFlash['notice'];
$mbEnabled    = Settings::get('mailbox_sync_enabled', '0') === '1';
$mbUrl        = (string) Settings::get('mailbox_broker_url', '');
$mbWebmail    = (string) Settings::get('mailbox_webmail_url', '');
$mbDomain     = MailboxService::domain();
$mbHasToken   = (string) Settings::get('mailbox_broker_token', '') !== '';
$mbSummary    = MailboxService::summary();
$mbHeld       = MailboxService::held();
$mbErrors     = MailboxService::errors();
$mbHealth     = MailboxBrokerClient::isConfigured() ? MailboxBrokerClient::health() : null;

// The dry run: what the next pass would decide for users with no address yet.
$mbPreview = null;
if (($_GET['preview'] ?? '') === '1' && $mbHealth !== null) {
    $mbPreview = MailboxService::plan(false);
}
