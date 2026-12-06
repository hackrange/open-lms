<?php
/**
 * RESTful API page: view. Uses $apiBase, $apiRate, $apiTokens, $newToken and
 * $testJson prepared by admin/api.php.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);
if (!defined('APP_ROOT')) { exit; }

$sampleCert = 'LMS-2025-40F0FD70AF';
// Echo back what the admin searched for; anything but a string is ignored.
$testVal = static fn (string $k): string => is_string($_POST[$k] ?? null) ? $_POST[$k] : '';
?>

<?php if ($newToken !== ''): ?>
    <div class="card" style="margin-bottom:18px; border:2px solid var(--brand);">
        <h3><i class="bi bi-key"></i> New API key</h3>
        <p class="muted">Copy this now. Only a hash is stored, so it can never be shown again. If it is lost, revoke it and create another.</p>
        <div style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
            <code id="api-new-key" style="flex:1; min-width:240px; word-break:break-all; background:var(--box); padding:12px; border-radius:var(--radius);"><?= e($newToken) ?></code>
            <button class="btn btn-secondary" type="button" id="api-copy-key"><i class="bi bi-clipboard"></i> Copy</button>
        </div>
    </div>
    <script nonce="<?= e(cspNonce()) ?>">
        (function () {
            var btn = document.getElementById('api-copy-key');
            var key = document.getElementById('api-new-key');
            btn.addEventListener('click', function () {
                navigator.clipboard.writeText(key.textContent.trim()).then(function () {
                    btn.innerHTML = '<i class="bi bi-check2"></i> Copied';
                    setTimeout(function () { btn.innerHTML = '<i class="bi bi-clipboard"></i> Copy'; }, 1500);
                });
            });
        })();
    </script>
<?php endif; ?>

<div class="card" style="margin-bottom:18px;">
    <h3><i class="bi bi-plug"></i> Certificate validation API</h3>
    <p class="muted">Lets a CPE body, employer, or other service confirm a learner's certificate: whether it is valid, its number,
        the learner's name, the course, credit hours, and total grade. Searches match exactly (case-insensitive) on certificate
        number, email address, or first and last name together. There are no wildcards and no way to list everyone.</p>
    <p><strong>Base URL:</strong> <code><?= e($apiBase) ?></code></p>
    <table style="width:100%; border-collapse:collapse; margin-bottom:12px;">
        <tr style="text-align:left; border-bottom:2px solid var(--border);"><th>Request</th><th>Purpose</th></tr>
        <tr style="border-bottom:1px solid #eee;"><td style="padding:6px 0;"><code>GET /certificates/{certificate_number}</code></td><td>Validate one certificate</td></tr>
        <tr style="border-bottom:1px solid #eee;"><td style="padding:6px 0;"><code>GET /certificates?email=...</code></td><td>Certificates for an email address</td></tr>
        <tr style="border-bottom:1px solid #eee;"><td style="padding:6px 0;"><code>GET /certificates?first_name=...&amp;last_name=...</code></td><td>Certificates for a name</td></tr>
        <tr style="border-bottom:1px solid #eee;"><td style="padding:6px 0;"><code>POST /certificates</code></td><td>Same search with a JSON body (keeps personal data out of URLs and logs)</td></tr>
    </table>
    <p class="muted">Send the key as <code>Authorization: Bearer &lt;key&gt;</code> or <code>X-API-Key: &lt;key&gt;</code>, never in the URL.
        Criteria combine with AND. A response's <code>valid</code> is true when at least one match is a currently valid certificate.</p>
    <pre style="background:var(--box); padding:12px; border-radius:var(--radius); overflow-x:auto; font-size:0.85rem;">curl -H "Authorization: Bearer $API_KEY" \
  <?= e($apiBase) ?>/certificates/<?= e($sampleCert) ?>

curl -X POST -H "Authorization: Bearer $API_KEY" -H "Content-Type: application/json" \
  -d '{"first_name":"Jane","last_name":"Doe"}' \
  <?= e($apiBase) ?>/certificates</pre>
    <div style="display:flex; gap:8px; flex-wrap:wrap;">
        <a class="btn" href="/admin/api.php?download=openapi"><i class="bi bi-filetype-json"></i> Download OpenAPI (Swagger)</a>
        <a class="btn btn-secondary" href="/admin/api.php?download=postman"><i class="bi bi-send"></i> Download Postman collection</a>
    </div>
    <p class="muted" style="margin-top:8px; font-size:0.85rem;">The OpenAPI file imports into Swagger UI, Swagger Editor, Insomnia, and most API gateways.
        In Postman, set the collection's <code>api_key</code> variable after importing. Neither file contains a key.</p>
</div>

<div class="card" style="margin-bottom:18px;">
    <h3><i class="bi bi-plus-lg"></i> Create API key</h3>
    <p class="muted">Each key is 256 bits from a secure random source. Give each outside service its own key, so one can be revoked without breaking the others. Where the service has a fixed address, list it: the key then works only from there, so a copy that leaks is useless elsewhere.</p>
    <form method="post" action="/admin/api.php" style="display:flex; gap:8px; align-items:end; flex-wrap:wrap;">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="create_token">
        <div class="form-group" style="flex:1; min-width:200px; margin:0;">
            <input class="form-control" type="text" name="label" maxlength="120" placeholder="Label (for example ISC2 CPE portal)" required>
        </div>
        <div class="form-group" style="flex:1; min-width:220px; margin:0;">
            <input class="form-control" type="text" name="allowed_ips" maxlength="500" placeholder="Allowed addresses (optional), e.g. 203.0.113.10, 198.51.100.0/24" autocomplete="off">
        </div>
        <div class="form-group" style="width:150px; margin:0;">
            <input class="form-control" type="number" name="days" min="0" max="3650" placeholder="Days valid (blank = no expiry)">
        </div>
        <button class="btn" type="submit"><i class="bi bi-key"></i> Generate key</button>
    </form>
</div>

<div class="card" style="margin-bottom:18px;">
    <h3><i class="bi bi-list-check"></i> API keys</h3>
    <?php if ($apiTokens === []): ?>
        <p class="muted">No keys yet. The API refuses every request until one is created.</p>
    <?php else: ?>
        <div style="overflow-x:auto;">
        <table style="width:100%; border-collapse:collapse;">
            <tr style="text-align:left; border-bottom:2px solid var(--border);">
                <th>Label</th><th>Created</th><th>Last used</th><th>Requests</th><th>Status</th><th></th>
            </tr>
            <?php foreach ($apiTokens as $t): ?>
                <tr style="border-bottom:1px solid #eee;">
                    <td style="padding:6px 0;"><?= e((string) $t['label']) ?></td>
                    <td class="muted"><?= e(fmtDateTime($t['created_at'] ?? null, 'Y-m-d H:i')) ?></td>
                    <td class="muted">
                        <?= $t['last_used_at'] !== null ? e(fmtDateTime($t['last_used_at'], 'Y-m-d H:i')) . ' from ' . e((string) $t['last_used_ip']) : 'never' ?>
                    </td>
                    <td class="muted"><?= e((string) $t['request_count']) ?></td>
                    <td><?php
                        $expired = $t['expires_at'] !== null && (\Lms\Database::epoch((string) $t['expires_at']) ?? 0) < time();
                        echo (int) $t['is_revoked'] === 1 ? 'Revoked' : ($expired ? 'Expired' : 'Active');
                        if ((int) $t['is_revoked'] === 0 && !$expired) {
                            echo '<div class="muted" style="font-size:12px;">'
                               . e((string) ($t['allowed_ips'] ?? '') !== '' ? 'Only from ' . $t['allowed_ips'] : 'Any address')
                               . ($t['expires_at'] !== null ? '; until ' . e(fmtDateTime((string) $t['expires_at'], 'Y-m-d')) : '')
                               . '</div>';
                        }
                    ?></td>
                    <td style="text-align:right;">
                        <?php if ((int) $t['is_revoked'] === 0): ?>
                            <form method="post" action="/admin/api.php"
                                  data-confirm="Revoke the API key &quot;<?= e((string) $t['label']) ?>&quot;? Services using it stop working immediately."
                                  data-confirm-title="Revoke API key" data-confirm-button="Revoke" data-confirm-danger>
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
        </div>
    <?php endif; ?>
</div>

<div class="card" style="margin-bottom:18px;">
    <h3><i class="bi bi-speedometer2"></i> Rate limit</h3>
    <p class="muted">Requests each key may make per minute; past it, the API answers 429 for a minute. Ten failed keys from one address lock that address out for 15 minutes.</p>
    <form method="post" action="/admin/api.php" style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="save_settings">
        <input class="form-control" type="number" name="rate_per_minute" min="1" max="6000" value="<?= e((string) $apiRate) ?>" style="max-width:140px;" required>
        <span class="muted">requests per minute per key</span>
        <button class="btn btn-secondary" type="submit"><i class="bi bi-save"></i> Save</button>
    </form>
</div>

<div class="card" style="margin-bottom:18px;">
    <h3><i class="bi bi-robot"></i> AI assistant access (MCP)</h3>
    <p class="muted">
        Lets instructors connect their own AI assistant to draft courses, at <code>/api/mcp.php</code>. Each person
        creates a personal token on their Profile page. An assistant can only reach the courses its owner manages,
        everything it makes is a draft, and it cannot publish, enroll, email or manage users. A person needs the
        <strong>Connect an AI assistant (MCP)</strong> permission, which you grant to a role on the Roles page.
        Administrators always have it.
    </p>
    <form method="post" action="/admin/api.php" style="display:flex; gap:12px; align-items:center; flex-wrap:wrap;">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="save_mcp">
        <label style="font-weight:400;">
            <input type="checkbox" name="mcp_enabled" value="1" <?= \Lms\UserTokenService::enabled() ? 'checked' : '' ?>> Turn on AI assistant access
        </label>
        <button class="btn btn-secondary" type="submit"><i class="bi bi-save"></i> Save</button>
    </form>
    <?php $liveTokens = \Lms\UserTokenService::enabled() ? \Lms\UserTokenService::listActive() : []; ?>
    <?php if ($liveTokens !== []): ?>
        <h4 style="margin-top:18px;">Live personal tokens</h4>
        <table style="width:100%; border-collapse:collapse;">
            <tr style="text-align:left; border-bottom:2px solid var(--border);">
                <th>Owner</th><th>Label</th><th>Allowed</th><th>Addresses</th><th>Expires</th><th>Last used</th><th>Calls</th><th></th>
            </tr>
            <?php foreach ($liveTokens as $t): ?>
                <tr style="border-bottom:1px solid #eee;">
                    <td style="padding:6px 0;"><?= e(trim($t['first_name'] . ' ' . $t['last_name']) ?: (string) $t['username']) ?></td>
                    <td><?= e((string) $t['label']) ?></td>
                    <td class="muted"><?= e(str_replace(',', ', ', (string) $t['scopes'])) ?></td>
                    <td class="muted"><?= e((string) $t['allowed_ips'] !== '' ? str_replace(',', ', ', (string) $t['allowed_ips']) : 'Any') ?></td>
                    <td class="muted"><?= e(fmtDateTime((string) $t['expires_at'])) ?></td>
                    <td class="muted"><?= $t['last_used_at'] ? e(fmtDateTime((string) $t['last_used_at'])) . ' from ' . e((string) $t['last_used_ip']) : 'Never' ?></td>
                    <td class="muted"><?= (int) $t['request_count'] ?></td>
                    <td style="text-align:right;">
                        <form method="post" action="/admin/api.php" style="display:inline;"
                              data-confirm="Revoke this person's token? Their assistant stops working at once." data-confirm-title="Revoke token" data-confirm-button="Revoke" data-confirm-danger>
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="revoke_user_token">
                            <input type="hidden" name="token_id" value="<?= (int) $t['id'] ?>">
                            <button class="btn btn-secondary btn-sm" type="submit">Revoke</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
        </table>
    <?php endif; ?>
</div>

<div class="card">
    <h3><i class="bi bi-search"></i> Test a lookup</h3>
    <p class="muted">Runs the same search the API does and shows the exact response, without needing a key.</p>
    <form method="post" action="/admin/api.php">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="test_lookup">
        <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(180px, 1fr)); gap:8px; margin-bottom:8px;">
            <input class="form-control" type="text" name="certificate" placeholder="Certificate number" value="<?= e($testVal('certificate')) ?>">
            <input class="form-control" type="email" name="email" placeholder="Email address" value="<?= e($testVal('email')) ?>">
            <input class="form-control" type="text" name="first_name" placeholder="First name" value="<?= e($testVal('first_name')) ?>">
            <input class="form-control" type="text" name="last_name" placeholder="Last name" value="<?= e($testVal('last_name')) ?>">
        </div>
        <button class="btn" type="submit"><i class="bi bi-search"></i> Run lookup</button>
    </form>
    <?php if ($testJson !== null): ?>
        <pre style="margin-top:12px; background:var(--box); padding:12px; border-radius:var(--radius); overflow:auto; max-height:480px; font-size:0.85rem;"><?= e((string) $testJson) ?></pre>
    <?php endif; ?>
</div>
