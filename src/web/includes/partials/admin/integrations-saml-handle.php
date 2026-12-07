<?php
/**
 * SAML tab: request handling. Sets $error / $notice and loads the data the view
 * needs. Included by admin/integrations.php before any output.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);
if (!defined('APP_ROOT')) { exit; }

use Lms\Acl;
use Lms\Config;
use Lms\Security;
use Lms\Database;
use Lms\AuditLog;
use Lms\SamlService;

Acl::requirePermission('saml.manage');

// Local-login policy pinned by config.php is shown read-only.
$localLoginPinned = Config::get('auth.local_login_enabled', null) !== null;
$breakGlassPinned = is_string(Config::get('auth.break_glass_admin', null))
    && trim((string) Config::get('auth.break_glass_admin', '')) !== '';

/** Validate an optional https URL field. */
$validUrl = static function (string $url): bool {
    return $url === '' || (bool) (filter_var($url, FILTER_VALIDATE_URL) && preg_match('#^https?://#', $url));
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Security::requireCsrf();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'save_config') {
        $ssoUrl = trim((string) ($_POST['idp_sso_url'] ?? ''));
        $sloUrl = trim((string) ($_POST['idp_slo_url'] ?? ''));
        if (!$validUrl($ssoUrl) || !$validUrl($sloUrl)) {
            $error = 'Enter valid https URLs for the identity provider.';
        } else {
            $attrMapping = json_encode([
                'email'     => trim((string) ($_POST['attr_email'] ?? 'email')),
                'username'  => trim((string) ($_POST['attr_username'] ?? 'username')),
                'full_name' => trim((string) ($_POST['attr_full_name'] ?? 'displayName')),
            ]);
            $groupAttr = preg_replace('/[^a-zA-Z0-9_:.\-\/]/', '', (string) ($_POST['group_attribute'] ?? '')) ?? '';
            Database::run(
                'UPDATE saml_config SET is_enabled = ?, idp_entity_id = ?, idp_sso_url = ?, idp_slo_url = ?,
                        idp_certificate = ?, group_attribute = ?, attribute_mapping = ?, auto_activate = ?,
                        allow_idp_initiated = ?, default_role = ? WHERE id = 1',
                [
                    !empty($_POST['is_enabled']) ? 1 : 0,
                    trim((string) ($_POST['idp_entity_id'] ?? '')),
                    $ssoUrl,
                    $sloUrl,
                    trim((string) ($_POST['idp_certificate'] ?? '')),
                    $groupAttr,
                    $attrMapping,
                    !empty($_POST['auto_activate']) ? 1 : 0,
                    !empty($_POST['allow_idp_initiated']) ? 1 : 0,
                    // Making single sign-on create administrators is an administrator's call.
                    in_array($_POST['default_role'] ?? 'student',
                        Acl::isAdmin((int) Acl::requireAuth()['id']) ? ['student', 'instructor', 'admin'] : ['student', 'instructor'], true)
                        ? $_POST['default_role'] : 'student',
                ]
            );
            // Local-login policy (only when not pinned by config.php).
            if (!$localLoginPinned) {
                $enabled = !empty($_POST['local_login_enabled']) ? '1' : '0';
                Database::run(
                    "INSERT INTO app_config (config_key, config_value) VALUES ('local_login_enabled', ?)
                     ON DUPLICATE KEY UPDATE config_value = VALUES(config_value)",
                    [$enabled]
                );
            }
            if (!$breakGlassPinned) {
                $bg = trim((string) ($_POST['break_glass_admin_username'] ?? ''));
                if ($bg !== '') {
                    Database::run(
                        "INSERT INTO app_config (config_key, config_value) VALUES ('break_glass_admin_username', ?)
                         ON DUPLICATE KEY UPDATE config_value = VALUES(config_value)",
                        [$bg]
                    );
                }
            }
            AuditLog::record('saml_config_update', $actorId, 'saml', 1);
            $notice = 'SAML configuration saved.';
        }
    }

    if ($action === 'add_mapping') {
        $idpGroup = trim((string) ($_POST['idp_group'] ?? ''));
        $aclId    = (int) ($_POST['acl_group_id'] ?? 0);
        // Mapping a directory group onto Administrator is an administrator's call.
        $mapsAdmin = (string) Database::run('SELECT name FROM acl_groups WHERE id = ?', [$aclId])->fetchColumn() === 'admin';
        if ($mapsAdmin && !Acl::isAdmin((int) Acl::requireAuth()['id'])) {
            $error = 'Only an administrator can map a directory group to the Administrator role.';
        } elseif ($idpGroup !== '' && $aclId > 0) {
            Database::run(
                'INSERT IGNORE INTO saml_group_mappings (idp_group, acl_group_id, auto_assign) VALUES (?, ?, 1)',
                [$idpGroup, $aclId]
            );
            $notice = 'Group mapping added.';
        }
    }

    if ($action === 'delete_mapping') {
        Database::run('DELETE FROM saml_group_mappings WHERE id = ?', [(int) ($_POST['mapping_id'] ?? 0)]);
        $notice = 'Group mapping removed.';
    }
}

$samlConfig   = SamlService::config();
$samlAttrs    = json_decode((string) ($samlConfig['attribute_mapping'] ?? '{}'), true) ?: [];
$aclGroups    = Database::run('SELECT id, name, label FROM acl_groups ORDER BY name')->fetchAll();
$samlMappings = Database::run(
    'SELECT m.*, g.label FROM saml_group_mappings m JOIN acl_groups g ON g.id = m.acl_group_id ORDER BY m.idp_group'
)->fetchAll();

// Effective local-login policy for the view.
$localLoginEffective = \Lms\Auth::localLoginEnabled();
$breakGlassAdmin     = \Lms\Auth::breakGlassAdmin();
