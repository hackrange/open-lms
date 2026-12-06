<?php
/**
 * Microsoft Teams integration settings. One designated Team holds a channel per
 * course; learners read and post as themselves via delegated Graph.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Acl;
use Lms\Security;
use Lms\Database;
use Lms\AuditLog;
use Lms\GraphService;
use Lms\TeamsService;

$actor   = Acl::requireRole('admin');
$actorId = (int) $actor['id'];

$error  = '';
$notice = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Security::requireCsrf();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'save') {
        Database::run(
            'UPDATE teams_config SET is_enabled = ?, team_id = ?, channel_prefix = ? WHERE id = 1',
            [
                !empty($_POST['is_enabled']) ? 1 : 0,
                trim((string) ($_POST['team_id'] ?? '')),
                trim((string) ($_POST['channel_prefix'] ?? '')),
            ]
        );
        \Lms\Settings::set('teams_allow_message_edit', !empty($_POST['allow_message_edit']) ? '1' : '0');
        AuditLog::record('teams_config_update', $actorId, 'teams', 1);
        $notice = 'Teams settings saved.';
    }

    if ($action === 'test') {
        try {
            $team = TeamsService::teamId();
            if ($team === '') {
                $error = 'Enter and save a Team ID first.';
            } else {
                GraphService::forgetAppToken(); // always test with a fresh token so consent changes show immediately
                $r = GraphService::get("teams/{$team}?\$select=displayName");
                $notice = 'Connected. Team: ' . (string) ($r['displayName'] ?? '(unnamed)') . '.';
            }
        } catch (\Throwable $e) {
            $error = 'Graph test failed: ' . Security::publicError($e);
        }
    }
}

$cfg = TeamsService::config();

$pageTitle   = 'Microsoft Teams';
$currentPage = 'teams';
require __DIR__ . '/../includes/layout/header.php';
?>

<?php if ($error !== ''): ?><div class="alert alert-error"><?= e($error) ?></div><?php endif; ?>
<?php if ($notice !== ''): ?><div class="alert alert-success"><?= e($notice) ?></div><?php endif; ?>

<div class="card" style="margin-bottom:18px;">
    <h3><i class="bi bi-microsoft-teams"></i> Setup</h3>
    <p class="muted">Teams reuses the Entra app configured for Microsoft (OIDC) sign-in. On that app, add these Microsoft Graph permissions and grant admin consent:</p>
    <ul class="muted" style="margin-top:0;">
        <li><strong>Application</strong>: <code>Team.ReadBasic.All</code> (read the team / connection test) and <code>Channel.Create</code> (provision course channels)</li>
        <li><strong>Delegated</strong>: <code>ChannelMessage.Read.All</code>, <code>ChannelMessage.Send</code>, <code>Channel.ReadBasic.All</code>, <code>Team.ReadBasic.All</code>, <code>offline_access</code></li>
    </ul>
    <p class="muted" style="font-size:0.85rem;">The delegated permissions are added to the Office 365 sign-in, so they must be admin-consented before enabling Teams or sign-in will fail. Create one Team to host the course channels and paste its Team (group) ID below.</p>
</div>

<div class="card" style="margin-bottom:18px;">
    <h3><i class="bi bi-gear"></i> Configuration</h3>
    <?php if (!GraphService::isConfigured()): ?>
        <div class="alert alert-info">Configure Microsoft (OIDC) sign-in first on the
            <a href="/admin/integrations.php?tab=oidc">Integrations page</a>; Teams reuses those app credentials.</div>
    <?php endif; ?>
    <form method="post" action="/admin/teams.php">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="save">
        <div class="form-group">
            <label style="font-weight:normal;">
                <input type="checkbox" name="is_enabled" value="1" <?= !empty($cfg['is_enabled']) ? 'checked' : '' ?>>
                Enable Microsoft Teams discussions
            </label>
        </div>
        <div class="form-group">
            <label style="font-weight:normal;">
                <input type="checkbox" name="allow_message_edit" value="1" <?= TeamsService::canEditMessages() ? 'checked' : '' ?>>
                Let learners edit and delete their own messages
            </label>
            <small class="muted">Needs the delegated <code>ChannelMessage.ReadWrite</code> permission on the Entra
                app, with admin consent granted. Turn this on only afterwards: the scope is requested during
                sign-in, so asking for one the tenant has not consented to stops everyone signing in with
                "Need admin approval". Learners receive the permission on their next sign-in, not the current
                session.</small>
        </div>
        <div class="card-grid">
            <div class="form-group"><label for="team_id">Team (group) ID</label>
                <input class="form-control" type="text" id="team_id" name="team_id"
                       value="<?= e((string) ($cfg['team_id'] ?? '')) ?>" placeholder="00000000-0000-0000-0000-000000000000"></div>
            <div class="form-group"><label for="channel_prefix">Channel name prefix (optional)</label>
                <input class="form-control" type="text" id="channel_prefix" name="channel_prefix"
                       value="<?= e((string) ($cfg['channel_prefix'] ?? '')) ?>" placeholder="e.g. Course - "></div>
        </div>
        <button class="btn" type="submit"><i class="bi bi-save"></i> Save settings</button>
    </form>

    <form method="post" action="/admin/teams.php" style="margin-top:10px;">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="test">
        <button class="btn btn-secondary" type="submit"><i class="bi bi-plug"></i> Test connection</button>
        <span class="muted" style="margin-left:8px;">Reads the Team with the app-only token to confirm permissions.</span>
    </form>
</div>

<?php require __DIR__ . '/../includes/layout/footer.php'; ?>
