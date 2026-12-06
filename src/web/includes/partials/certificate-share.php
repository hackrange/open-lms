<?php
/**
 * Share-a-certificate buttons: Open Badge PNG, LinkedIn, copy badge URL.
 * Expects $shareCourse (course row) and $shareCompletion (course_completions
 * row); renders nothing without a certificate number.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);
if (!defined('APP_ROOT')) { return; }

use Lms\CertificateService;

$shareSerial = (string) ($shareCompletion['serial'] ?? '');
?>
<?php if ($shareSerial !== '' && CertificateService::hasPublicLink()): ?>
    <a class="btn btn-secondary" href="<?= e(CertificateService::badgeImageUrl($shareSerial)) ?>"
       title="Download your Open Badge. It works with Open Badges backpacks such as Badgr and Canvas Credentials.">
        <i class="bi bi-patch-check"></i> Open Badge
    </a>
    <a class="btn btn-secondary" href="<?= e(CertificateService::linkedInUrl($shareCourse, $shareCompletion)) ?>"
       target="_blank" rel="noopener noreferrer" title="Add this certificate to your LinkedIn profile">
        <i class="bi bi-linkedin"></i> Add to LinkedIn
    </a>
    <?php $shareField = 'badge-url-' . strtolower($shareSerial); ?>
    <input type="text" id="<?= e($shareField) ?>" value="<?= e(CertificateService::badgeUrl($shareSerial)) ?>" readonly
           tabindex="-1" aria-hidden="true" style="position:absolute; left:-9999px; width:1px; height:1px; opacity:0;">
    <button class="btn btn-secondary" type="button" data-copy-target="<?= e($shareField) ?>"
            title="Copy your badge URL: <?= e(CertificateService::badgeUrl($shareSerial)) ?>. Paste it into Credly or another badge site to import your badge.">
        <i class="bi bi-clipboard"></i> Copy badge URL
    </button>
    <?php if (empty($GLOBALS['certificateShareScript'])): ?>
        <?php $GLOBALS['certificateShareScript'] = true; ?>
        <script nonce="<?= e(cspNonce()) ?>" src="<?= e(asset('/assets/js/copy-link.js')) ?>"></script>
    <?php endif; ?>
<?php endif; ?>
