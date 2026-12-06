<?php
/**
 * General Settings: instance-wide preferences such as the display timezone.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Acl;
use Lms\Security;
use Lms\Settings;

$user = Acl::requireRole('admin');

$error   = '';
$success = '';

$zones = timezone_identifiers_list();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Security::requireCsrf();
    if ((string) ($_POST['action'] ?? '') === 'save_general') {
        $tz = (string) ($_POST['timezone'] ?? 'UTC');
        if (!in_array($tz, $zones, true)) {
            $error = 'Please choose a valid timezone.';
        } else {
            Settings::set('general.timezone', $tz);
            date_default_timezone_set($tz);
            $success = 'Settings saved.';
        }
    }
    if ((string) ($_POST['action'] ?? '') === 'save_certificates') {
        $certUrl    = trim((string) ($_POST['certificate_public_url'] ?? ''));
        $certIssuer = mb_substr(trim((string) ($_POST['certificate_issuer'] ?? '')), 0, 120);
        if ($certUrl !== '' && (strlen($certUrl) > 255 || preg_match('#^https://[^\s/]+\S*$#i', $certUrl) !== 1)) {
            $error = 'The public certificate page must be an https:// address.';
        } else {
            Settings::set('certificate.public_url', $certUrl);
            Settings::set('certificate.issuer', $certIssuer);
            \Lms\AuditLog::record('certificate_settings_update', (int) $user['id'], 'settings', 0);
            $success = 'Certificate settings saved.';
        }
    }
}

// The CSRF check above covers every POST; a section must not validate the
// token again (validating consumes it).
require __DIR__ . '/../includes/partials/admin/settings-leaderboard-handle.php';

$currentTz = (string) (Settings::get('general.timezone', date_default_timezone_get()) ?: 'UTC');

// Group the zone list by region (Africa, America, ...) for a tidy dropdown.
$grouped = [];
foreach ($zones as $z) {
    $region = str_contains($z, '/') ? substr($z, 0, strpos($z, '/')) : 'Other';
    $grouped[$region][] = $z;
}

$pageTitle   = 'General Settings';
$currentPage = 'settings';
require __DIR__ . '/../includes/layout/header.php';
?>

<h2><i class="bi bi-sliders"></i> General Settings</h2>
<p class="muted">Instance-wide preferences. More options will appear here over time.</p>

<?php if ($error !== ''): ?><div class="alert alert-error"><?= e($error) ?></div><?php endif; ?>
<?php if ($success !== ''): ?><div class="alert alert-success"><?= e($success) ?></div><?php endif; ?>

<div class="card" style="max-width:620px;">
    <h3 style="margin-top:0;"><i class="bi bi-clock"></i> Time Zone</h3>
    <p class="muted">Dates and times across the platform (gradebook, emails, reports) display in this zone. Stored times are unchanged; only how they are shown.</p>
    <form method="post" action="/admin/settings.php">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="save_general">
        <div class="form-group">
            <label for="timezone">Timezone</label>
            <select class="form-control" id="timezone" name="timezone" required>
                <?php foreach ($grouped as $region => $list): ?>
                    <optgroup label="<?= e($region) ?>">
                        <?php foreach ($list as $z): ?>
                            <option value="<?= e($z) ?>"<?= $z === $currentTz ? ' selected' : '' ?>><?= e($z) ?></option>
                        <?php endforeach; ?>
                    </optgroup>
                <?php endforeach; ?>
            </select>
        </div>
        <p class="muted" style="font-size:0.85rem;">
            Current time in this zone: <strong><?= e(fmtDateTime(gmdate('Y-m-d H:i:s'))) ?></strong>
        </p>
        <button class="btn" type="submit"><i class="bi bi-check-lg"></i> Save</button>
    </form>
</div>

<div class="card">
    <h3 style="margin-top:0;"><i class="bi bi-award"></i> Certificates</h3>
    <p class="muted">A certificate can carry a QR code and share buttons (Open Badge, LinkedIn) that lead to a public page where anyone can confirm it is genuine. That page lives on your own public website and reads this site through the certificate API (see Admin, RESTful API). Leave the address blank if you have no such page: certificates are still issued, without the QR code and share buttons.</p>
    <form method="post" action="/admin/settings.php">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="save_certificates">
        <div class="form-group">
            <label for="certificate_issuer">Issued by</label>
            <input class="form-control" type="text" id="certificate_issuer" name="certificate_issuer" maxlength="120"
                   value="<?= e((string) Settings::get('certificate.issuer', '')) ?>" placeholder="Your organization's name (defaults to the site name)">
        </div>
        <div class="form-group">
            <label for="certificate_public_url">Public certificate page</label>
            <input class="form-control" type="url" id="certificate_public_url" name="certificate_public_url" maxlength="255"
                   value="<?= e((string) Settings::get('certificate.public_url', '')) ?>" placeholder="https://www.example.com/certificate">
            <p class="muted" style="font-size:0.85rem;">The certificate number is added to this address as <code>?cid=...</code>.</p>
        </div>
        <button class="btn" type="submit"><i class="bi bi-check-lg"></i> Save</button>
    </form>
</div>

<?php require __DIR__ . '/../includes/partials/admin/settings-leaderboard.php'; ?>

<?php require __DIR__ . '/../includes/layout/footer.php'; ?>
