<?php
/**
 * OIDC tab: request handling. Sets $error / $notice and loads $oidcConfig for
 * the view. Included by admin/integrations.php before any output.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);
if (!defined('APP_ROOT')) { exit; }

use Lms\Acl;
use Lms\Security;
use Lms\Database;
use Lms\AuditLog;
use Lms\Encryption;
use Lms\OidcService;

Acl::requirePermission('saml.manage');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && (string) ($_POST['action'] ?? '') === 'save_oidc') {
    Security::requireCsrf();

    // Blank secret means keep the stored one; a new value is encrypted at rest.
    $postedSecret = (string) ($_POST['client_secret'] ?? '');
    $secretSql = '';
    $params    = [];
    if (trim($postedSecret) !== '') {
        $secretSql = ', client_secret_enc = ?';
    }

    // Must be the directory's id: "common", "organizations" or a domain name
    // leave nothing to compare a token against.
    $oidcTenant = trim((string) ($_POST['tenant_id'] ?? ''));
    $oidcTenantOk = $oidcTenant === '' || (bool) preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i', $oidcTenant);
    // Making single sign-on create administrators is an administrator's call.
    $oidcRole = in_array($_POST['default_role'] ?? 'student', ['student', 'instructor', 'admin'], true)
        ? (string) $_POST['default_role'] : 'student';
    if ($oidcRole === 'admin' && !Acl::isAdmin((int) (Acl::requireAuth()['id']))) {
        $oidcRole = 'student';
    }

    $attrMapping = json_encode([
        'email'    => trim((string) ($_POST['attr_email'] ?? 'email')),
        'username' => trim((string) ($_POST['attr_username'] ?? 'preferred_username')),
    ]);

    $params = [
        !empty($_POST['is_enabled']) ? 1 : 0,
        $oidcTenantOk ? $oidcTenant : (string) (OidcService::config()['tenant_id'] ?? ''),
        trim((string) ($_POST['client_id'] ?? '')),
        trim((string) ($_POST['button_label'] ?? 'Sign in with Microsoft')) ?: 'Sign in with Microsoft',
        $oidcRole,
        !empty($_POST['auto_activate']) ? 1 : 0,
        !empty($_POST['force_logout']) ? 1 : 0,
        trim((string) ($_POST['scopes'] ?? 'openid profile email User.Read')) ?: 'openid profile email User.Read',
        $attrMapping,
    ];
    if ($secretSql !== '') {
        $params[] = Encryption::encrypt(trim($postedSecret));
    }

    Database::run(
        'UPDATE oidc_config SET is_enabled = ?, tenant_id = ?, client_id = ?, button_label = ?,
                default_role = ?, auto_activate = ?, force_logout = ?, scopes = ?, attribute_mapping = ?' . $secretSql . '
         WHERE id = 1',
        $params
    );
    if (!$oidcTenantOk) {
        $error = 'The tenant must be the directory (tenant) ID, a GUID. The previous value was kept.';
    }
    \Lms\Settings::set('oidc_mail_enabled', !empty($_POST['mail_enabled']) ? '1' : '0');

    // Extra domains single sign-on may complete from. Stored as bare hosts,
    // one per line, matching allowedHosts().
    $altHosts = [];
    foreach (preg_split('/[,\s]+/', (string) ($_POST['alt_domains'] ?? '')) ?: [] as $d) {
        $d = strtolower(trim($d, " \t.\r\n/"));
        if (str_contains($d, '://')) {
            $d = (string) parse_url($d, PHP_URL_HOST);
        }
        if ($d !== '' && !in_array($d, $altHosts, true)) {
            $altHosts[] = $d;
        }
    }
    \Lms\Settings::set('oidc_alt_domains', implode("\n", $altHosts));

    AuditLog::record('oidc_config_update', $actorId, 'oidc', 1);
    $notice = 'Microsoft (OIDC) configuration saved.';
}

$oidcMailEnabled = \Lms\Settings::get('oidc_mail_enabled', '0') === '1';
$oidcAltDomains  = (string) \Lms\Settings::get('oidc_alt_domains', '');

$oidcConfig = OidcService::config();
$oidcAttrs  = json_decode((string) ($oidcConfig['attribute_mapping'] ?? '{}'), true) ?: [];
