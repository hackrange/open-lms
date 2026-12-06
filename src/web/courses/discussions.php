<?php
/**
 * Discussions hub: the courses with a Teams channel that the user can access.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Acl;
use Lms\Database;
use Lms\CourseService;
use Lms\TeamsService;

$user = Acl::requireAuth();
$uid  = (int) $user['id'];

if (!TeamsService::isEnabled()) {
    http_response_code(404);
    exit('Discussions are not enabled.');
}

$rows = Database::run(
    'SELECT c.* FROM courses c JOIN course_teams ct ON ct.course_id = c.id ORDER BY c.title'
)->fetchAll();
$mine = array_values(array_filter($rows, static fn (array $c): bool => CourseService::canViewContent($uid, $c)));

$pageTitle   = 'Discussion';
$currentPage = 'discussions';
require __DIR__ . '/../includes/layout/header.php';
?>

<p class="muted">Course discussions you can take part in. Each opens the Teams channel for that course, right here in the LMS.</p>

<?php if ($mine === []): ?>
    <div class="alert alert-info">No course discussions are available to you yet.</div>
<?php else: ?>
    <div class="card-grid">
        <?php foreach ($mine as $c): ?>
            <div class="card" style="display:flex; justify-content:space-between; align-items:center; gap:12px;">
                <div>
                    <strong><?= e((string) $c['title']) ?></strong>
                    <?php if (($c['summary'] ?? '') !== ''): ?>
                        <p class="muted" style="margin:4px 0 0; font-size:0.9rem;"><?= e((string) $c['summary']) ?></p>
                    <?php endif; ?>
                </div>
                <?php $tok = TeamsService::tokenFor((int) $c['id']); ?>
                <a class="btn discussion-open" href="/courses/discussion.php?c=<?= e($tok) ?>"
                   data-token="<?= e($tok) ?>">
                    <i class="bi bi-chat-dots"></i> Open
                </a>
            </div>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<script nonce="<?= e(cspNonce()) ?>">
(function () {
    // Open a course discussion in its own window instead of leaving the hub.
    Array.prototype.forEach.call(document.querySelectorAll('a.discussion-open'), function (a) {
        a.addEventListener('click', function (ev) {
            var tok = a.getAttribute('data-token');
            var w = window.open('/courses/discussion.php?c=' + tok, 'discwin_' + tok,
                'width=460,height=720,menubar=no,toolbar=no,location=no,resizable=yes,scrollbars=yes');
            if (w) { ev.preventDefault(); w.focus(); } // if blocked, fall back to the link
        });
    });
})();
</script>

<?php require __DIR__ . '/../includes/layout/footer.php'; ?>
