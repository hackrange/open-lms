<?php
/**
 * SAML tab: view. Uses $samlConfig, $samlAttrs, $aclGroups, $samlMappings
 * prepared by integrations-saml-handle.php.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);
if (!defined('APP_ROOT')) { exit; }

use Lms\SamlService;
?>

<div class="card" style="margin-bottom:18px;">
    <h3><i class="bi bi-box-arrow-in-right"></i> Service provider details</h3>
    <p class="muted">Give these to your identity provider.</p>
    <p><strong>Entity ID:</strong> <?= e(SamlService::spEntityId()) ?></p>
    <p><strong>ACS URL:</strong> <?= e(SamlService::acsUrl()) ?></p>
    <p><strong>Single Logout URL:</strong> <?= e(SamlService::slsUrl()) ?></p>
    <p><a href="/saml/metadata.php">Download SP metadata XML</a></p>
</div>

<div class="card" style="margin-bottom:18px;">
    <h3><i class="bi bi-gear"></i> Identity provider</h3>
    <form method="post" action="/admin/integrations.php?tab=saml">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="save_config">
        <div class="form-group">
            <label style="font-weight:normal;">
                <input type="checkbox" name="is_enabled" value="1" <?= !empty($samlConfig['is_enabled']) ? 'checked' : '' ?>>
                Enable SAML single sign-on
            </label>
        </div>
        <div class="form-group"><label for="idp_entity_id">IdP entity ID</label>
            <input class="form-control" type="text" id="idp_entity_id" name="idp_entity_id" value="<?= e((string) ($samlConfig['idp_entity_id'] ?? '')) ?>"></div>
        <div class="form-group"><label for="idp_sso_url">IdP SSO URL</label>
            <input class="form-control" type="url" id="idp_sso_url" name="idp_sso_url" value="<?= e((string) ($samlConfig['idp_sso_url'] ?? '')) ?>"></div>
        <div class="form-group"><label for="idp_slo_url">IdP SLO URL (optional)</label>
            <input class="form-control" type="url" id="idp_slo_url" name="idp_slo_url" value="<?= e((string) ($samlConfig['idp_slo_url'] ?? '')) ?>"></div>
        <div class="form-group"><label for="idp_certificate">IdP X.509 certificate</label>
            <textarea class="form-control" id="idp_certificate" name="idp_certificate" rows="6"><?= e((string) ($samlConfig['idp_certificate'] ?? '')) ?></textarea></div>

        <div class="card-grid">
            <div class="form-group"><label for="attr_email">Email attribute</label>
                <input class="form-control" type="text" id="attr_email" name="attr_email" value="<?= e((string) ($samlAttrs['email'] ?? 'email')) ?>"></div>
            <div class="form-group"><label for="attr_username">Username attribute</label>
                <input class="form-control" type="text" id="attr_username" name="attr_username" value="<?= e((string) ($samlAttrs['username'] ?? 'username')) ?>"></div>
            <div class="form-group"><label for="attr_full_name">Full name attribute</label>
                <input class="form-control" type="text" id="attr_full_name" name="attr_full_name" value="<?= e((string) ($samlAttrs['full_name'] ?? 'displayName')) ?>"></div>
            <div class="form-group"><label for="group_attribute">Group attribute (optional)</label>
                <input class="form-control" type="text" id="group_attribute" name="group_attribute" value="<?= e((string) ($samlConfig['group_attribute'] ?? '')) ?>"></div>
        </div>

        <div class="card-grid">
            <div class="form-group"><label for="default_role">Default role for new users</label>
                <select class="form-control" id="default_role" name="default_role">
                    <?php foreach (['student', 'instructor', 'admin'] as $r): ?>
                        <option value="<?= e($r) ?>" <?= ($samlConfig['default_role'] ?? 'student') === $r ? 'selected' : '' ?>><?= e(ucfirst($r)) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group"><label style="font-weight:normal; margin-top:28px; display:block;">
                <input type="checkbox" name="auto_activate" value="1" <?= (int) ($samlConfig['auto_activate'] ?? 1) === 1 ? 'checked' : '' ?>>
                Activate new users automatically
            </label></div>
        </div>
        <div class="form-group">
            <label style="font-weight:normal;">
                <input type="checkbox" name="allow_idp_initiated" value="1" <?= !empty($samlConfig['allow_idp_initiated']) ? 'checked' : '' ?>>
                Accept sign-in started at the identity provider (app portal tiles)
            </label>
            <p class="muted" style="margin:4px 0 0; font-size:0.85rem;">Leave off unless users open this site from the IdP portal. When off, a response is accepted only if it answers a sign-in started here.</p>
        </div>

        <fieldset style="border:1px solid var(--border); border-radius:var(--radius); padding:12px 16px; margin:12px 0;">
            <legend style="padding:0 6px; font-size:0.9rem;"><i class="bi bi-unlock"></i> Local sign-in and break-glass</legend>
            <div class="form-group">
                <label style="font-weight:normal;">
                    <input type="checkbox" name="local_login_enabled" value="1"
                        <?= $localLoginEffective ? 'checked' : '' ?>
                        <?= $localLoginPinned ? 'disabled' : '' ?>>
                    Allow local username and password sign-in for everyone
                </label>
                <p class="muted" style="margin-top:4px;">
                    When unchecked and SAML is enabled, single sign-on is the only path for normal users.
                    The break-glass administrator below can always sign in locally, so a broken identity
                    provider can never lock you out.
                    <?php if ($localLoginPinned): ?>
                        <br><strong>This setting is controlled by config.php (<code>auth.local_login_enabled</code>).</strong>
                    <?php endif; ?>
                </p>
            </div>
            <div class="form-group">
                <label for="break_glass_admin_username">Break-glass administrator username</label>
                <input class="form-control" type="text" id="break_glass_admin_username" name="break_glass_admin_username"
                       value="<?= e($breakGlassAdmin) ?>" <?= $breakGlassPinned ? 'disabled' : '' ?>>
                <?php if ($breakGlassPinned): ?>
                    <p class="muted" style="margin-top:4px;"><strong>Controlled by config.php (<code>auth.break_glass_admin</code>).</strong></p>
                <?php endif; ?>
            </div>
        </fieldset>

        <button class="btn" type="submit"><i class="bi bi-save"></i> Save configuration</button>
    </form>
</div>

<div class="card">
    <h3><i class="bi bi-diagram-3"></i> Group to role mappings</h3>
    <p class="muted">Map an identity provider group claim to a local role.</p>
    <form method="post" action="/admin/integrations.php?tab=saml" style="display:flex; gap:8px; align-items:end; flex-wrap:wrap;">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="add_mapping">
        <div class="form-group" style="margin:0;"><label>IdP group</label>
            <input class="form-control" type="text" name="idp_group" required></div>
        <div class="form-group" style="margin:0;"><label>Local role</label>
            <select class="form-control" name="acl_group_id">
                <?php foreach ($aclGroups as $g): ?>
                    <option value="<?= e((string) $g['id']) ?>"><?= e($g['label']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <button class="btn" type="submit">Add mapping</button>
    </form>
    <ul style="list-style:none; padding:0; margin-top:12px;">
        <?php foreach ($samlMappings as $m): ?>
            <li style="display:flex; justify-content:space-between; padding:6px 0; border-bottom:1px solid #eee;">
                <span><?= e($m['idp_group']) ?> &rarr; <?= e($m['label']) ?></span>
                <form method="post" action="/admin/integrations.php?tab=saml">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="delete_mapping">
                    <input type="hidden" name="mapping_id" value="<?= e((string) $m['id']) ?>">
                    <button class="btn btn-secondary" type="submit">Remove</button>
                </form>
            </li>
        <?php endforeach; ?>
    </ul>
</div>
