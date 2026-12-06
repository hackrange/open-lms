<?php
/**
 * OIDC tab: view. Uses $oidcConfig and $oidcAttrs from the handle partial.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);
if (!defined('APP_ROOT')) { exit; }

use Lms\OidcService;
?>

<div class="card" style="margin-bottom:18px;">
    <h3><i class="bi bi-microsoft"></i> Microsoft Entra ID application</h3>
    <p class="muted">Register an app in Entra ID, then paste its details here. Add <strong>every</strong> redirect URI below to the app's Web platform &mdash; one per domain the LMS is reached on:</p>
    <table class="table" style="margin-bottom:8px;">
        <thead><tr><th>Domain</th><th>Redirect URI</th><th>Sign-out redirect URI</th></tr></thead>
        <tbody>
        <?php foreach (OidcService::registrableUris() as $u): ?>
            <tr>
                <td><?= e($u['host']) ?></td>
                <td><code><?= e($u['redirect']) ?></code></td>
                <td><code><?= e($u['logout']) ?></code></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <p class="muted" style="font-size:0.85rem;">In Entra: App registrations &rarr; New registration &rarr; Web platform with the redirect URIs above &rarr; add a client secret &rarr; API permissions: Microsoft Graph delegated openid, profile, email, User.Read (grant admin consent). To return here after signing out of Microsoft, also add each sign-out redirect URI to the app's Web redirect URIs. Alternate domains beyond the primary are set under Configuration below.</p>
</div>

<div class="card" style="margin-bottom:18px;">
    <h3><i class="bi bi-gear"></i> Configuration</h3>
    <form method="post" action="/admin/integrations.php?tab=oidc">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="save_oidc">
        <div class="form-group">
            <label style="font-weight:normal;">
                <input type="checkbox" name="is_enabled" value="1" <?= !empty($oidcConfig['is_enabled']) ? 'checked' : '' ?>>
                Enable Microsoft (OIDC) single sign-on
            </label>
        </div>
        <div class="card-grid">
            <div class="form-group"><label for="tenant_id">Directory (tenant) ID</label>
                <input class="form-control" type="text" id="tenant_id" name="tenant_id"
                       value="<?= e((string) ($oidcConfig['tenant_id'] ?? '')) ?>" placeholder="00000000-0000-0000-0000-000000000000"></div>
            <div class="form-group"><label for="client_id">Application (client) ID</label>
                <input class="form-control" type="text" id="client_id" name="client_id"
                       value="<?= e((string) ($oidcConfig['client_id'] ?? '')) ?>"></div>
        </div>
        <div class="form-group"><label for="client_secret">Client secret</label>
            <input class="form-control" type="password" id="client_secret" name="client_secret" autocomplete="new-password"
                   placeholder="<?= !empty($oidcConfig['client_secret_enc']) ? 'Stored — leave blank to keep' : '' ?>">
            <p class="muted" style="font-size:0.85rem; margin:4px 0 0;">Stored encrypted. Leave blank to keep the current secret.</p></div>

        <div class="card-grid">
            <div class="form-group"><label for="button_label">Sign-in button label</label>
                <input class="form-control" type="text" id="button_label" name="button_label"
                       value="<?= e((string) ($oidcConfig['button_label'] ?? 'Sign in with Microsoft')) ?>"></div>
            <div class="form-group"><label for="scopes">Scopes</label>
                <input class="form-control" type="text" id="scopes" name="scopes"
                       value="<?= e((string) ($oidcConfig['scopes'] ?? 'openid profile email User.Read')) ?>"></div>
        </div>

        <div class="form-group"><label for="alt_domains">Additional domains</label>
            <textarea class="form-control" id="alt_domains" name="alt_domains" rows="2"
                      placeholder="lms.example.com"><?= e($oidcAltDomains) ?></textarea>
            <p class="muted" style="font-size:0.85rem; margin:4px 0 0;">Other hostnames this LMS answers on, one per line (or comma separated). Sign-in is allowed to finish on any of these, so a user who starts on such a domain is returned there instead of the primary. Add each one's redirect URI (shown above) to the Entra app registration too.</p></div>

        <div class="card-grid">
            <div class="form-group"><label for="attr_email">Email claim</label>
                <input class="form-control" type="text" id="attr_email" name="attr_email"
                       value="<?= e((string) ($oidcAttrs['email'] ?? 'email')) ?>"></div>
            <div class="form-group"><label for="attr_username">Username claim</label>
                <input class="form-control" type="text" id="attr_username" name="attr_username"
                       value="<?= e((string) ($oidcAttrs['username'] ?? 'preferred_username')) ?>"></div>
        </div>

        <div class="card-grid">
            <div class="form-group"><label for="default_role">Default role for new users</label>
                <select class="form-control" id="default_role" name="default_role">
                    <?php foreach (['student', 'instructor', 'admin'] as $r): ?>
                        <option value="<?= e($r) ?>" <?= ($oidcConfig['default_role'] ?? 'student') === $r ? 'selected' : '' ?>><?= e(ucfirst($r)) ?></option>
                    <?php endforeach; ?>
                </select></div>
            <div class="form-group"><label style="font-weight:normal; display:block; margin-top:28px;">
                <input type="checkbox" name="auto_activate" value="1" <?= (int) ($oidcConfig['auto_activate'] ?? 1) === 1 ? 'checked' : '' ?>>
                Activate new users automatically
            </label></div>
        </div>

        <div class="form-group">
            <label style="font-weight:normal;">
                <input type="checkbox" name="mail_enabled" value="1" <?= !empty($oidcMailEnabled) ? 'checked' : '' ?>>
                Show the user's email inbox inside the LMS (Graph <code>Mail.Read</code>)
            </label>
            <p class="muted" style="font-size:0.85rem; margin:4px 0 0;">Adds an Email link in the Learning menu that reads the mailbox via Microsoft Graph with the user's token, so there is no second sign-in. Add the delegated <code>Mail.Read</code> permission to this app and grant admin consent BEFORE enabling, then users get access on their next Office 365 sign-in.</p>
        </div>

        <div class="form-group">
            <label style="font-weight:normal;">
                <input type="checkbox" name="force_logout" value="1" <?= (int) ($oidcConfig['force_logout'] ?? 1) === 1 ? 'checked' : '' ?>>
                Force sign-out from Microsoft when signing out of the LMS
            </label>
            <p class="muted" style="font-size:0.85rem; margin:4px 0 0;">On: LMS sign-out also ends the Microsoft session, so the next sign-in re-prompts (best for shared computers). Off: sign-out is local only and single sign-on logs the user straight back in.</p>
        </div>

        <button class="btn" type="submit"><i class="bi bi-save"></i> Save configuration</button>
    </form>
</div>
