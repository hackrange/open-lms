<?php
/**
 * Profile: create or revoke a personal token for an AI assistant (MCP).
 * Included from profile.php inside its POST block, after the CSRF check, with
 * $action, $uid, $error and $success in scope. Sets $newToken when one is made.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);
if (!defined('APP_ROOT')) { return; }

use Lms\UserTokenService;

$newToken = '';

if ($action === 'create_user_token') {
    // A token outlives the session, so creating one requires the password.
    $stepUpKey = 'stepup:' . $uid;
    $pwRow     = \Lms\Database::run('SELECT password_hash FROM users WHERE id = ?', [$uid])->fetch();
    $hasLocal  = $pwRow && $pwRow['password_hash'] !== null && (string) $pwRow['password_hash'] !== '';
    if (\Lms\RateLimiter::isLocked($stepUpKey)) {
        $action = '';
        $error  = 'Too many attempts. Try again later.';
    } elseif ($hasLocal && !\Lms\Encryption::verifyPassword((string) ($_POST['current_password'] ?? ''), (string) $pwRow['password_hash'])) {
        \Lms\RateLimiter::recordFailure($stepUpKey, 5, 900);
        $action = '';
        $error  = 'Your current password is incorrect.';
    }
}

if ($action === 'create_user_token') {
    $made = UserTokenService::create(
        $uid,
        (string) ($_POST['token_label'] ?? ''),
        array_map('strval', (array) ($_POST['token_scopes'] ?? [])),
        (int) ($_POST['token_days'] ?? UserTokenService::DEFAULT_DAYS),
        (string) ($_POST['token_ips'] ?? '')
    );
    if ($made['status'] === 'ok') {
        $newToken = $made['token'];
        $success  = 'Token created. Copy it now: it is shown only once.';
    } else {
        $error = $made['message'];
    }
}

if ($action === 'revoke_user_token') {
    $success = UserTokenService::revoke($uid, (int) ($_POST['token_id'] ?? 0))
        ? 'Token revoked. It stops working immediately.'
        : '';
    if ($success === '') {
        $error = 'That token was not found.';
    }
}
