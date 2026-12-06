<?php
/**
 * Shared page header and app shell (top bar + sidebar open).
 *
 * Author: Tim Rice
 *
 * A page sets $pageTitle and $currentPage, includes this file, then
 * includes layout/footer.php at the end.
 */

declare(strict_types=1);

if (!defined('APP_ROOT')) {
    http_response_code(500);
    exit('Direct access is not allowed.');
}

$theme       = theme();
$user        = currentUser();
$currentPage = $currentPage ?? '';
$pageTitle   = $pageTitle ?? appName();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="strict-origin-when-cross-origin">
    <title><?= e($pageTitle) ?> - <?= e(appName()) ?></title>
    <?php if (\Lms\Branding::path('favicon') !== null): ?>
        <link rel="icon" href="/branding.php?asset=favicon">
    <?php endif; ?>
    <?php // Generated manifest: name, colors and icon come from
          // this instance's branding. ?>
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
            --footer: <?= e($theme['footer_color']) ?>;
            --body-bg: <?= e($theme['body_bg_color']) ?>;
            --box: <?= e($theme['box_color']) ?>;
            --muted: <?= e($theme['muted_color']) ?>;
            --success: <?= e($theme['success_color']) ?>;
            --text: <?= e($theme['text_color']) ?>;
            --radius: <?= e($theme['border_radius']) ?>;
            --nav-width: <?= e($theme['nav_width']) ?>px;
        }
    </style>
</head>
<body>
<div class="app">
    <?php if (\Lms\Impersonation::isActive()): ?>
        <?php
            $realUser = \Lms\Impersonation::originalUser();
            $realName = $realUser
                ? (trim(($realUser['first_name'] ?? '') . ' ' . ($realUser['last_name'] ?? '')) ?: ($realUser['username'] ?? 'your account'))
                : 'your account';
            $asName = $user['full_name'] ?: ($user['username'] ?? 'this user');
        ?>
        <div class="impersonation-bar" role="status">
            <span>
                <i class="bi bi-incognito"></i>
                Viewing as <strong><?= e($asName) ?></strong>
                <span class="muted">(<?= e($realName) ?>)</span>
            </span>
            <form method="post" action="/impersonate.php" style="margin:0;">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="stop">
                <button class="btn btn-secondary btn-sm" type="submit">
                    <i class="bi bi-box-arrow-left"></i> Return to <?= e($realName) ?>
                </button>
            </form>
        </div>
    <?php endif; ?>
    <header class="topbar">
        <?php if ($user): ?>
            <?php // Drawer toggle for narrow screens; app.css hides it
                  // at desktop widths. ?>
            <button type="button" class="nav-drawer-toggle" id="nav-drawer-toggle"
                    aria-label="Open navigation" aria-controls="app-sidebar" aria-expanded="false">
                <i class="bi bi-list" aria-hidden="true"></i>
            </button>
        <?php endif; ?>
        <a class="brand" href="/index.php">
            <?php if (!empty($theme['logo_url'])): ?>
                <img src="/branding.php?asset=logo" alt="<?= e(appName()) ?>">
            <?php else: ?>
                <i class="bi bi-mortarboard-fill"></i>
            <?php endif; ?>
            <span><?= e(appName()) ?></span>
        </a>
        <nav class="user-menu">
            <?php if ($user): ?>
                <?php
                    $displayName = trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? ''));
                    if ($displayName === '') {
                        $displayName = $user['full_name'] ?: $user['username'];
                    }
                ?>
                <?php // Active time this session. Stops on its own when nobody is here. ?>
                <span class="session-clock" id="session-clock"
                      data-csrf="<?= e(\Lms\Security::csrfToken()) ?>"
                      data-active="<?= e((string) \Lms\Auth::activeSeconds()) ?>"
                      data-beat="<?= e((string) \Lms\ActivitySettings::beatSeconds()) ?>"
                      data-idle="<?= e((string) \Lms\ActivitySettings::windowSeconds()) ?>"
                      data-frame="<?= e((string) \Lms\ActivitySettings::consoleSeconds()) ?>"
                      data-media="<?= \Lms\ActivitySettings::countMedia() ? '1' : '0' ?>">
                    <i class="bi bi-stopwatch"></i>
                    <span class="session-clock-time">0:00</span>
                </span>
                <span><i class="bi bi-person-circle"></i> <?= e($displayName) ?></span>
                <a href="/profile.php" title="Profile"><i class="bi bi-gear"></i></a>
                <a href="/auth/logout.php" title="Sign out"><i class="bi bi-box-arrow-right"></i> Sign out</a>
            <?php else: ?>
                <a href="/auth/login.php">Sign in</a>
            <?php endif; ?>
        </nav>
    </header>

    <div class="layout">
        <?php require __DIR__ . '/sidebar-nav.php'; ?>
        <?php // Backdrop behind an open drawer. Tapping it closes the drawer. ?>
        <div class="nav-scrim" id="nav-scrim"></div>
        <main class="main">
            <?php
            // Nag local-account users to enable two-factor, once per login session.
            // Skipped for anyone who signed in through a provider this session.
            $showTotpNag = $user
                && ($user['auth_source'] ?? 'local') === 'local'
                && empty($_SESSION['sso_provider'])
                && (int) ($user['totp_enabled'] ?? 0) !== 1
                && ($currentPage ?? '') !== 'profile'
                && \Lms\Settings::get('totp_nag', '1') === '1'
                && empty($_SESSION['totp_nag_dismissed'])
                && \Lms\Auth::localLoginEnabled();
            ?>
            <?php if ($showTotpNag): ?>
                <div class="alert alert-warning" style="display:flex; align-items:center; gap:12px; flex-wrap:wrap;">
                    <span style="flex:1; min-width:200px;"><i class="bi bi-shield-exclamation"></i>
                        Protect your account: set up two-factor authentication.</span>
                    <a class="btn btn-sm" href="/profile.php#totp">Set up 2FA</a>
                    <form method="post" action="/dismiss-totp-nag.php" style="margin:0;">
                        <?= csrfField() ?>
                        <input type="hidden" name="return" value="<?= e($_SERVER['REQUEST_URI'] ?? '/index.php') ?>">
                        <button type="submit" class="btn btn-secondary btn-sm">Not now</button>
                    </form>
                </div>
            <?php endif; ?>
            <?php if (!empty($pageTitle)): ?>
                <h1 class="page-title"><?= e($pageTitle) ?></h1>
            <?php endif; ?>
