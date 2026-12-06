<?php
/**
 * Preview of one of a course's editable emails, rendered as it would be sent,
 * with the viewer standing in for the learner.
 *
 * Served as its own document with an email-only Content-Security-Policy.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Acl;
use Lms\CourseService;
use Lms\EmailTemplateService;
use Lms\NotificationService;

$user = Acl::requireAuth();
$uid  = (int) $user['id'];

// Managers of this course only.
$course = CourseService::getByPublicId((string) ($_GET['c'] ?? ''));
if ($course === null || !CourseService::canManage($uid, $course)) {
    http_response_code(403);
    exit('You do not have permission to manage this course.');
}

$kind = (string) ($_GET['t'] ?? 'enroll');
if (!isset(EmailTemplateService::KINDS[$kind])) {
    http_response_code(404);
    exit('No such email.');
}

$template = EmailTemplateService::get((int) $course['id'], $kind);
$rendered = NotificationService::previewCourseEmail($template, $user, $course);

header("Content-Security-Policy: default-src 'none'; img-src data: https:; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'");
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('Content-Type: text/html; charset=utf-8');

echo '<!doctype html><html><head><meta charset="utf-8">'
   . '<meta name="viewport" content="width=device-width, initial-scale=1">'
   . '<title>' . e($rendered['subject']) . '</title>'
   . '<style>body{margin:0;padding:18px;background:#f6f6f6;'
   . 'font:14px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;}'
   . '.hdr{max-width:560px;margin:0 auto 14px;color:#555;}'
   . '</style></head><body>'
   . '<p class="hdr"><strong>Subject:</strong> ' . e($rendered['subject'])
   . ($template['is_enabled'] ? '' : '<br><em>This email is switched off for this course.</em>')
   . '</p>'
   . $rendered['html']
   . '</body></html>';
