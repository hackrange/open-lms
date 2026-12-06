<?php
/**
 * Centered card shell for authentication screens.
 *
 * Set $pageTitle, optional $authSubtitle and $authCardClass, include this,
 * render the form, then include layout/auth-footer.php.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

if (!defined('APP_ROOT')) {
    exit;
}
$theme       = theme();
$pageTitle   = $pageTitle ?? 'Sign in';
$authSubtitle = $authSubtitle ?? '';
$authCardClass = $authCardClass ?? '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($pageTitle) ?> - <?= e(appName()) ?></title>
    <?php if (\Lms\Branding::path('favicon') !== null): ?>
        <link rel="icon" href="/branding.php?asset=favicon">
    <?php endif; ?>
    <?php // Installable to a home screen. The manifest is generated because its
          // name, colors and icon all come from this instance's branding. ?>
    <link rel="manifest" href="/manifest.php">
    <link rel="apple-touch-icon" href="/branding.php?asset=pwa-icon&amp;size=192">
    <meta name="theme-color" content="<?= e($theme['header_color']) ?>">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-title" content="<?= e(appName()) ?>">
    <link rel="stylesheet" href="/assets/css/bootstrap-icons.min.css">
    <link rel="stylesheet" href="<?= e(asset('/assets/css/app.css')) ?>">
    <style nonce="<?= e(cspNonce()) ?>">
        :root {
            --brand: <?= e($theme['brand_color']) ?>;
            --brand-hover: <?= e($theme['brand_hover_color']) ?>;
            --header: <?= e($theme['header_color']) ?>;
            --body-bg: <?= e($theme['body_bg_color']) ?>;
            --box: <?= e($theme['box_color']) ?>;
            --muted: <?= e($theme['muted_color']) ?>;
            --text: <?= e($theme['text_color']) ?>;
            --radius: <?= e($theme['border_radius']) ?>;
        }
    </style>
</head>
<body>
<div class="auth-wrap">
    <div class="auth-card<?= $authCardClass !== '' ? ' ' . e($authCardClass) : '' ?>">
        <div class="auth-brand"><i class="bi bi-mortarboard-fill"></i> <?= e(appName()) ?></div>
        <?php if ($authSubtitle !== ''): ?>
            <div class="auth-sub"><?= e($authSubtitle) ?></div>
        <?php endif; ?>
