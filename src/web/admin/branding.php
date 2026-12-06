<?php
/**
 * Branding and theme administration.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Acl;
use Lms\Security;
use Lms\Settings;
use Lms\Theme;
use Lms\Branding;

$user = Acl::requirePermission('branding.manage');

$error   = '';
$success = '';

$colorKeys = [
    'brand_color', 'brand_hover_color', 'header_color', 'footer_color',
    'body_bg_color', 'box_color', 'muted_color', 'success_color', 'text_color',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Security::requireCsrf();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'save_theme') {
        // A blank name would leave the header and every email without one.
        $appName = is_string($_POST['app_name'] ?? null) ? mb_substr(trim($_POST['app_name']), 0, 100) : '';
        if ($appName === '') {
            $error = 'Enter a site name. The other theme settings were saved.';
        } else {
            Settings::set('app_name', $appName);
        }

        foreach ($colorKeys as $key) {
            $current = Theme::current()[$key];
            $value   = Theme::safeColor((string) ($_POST[$key] ?? ''), $current);
            Settings::set($key, $value);
        }

        $navWidth = (string) max(180, min(400, (int) ($_POST['nav_width'] ?? 260)));
        Settings::set('nav_width', $navWidth);

        $radius = (string) ($_POST['border_radius'] ?? '10px');
        Settings::set('border_radius', preg_match('/^\d{1,3}px$/', $radius) ? $radius : '10px');

        if ($error === '') {
            $success = 'Theme saved.';
        }
    }

    if ($action === 'save_assets') {
        foreach (array_keys(Branding::assets()) as $key) {
            if (!empty($_FILES[$key]['name'])) {
                $result = Branding::handleUpload($key, $_FILES[$key]);
                if ($result['status'] === 'error') {
                    $error = $result['message'];
                }
            }
        }
        if ($error === '') {
            $success = 'Branding assets updated.';
        }
    }

    if ($action === 'reset_asset') {
        Branding::reset((string) ($_POST['asset'] ?? ''));
        $success = 'Asset reset to default.';
    }
}

$theme = Theme::current();

$pageTitle   = 'Branding';
$currentPage = 'branding';
require __DIR__ . '/../includes/layout/header.php';

$colorLabels = [
    'brand_color'       => 'Brand / buttons',
    'brand_hover_color' => 'Brand hover',
    'header_color'      => 'Header background',
    'footer_color'      => 'Footer background',
    'body_bg_color'     => 'Page background',
    'box_color'         => 'Cards / boxes',
    'muted_color'       => 'Muted text',
    'success_color'     => 'Success',
    'text_color'        => 'Body text',
];
?>

<?php if ($error !== ''): ?>
    <div class="alert alert-error"><?= e($error) ?></div>
<?php endif; ?>
<?php if ($success !== ''): ?>
    <div class="alert alert-success"><?= e($success) ?></div>
<?php endif; ?>

<div class="card" style="margin-bottom:18px;">
    <h3><i class="bi bi-palette"></i> Theme</h3>
    <form method="post" action="/admin/branding.php">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="save_theme">

        <div class="form-group">
            <label for="app_name">Application name</label>
            <input class="form-control" type="text" id="app_name" name="app_name"
                   value="<?= e($theme['app_name']) ?>" maxlength="120" required>
        </div>

        <div class="card-grid">
            <?php foreach ($colorLabels as $key => $label): ?>
                <div class="form-group">
                    <label for="<?= e($key) ?>"><?= e($label) ?></label>
                    <input type="color" id="<?= e($key) ?>" name="<?= e($key) ?>"
                           value="<?= e($theme[$key]) ?>">
                </div>
            <?php endforeach; ?>
        </div>

        <div class="form-group">
            <label for="nav_width">Sidebar width (px)</label>
            <input class="form-control" type="number" id="nav_width" name="nav_width"
                   min="180" max="400" value="<?= e($theme['nav_width']) ?>">
        </div>
        <div class="form-group">
            <label for="border_radius">Corner radius (for example 10px)</label>
            <input class="form-control" type="text" id="border_radius" name="border_radius"
                   value="<?= e($theme['border_radius']) ?>">
        </div>

        <button class="btn" type="submit"><i class="bi bi-save"></i> Save theme</button>
    </form>
</div>

<div class="card">
    <h3><i class="bi bi-image"></i> Logos and favicon</h3>
    <form method="post" action="/admin/branding.php" enctype="multipart/form-data">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="save_assets">
        <div class="form-group">
            <label for="logo">Header logo (PNG, JPG, GIF, or WebP, 2 MB max)</label>
            <input class="form-control" type="file" id="logo" name="logo" accept="image/*">
        </div>
        <div class="form-group">
            <label for="footer_logo">Footer logo</label>
            <input class="form-control" type="file" id="footer_logo" name="footer_logo" accept="image/*">
        </div>
        <div class="form-group">
            <label for="favicon">Favicon (ICO or PNG)</label>
            <input class="form-control" type="file" id="favicon" name="favicon" accept="image/x-icon,image/png">
        </div>
        <button class="btn" type="submit"><i class="bi bi-upload"></i> Upload</button>
    </form>

    <div style="margin-top:14px; display:flex; gap:10px;">
        <?php foreach (array_keys(Branding::assets()) as $key): ?>
            <form method="post" action="/admin/branding.php">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="reset_asset">
                <input type="hidden" name="asset" value="<?= e($key) ?>">
                <button class="btn btn-secondary" type="submit">Reset <?= e(str_replace('_', ' ', $key)) ?></button>
            </form>
        <?php endforeach; ?>
    </div>
</div>

<?php require __DIR__ . '/../includes/layout/footer.php'; ?>
