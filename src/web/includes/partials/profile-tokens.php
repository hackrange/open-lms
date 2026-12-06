<?php
/**
 * Profile card: personal tokens for connecting an AI assistant (MCP).
 * Shown only when the site has the feature on and this account may use it.
 * Expects $uid and $newToken.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);
if (!defined('APP_ROOT')) { return; }

use Lms\UserTokenService;

if (!UserTokenService::enabled() || !UserTokenService::userMayUse($uid)) {
    return;
}
$userTokens = UserTokenService::listFor($uid);
$mcpUrl     = rtrim((string) \Lms\Config::get('app.url', ''), '/') . '/api/mcp.php';
?>
<div class="card">
    <h3><i class="bi bi-robot"></i> AI assistant access</h3>
    <p class="muted">
        Connect your own AI assistant to draft courses for you. It can only reach the courses you manage,
        everything it makes is a draft, and it cannot publish, enroll or email anyone. A token is a password:
        keep it private, and revoke it when you are done. Changing your password revokes all your tokens.
    </p>
    <p class="muted" style="font-size:0.85rem;">Server address (MCP, HTTP): <code><?= e($mcpUrl) ?></code></p>

    <?php if ($newToken !== ''): ?>
        <div class="alert alert-success">
            <strong>Your new token:</strong>
            <div style="font-family:Consolas,monospace; word-break:break-all; margin-top:6px;"><?= e($newToken) ?></div>
            <div class="muted" style="font-size:0.85rem; margin-top:6px;">Send it as the header <code>Authorization: Bearer &lt;token&gt;</code>. It cannot be shown again.</div>
        </div>
    <?php endif; ?>

    <form method="post" action="/profile.php">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="create_user_token">
        <div class="form-group">
            <label for="token_label">Label</label>
            <input class="form-control" type="text" id="token_label" name="token_label" maxlength="120" required placeholder="For example: laptop assistant">
        </div>
        <div class="form-group">
            <label>What it may do</label>
            <?php foreach (UserTokenService::SCOPES as $code => $text): ?>
                <label style="display:block; font-weight:400;">
                    <input type="checkbox" name="token_scopes[]" value="<?= e($code) ?>" checked> <?= e($text) ?>
                </label>
            <?php endforeach; ?>
        </div>
        <div class="form-group">
            <label for="token_days">Expires after (days)</label>
            <input class="form-control" type="number" id="token_days" name="token_days" min="1" max="<?= UserTokenService::MAX_DAYS ?>"
                   value="<?= UserTokenService::DEFAULT_DAYS ?>" style="max-width:120px;" required>
        </div>
        <div class="form-group">
            <label for="token_ips">Only from these addresses (optional)</label>
            <input class="form-control" type="text" id="token_ips" name="token_ips" maxlength="500" placeholder="203.0.113.10, 198.51.100.0/24">
            <p class="muted" style="font-size:0.85rem;">Leave blank to allow any address. A list makes a stolen token useless elsewhere.</p>
        </div>
        <?php $tokHasPw = (string) (\Lms\Database::run('SELECT COALESCE(password_hash, "") FROM users WHERE id = ?', [$uid])->fetchColumn() ?: '') !== ''; ?>
        <?php if ($tokHasPw): ?>
            <div class="form-group">
                <label for="token_current_password">Your current password</label>
                <input class="form-control" type="password" id="token_current_password" name="current_password" autocomplete="current-password" required>
                <p class="muted" style="font-size:0.85rem;">Asked for because a token keeps working after you sign out.</p>
            </div>
        <?php endif; ?>
        <button class="btn" type="submit"><i class="bi bi-plus-lg"></i> Create token</button>
    </form>

    <?php if ($userTokens !== []): ?>
        <table style="width:100%; border-collapse:collapse; margin-top:16px;">
            <tr style="text-align:left; border-bottom:2px solid var(--border);">
                <th>Label</th><th>Allowed</th><th>Expires</th><th>Last used</th><th></th>
            </tr>
            <?php foreach ($userTokens as $t): ?>
                <?php $dead = (int) $t['is_revoked'] === 1 || (\Lms\Database::epoch((string) $t['expires_at']) ?? 0) < time(); ?>
                <tr style="border-bottom:1px solid #eee;<?= $dead ? ' opacity:0.55;' : '' ?>">
                    <td style="padding:6px 0;"><?= e((string) $t['label']) ?></td>
                    <td class="muted"><?= e(str_replace(',', ', ', (string) $t['scopes'])) ?></td>
                    <td class="muted"><?= (int) $t['is_revoked'] === 1 ? 'Revoked' : e(fmtDateTime((string) $t['expires_at'])) ?></td>
                    <td class="muted"><?= $t['last_used_at'] ? e(fmtDateTime((string) $t['last_used_at'])) : 'Never' ?></td>
                    <td style="text-align:right;">
                        <?php if (!$dead): ?>
                            <form method="post" action="/profile.php" style="display:inline;"
                                  data-confirm="Revoke this token? Anything using it stops working at once." data-confirm-title="Revoke token" data-confirm-button="Revoke" data-confirm-danger>
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="revoke_user_token">
                                <input type="hidden" name="token_id" value="<?= (int) $t['id'] ?>">
                                <button class="btn btn-secondary btn-sm" type="submit">Revoke</button>
                            </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
        </table>
    <?php endif; ?>
</div>
