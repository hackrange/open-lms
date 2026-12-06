<?php
/**
 * Guacamole lab lesson renderer: launches an Apache Guacamole remote session.
 * Expects $lesson, $content, $course, $canManage.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);
if (!defined('APP_ROOT')) { return; }

use Lms\GuacamoleService;
use Lms\HtmlSanitizer;

$uid       = (int) currentUser()['id'];
$mode      = GuacamoleService::authMode($content);
$launchable = GuacamoleService::launchable($content, $uid);
$notes     = (string) ($content['instructions'] ?? '');
$notesHtml = ($content['instructions_format'] ?? '') === 'html'
    ? HtmlSanitizer::clean($notes)          // rich text (newer lessons)
    : nl2br(e($notes));                       // plain text (older lessons)
$lessonId  = (int) $lesson['id'];

// Rendered at the top and again at the bottom; one script wires every copy
// through the shared class.
$launchButton = static function () use ($lessonId): void {
    if (\Lms\Device::isPhone()) {
        require APP_ROOT . '/includes/partials/lab-phone-notice.php';
        return;
    }
    ?>
    <a class="btn guacLaunch" href="/lessons/guac-launch.php?id=<?= e((string) $lessonId) ?>" target="_blank" rel="noopener noreferrer">
        <i class="bi bi-play-circle"></i> Launch lab
    </a>
<?php };
?>

<h2 style="margin-top:0;"><i class="bi bi-pc-display"></i> <?= e((string) $lesson['title']) ?></h2>

<?php if ($mode === 'profile' && !GuacamoleService::hasAccount($uid)): ?>
    <?php if ($notes !== ''): ?><div class="lesson-text" style="margin:12px 0;"><?= $notesHtml ?></div><?php endif; ?>
    <div class="alert alert-info">
        <?= $canManage
            ? 'Learners open this lab with their own Guacamole account, set per user under Users. Your account is not configured, so there is nothing to preview.'
            : 'Your lab access has not been set up yet. Please contact your administrator.' ?>
    </div>
<?php elseif ($launchable): ?>
    <p class="muted">
        <i class="bi bi-shield-lock"></i>
        <?php
        echo match ($mode) {
            'profile' => 'You are signed in with your own lab account.',
            'login', 'token' => 'You are signed in to the lab automatically.',
            default   => 'Opens the lab environment in a new tab.',
        };
        ?>
    </p>

    <?php // Top launch button. ?>
    <div style="margin-bottom:4px;"><?php $launchButton(); ?></div>

    <?php if ($notes !== ''): ?>
        <div class="lesson-text" style="margin:16px 0;"><?= $notesHtml ?></div>
    <?php endif; ?>

    <?php // Hidden until JS confirms the page scrolls. ?>
    <div id="guacLaunchBottom" style="display:none; margin-top:8px; padding-top:12px; border-top:1px solid var(--border);">
        <?php $launchButton(); ?>
    </div>

    <script nonce="<?= e(cspNonce()) ?>">
        (function () {
            var links = document.querySelectorAll('.guacLaunch');
            if (!links.length) { return; }
            Array.prototype.forEach.call(links, function (link) {
                link.addEventListener('click', function (ev) {
                    // iOS Safari blocks the boot page's redirect inside a window.open popup, so
                    // touch devices use the plain target="_blank" link.
                    var coarse = (window.matchMedia && window.matchMedia('(pointer: coarse)').matches) ||
                                 ('ontouchstart' in window) || (navigator.maxTouchPoints > 0);
                    if (coarse) { return; }
                    var w = Math.min(screen.availWidth || 1440, 1680);
                    var h = Math.min(screen.availHeight || 900, 1050);
                    var left = Math.max(0, ((screen.availWidth || w) - w) / 2);
                    var top  = Math.max(0, ((screen.availHeight || h) - h) / 2);
                    var feat = 'width=' + w + ',height=' + h + ',left=' + left + ',top=' + top +
                               ',menubar=no,toolbar=no,location=no,status=no,resizable=yes,scrollbars=yes';
                    // A named window means re-clicking focuses the same lab, not a new one.
                    var win = window.open(link.href, 'guaclab_<?= e((string) $lessonId) ?>', feat);
                    if (win) { ev.preventDefault(); win.focus(); }
                    // If the popup was blocked, fall through to the plain new-tab link.
                });
            });

            // Bottom launch button only when the instructions run past one screen.
            var bottom = document.getElementById('guacLaunchBottom');
            if (!bottom) { return; }
            var check = function () {
                var scrolls = (document.documentElement.scrollHeight - window.innerHeight) > 120;
                bottom.style.display = scrolls ? 'block' : 'none';
            };
            check();
            window.addEventListener('resize', check);
        })();
    </script>
    <?php if ($canManage): ?>
        <p class="muted" style="margin-top:12px; font-size:0.85rem;">
            <i class="bi bi-gear"></i> Sign-on: <?= e($mode) ?>
            <?php if (($content['connection'] ?? '') !== ''): ?>&middot; connection <?= e((string) $content['connection']) ?><?php endif; ?>
        </p>
    <?php endif; ?>
<?php else: ?>
    <?php if ($notes !== ''): ?><div class="lesson-text" style="margin:12px 0;"><?= $notesHtml ?></div><?php endif; ?>
    <div class="alert alert-info">
        <?= $canManage
            ? 'Add your Guacamole server address (or choose the User profile sign-on method) in the lesson editor to enable this lab.'
            : 'This lab is not available yet.' ?>
    </div>
<?php endif; ?>
