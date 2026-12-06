<?php
/**
 * Standalone course discussion page, also the pop-out chat window.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Acl;
use Lms\CourseService;
use Lms\TeamsService;

$user = Acl::requireAuth();
$uid  = (int) $user['id'];

if (!TeamsService::isEnabled()) {
    http_response_code(404);
    exit('Discussions are not enabled.');
}
// Addressed by an opaque token, not the sequential course id.
$channel = TeamsService::channelByToken((string) ($_GET['c'] ?? ''));
$course  = $channel !== null ? CourseService::getById((int) $channel['course_id']) : null;
if ($course === null || !CourseService::canViewContent($uid, $course)) {
    http_response_code(403);
    exit('You do not have access to this discussion.');
}

$canManage   = CourseService::canManage($uid, $course);
$asManager   = $canManage;
$teamsPopout = true;
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Discussion &middot; <?= e((string) $course['title']) ?></title>
<link rel="stylesheet" href="/assets/css/bootstrap-icons.min.css">
<link rel="stylesheet" href="/assets/css/app.css">
</head>
<body style="background:var(--body-bg);">
<div style="max-width:640px; margin:0 auto; padding:12px;">
    <p class="muted" style="margin:0 0 4px;"><i class="bi bi-mortarboard-fill"></i> <?= e((string) $course['title']) ?></p>
    <?php require __DIR__ . '/../includes/partials/teams-discussion.php'; ?>
</div>
<script src="<?= e(asset('/assets/js/confirm-modal.js')) ?>"></script>
</body>
</html>
