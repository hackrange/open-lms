<?php
/**
 * SCIM tab: request handling. Sets $error / $notice / $scimNewToken and loads the
 * data the view needs. Included by admin/integrations.php before any output.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);
if (!defined('APP_ROOT')) { exit; }

use Lms\Acl;
use Lms\Config;
use Lms\Security;
use Lms\ScimService;

Acl::requirePermission('scim.manage');

$scimNewToken = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Security::requireCsrf();
    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'create_token') {
        if (\Lms\UserTokenService::normalizeIps((string) ($_POST['allowed_ips'] ?? '')) === null) {
            $error = 'The address list must hold IP addresses or IPv4 ranges such as 203.0.113.0/24, separated by commas.';
        } else {
            $scimNewToken = ScimService::createToken($actorId, trim((string) ($_POST['label'] ?? 'SCIM token')),
                (string) ($_POST['allowed_ips'] ?? ''), (int) ($_POST['days'] ?? 0));
            $notice = 'Token created. Copy it now; it is shown only once.';
        }
    }
    if ($action === 'revoke_token') {
        ScimService::revokeToken($actorId, (int) ($_POST['token_id'] ?? 0));
        $notice = 'Token revoked.';
    }
}

$scimTokens  = ScimService::listTokens();
$scimBaseUrl = rtrim((string) Config::get('app.url', ''), '/') . '/scim/v2';
