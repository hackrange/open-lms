<?php
/**
 * Email integration: SMTP configuration and a test send.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Acl;
use Lms\Security;
use Lms\MailService;
use Lms\MailQueue;
use Lms\Settings;

$actor   = Acl::requirePermission('email.manage');
$actorId = (int) $actor['id'];

$error  = '';
$notice = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Security::requireCsrf();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'save_config') {
        MailService::save($actorId, [
            'email_enabled' => $_POST['email_enabled'] ?? null,
            'method'        => $_POST['method'] ?? 'smtp',
            'from_name'     => $_POST['from_name'] ?? '',
            'from_email'    => $_POST['from_email'] ?? '',
            'host'          => $_POST['host'] ?? '',
            'port'          => $_POST['port'] ?? '',
            'encryption'    => $_POST['encryption'] ?? 'none',
            'username'      => $_POST['username'] ?? '',
            'password'      => $_POST['password'] ?? '',
            'ms_tenant_id'  => $_POST['ms_tenant_id'] ?? '',
            'ms_client_id'  => $_POST['ms_client_id'] ?? '',
            'ms_secret'     => $_POST['ms_secret'] ?? '',
            'ms_sender'     => $_POST['ms_sender'] ?? '',
        ]);
        $fromIn = trim((string) ($_POST['from_email'] ?? ''));
        if ($fromIn !== '' && !filter_var($fromIn, FILTER_VALIDATE_EMAIL)) {
            $error = 'The From address is not a valid email address. It was not changed; the other settings were saved.';
        } else {
            $notice = 'Email settings saved.';
        }
    }

    if ($action === 'send_test') {
        $r = MailService::sendTest(trim((string) ($_POST['recipient'] ?? '')));
        $r['status'] === 'ok' ? $notice = $r['message'] : $error = $r['message'];
    }

    if ($action === 'save_notifications') {
        Settings::set('notifications_enabled', !empty($_POST['notifications_enabled']) ? '1' : '0');
        // Only an http(s) address may become the base of emailed links.
        $baseIn = rtrim(trim((string) ($_POST['app_base_url'] ?? '')), '/');
        if ($baseIn === '' || (preg_match('#^https?://[A-Za-z0-9.\-]+(:\d{1,5})?(/[A-Za-z0-9._~/\-]*)?$#', $baseIn) && strlen($baseIn) <= 255)) {
            Settings::set('app_base_url', $baseIn);
        } else {
            $error = 'The site address must start with http:// or https:// and contain only a host name and path. It was not changed.';
        }
        Settings::set('reminders_enabled', !empty($_POST['reminders_enabled']) ? '1' : '0');
        $days = (int) ($_POST['reminder_inactive_days'] ?? 3);
        Settings::set('reminder_inactive_days', (string) max(1, min(365, $days)));
        $hour = (int) ($_POST['reminder_hour'] ?? 13);
        Settings::set('reminder_hour', (string) max(0, min(23, $hour)));
        Settings::set('signup_admin_notify', !empty($_POST['signup_admin_notify']) ? '1' : '0');
        Settings::set('signup_notify_email', trim((string) ($_POST['signup_notify_email'] ?? '')));
        Settings::set('access_request_notify_email', trim((string) ($_POST['access_request_notify_email'] ?? '')));
        $notice = 'Notification settings saved.';
    }
}

$c = MailService::config();

$notifEnabled    = Settings::get('notifications_enabled', '1') === '1';
$baseUrl         = (string) Settings::get('app_base_url', '');
$remindersOn     = Settings::get('reminders_enabled', '0') === '1';
$reminderDays    = (int) Settings::get('reminder_inactive_days', '3');
$reminderHour    = (int) Settings::get('reminder_hour', '13');
$signupNotify    = Settings::get('signup_admin_notify', '0') === '1';
$signupNotifyTo  = (string) Settings::get('signup_notify_email', '');
$accessReqNotify = (string) Settings::get('access_request_notify_email', '');
$pendingEmails   = MailQueue::pendingCount();

$pageTitle   = 'Email';
$currentPage = 'email';
require __DIR__ . '/../includes/layout/header.php';
?>

<?php if ($error !== ''): ?><div class="alert alert-error"><?= e($error) ?></div><?php endif; ?>
<?php if ($notice !== ''): ?><div class="alert alert-success"><?= e($notice) ?></div><?php endif; ?>

<div class="card" style="margin-bottom:18px;">
    <h3><i class="bi bi-envelope-gear"></i> Email configuration</h3>
    <p class="muted">Outbound email for account verification, notifications, and password resets.</p>
    <form method="post" action="/admin/email.php">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="save_config">
        <div class="form-group">
            <label style="font-weight:normal;">
                <input type="checkbox" name="email_enabled" value="1" <?= $c['enabled'] === '1' ? 'checked' : '' ?>>
                Enable outbound email
            </label>
            <p class="muted" style="margin-top:4px;">When disabled, messages are written to the server log instead of sent.</p>
        </div>

        <div class="card-grid">
            <div class="form-group"><label for="method">Transport method</label>
                <select class="form-control" id="method" name="method">
                    <?php foreach (MailService::METHODS as $val => $label): ?>
                        <option value="<?= e($val) ?>" <?= $c['method'] === $val ? 'selected' : '' ?>><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
                <p class="muted" style="margin-top:4px;">Fill in the section for the method you select below.</p>
            </div>
            <div class="form-group"><label for="from_name">From name</label>
                <input class="form-control" type="text" id="from_name" name="from_name" value="<?= e($c['from_name']) ?>"></div>
        </div>

        <div class="form-group"><label for="from_email">From address</label>
            <input class="form-control" type="email" id="from_email" name="from_email" value="<?= e($c['from_email']) ?>"></div>

        <fieldset class="method-section" data-method="smtp" style="border:1px solid var(--border); border-radius:var(--radius); padding:12px 16px; margin:12px 0;">
            <legend style="padding:0 6px; font-size:0.9rem;">SMTP</legend>
        <div class="card-grid">
            <div class="form-group"><label for="host">SMTP host</label>
                <input class="form-control" type="text" id="host" name="host" value="<?= e($c['host']) ?>"></div>
            <div class="form-group"><label for="port">SMTP port</label>
                <input class="form-control" type="number" id="port" name="port" min="1" max="65535" value="<?= e($c['port']) ?>"></div>
        </div>

        <div class="card-grid">
            <div class="form-group"><label for="encryption">Encryption</label>
                <select class="form-control" id="encryption" name="encryption">
                    <?php foreach (MailService::ENCRYPTION_MODES as $val => $label): ?>
                        <option value="<?= e($val) ?>" <?= $c['encryption'] === $val ? 'selected' : '' ?>><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
                <p class="muted" style="margin-top:4px;">Use STARTTLS with port 587, or SSL/TLS with port 465.</p>
            </div>
            <div class="form-group"><label for="username">SMTP username (optional)</label>
                <input class="form-control" type="text" id="username" name="username" value="<?= e($c['username']) ?>" autocomplete="off"></div>
        </div>

        <div class="form-group"><label for="password">SMTP password</label>
            <input class="form-control" type="password" id="password" name="password" autocomplete="new-password"
                   placeholder="<?= $c['password'] !== '' ? 'Leave blank to keep the current password' : 'Password for the SMTP account' ?>">
        </div>
        </fieldset>

        <fieldset class="method-section" data-method="microsoft_graph" style="border:1px solid var(--border); border-radius:var(--radius); padding:12px 16px; margin:12px 0;">
            <legend style="padding:0 6px; font-size:0.9rem;">Microsoft 365 (Graph API)</legend>
            <p class="muted">Register an Azure AD app with the <code>Mail.Send</code> application permission (admin consented).</p>
            <div class="card-grid">
                <div class="form-group"><label for="ms_tenant_id">Directory (tenant) ID</label>
                    <input class="form-control" type="text" id="ms_tenant_id" name="ms_tenant_id" value="<?= e($c['ms_tenant_id']) ?>"></div>
                <div class="form-group"><label for="ms_client_id">Application (client) ID</label>
                    <input class="form-control" type="text" id="ms_client_id" name="ms_client_id" value="<?= e($c['ms_client_id']) ?>"></div>
            </div>
            <div class="card-grid">
                <div class="form-group"><label for="ms_sender">Sender mailbox</label>
                    <input class="form-control" type="email" id="ms_sender" name="ms_sender" value="<?= e($c['ms_sender']) ?>" placeholder="no-reply@your-domain.com"></div>
                <div class="form-group"><label for="ms_secret">Client secret</label>
                    <input class="form-control" type="password" id="ms_secret" name="ms_secret" autocomplete="new-password"
                           placeholder="<?= $c['ms_secret'] !== '' ? 'Leave blank to keep the current secret' : 'Client secret value' ?>"></div>
            </div>
        </fieldset>

        <button class="btn" type="submit"><i class="bi bi-save"></i> Save settings</button>
    </form>
</div>

<script nonce="<?= e(cspNonce()) ?>">
(function () {
    var select = document.getElementById('method');
    if (!select) { return; }
    function sync() {
        var chosen = select.value;
        var sections = document.querySelectorAll('.method-section');
        Array.prototype.forEach.call(sections, function (s) {
            s.style.display = (s.getAttribute('data-method') === chosen) ? '' : 'none';
        });
    }
    select.addEventListener('change', sync);
    sync();
})();
</script>

<div class="card" style="margin-bottom:18px;">
    <h3><i class="bi bi-bell"></i> Notifications and reminders</h3>
    <p class="muted">Transactional emails (enrollment, completion) and optional learner reminders.
        Messages are queued and delivered by the background worker.
        <?php if ($pendingEmails > 0): ?>
            <strong><?= e((string) $pendingEmails) ?></strong> message(s) waiting in the queue.
        <?php endif; ?>
    </p>
    <form method="post" action="/admin/email.php">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="save_notifications">
        <div class="form-group">
            <label style="font-weight:normal;">
                <input type="checkbox" name="notifications_enabled" value="1" <?= $notifEnabled ? 'checked' : '' ?>>
                Send transactional notifications (enrollment and course completion)
            </label>
        </div>
        <div class="form-group">
            <label for="app_base_url">Site URL for email links</label>
            <input class="form-control" type="url" id="app_base_url" name="app_base_url"
                   value="<?= e($baseUrl) ?>" placeholder="https://lms.your-domain.com">
            <p class="muted" style="margin-top:4px;">Used to build links in emails. Leave blank to use the site address from the configuration file.</p>
        </div>
        <div class="form-group">
            <label style="font-weight:normal;">
                <input type="checkbox" name="signup_admin_notify" value="1" <?= $signupNotify ? 'checked' : '' ?>>
                Email administrators when a new user signs up
            </label>
        </div>
        <div class="form-group">
            <label for="signup_notify_email">Signup alert recipients</label>
            <input class="form-control" type="text" id="signup_notify_email" name="signup_notify_email"
                   value="<?= e($signupNotifyTo) ?>" placeholder="admin@your-domain.com, team@your-domain.com">
            <p class="muted" style="margin-top:4px;">Comma-separated addresses for the signup alert. Leave blank to notify every active administrator.</p>
        </div>
        <div class="form-group">
            <label for="access_request_notify_email">Course access request recipients</label>
            <input class="form-control" type="text" id="access_request_notify_email" name="access_request_notify_email"
                   value="<?= e($accessReqNotify) ?>" placeholder="admissions@your-domain.com">
            <p class="muted" style="margin-top:4px;">Comma-separated addresses that receive the application survey when a
                student requests access to an invitation-only course. Leave blank to fall back to the signup alert list.</p>
        </div>
        <div class="form-group">
            <label style="font-weight:normal;">
                <input type="checkbox" name="reminders_enabled" value="1" <?= $remindersOn ? 'checked' : '' ?>>
                Send daily reminders to learners with unfinished courses
            </label>
        </div>
        <div class="card-grid">
            <div class="form-group"><label for="reminder_inactive_days">Remind after inactivity (days)</label>
                <input class="form-control" type="number" id="reminder_inactive_days" name="reminder_inactive_days"
                       min="1" max="365" value="<?= e((string) $reminderDays) ?>"></div>
            <div class="form-group"><label for="reminder_hour">Reminder hour (0-23, <?= e(date_default_timezone_get()) ?>)</label>
                <input class="form-control" type="number" id="reminder_hour" name="reminder_hour"
                       min="0" max="23" value="<?= e((string) $reminderHour) ?>"></div>
        </div>
        <button class="btn" type="submit"><i class="bi bi-save"></i> Save notification settings</button>
    </form>
</div>

<div class="card">
    <h3><i class="bi bi-send"></i> Send a test email</h3>
    <p class="muted">Uses the settings above, whether or not outbound email is enabled.</p>
    <form method="post" action="/admin/email.php" style="display:flex; gap:8px; align-items:end;">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="send_test">
        <div class="form-group" style="flex:1; margin:0;">
            <input class="form-control" type="email" name="recipient" placeholder="you@example.com" required>
        </div>
        <button class="btn btn-secondary" type="submit">Send test</button>
    </form>
</div>

<?php require __DIR__ . '/../includes/layout/footer.php'; ?>
