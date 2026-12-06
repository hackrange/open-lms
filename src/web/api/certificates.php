<?php
/**
 * RESTful API: certificate lookup and validation.
 *
 *   GET  /api/v1/certificates?certificate=...|email=...|first_name=...&last_name=...
 *   GET  /api/v1/certificates/{certificate_number}
 *   POST /api/v1/certificates   (JSON or form body with the same fields)
 *
 * Auth: API key from Admin > RESTful API, as "Authorization: Bearer <key>"
 * or "X-API-Key: <key>". Prefer POST: it keeps emails and names out of URLs.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

// Called by machines: no session file per request.
define('LMS_NO_SESSION', true);

require_once __DIR__ . '/../includes/init.php';

use Lms\ApiTokenService;
use Lms\AuditLog;
use Lms\CertificateLookupService;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$fail = static function (int $status, string $code, string $message): never {
    http_response_code($status);
    echo json_encode(['ok' => false, 'error' => ['code' => $code, 'message' => $message]]);
    exit;
};

$method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
if (!in_array($method, ['GET', 'HEAD', 'POST'], true)) {
    header('Allow: GET, HEAD, POST');
    $fail(405, 'method_not_allowed', 'Use GET or POST.');
}

$token = ApiTokenService::authenticate();
if (isset($token['error'])) {
    if ($token['status'] === 401) {
        header('WWW-Authenticate: Bearer');
        $fail(401, 'unauthorized', 'A valid API key is required.');
    }
    header('Retry-After: 60');
    $fail(429, (string) $token['error'], 'Too many requests. Try again later.');
}

// Criteria from the query string, a JSON body, or a form body.
$input = $_GET;
if ($method === 'POST') {
    $raw  = (string) file_get_contents('php://input', false, null, 0, 64 * 1024);
    $json = json_decode($raw, true);
    $input = is_array($json) ? $json : $_POST;
}
// /api/v1/certificates/{number}
$pathInfo = trim((string) ($_SERVER['PATH_INFO'] ?? ''), '/');
if ($pathInfo !== '') {
    $input['certificate'] = rawurldecode($pathInfo);
}

[$criteria, $problem] = CertificateLookupService::criteria($input);
if ($problem !== null) {
    $fail(400, 'invalid_request', $problem);
}

$results = CertificateLookupService::search($criteria);
$valid   = array_values(array_filter($results, static fn ($r) => $r['valid']));

// Log who asked and the certificate numbers returned, never the search values.
AuditLog::record(
    'api_certificate_lookup',
    null,
    'api_token',
    (int) $token['id'],
    'by=' . implode(',', array_keys($criteria)) . ' count=' . count($results)
        . ' serials=' . implode(',', array_column($results, 'certificate_number'))
);

echo json_encode([
    'ok'          => true,
    'valid'       => $valid !== [],
    'count'       => count($results),
    'valid_count' => count($valid),
    'results'     => $results,
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
