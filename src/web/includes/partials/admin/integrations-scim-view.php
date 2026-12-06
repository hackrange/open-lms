<?php
/**
 * SCIM tab: view. Uses $scimTokens, $scimBaseUrl, $scimNewToken prepared by
 * integrations-scim-handle.php.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);
if (!defined('APP_ROOT')) { exit; }
?>

<div class="card" style="margin-bottom:18px;">
    <h3><i class="bi bi-plug"></i> Endpoint</h3>
    <p><strong>Base URL:</strong> <?= e($scimBaseUrl) ?></p>
    <p class="muted">Provide this base URL and a bearer token to your identity provider's SCIM connector. The Users resource is supported.</p>
</div>

<?php if ($scimNewToken !== ''): ?>
    <div class="card" style="margin-bottom:18px; border:2px solid var(--brand);">
        <h3><i class="bi bi-key"></i> New token</h3>
        <p class="muted">Copy this now. It will not be shown again.</p>
        <code style="display:block; word-break:break-all; background:var(--box); padding:12px; border-radius:var(--radius);"><?= e($scimNewToken) ?></code>
    </div>
<?php endif; ?>

<div class="card" style="margin-bottom:18px;">
    <h3><i class="bi bi-plus-lg"></i> Create token</h3>
    <form method="post" action="/admin/integrations.php?tab=scim" style="display:flex; gap:8px; align-items:end;">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="create_token">
        <div class="form-group" style="flex:1; margin:0;">
            <input class="form-control" type="text" name="label" placeholder="Label (for example Okta)" required>
        </div>
        <div class="form-group" style="flex:1; min-width:220px; margin:0;">
            <input class="form-control" type="text" name="allowed_ips" maxlength="500" placeholder="Allowed addresses (optional), e.g. 203.0.113.10, 198.51.100.0/24" autocomplete="off">
        </div>
        <div class="form-group" style="width:150px; margin:0;">
            <input class="form-control" type="number" name="days" min="0" max="3650" placeholder="Days valid (blank = no expiry)">
        </div>
        <button class="btn" type="submit">Generate</button>
    </form>
</div>

<div class="card">
    <h3><i class="bi bi-list-check"></i> Tokens</h3>
    <?php if ($scimTokens === []): ?>
        <p class="muted">No tokens yet.</p>
    <?php else: ?>
        <table style="width:100%; border-collapse:collapse;">
            <tr style="text-align:left; border-bottom:2px solid var(--border);">
                <th>Label</th><th>Created</th><th>Last used</th><th>Status</th><th></th>
            </tr>
            <?php foreach ($scimTokens as $t): ?>
                <tr style="border-bottom:1px solid #eee;">
                    <td style="padding:6px 0;"><?= e((string) $t['label']) ?></td>
                    <td class="muted"><?= e(fmtDateTime((string) $t['created_at'])) ?></td>
                    <td class="muted"><?= e(fmtDateTime($t['last_used_at'] ?? null) ?: 'never') ?></td>
                    <td><?php
                        $expired = ($t['expires_at'] ?? null) !== null && (\Lms\Database::epoch((string) $t['expires_at']) ?? 0) < time();
                        echo (int) $t['is_revoked'] === 1 ? 'Revoked' : ($expired ? 'Expired' : 'Active');
                        if ((int) $t['is_revoked'] === 0 && !$expired) {
                            echo '<div class="muted" style="font-size:12px;">'
                               . e((string) ($t['allowed_ips'] ?? '') !== '' ? 'Only from ' . $t['allowed_ips'] : 'Any address')
                               . (($t['expires_at'] ?? null) !== null ? '; until ' . e(substr((string) $t['expires_at'], 0, 10)) : '')
                               . '</div>';
                        }
                    ?></td>
                    <td style="text-align:right;">
                        <?php if ((int) $t['is_revoked'] === 0): ?>
                            <form method="post" action="/admin/integrations.php?tab=scim">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="revoke_token">
                                <input type="hidden" name="token_id" value="<?= e((string) $t['id']) ?>">
                                <button class="btn btn-secondary" type="submit">Revoke</button>
                            </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
        </table>
    <?php endif; ?>
</div>
