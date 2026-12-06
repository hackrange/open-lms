<?php
/**
 * Your Live Environment: lists the Guacamole connections the signed-in user
 * can reach with their own lab account, each launchable in the browser.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/init.php';

use Lms\Acl;
use Lms\GuacamoleService;

$user = Acl::requireAuth();
$uid  = (int) $user['id'];

$hasAccount  = GuacamoleService::hasAccount($uid);
$connections = $hasAccount ? labConnectionsRefresh($uid) : [];

$pageTitle   = 'Your Live Environment';
$currentPage = 'environment';
require __DIR__ . '/includes/layout/header.php';
?>

<div class="card">
    <h3><i class="bi bi-pc-display-horizontal"></i> Your Live Environment</h3>

    <?php if (!$hasAccount): ?>
        <p class="muted">
            You do not have a personal lab environment yet.  When an administrator gives your account lab
            access, your machines will appear here.
        </p>
    <?php elseif ($connections === []): ?>
        <p class="muted">
            No connections are available right now.  If you expect to see machines here, your lab server may
            be unreachable for the moment &mdash; refresh in a little while, or contact your administrator.
        </p>
    <?php else: ?>
        <p class="muted">
            These are the machines your account can reach.  Open one to work in it right in your browser; it
            opens in a new tab.
        </p>
        <?php if (\Lms\Device::isPhone()): ?>
            <?php require APP_ROOT . '/includes/partials/lab-phone-notice.php'; ?>
        <?php endif; ?>
        <div class="card-grid">
            <?php foreach ($connections as $cn): ?>
                <div style="border:1px solid var(--border); border-radius:8px; padding:14px; display:flex;
                            align-items:center; justify-content:space-between; gap:10px;">
                    <span style="min-width:0; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;">
                        <i class="bi bi-pc-display"></i> <strong><?= e($cn) ?></strong>
                    </span>
                    <?php if (!\Lms\Device::isPhone()): ?>
                        <a class="btn" href="/lessons/env-launch.php?connection=<?= e(rawurlencode($cn)) ?>"
                           target="_blank" rel="noopener" style="white-space:nowrap;">
                            <i class="bi bi-play-circle"></i> Connect
                        </a>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>

<?php require __DIR__ . '/includes/layout/footer.php'; ?>
