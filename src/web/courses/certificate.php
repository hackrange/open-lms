<?php
/**
 * Streams the current user's own course completion certificate as a PDF.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Acl;
use Lms\CourseService;
use Lms\CertificateService;

$user = Acl::requireAuth();
$uid  = (int) $user['id'];

// Addressed by opaque public id, not the sequential course id.
$course = CourseService::getByPublicId((string) ($_GET['c'] ?? ''));
if ($course === null) {
    http_response_code(404);
    exit('Course not found.');
}

// Only the owner's own completion, and only while the course's current
// settings still allow a certificate.
if (!CertificateService::available($uid, $course)) {
    http_response_code(403);
    exit('No certificate is available for this course.');
}
$completion = CertificateService::getCompletion($uid, (int) $course['id']);

$pdf = CertificateService::renderPdf($user, $course, $completion);

$filename = 'certificate-' . preg_replace('/[^a-z0-9]+/i', '-', strtolower((string) $course['title'])) . '.pdf';

header('Content-Type: application/pdf');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Content-Length: ' . strlen($pdf));
header('Cache-Control: private, no-store');
echo $pdf;
