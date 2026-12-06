<?php
/**
 * Integrations: SAML single sign-on and SCIM provisioning, as tabs of one page.
 * Student Mailboxes rides with SCIM under scim.manage.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Acl;

$actor   = Acl::requireAuth();
$actorId = (int) $actor['id'];

$canSaml = Acl::hasPermission($actorId, 'saml.manage');
$canScim = Acl::hasPermission($actorId, 'scim.manage');
if (!$canSaml && !$canScim) {
    http_response_code(403);
    exit('You do not have permission to manage integrations.');
}

// Active tab, by per-tab permission. SAML and OIDC both use saml.manage.
$tab = (string) ($_GET['tab'] ?? 'saml');
if (!in_array($tab, ['saml', 'oidc', 'scim', 'mailbox', 'chat'], true)) {
    $tab = 'saml';
}
if (($tab === 'saml' || $tab === 'oidc') && !$canSaml) {
    $tab = 'scim';
}
if (($tab === 'scim' || $tab === 'mailbox' || $tab === 'chat') && !$canScim) {
    $tab = 'saml';
}

// Each tab partial handles its own POST and produces $error / $notice.
$error  = '';
$notice = '';
if ($tab === 'saml') {
    require __DIR__ . '/../includes/partials/admin/integrations-saml-handle.php';
} elseif ($tab === 'oidc') {
    require __DIR__ . '/../includes/partials/admin/integrations-oidc-handle.php';
} elseif ($tab === 'mailbox') {
    require __DIR__ . '/../includes/partials/admin/integrations-mailbox-handle.php';
} elseif ($tab === 'chat') {
    require __DIR__ . '/../includes/partials/admin/integrations-chat-handle.php';
} else {
    require __DIR__ . '/../includes/partials/admin/integrations-scim-handle.php';
}

$pageTitle   = 'Integrations';
// Student Mailboxes and Chat have their own sidebar entries.
$currentPage = $tab === 'mailbox' ? 'mailboxes' : ($tab === 'chat' ? 'chat' : 'integrations');
require __DIR__ . '/../includes/layout/header.php';

$tabLink = static function (string $key, string $label, string $icon) use ($tab): void {
    $cls = 'subnav-link' . ($tab === $key ? ' active' : '');
    echo '<a class="' . e($cls) . '" href="/admin/integrations.php?tab=' . e($key) . '">'
       . '<i class="bi ' . e($icon) . '"></i> ' . e($label) . '</a>';
};
?>

<nav class="subnav" aria-label="Integration settings">
    <?php if ($canSaml) { $tabLink('saml', 'SAML Single Sign-On', 'bi-box-arrow-in-right'); } ?>
    <?php if ($canSaml) { $tabLink('oidc', 'Microsoft / OIDC', 'bi-microsoft'); } ?>
    <?php if ($canScim) { $tabLink('scim', 'SCIM Provisioning', 'bi-people-fill'); } ?>
    <?php if ($canScim) { $tabLink('mailbox', 'Student Mailboxes', 'bi-envelope-at'); } ?>
    <?php if ($canScim) { $tabLink('chat', 'Chat', 'bi-chat-dots'); } ?>
</nav>

<?php if ($error !== ''): ?><div class="alert alert-error"><?= e($error) ?></div><?php endif; ?>
<?php if ($notice !== ''): ?><div class="alert alert-success"><?= e($notice) ?></div><?php endif; ?>

<?php
if ($tab === 'saml') {
    require __DIR__ . '/../includes/partials/admin/integrations-saml-view.php';
} elseif ($tab === 'oidc') {
    require __DIR__ . '/../includes/partials/admin/integrations-oidc-view.php';
} elseif ($tab === 'mailbox') {
    require __DIR__ . '/../includes/partials/admin/integrations-mailbox-view.php';
} elseif ($tab === 'chat') {
    require __DIR__ . '/../includes/partials/admin/integrations-chat-view.php';
} else {
    require __DIR__ . '/../includes/partials/admin/integrations-scim-view.php';
}

require __DIR__ . '/../includes/layout/footer.php';
