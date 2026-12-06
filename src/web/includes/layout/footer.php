<?php
/**
 * Shared page footer and app shell close.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

if (!defined('APP_ROOT')) {
    exit;
}
$theme = theme();
?>
        </main>
    </div>

    <footer class="footer">
        <?php if (!empty($theme['footer_logo_url'])): ?>
            <img src="/branding.php?asset=footer_logo" alt="<?= e(appName()) ?>">
        <?php endif; ?>
        <span><?= e(appName()) ?> &middot; &copy; <?= e(date('Y')) ?></span>
    </footer>
</div>
<script nonce="<?= e(cspNonce()) ?>" src="<?= e(asset('/assets/js/pwa.js')) ?>"></script>
<script nonce="<?= e(cspNonce()) ?>" src="<?= e(asset('/assets/js/confirm-modal.js')) ?>"></script>
<?php if (\Lms\Auth::currentUser()): ?>
    <script nonce="<?= e(cspNonce()) ?>" src="<?= e(asset('/assets/js/mobile-nav.js')) ?>"></script>
    <script nonce="<?= e(cspNonce()) ?>" src="<?= e(asset('/assets/js/activity.js')) ?>"></script>
    <script nonce="<?= e(cspNonce()) ?>" src="<?= e(asset('/assets/js/nav-unread.js')) ?>"></script>
    <?php // Notifications on by default for this device, where the browser allows it. ?>
    <?php if (\Lms\PushService::availableFor(\Lms\Auth::currentUser())): ?>
        <div id="push-auto" hidden data-csrf="<?= e(csrfToken()) ?>" data-vapid="<?= e(\Lms\WebPush::publicKey()) ?>"></div>
        <script nonce="<?= e(cspNonce()) ?>" src="<?= e(asset('/assets/js/push-auto.js')) ?>"></script>
    <?php endif; ?>
<?php endif; ?>
</body>
</html>
