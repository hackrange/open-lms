<?php
/**
 * RESTful API: the public facts about one certificate-issuing course.
 *
 *   GET /api/v1/courses/{course_id}
 *
 * course_id is the opaque id the certificate API returns as course.id. Only
 * courses that issue certificates are answered; nothing personal is returned.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

// Called by machines: no session file per request.
define('LMS_NO_SESSION', true);

require_once __DIR__ . '/../includes/init.php';

use Lms\ApiTokenService;
use Lms\CourseService;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$fail = static function (int $status, string $code, string $message): never {
    http_response_code($status);
    echo json_encode(['ok' => false, 'error' => ['code' => $code, 'message' => $message]]);
    exit;
};

$method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
if (!in_array($method, ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD');
    $fail(405, 'method_not_allowed', 'Use GET.');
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

$id     = trim((string) ($_SERVER['PATH_INFO'] ?? ''), '/');
$course = $id !== '' ? CourseService::getByPublicId($id) : null;
// Drafts are not public facts yet: answer as if the course did not exist.
if ($course === null || (int) ($course['issues_certificate'] ?? 0) !== 1 || ($course['status'] ?? '') !== 'published') {
    $fail(404, 'not_found', 'No certificate-issuing course has that id.');
}

$hours   = $course['certificate_hours'] ?? null;
$summary = trim((string) ($course['summary'] ?? ''));
if ($summary === '') {
    $summary = trim(html_entity_decode(strip_tags((string) ($course['description'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
}
$summary = preg_replace('/\s+/u', ' ', $summary) ?? '';
if (mb_strlen($summary) > 600) {
    $summary = rtrim(mb_substr($summary, 0, 597)) . '...';
}

echo json_encode([
    'ok'     => true,
    'course' => [
        'id'           => (string) $course['public_id'],
        'title'        => (string) $course['title'],
        'summary'      => $summary !== '' ? $summary : null,
        'credit_hours' => $hours !== null ? (float) $hours : null,
    ],
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
