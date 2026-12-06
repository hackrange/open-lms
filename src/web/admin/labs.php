<?php
/**
 * Live Labs: manage the pool of disposable-lab nodes (Local and Remote brokers).
 * Admin only.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Acl;

$actor   = Acl::requireAuth();
$actorId = (int) $actor['id'];
if (!Acl::isAdmin($actorId)) {
    http_response_code(403);
    exit('You do not have permission to manage live labs.');
}

// The partial handles its own POST and produces $error / $notice.
$error  = '';
$notice = '';
$warning = '';
require __DIR__ . '/../includes/partials/admin/labs-handle.php';

$pageTitle   = 'Live Labs';
$currentPage = 'labs';
require __DIR__ . '/../includes/layout/header.php';
?>

<?php if ($error !== ''): ?><div class="alert alert-error"><?= e($error) ?></div><?php endif; ?>
<?php if ($notice !== ''): ?><div class="alert alert-success"><?= e($notice) ?></div><?php endif; ?>
<?php if ($warning !== ''): ?><div class="alert alert-warning"><?= e($warning) ?></div><?php endif; ?>

<?php require __DIR__ . '/../includes/partials/admin/labs-view.php'; ?>

<?php require __DIR__ . '/../includes/layout/footer.php'; ?>
