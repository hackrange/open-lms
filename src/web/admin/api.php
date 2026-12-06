<?php
/**
 * RESTful API administration: keys, rate limit, documentation, downloadable
 * OpenAPI (Swagger) and Postman files, and an in-page test lookup.
 *
 * Author: Tim Rice
 *
 * Administrators only. The API itself is api/certificates.php.
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Acl;
use Lms\Security;
use Lms\Settings;
use Lms\AuditLog;
use Lms\ApiSpecService;
use Lms\ApiTokenService;
use Lms\CertificateLookupService;

$actor   = Acl::requireRole('admin');
$actorId = (int) $actor['id'];

// Downloads: read-only GETs. No key inside.
$download = (string) ($_GET['download'] ?? '');
if ($download === 'openapi' || $download === 'postman') {
    $doc  = $download === 'openapi' ? ApiSpecService::openApi() : ApiSpecService::postman();
    $name = $download === 'openapi' ? 'certificate-api.openapi.json' : 'certificate-api.postman_collection.json';
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Cache-Control: no-store');
    echo json_encode($doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

$error    = '';
$notice   = '';
$newToken = '';
$testJson = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Security::requireCsrf();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'create_token') {
        $label = trim((string) ($_POST['label'] ?? ''));
        if ($label === '') {
            $error = 'Give the key a label, such as the name of the service that will use it.';
        } elseif (\Lms\UserTokenService::normalizeIps((string) ($_POST['allowed_ips'] ?? '')) === null) {
            $error = 'The address list must hold IP addresses or IPv4 ranges such as 203.0.113.0/24, separated by commas.';
        } else {
            $newToken = ApiTokenService::createToken($actorId, $label,
                (string) ($_POST['allowed_ips'] ?? ''), (int) ($_POST['days'] ?? 0));
            $notice   = 'API key created. Copy it now; it is shown only once.';
        }
    }

    if ($action === 'revoke_token') {
        $notice = ApiTokenService::revokeToken($actorId, (int) ($_POST['token_id'] ?? 0))
            ? 'API key revoked. It stops working immediately.'
            : 'That key was already revoked.';
    }

    if ($action === 'revoke_user_token') {
        $notice = \Lms\UserTokenService::revokeAsAdmin($actorId, (int) ($_POST['token_id'] ?? 0))
            ? 'Token revoked. It stops working immediately.'
            : 'That token was already revoked.';
    }

    if ($action === 'save_mcp') {
        $on = !empty($_POST['mcp_enabled']);
        Settings::set('mcp_enabled', $on ? '1' : '0');
        AuditLog::record('mcp_settings_update', $actorId, 'api', null, $on ? 'on' : 'off');
        $notice = $on ? 'AI assistant access is on.' : 'AI assistant access is off. Existing tokens stop working until it is turned on again.';
    }

    if ($action === 'save_settings') {
        $rate = (int) ($_POST['rate_per_minute'] ?? 0);
        if ($rate < 1 || $rate > 6000) {
            $error = 'The rate limit must be between 1 and 6000 requests per minute.';
        } else {
            Settings::set('api_rate_per_minute', (string) $rate);
            AuditLog::record('api_settings_update', $actorId, 'api', null, 'rate=' . $rate);
            $notice = 'API settings saved.';
        }
    }

    if ($action === 'test_lookup') {
        [$criteria, $problem] = CertificateLookupService::criteria($_POST);
        if ($problem !== null) {
            $error = $problem;
        } else {
            $results = CertificateLookupService::search($criteria);
            AuditLog::record('api_certificate_test', $actorId, 'api', null,
                'by=' . implode(',', array_keys($criteria)) . ' count=' . count($results));
            $valid = array_values(array_filter($results, static fn ($r) => $r['valid']));
            $testJson = json_encode([
                'ok'          => true,
                'valid'       => $valid !== [],
                'count'       => count($results),
                'valid_count' => count($valid),
                'results'     => $results,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
    }
}

$apiTokens = ApiTokenService::listTokens();
$apiBase   = ApiSpecService::baseUrl();
$apiRate   = ApiTokenService::ratePerMinute();

$pageTitle   = 'RESTful API';
$currentPage = 'api';
require __DIR__ . '/../includes/layout/header.php';
?>

<?php if ($error !== ''): ?><div class="alert alert-error"><?= e($error) ?></div><?php endif; ?>
<?php if ($notice !== ''): ?><div class="alert alert-success"><?= e($notice) ?></div><?php endif; ?>

<?php require __DIR__ . '/../includes/partials/admin/api-view.php'; ?>

<?php require __DIR__ . '/../includes/layout/footer.php'; ?>
