<?php
/**
 * Lockdown: manage the ModSecurity web application firewall. Set the engine
 * mode, tune path and IP rules, learn false positives from a smoke test, and
 * review recent detections. Part of Administration.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Acl;
use Lms\Security;
use Lms\WafService;

$actor   = Acl::requirePermission('lockdown.manage');
$actorId = (int) $actor['id'];

// Downloads: raw audit log or events CSV.
$export = (string) ($_GET['export'] ?? '');
if ($export === 'audit') {
    $path = WafService::auditLogPath();
    header('Content-Type: application/json');
    header('Content-Disposition: attachment; filename="modsec_audit_' . date('Ymd_His') . '.json"');
    if (is_file($path)) {
        readfile($path);
    }
    exit;
}
if ($export === 'events') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="waf_detections_' . date('Ymd_His') . '.csv"');
    $out = fopen('php://output', 'w');
    WafService::exportEventsCsv($out);
    fclose($out);
    exit;
}

$error  = '';
$notice = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Security::requireCsrf();
    $action = (string) ($_POST['action'] ?? '');

    // Audit every Lockdown change. Only non-secret fields are recorded.
    if (preg_match('/^[a-z_]{1,40}$/', $action)) {
        $auditBits = [];
        foreach (['mode', 'positive_mode', 'learn', 'ip', 'uri', 'match_type', 'directive', 'label', 'id', 'active'] as $k) {
            if (isset($_POST[$k]) && is_scalar($_POST[$k])) {
                $auditBits[] = $k . '=' . mb_substr(preg_replace('/[^\x20-\x7E]/', '?', (string) $_POST[$k]), 0, 80);
            }
        }
        \Lms\AuditLog::record('lockdown_' . $action, $actorId, 'lockdown', null, implode(' ', $auditBits));
    }

    if ($action === 'set_mode') {
        WafService::setEngineMode((string) ($_POST['mode'] ?? 'DetectionOnly'));
        WafService::generate();
        $notice = 'Firewall mode saved. Reload requested.';
    }

    if ($action === 'set_positive_mode') {
        WafService::setPositiveMode((string) ($_POST['positive_mode'] ?? 'Off'));
        WafService::generate();
        $notice = 'Positive security model updated. Reload requested.';
    }

    if ($action === 'toggle_learn') {
        WafService::setLearn(!empty($_POST['learn']));
        $notice = WafService::learnEnabled()
            ? 'Learning enabled. Use the app normally so real requests are recorded, then rebuild the allowlist.'
            : 'Learning disabled.';
    }

    if ($action === 'rebuild_allowlist') {
        $r = WafService::rebuildAllowlist();
        WafService::generate();
        $notice = 'Allowlist rebuilt from ' . (int) $r['observed'] . ' observed endpoint(s) ('
            . (int) $r['learned'] . ' new). Reload requested.';
    }

    if ($action === 'toggle_allow') {
        WafService::setAllowlistActive((int) ($_POST['id'] ?? 0), (int) ($_POST['active'] ?? 0) === 1);
        WafService::generate();
        $notice = 'Allowlist entry updated.';
    }

    if ($action === 'clear_learn_log') {
        WafService::clearLearnLog();
        $notice = 'Learning log cleared.';
    }

    if ($action === 'add_whitelist') {
        $ok = WafService::addWhitelist(
            (string) ($_POST['uri'] ?? ''),
            (string) ($_POST['match_type'] ?? 'beginsWith'),
            (string) ($_POST['directive'] ?? 'ctl:ruleEngine=DetectionOnly'),
            trim((string) ($_POST['description'] ?? ''))
        );
        if ($ok) {
            WafService::generate();
            $notice = 'Whitelist rule added.';
        } else {
            $error = 'Enter a valid path (letters, digits, / . _ - ? & = % :).';
        }
    }

    if ($action === 'toggle_whitelist') {
        WafService::setWhitelistActive((int) ($_POST['id'] ?? 0), (int) ($_POST['active'] ?? 0) === 1);
        WafService::generate();
        $notice = 'Rule updated.';
    }

    if ($action === 'delete_whitelist') {
        WafService::deleteWhitelist((int) ($_POST['id'] ?? 0));
        WafService::generate();
        $notice = 'Rule deleted.';
    }

    if ($action === 'add_ip') {
        $ok = WafService::addIpRule(
            (string) ($_POST['ip'] ?? ''),
            (string) ($_POST['mode'] ?? 'block'),
            trim((string) ($_POST['label'] ?? '')),
            $actorId
        );
        if ($ok) {
            WafService::generate();
            $notice = 'IP rule saved.';
        } else {
            $error = 'Enter a valid IP address or CIDR range.';
        }
    }

    if ($action === 'delete_ip') {
        WafService::deleteIpRule((int) ($_POST['id'] ?? 0));
        WafService::generate();
        $notice = 'IP rule deleted.';
    }

    if ($action === 'learn') {
        $n = WafService::learnFromAudit();
        $notice = $n > 0
            ? "Ingested {$n} detection event(s) from the audit log."
            : 'No new detection events in the audit log.';
    }

    if ($action === 'promote_learned') {
        WafService::promoteLearned((int) ($_POST['id'] ?? 0)) ? WafService::generate() : null;
        $notice = 'Pattern promoted to a detection-only whitelist rule.';
    }

    if ($action === 'regenerate') {
        WafService::generate();
        $notice = 'Firewall configuration regenerated. Reload requested.';
    }

    if ($action === 'flush_audit') {
        WafService::clearAuditLog();
        $notice = 'Raw audit log cleared.';
    }

    if ($action === 'clear_events') {
        WafService::clearEvents();
        $notice = 'Detection events cleared.';
    }

    if ($action === 'clear_learned') {
        WafService::clearLearned();
        $notice = 'Learned patterns cleared.';
    }

    if ($action === 'save_signup_enum') {
        \Lms\Settings::set('signup_enum_protection', !empty($_POST['enum_enabled']) ? '1' : '0');
        \Lms\Settings::set('signup_enum_max_emails', (string) max(1, min(1000, (int) ($_POST['enum_max'] ?? 6))));
        $mins = max(1, min(1440, (int) ($_POST['enum_minutes'] ?? 5)));
        \Lms\Settings::set('signup_enum_block_seconds', (string) ($mins * 60));
        $notice = 'Signup protection saved.';
    }

    if ($action === 'save_password_policy') {
        \Lms\Settings::set('password_min_length', (string) max(8, min(128, (int) ($_POST['min_length'] ?? 12))));
        \Lms\Settings::set('password_hibp_check', !empty($_POST['hibp']) ? '1' : '0');
        \Lms\Settings::set('pwreset_enabled', !empty($_POST['pwreset_enabled']) ? '1' : '0');
        \Lms\Settings::set('pwreset_ip_max', (string) max(1, min(100, (int) ($_POST['pwreset_ip_max'] ?? 5))));
        \Lms\Settings::set('pwreset_email_max', (string) max(1, min(100, (int) ($_POST['pwreset_email_max'] ?? 3))));
        \Lms\Settings::set('pwreset_ttl_minutes', (string) max(5, min(4320, (int) ($_POST['pwreset_ttl_minutes'] ?? 60))));
        $notice = 'Password policy saved.';
    }

    if ($action === 'save_turnstile') {
        \Lms\Settings::set('turnstile_enabled', !empty($_POST['ts_enabled']) ? '1' : '0');
        \Lms\Settings::set('turnstile_site_key', trim((string) ($_POST['ts_site_key'] ?? '')));
        // Only overwrite the secret when a new one is supplied.
        $tsSecret = trim((string) ($_POST['ts_secret_key'] ?? ''));
        if ($tsSecret !== '') {
            \Lms\Settings::set('turnstile_secret_key', $tsSecret, true);
        }
        $notice = 'Turnstile settings saved.';
    }

    if ($action === 'save_login_protection') {
        \Lms\Settings::set('login_ip_max', (string) max(3, min(1000, (int) ($_POST['login_ip_max'] ?? 20))));
        \Lms\Settings::set('login_ip_minutes', (string) max(1, min(1440, (int) ($_POST['login_ip_minutes'] ?? 15))));
        $notice = 'Login protection saved.';
    }

    if ($action === 'save_sessions') {
        \Lms\Settings::set('session_idle_minutes', (string) max(5, min(720, (int) ($_POST['sess_idle'] ?? 120))));
        \Lms\Settings::set('session_absolute_hours', (string) max(1, min(24, (int) ($_POST['sess_absolute'] ?? 12))));
        \Lms\Settings::set('session_rotate_minutes', (string) max(1, min(120, (int) ($_POST['sess_rotate'] ?? 30))));
        \Lms\Settings::set('remember_device_days', (string) max(0, min(90, (int) ($_POST['remember_days'] ?? 30))));
        $notice = 'Session settings saved.';
    }

    if ($action === 'save_activity') {
        \Lms\Settings::set('activity_window_minutes', (string) max(1, min(60, (int) ($_POST['act_window'] ?? 5))));
        \Lms\Settings::set('activity_console_minutes', (string) max(1, min(120, (int) ($_POST['act_console'] ?? 15))));
        \Lms\Settings::set('activity_beat_seconds', (string) max(15, min(300, (int) ($_POST['act_beat'] ?? 60))));
        \Lms\Settings::set('activity_count_media', !empty($_POST['act_media']) ? '1' : '0');
        $notice = 'Activity settings saved.';
    }

    if ($action === 'save_auth_alerts') {
        \Lms\Settings::set('new_device_alert', !empty($_POST['new_device']) ? '1' : '0');
        \Lms\Settings::set('password_change_alert', !empty($_POST['pw_change']) ? '1' : '0');
        \Lms\Settings::set('totp_nag', !empty($_POST['totp_nag']) ? '1' : '0');
        $notice = 'Account-alert settings saved.';
    }
}

$enumEnabled = \Lms\Settings::get('signup_enum_protection', '1') === '1';
$enumMax     = (int) \Lms\Settings::get('signup_enum_max_emails', '6');
$enumMinutes = max(1, (int) round(((int) \Lms\Settings::get('signup_enum_block_seconds', '300')) / 60));
$pwMinLength = (int) \Lms\Settings::get('password_min_length', '12');
$pwHibp      = \Lms\Settings::get('password_hibp_check', '1') === '1';
$prEnabled   = \Lms\Settings::get('pwreset_enabled', '1') === '1';
$prIpMax     = (int) \Lms\Settings::get('pwreset_ip_max', '5');
$prEmailMax  = (int) \Lms\Settings::get('pwreset_email_max', '3');
$prTtlMinutes = (int) \Lms\Settings::get('pwreset_ttl_minutes', '60');
$liMax       = (int) \Lms\Settings::get('login_ip_max', '20');
$liMinutes   = (int) \Lms\Settings::get('login_ip_minutes', '15');
$tsEnabled   = \Lms\Settings::get('turnstile_enabled', '0') === '1';
$tsSiteKey   = (string) \Lms\Settings::get('turnstile_site_key', '');
$tsHasSecret = trim((string) \Lms\Settings::get('turnstile_secret_key', '')) !== '';
$alNewDevice = \Lms\Settings::get('new_device_alert', '1') === '1';
$alPwChange  = \Lms\Settings::get('password_change_alert', '1') === '1';
$alTotpNag   = \Lms\Settings::get('totp_nag', '1') === '1';
$sessIdle     = (int) \Lms\Settings::get('session_idle_minutes', '120');
$sessAbsolute = (int) \Lms\Settings::get('session_absolute_hours', '12');
$sessRotate   = (int) \Lms\Settings::get('session_rotate_minutes', '30');
$rememberDays = \Lms\RememberDevice::days();
$actBeat      = \Lms\ActivitySettings::beatSeconds();
$actWindow    = (int) (\Lms\ActivitySettings::windowSeconds() / 60);
$actConsole   = (int) (\Lms\ActivitySettings::consoleSeconds() / 60);
$actMedia     = \Lms\ActivitySettings::countMedia();

$mode      = WafService::engineMode();
$positiveMode = WafService::positiveMode();
$learnOn      = WafService::learnEnabled();
$learnSize    = WafService::learnLogSize();
$allowlist    = WafService::listAllowlist();
$status    = WafService::reloadStatus();
$whitelist = WafService::listWhitelist();
$ipRules   = WafService::listIpRules();
$learned   = WafService::learnedPatterns(50);
// Ingest new audit-log detections so the page is current.
WafService::learnFromAudit();
$events    = WafService::recentEvents(50);
$posEventCount = WafService::positiveEventCount();
$posEvents     = WafService::recentPositiveEvents(10);
$auditSize = WafService::auditLogSize();
$eventTotal = WafService::eventCount();
$fmtSize = static function (int $b): string {
    if ($b < 1024) return $b . ' B';
    if ($b < 1048576) return round($b / 1024, 1) . ' KB';
    return round($b / 1048576, 1) . ' MB';
};

$pageTitle   = 'Lockdown';
$currentPage = 'lockdown';
require __DIR__ . '/../includes/layout/header.php';
?>

<?php if ($error !== ''): ?><div class="alert alert-error"><?= e($error) ?></div><?php endif; ?>
<?php if ($notice !== ''): ?><div class="alert alert-success"><?= e($notice) ?></div><?php endif; ?>

<?php
// Summary of the current posture across all three layers.
$engBadge = static function (string $m): string {
    if ($m === 'On')            { return '<span class="pill pill-risk"><i class="bi bi-shield-fill-check"></i> Enforcing</span>'; }
    if ($m === 'DetectionOnly') { return '<span class="pill pill-ok">Detecting (not blocking)</span>'; }
    return '<span class="pill pill-ok">Off</span>';
};
?>
<div class="card" style="margin-bottom:18px;">
    <h3><i class="bi bi-clipboard-check"></i> Firewall status</h3>
    <table style="width:100%; border-collapse:collapse;">
        <tr style="border-bottom:1px solid var(--border);">
            <td style="padding:8px 0;"><strong>Known-bad filter (ModSecurity + OWASP CRS)</strong><br>
                <span class="muted">Blocks recognised attack patterns everywhere except the path exceptions below.</span></td>
            <td style="text-align:right; white-space:nowrap;">
                <?= $engBadge($mode) ?>
                <?php if ($mode === 'On'): ?>
                    <form method="post" action="/admin/lockdown.php" style="display:inline; margin-left:8px;"
                          data-confirm="Stop enforcing the known-bad filter? It will keep logging but will not block. Use this to clear a false positive, then switch it back On." data-confirm-danger>
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="set_mode">
                        <input type="hidden" name="mode" value="DetectionOnly">
                        <button class="btn btn-secondary" type="submit" style="padding:2px 8px; font-size:0.8rem;">Stop enforcing</button>
                    </form>
                <?php elseif ($mode === 'DetectionOnly'): ?>
                    <form method="post" action="/admin/lockdown.php" style="display:inline; margin-left:8px;">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="set_mode">
                        <input type="hidden" name="mode" value="On">
                        <button class="btn btn-secondary" type="submit" style="padding:2px 8px; font-size:0.8rem;">Enforce again</button>
                    </form>
                <?php endif; ?>
            </td>
        </tr>
        <tr style="border-bottom:1px solid var(--border);">
            <td style="padding:8px 0;"><strong>Positive model (allowlist)</strong><br>
                <span class="muted">Allows only known-good paths, methods, and parameters; denies the rest.
                    <?= (int) $posEventCount ?> detection(s) recorded so far.</span></td>
            <td style="text-align:right;"><?= $engBadge($positiveMode) ?></td>
        </tr>
        <tr>
            <td style="padding:8px 0;"><strong>Detection visibility</strong><br>
                <span class="muted">Flagged requests appear under <em>Recent detections</em> below (refreshed on each page load).</span></td>
            <td style="text-align:right;"><span class="pill pill-ok"><?= (int) $eventTotal ?> total</span></td>
        </tr>
    </table>
    <?php if ($mode === 'On' && $positiveMode !== 'On'): ?>
        <p class="muted" style="margin:12px 0 0;"><i class="bi bi-info-circle"></i>
            The known-bad filter <strong>is</strong> enforcing. The positive model is still in detection while you confirm
            it flags no legitimate traffic; switch it On in its card below to block everything outside the allowlist.</p>
    <?php endif; ?>
</div>

<!-- Login protection -->
<div class="card" style="margin-bottom:18px;">
    <h3><i class="bi bi-box-arrow-in-right"></i> Login protection</h3>
    <p class="muted">Throttles failed sign-ins per source IP address to resist password spray and credential stuffing.
        This complements the per account lockout, which alone does not stop one password tried across many accounts.</p>
    <form method="post" action="/admin/lockdown.php" style="display:flex; gap:14px; align-items:end; flex-wrap:wrap;">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="save_login_protection">
        <div class="form-group" style="margin:0;">
            <label for="login_ip_max">Failed sign-ins / IP</label>
            <input class="form-control" type="number" id="login_ip_max" name="login_ip_max" min="3" max="1000"
                   value="<?= e((string) $liMax) ?>" style="width:130px;">
        </div>
        <div class="form-group" style="margin:0;">
            <label for="login_ip_minutes">Block for (minutes)</label>
            <input class="form-control" type="number" id="login_ip_minutes" name="login_ip_minutes" min="1" max="1440"
                   value="<?= e((string) $liMinutes) ?>" style="width:130px;">
        </div>
        <button class="btn" type="submit">Save</button>
    </form>
</div>

<?php require APP_ROOT . '/includes/partials/admin/lockdown-sessions.php'; ?>
<?php require APP_ROOT . '/includes/partials/admin/lockdown-activity.php'; ?>

<!-- Signup enumeration protection -->
<div class="card" style="margin-bottom:18px;">
    <h3><i class="bi bi-person-lock"></i> Signup protection</h3>
    <p class="muted">Counts how many <strong>different</strong> email addresses one IP tries in an hour and blocks it
        (with an escalating backoff) once it exceeds the limit. This stops enumeration sweeps while a real person
        retrying their own address, even with typos, is never affected. On by default.</p>
    <form method="post" action="/admin/lockdown.php" style="display:flex; gap:14px; align-items:end; flex-wrap:wrap;">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="save_signup_enum">
        <label style="font-weight:normal;">
            <input type="checkbox" name="enum_enabled" value="1" <?= $enumEnabled ? 'checked' : '' ?>> Enabled
        </label>
        <div class="form-group" style="margin:0;">
            <label for="enum_max">Distinct emails / IP / hour</label>
            <input class="form-control" type="number" id="enum_max" name="enum_max" min="1" max="1000"
                   value="<?= e((string) $enumMax) ?>" style="width:130px;">
        </div>
        <div class="form-group" style="margin:0;">
            <label for="enum_minutes">Initial block (minutes)</label>
            <input class="form-control" type="number" id="enum_minutes" name="enum_minutes" min="1" max="1440"
                   value="<?= e((string) $enumMinutes) ?>" style="width:130px;">
            <span class="muted" style="font-size:0.8rem;">doubles on repeat</span>
        </div>
        <button class="btn" type="submit">Save</button>
    </form>
</div>

<!-- Bot protection (Turnstile) -->
<div class="card" style="margin-bottom:18px;">
    <h3><i class="bi bi-robot"></i> Bot protection (Cloudflare Turnstile)</h3>
    <p class="muted">Adds a privacy-friendly CAPTCHA challenge to the <strong>signup</strong> and
        <strong>forgot-password</strong> forms, verified server-side. Create a Turnstile widget in your Cloudflare
        dashboard, then paste its site key and secret key here. Off until both keys are set.</p>
    <form method="post" action="/admin/lockdown.php">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="save_turnstile">
        <label style="display:block; font-weight:normal; margin-bottom:8px;">
            <input type="checkbox" name="ts_enabled" value="1" <?= $tsEnabled ? 'checked' : '' ?>> Enabled
        </label>
        <div class="form-group"><label for="ts_site_key">Site key</label>
            <input class="form-control" type="text" id="ts_site_key" name="ts_site_key"
                   value="<?= e($tsSiteKey) ?>" placeholder="0x4AAAAAAA..."></div>
        <div class="form-group"><label for="ts_secret_key">Secret key</label>
            <input class="form-control" type="password" id="ts_secret_key" name="ts_secret_key" autocomplete="new-password"
                   placeholder="<?= $tsHasSecret ? 'Stored — leave blank to keep' : '0x4AAAAAAA...' ?>">
            <p class="muted" style="font-size:0.85rem; margin:4px 0 0;">Stored encrypted. Leave blank to keep the current secret.</p></div>
        <button class="btn" type="submit">Save</button>
    </form>
</div>

<!-- Password policy -->
<div class="card" style="margin-bottom:18px;">
    <h3><i class="bi bi-key"></i> Password policy</h3>
    <p class="muted">Length plus breach screening (no forced complexity rules, per current NIST guidance). Common and
        known-breached passwords are always rejected; the breach lookup uses HaveIBeenPwned via k-anonymity, so no
        password ever leaves the server.</p>
    <form method="post" action="/admin/lockdown.php" style="display:flex; gap:14px; align-items:end; flex-wrap:wrap;">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="save_password_policy">
        <div class="form-group" style="margin:0;">
            <label for="min_length">Minimum length</label>
            <input class="form-control" type="number" id="min_length" name="min_length" min="8" max="128"
                   value="<?= e((string) $pwMinLength) ?>" style="width:130px;">
        </div>
        <label style="font-weight:normal;">
            <input type="checkbox" name="hibp" value="1" <?= $pwHibp ? 'checked' : '' ?>> Reject breached passwords (HaveIBeenPwned)
        </label>
        <hr style="width:100%; border:0; border-top:1px solid var(--border); margin:6px 0;">
        <label style="font-weight:normal;">
            <input type="checkbox" name="pwreset_enabled" value="1" <?= $prEnabled ? 'checked' : '' ?>> Allow self-service password reset
        </label>
        <div class="form-group" style="margin:0;">
            <label for="pwreset_ip_max">Reset requests / IP / 15 min</label>
            <input class="form-control" type="number" id="pwreset_ip_max" name="pwreset_ip_max" min="1" max="100"
                   value="<?= e((string) $prIpMax) ?>" style="width:130px;">
        </div>
        <div class="form-group" style="margin:0;">
            <label for="pwreset_email_max">Reset requests / email / 15 min</label>
            <input class="form-control" type="number" id="pwreset_email_max" name="pwreset_email_max" min="1" max="100"
                   value="<?= e((string) $prEmailMax) ?>" style="width:130px;">
        </div>
        <div class="form-group" style="margin:0;">
            <label for="pwreset_ttl_minutes">Reset link expires (minutes)</label>
            <input class="form-control" type="number" id="pwreset_ttl_minutes" name="pwreset_ttl_minutes" min="5" max="4320"
                   value="<?= e((string) $prTtlMinutes) ?>" style="width:130px;">
        </div>
        <button class="btn" type="submit">Save</button>
    </form>
</div>

<!-- Login & account alerts -->
<div class="card" style="margin-bottom:18px;">
    <h3><i class="bi bi-bell"></i> Login &amp; account alerts</h3>
    <p class="muted">Email notifications and the two-factor prompt. Alerts go to the user's login email and personal email.</p>
    <form method="post" action="/admin/lockdown.php">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="save_auth_alerts">
        <label style="display:block; font-weight:normal; margin:4px 0;">
            <input type="checkbox" name="new_device" value="1" <?= $alNewDevice ? 'checked' : '' ?>>
            Email the user when their account signs in from a new IP address
        </label>
        <label style="display:block; font-weight:normal; margin:4px 0;">
            <input type="checkbox" name="pw_change" value="1" <?= $alPwChange ? 'checked' : '' ?>>
            Email the user when their password is changed
        </label>
        <label style="display:block; font-weight:normal; margin:4px 0;">
            <input type="checkbox" name="totp_nag" value="1" <?= $alTotpNag ? 'checked' : '' ?>>
            Prompt local-account users to set up two-factor authentication
        </label>
        <button class="btn" type="submit" style="margin-top:8px;">Save</button>
    </form>
</div>

<!-- Engine mode -->
<div class="card" style="margin-bottom:18px;">
    <h3><i class="bi bi-shield-lock"></i> Firewall engine</h3>
    <p class="muted">ModSecurity with the OWASP Core Rule Set. Start in <strong>Detection only</strong>, review what
        it would block, whitelist any false positives, then switch to <strong>On</strong> to enforce.</p>
    <form method="post" action="/admin/lockdown.php" style="display:flex; gap:10px; align-items:end; flex-wrap:wrap;">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="set_mode">
        <div class="form-group" style="margin:0;">
            <label for="mode">Mode</label>
            <select class="form-control" id="mode" name="mode">
                <?php foreach (WafService::MODES as $val => $label): ?>
                    <option value="<?= e($val) ?>" <?= $mode === $val ? 'selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <button class="btn" type="submit">Save mode</button>
    </form>
    <p style="margin-top:12px;">
        <span class="muted">Reload status:</span>
        <?php if ($status['pending']): ?>
            <span><i class="bi bi-hourglass-split"></i> reload pending</span>
        <?php elseif ($status['state'] === 'ok'): ?>
            <span style="color:var(--success);"><i class="bi bi-check-circle"></i> applied</span>
        <?php elseif ($status['state'] === 'error'): ?>
            <span style="color:#b02a1f;"><i class="bi bi-exclamation-triangle"></i> config error (not applied)</span>
        <?php else: ?>
            <span class="muted">unknown</span>
        <?php endif; ?>
        <form method="post" action="/admin/lockdown.php" style="display:inline; margin-left:10px;">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="regenerate">
            <button class="btn btn-secondary" type="submit"><i class="bi bi-arrow-repeat"></i> Regenerate and reload</button>
        </form>
    </p>
    <?php if ($status['state'] === 'error' && $status['detail'] !== ''): ?>
        <pre style="white-space:pre-wrap; font-size:0.8rem; color:#b02a1f;"><?= e($status['detail']) ?></pre>
    <?php endif; ?>
</div>

<!-- Positive security model (allowlist) -->
<?php $activeAllow = count(array_filter($allowlist, static fn ($a) => (int) $a['is_active'] === 1)); ?>
<div class="card" style="margin-bottom:18px;">
    <h3><i class="bi bi-shield-check"></i> Positive security model (allowlist)</h3>
    <p class="muted">
        The engine and CRS above block <em>known-bad</em> patterns. This layer is the inverse: it allows only the
        application's <em>known-good</em> requests and blocks everything else &mdash; unknown paths, unexpected methods,
        and unexpected parameters. Build it by learning from real usage, run it in <strong>Detection only</strong>
        until no legitimate request is flagged, then switch it <strong>On</strong> to enforce.
    </p>

    <!-- Step 1: learn -->
    <div style="border:1px solid var(--border); border-radius:var(--radius); padding:12px; margin-bottom:12px;">
        <strong>1. Learn from usage</strong>
        <p class="muted" style="margin:6px 0;">
            While learning is on, every request's shape (path, method, parameter names) is recorded. Turn it on, use the
            app normally across the roles you support, then rebuild the allowlist.
            Learning log: <?= e($fmtSize($learnSize)) ?>.
        </p>
        <div style="display:flex; gap:10px; flex-wrap:wrap; align-items:center;">
            <form method="post" action="/admin/lockdown.php" style="display:inline;">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="toggle_learn">
                <input type="hidden" name="learn" value="<?= $learnOn ? '0' : '1' ?>">
                <button class="btn <?= $learnOn ? 'btn-secondary' : '' ?>" type="submit">
                    <?= $learnOn ? 'Stop learning' : 'Start learning' ?>
                </button>
            </form>
            <span class="muted"><?= $learnOn ? '<i class="bi bi-record-circle"></i> learning is ON' : 'learning is off' ?></span>
            <form method="post" action="/admin/lockdown.php" style="display:inline;">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="rebuild_allowlist">
                <button class="btn btn-secondary" type="submit"><i class="bi bi-arrow-repeat"></i> Rebuild allowlist from learning</button>
            </form>
            <form method="post" action="/admin/lockdown.php" style="display:inline;"
                  data-confirm="Clear the learning log? The current allowlist is unaffected." data-confirm-title="Clear learning log" data-confirm-button="Clear">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="clear_learn_log">
                <button class="btn btn-secondary" type="submit">Clear log</button>
            </form>
        </div>
    </div>

    <!-- Step 2: enforce -->
    <form method="post" action="/admin/lockdown.php" style="display:flex; gap:10px; align-items:end; flex-wrap:wrap;"
          data-confirm="Change the positive-model mode? Turning it On blocks any request outside the learned allowlist. Make sure Detection only showed no legitimate hits first."
          data-confirm-title="Change positive-model mode" data-confirm-button="Apply">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="set_positive_mode">
        <div class="form-group" style="margin:0;">
            <label for="positive_mode">2. Mode (<?= (int) $activeAllow ?> allowlist entries)</label>
            <select class="form-control" id="positive_mode" name="positive_mode">
                <?php foreach (WafService::POSITIVE_MODES as $val => $label): ?>
                    <option value="<?= e($val) ?>" <?= $positiveMode === $val ? 'selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <button class="btn" type="submit">Save</button>
    </form>
    <?php if ($positiveMode === 'DetectionOnly'): ?>
        <p class="muted" style="margin-top:10px;"><i class="bi bi-info-circle"></i>
            Detecting. Watch the detection events below for any <code>LMS positive model</code> message on a legitimate
            request; if you see one, use the app so it is learned, rebuild, and re-check before enforcing.</p>
    <?php elseif ($positiveMode === 'On'): ?>
        <p style="margin-top:10px; color:var(--success);"><i class="bi bi-check-circle"></i> Enforcing: requests outside the allowlist are blocked with 403.</p>
    <?php endif; ?>

    <?php if ($positiveMode !== 'Off'): ?>
        <div style="border:1px solid var(--border); border-radius:var(--radius); padding:12px; margin-top:12px;">
            <strong>Positive-model detections: <?= (int) $posEventCount ?></strong>
            <?php if ($posEvents === []): ?>
                <p class="muted" style="margin:6px 0 0;">
                    None yet &mdash; all traffic so far matched the allowlist. To confirm it is live, visit a path that is
                    not part of the app (for example <code>/admin/nope.php</code> or <code>/wp-login.php</code>) in another
                    tab, then reload this page: it should appear here
                    <?= $positiveMode === 'On' ? 'and return 403' : '(logged only, since the model is in detection)' ?>.
                </p>
            <?php else: ?>
                <table style="width:100%; border-collapse:collapse; font-size:0.82rem; margin-top:8px;">
                    <tr style="text-align:left; border-bottom:1px solid var(--border);"><th>When</th><th>Path</th><th>Reason</th></tr>
                    <?php foreach ($posEvents as $ev): ?>
                        <tr style="border-bottom:1px solid #eee;">
                            <td class="muted" style="white-space:nowrap;"><?= e((string) $ev['event_time']) ?></td>
                            <td style="font-family:Consolas,monospace;"><?= e((string) $ev['uri']) ?></td>
                            <td><?= e(str_replace('LMS positive model: ', '', (string) $ev['message'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </table>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <details style="margin-top:12px;">
        <summary style="cursor:pointer; font-weight:600;">Allowlisted routes (<?= count($allowlist) ?>)</summary>
        <div style="overflow-x:auto; margin-top:10px;">
        <table style="width:100%; border-collapse:collapse; font-size:0.85rem;">
            <tr style="text-align:left; border-bottom:2px solid var(--border);">
                <th>Path</th><th>Match</th><th>Methods</th><th>Allowed params</th><th>Source</th><th></th>
            </tr>
            <?php foreach ($allowlist as $a): ?>
                <tr style="border-bottom:1px solid #eee; <?= (int) $a['is_active'] !== 1 ? 'opacity:0.5;' : '' ?>">
                    <td style="font-family:Consolas,monospace;"><?= e((string) $a['path']) ?></td>
                    <td><?= e((string) $a['match_type']) ?></td>
                    <td><?= e((string) $a['methods']) ?></td>
                    <td style="font-family:Consolas,monospace; font-size:0.8rem;"><?= e((string) ($a['check_params'] ? $a['params'] : '(not checked)')) ?></td>
                    <td><?= e((string) $a['source']) ?></td>
                    <td style="text-align:right; white-space:nowrap;">
                        <form method="post" action="/admin/lockdown.php" style="display:inline;">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="toggle_allow">
                            <input type="hidden" name="id" value="<?= (int) $a['id'] ?>">
                            <input type="hidden" name="active" value="<?= (int) $a['is_active'] === 1 ? '0' : '1' ?>">
                            <button class="btn btn-secondary btn-sm" type="submit"><?= (int) $a['is_active'] === 1 ? 'Disable' : 'Enable' ?></button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
        </table>
        </div>
    </details>
</div>

<!-- Path whitelist -->
<div class="card" style="margin-bottom:18px;">
    <h3><i class="bi bi-signpost-split"></i> Path rules (known-bad filter exceptions)</h3>
    <p class="muted">These are <strong>exceptions</strong> to the known-bad filter above, not enforcement rules. Each one
        <em>relaxes</em> the CRS on a specific path &mdash; for example, rich-content editors (lessons, branding) that
        would otherwise trigger false positives are kept in detection-only here. So "detect only" in the Effect column
        means the CRS does not block <em>on that path</em>; everywhere else it still enforces. Seeded defaults cannot be
        deleted, only disabled.</p>
    <form method="post" action="/admin/lockdown.php" style="display:flex; gap:8px; align-items:end; flex-wrap:wrap; margin-bottom:14px;">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="add_whitelist">
        <div class="form-group" style="margin:0;"><label>Match</label>
            <select class="form-control" name="match_type">
                <option value="beginsWith">begins with</option>
                <option value="contains">contains</option>
                <option value="streq">equals</option>
                <option value="rx">regex</option>
            </select>
        </div>
        <div class="form-group" style="margin:0; flex:1; min-width:180px;"><label>Path</label>
            <input class="form-control" type="text" name="uri" placeholder="/courses/edit.php" required>
        </div>
        <div class="form-group" style="margin:0;"><label>Action</label>
            <select class="form-control" name="directive">
                <option value="ctl:ruleEngine=DetectionOnly">detect only</option>
                <option value="ctl:ruleEngine=Off">trust (skip rules)</option>
            </select>
        </div>
        <div class="form-group" style="margin:0; flex:1; min-width:140px;"><label>Note</label>
            <input class="form-control" type="text" name="description" placeholder="optional">
        </div>
        <button class="btn" type="submit">Add</button>
    </form>
    <div style="overflow-x:auto;">
    <table class="table" style="width:100%;">
        <thead><tr><th>ID</th><th>Match</th><th>Path</th><th>Effect on this path</th><th>Source</th><th>Active</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($whitelist as $r): ?>
            <tr>
                <td><?= e((string) $r['rule_id']) ?></td>
                <td><?= e($r['match_type']) ?></td>
                <td><code><?= e($r['uri']) ?></code><?php if (($r['description'] ?? '') !== ''): ?><div class="muted" style="font-size:0.8rem;"><?= e($r['description']) ?></div><?php endif; ?></td>
                <td class="muted"><?php
                    $d = str_replace('ctl:ruleEngine=', '', (string) $r['directive']);
                    echo e($d === 'DetectionOnly' ? 'CRS detect-only (does not block here)'
                        : ($d === 'Off' ? 'CRS off (fully trusted)' : $d));
                ?></td>
                <td><?= e($r['source']) ?></td>
                <td>
                    <form method="post" action="/admin/lockdown.php" style="display:inline;">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="toggle_whitelist">
                        <input type="hidden" name="id" value="<?= e((string) $r['id']) ?>">
                        <input type="hidden" name="active" value="<?= (int) $r['is_active'] === 1 ? '0' : '1' ?>">
                        <button type="submit" style="background:none;border:0;cursor:pointer;color:<?= (int) $r['is_active'] === 1 ? 'var(--success)' : 'var(--muted)' ?>;">
                            <i class="bi <?= (int) $r['is_active'] === 1 ? 'bi-toggle-on' : 'bi-toggle-off' ?>"></i>
                        </button>
                    </form>
                </td>
                <td style="text-align:right;">
                    <?php if ($r['source'] !== 'default'): ?>
                        <form method="post" action="/admin/lockdown.php" style="display:inline;"
                              data-confirm="Delete this rule?" data-confirm-danger>
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="delete_whitelist">
                            <input type="hidden" name="id" value="<?= e((string) $r['id']) ?>">
                            <button type="submit" style="background:none;border:0;cursor:pointer;color:#b02a1f;"><i class="bi bi-trash"></i></button>
                        </form>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
</div>

<!-- IP rules -->
<div class="card" style="margin-bottom:18px;">
    <h3><i class="bi bi-hdd-network"></i> IP rules</h3>
    <p class="muted">Allow trusted addresses to bypass the firewall, or block abusive ones. Blocks take effect when the
        engine is On.</p>
    <form method="post" action="/admin/lockdown.php" style="display:flex; gap:8px; align-items:end; flex-wrap:wrap; margin-bottom:14px;">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="add_ip">
        <div class="form-group" style="margin:0;"><label>IP or CIDR</label>
            <input class="form-control" type="text" name="ip" placeholder="203.0.113.4 or 10.0.0.0/8" required>
        </div>
        <div class="form-group" style="margin:0;"><label>Mode</label>
            <select class="form-control" name="mode">
                <option value="block">block</option>
                <option value="allow">allow (trust)</option>
            </select>
        </div>
        <div class="form-group" style="margin:0; flex:1; min-width:140px;"><label>Label</label>
            <input class="form-control" type="text" name="label" placeholder="optional">
        </div>
        <button class="btn" type="submit">Add</button>
    </form>
    <?php if ($ipRules === []): ?>
        <p class="muted">No IP rules.</p>
    <?php else: ?>
        <div style="overflow-x:auto;">
        <table class="table" style="width:100%;">
            <thead><tr><th>IP</th><th>Mode</th><th>Label</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($ipRules as $r): ?>
                <tr>
                    <td><code><?= e($r['ip']) ?></code></td>
                    <td><?= $r['mode'] === 'allow' ? '<span style="color:var(--success);">allow</span>' : '<span style="color:#b02a1f;">block</span>' ?></td>
                    <td class="muted"><?= e((string) ($r['label'] ?? '')) ?></td>
                    <td style="text-align:right;">
                        <form method="post" action="/admin/lockdown.php" style="display:inline;">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="delete_ip">
                            <input type="hidden" name="id" value="<?= e((string) $r['id']) ?>">
                            <button type="submit" style="background:none;border:0;cursor:pointer;color:#b02a1f;"><i class="bi bi-trash"></i></button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    <?php endif; ?>
</div>

<!-- Learn from smoke test -->
<div class="card" style="margin-bottom:18px;">
    <h3><i class="bi bi-mortarboard"></i> Learn from traffic</h3>
    <p class="muted">While in detection-only, exercise the app (a smoke test), then ingest the audit log to see what the
        rules would have blocked. Promote any legitimate pattern to a whitelist rule before enforcing.
        Raw audit log on disk: <strong><?= e($fmtSize($auditSize)) ?></strong>.</p>
    <div style="display:flex; gap:8px; flex-wrap:wrap; margin-bottom:12px; align-items:center;">
        <form method="post" action="/admin/lockdown.php">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="learn">
            <button class="btn btn-secondary" type="submit"><i class="bi bi-arrow-down-circle"></i> Ingest audit log</button>
        </form>
        <a class="btn btn-secondary" href="/admin/lockdown.php?export=audit"><i class="bi bi-download"></i> Export audit log (JSON)</a>
        <form method="post" action="/admin/lockdown.php"
              data-confirm="Clear the raw ModSecurity audit log on disk? This does not remove already-ingested detections." data-confirm-danger>
            <?= csrfField() ?>
            <input type="hidden" name="action" value="flush_audit">
            <button class="btn btn-secondary" type="submit"><i class="bi bi-eraser"></i> Flush audit log</button>
        </form>
        <?php if ($learned !== []): ?>
            <form method="post" action="/admin/lockdown.php"
                  data-confirm="Clear all learned patterns?" data-confirm-danger>
                <?= csrfField() ?>
                <input type="hidden" name="action" value="clear_learned">
                <button class="btn btn-secondary" type="submit"><i class="bi bi-x-circle"></i> Clear learned</button>
            </form>
        <?php endif; ?>
    </div>
    <?php if ($learned === []): ?>
        <p class="muted">No learned patterns yet.</p>
    <?php else: ?>
        <div style="overflow-x:auto;">
        <table class="table" style="width:100%;">
            <thead><tr><th>Path</th><th>Method</th><th>Rule</th><th>Hits</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($learned as $p): ?>
                <tr>
                    <td><code><?= e(mb_strimwidth((string) $p['uri'], 0, 70, '...')) ?></code></td>
                    <td class="muted"><?= e((string) $p['method']) ?></td>
                    <td class="muted"><?= e((string) ($p['rule_id'] ?? '')) ?></td>
                    <td><?= e((string) $p['hits']) ?></td>
                    <td style="text-align:right;">
                        <?php if ((int) $p['promoted'] === 1): ?>
                            <span class="muted">promoted</span>
                        <?php else: ?>
                            <form method="post" action="/admin/lockdown.php" style="display:inline;">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="promote_learned">
                                <input type="hidden" name="id" value="<?= e((string) $p['id']) ?>">
                                <button class="btn btn-secondary" type="submit">Whitelist</button>
                            </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    <?php endif; ?>
</div>

<!-- Recent detections -->
<div class="card">
    <h3><i class="bi bi-activity"></i> Recent detections</h3>
    <?php if ($events === []): ?>
        <p class="muted">No detections recorded. Ingest the audit log after a smoke test to populate this.</p>
    <?php else: ?>
        <div style="display:flex; gap:8px; flex-wrap:wrap; margin-bottom:12px; align-items:center;">
            <span class="muted"><?= e((string) $eventTotal) ?> event(s) recorded<?= $eventTotal > count($events) ? ', showing latest ' . count($events) : '' ?>.</span>
            <a class="btn btn-secondary" href="/admin/lockdown.php?export=events"><i class="bi bi-filetype-csv"></i> Export CSV</a>
            <form method="post" action="/admin/lockdown.php"
                  data-confirm="Clear all recorded detection events?" data-confirm-danger>
                <?= csrfField() ?>
                <input type="hidden" name="action" value="clear_events">
                <button class="btn btn-secondary" type="submit"><i class="bi bi-x-circle"></i> Clear events</button>
            </form>
        </div>
        <div style="overflow-x:auto;">
        <table class="table" style="width:100%;">
            <thead><tr><th>Time</th><th>IP</th><th>Path</th><th>Rule</th><th>Message</th></tr></thead>
            <tbody>
            <?php foreach ($events as $ev): ?>
                <tr>
                    <td class="muted"><?= e(date('j M H:i', strtotime((string) $ev['event_time']))) ?></td>
                    <td><?= e((string) ($ev['client_ip'] ?? '')) ?></td>
                    <td><code><?= e(mb_strimwidth((string) ($ev['uri'] ?? ''), 0, 50, '...')) ?></code></td>
                    <td class="muted"><?= e((string) ($ev['rule_id'] ?? '')) ?></td>
                    <td class="muted"><?= e(mb_strimwidth((string) ($ev['message'] ?? ''), 0, 60, '...')) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    <?php endif; ?>
</div>

<?php require __DIR__ . '/../includes/layout/footer.php'; ?>
