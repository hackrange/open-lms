<?php
/**
 * Role-aware sidebar navigation. Included by layout/header.php.
 *
 * Author: Tim Rice
 *
 * Visibility here is cosmetic only; every target page enforces its own
 * access check.
 */

declare(strict_types=1);

use Lms\Acl;

if (!defined('APP_ROOT')) {
    exit;
}

$user   = currentUser();
$uid    = $user ? (int) $user['id'] : 0;
$active = $currentPage ?? '';

/** Render one navigation link. The title doubles as a tooltip in rail mode. */
$navLink = static function (string $key, string $href, string $icon, string $label) use ($active): void {
    $cls = 'nav-link' . ($active === $key ? ' active' : '');
    echo '<a class="' . e($cls) . '" href="' . e($href) . '" title="' . e($label) . '">'
       . '<i class="bi ' . e($icon) . '"></i><span class="nav-label">' . e($label) . '</span></a>';
};

/** Open a collapsible section. $key is the stable id used to remember its state. */
$sectionOpen = static function (string $key, string $label): void {
    echo '<div class="nav-group" data-nav-group="' . e($key) . '">'
       . '<button type="button" class="nav-section" aria-expanded="true">'
       . '<span class="nav-section-label">' . e($label) . '</span>'
       . '<i class="bi bi-chevron-down nav-section-caret" aria-hidden="true"></i>'
       . '</button><div class="nav-group-body">';
};
$sectionClose = static function (): void {
    echo '</div></div>';
};

$canManageCourses = $uid && (Acl::hasPermission($uid, 'course.edit') || Acl::hasPermission($uid, 'course.create'));
$canViewReports   = $uid && Acl::hasPermission($uid, 'report.view');
$isAdmin          = $uid && Acl::isAdmin($uid);
// Class instructors use the admin groups page, limited to their own cohorts.
$classInstructor  = $uid && !Acl::hasPermission($uid, 'user.manage') && Acl::hasPermission($uid, 'group.instruct');

// Bubble links and unread counts come from NavUnreadService, same as nav-unread.php.
$navState      = $uid ? \Lms\NavUnreadService::state($user) : null;
$msLinksOk     = $navState['msLinksOk'] ?? false;
$passwordOnly  = $navState['passwordOnly'] ?? false;
$schoolMailbox = $navState['schoolMailbox'] ?? null;
$schoolWebmail = $navState['schoolWebmail'] ?? '';
$msUnread      = $navState['msUnread'] ?? ['mail' => 0, 'teams' => []];
$discChannels  = $navState['discChannels'] ?? [];
$chatChannels  = $navState['chatChannels'] ?? [];
$bubble        = static fn (int $n): string => \Lms\NavUnreadService::bubble($n);
?>
<aside class="sidebar" id="app-sidebar">
    <div class="sidebar-head">
        <?php // Closes the drawer on narrow screens; app.css hides it
              // at desktop widths. ?>
        <button type="button" class="nav-drawer-close" id="nav-drawer-close"
                aria-label="Close navigation">
            <i class="bi bi-x-lg" aria-hidden="true"></i>
        </button>
        <button type="button" class="rail-toggle" id="rail-toggle"
                aria-label="Collapse navigation" title="Collapse navigation">
            <i class="bi bi-chevron-double-left" aria-hidden="true"></i>
        </button>
    </div>

    <?php $sectionOpen('learning', 'Learning'); ?>
        <?php $navLink('dashboard', '/index.php', 'bi-house-door', 'Dashboard'); ?>
        <?php $navLink('my-courses', '/courses/my-courses.php', 'bi-journal-bookmark', 'My Courses'); ?>
        <?php $navLink('my-grades', '/courses/my-grades.php', 'bi-clipboard-data', 'My Grades'); ?>
        <?php // The learner's own glossary flashcards. Shown once they have saved one. ?>
        <?php if ($uid && \Lms\FlashcardService::countForUser($uid) > 0): ?>
            <?php $navLink('flashcards', '/flashcards.php', 'bi-card-text', 'My Flashcards'); ?>
        <?php endif; ?>
        <?php // Milestone badges. Every learner can earn these, class or not. ?>
        <?php if ($uid): ?>
            <?php $navLink('badges', '/badges.php', 'bi-award', 'My Badges'); ?>
        <?php endif; ?>
        <?php // Cohort leaderboard, for learners who are in a class. ?>
        <?php if ($uid && \Lms\LeaderboardService::groupsForUser($uid) !== []): ?>
            <?php $navLink('leaderboard', '/leaderboard.php', 'bi-trophy', 'Leaderboard'); ?>
        <?php endif; ?>
        <?php $navLink('catalog', '/courses/catalog.php', 'bi-grid', 'Course Catalog'); ?>
        <?php if ($msLinksOk && \Lms\TeamsService::isEnabled()): ?>
            <?php if ($discChannels !== []): ?>
                <?php // Expands in place to list each course channel,
                      // instead of linking to a separate hub. ?>
                <div class="nav-expand-item<?= $active === 'discussions' ? ' active' : '' ?>" data-nav-expand="discussions">
                    <?php $discUnread = array_sum(array_column($discChannels, 'unread')); ?>
                    <button type="button" class="nav-expand-toggle" aria-expanded="true" title="Discussion" data-unread="disc">
                        <i class="bi bi-chat-dots"></i><span class="nav-label">Discussion</span>
                        <?= $bubble((int) $discUnread) ?>
                        <i class="bi bi-chevron-down nav-expand-caret" aria-hidden="true"></i>
                    </button>
                    <div class="nav-sub">
                        <?php foreach ($discChannels as $dch): ?>
                            <a class="nav-link nav-sublink discussion-open"
                               href="/courses/discussion.php?c=<?= e($dch['token']) ?>"
                               data-token="<?= e($dch['token']) ?>" data-unread="disc:<?= e($dch['token']) ?>" title="<?= e($dch['title']) ?>">
                                <i class="bi bi-hash"></i><span class="nav-label"><?= e($dch['title']) ?></span>
                                <?= $bubble((int) $dch['unread']) ?>
                            </a>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php else: ?>
                <?php // No channels yet: plain link to the hub,
                      // which explains why. ?>
                <?php $navLink('discussions', '/courses/discussions.php', 'bi-chat-dots', 'Discussion'); ?>
            <?php endif; ?>
        <?php endif; ?>
        <?php // Chat server channels, named "Discussion" unless Teams holds
              // that name. chat-open.php signs the student in. ?>
        <?php if ($chatChannels !== []): ?>
            <?php $chatLabel = ($msLinksOk && \Lms\TeamsService::isEnabled()) ? 'Chat' : 'Discussion'; ?>
            <?php $chatUnread = array_sum(array_column($chatChannels, 'unread')); ?>
            <div class="nav-expand-item" data-nav-expand="chat">
                <button type="button" class="nav-expand-toggle" aria-expanded="true" title="<?= e($chatLabel) ?>" data-unread="chat">
                    <i class="bi bi-chat-dots"></i><span class="nav-label"><?= e($chatLabel) ?></span>
                    <?= $bubble((int) $chatUnread) ?>
                    <i class="bi bi-chevron-down nav-expand-caret" aria-hidden="true"></i>
                </button>
                <div class="nav-sub">
                    <?php foreach ($chatChannels as $cch): ?>
                        <a class="nav-link nav-sublink" href="/chat-open.php?c=<?= e((string) $cch['id']) ?>" target="_blank" rel="noopener"
                           data-unread="chat:<?= e((string) $cch['id']) ?>" title="<?= e($cch['name']) ?>">
                            <i class="bi <?= $cch['id'] === \Lms\ChatService::DM_ID ? 'bi-person-lines-fill' : 'bi-hash' ?>"></i><span class="nav-label"><?= e($cch['name']) ?></span>
                            <?= $bubble((int) $cch['unread']) ?>
                        </a>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endif; ?>
        <?php if ($uid && \Lms\GroupService::hasMeetings($uid)): ?>
            <?php $navLink('meetings', '/meetings.php', 'bi-calendar-event', 'Scheduled Meeting'); ?>
        <?php endif; ?>
        <?php // Live tabletop: shown only while an exercise is running
              // for this learner's cohort. ?>
        <?php if ($uid && \Lms\TtxService::hasLiveRun($uid)): ?>
            <?php $navLink('ttx', '/lessons/ttx.php', 'bi-people', 'Tabletop'); ?>
        <?php endif; ?>
        <?php if ($schoolWebmail !== ''): ?>
            <?php $mailUnread = (int) ($schoolMailbox['unread'] ?? 0); ?>
            <a class="nav-link" href="<?= e($schoolWebmail) ?>" target="_blank" rel="noopener noreferrer" title="Email" data-unread="mail">
                <i class="bi bi-envelope"></i><span class="nav-label">Email</span>
                <?= $bubble((int) $mailUnread) ?>
            </a>
        <?php elseif ($passwordOnly && $schoolMailbox !== null): ?>
            <?php // A school mailbox but no webmail URL configured: show nothing rather than an Office 365 link it cannot use. ?>
        <?php elseif ($msLinksOk && \Lms\OidcService::mailEnabled()): ?>
            <?php // In-LMS inbox via Graph for same-domain users (see $msLinksOk).
                  // Opens in its own window. ?>
            <a class="nav-link<?= $active === 'mail' ? ' active' : '' ?>" href="/mail.php" data-mail-popout title="Email" data-unread="mail">
                <i class="bi bi-envelope"></i><span class="nav-label">Email</span>
                <?= $bubble((int) $msUnread['mail']) ?>
            </a>
        <?php elseif ($msLinksOk && !empty($_SESSION['sso_provider'])): ?>
            <?php // Fallback: open Outlook signed in as THIS account (login_hint), so another O365 session is not picked up. ?>
            <a class="nav-link" href="<?= e(\Lms\OidcService::mailUrl((string) ($user['email'] ?? ''))) ?>" target="_blank" rel="noopener noreferrer" title="Email">
                <i class="bi bi-envelope"></i><span class="nav-label">Email</span>
            </a>
        <?php endif; ?>
    <?php $sectionClose(); ?>

    <?php // Course lessons, rendered only when the page set $navCourse
          // (see partials/sidebar-course-nav.php). ?>
    <?php require __DIR__ . '/../partials/sidebar-course-nav.php'; ?>

    <?php if ($uid && \Lms\GuacamoleService::hasAccount($uid)): ?>
        <?php $sectionOpen('environment', 'Your Live Environment'); ?>
            <?php // These open a remote desktop, so phones get only
                  // the "All connections" link. ?>
            <?php $envConns = \Lms\Device::isPhone() ? [] : labConnectionsCached($uid); ?>
            <?php foreach ($envConns as $cn): ?>
                <a class="nav-link" href="/lessons/env-launch.php?connection=<?= e(rawurlencode($cn)) ?>"
                   target="_blank" rel="noopener" title="<?= e($cn) ?>">
                    <i class="bi bi-pc-display"></i><span class="nav-label"><?= e($cn) ?></span>
                </a>
            <?php endforeach; ?>
            <?php $navLink('environment', '/environment.php', $envConns === [] ? 'bi-pc-display-horizontal' : 'bi-list-ul',
                           $envConns === [] ? 'Your Live Environment' : 'All connections'); ?>
        <?php $sectionClose(); ?>
    <?php endif; ?>

    <?php if ($canManageCourses): ?>
        <?php $sectionOpen('teaching', 'Teaching'); ?>
            <?php $navLink('manage-courses', '/courses/manage.php', 'bi-kanban', 'Manage Courses'); ?>
            <?php $navLink('gradebooks', '/lessons/gradebooks.php', 'bi-table', 'Gradebooks'); ?>
            <?php if ($classInstructor): ?>
                <?php $navLink('groups', '/admin/groups.php', 'bi-mortarboard', 'My Classes'); ?>
            <?php endif; ?>
            <?php $navLink('media', '/admin/media.php', 'bi-collection-play', 'Media Library'); ?>
            <?php if ($canViewReports): ?>
                <?php $navLink('reports', '/admin/reports.php', 'bi-graph-up', 'Reports'); ?>
                <?php $navLink('analytics', '/admin/analytics.php', 'bi-bar-chart-line', 'Course Analytics'); ?>
            <?php endif; ?>
        <?php $sectionClose(); ?>
    <?php elseif ($canViewReports || $classInstructor): ?>
        <?php $sectionOpen('teaching', 'Teaching'); ?>
            <?php if ($classInstructor): ?>
                <?php $navLink('groups', '/admin/groups.php', 'bi-mortarboard', 'My Classes'); ?>
            <?php endif; ?>
            <?php if ($canViewReports): ?>
                <?php $navLink('reports', '/admin/reports.php', 'bi-graph-up', 'Reports'); ?>
                <?php $navLink('analytics', '/admin/analytics.php', 'bi-bar-chart-line', 'Course Analytics'); ?>
            <?php endif; ?>
        <?php $sectionClose(); ?>
    <?php endif; ?>

    <?php if ($isAdmin): ?>
        <?php $sectionOpen('administration', 'Administration'); ?>
            <?php $navLink('settings', '/admin/settings.php', 'bi-sliders', 'General Settings'); ?>
            <?php $navLink('users', '/admin/users.php', 'bi-people', 'Users'); ?>
            <?php $navLink('groups', '/admin/groups.php', 'bi-people-fill', 'Student Groups'); ?>
            <?php $navLink('roles', '/admin/roles.php', 'bi-shield-lock', 'Roles and Permissions'); ?>
            <?php $navLink('branding', '/admin/branding.php', 'bi-palette', 'Branding'); ?>
            <?php $navLink('lockdown', '/admin/lockdown.php', 'bi-shield-lock', 'Lockdown'); ?>
            <?php $navLink('audit', '/admin/audit.php', 'bi-clock-history', 'Audit Log'); ?>
            <?php $navLink('backup', '/admin/backup.php', 'bi-database', 'Backup & Restore'); ?>
            <?php $navLink('api', '/admin/api.php', 'bi-braces', 'RESTful API'); ?>
        <?php $sectionClose(); ?>

        <?php $sectionOpen('integrations', 'Integrations'); ?>
            <?php $navLink('integrations', '/admin/integrations.php', 'bi-box-arrow-in-right', 'SAML Single Sign-On'); ?>
            <?php $navLink('teams', '/admin/teams.php', 'bi-microsoft-teams', 'Microsoft Teams'); ?>
            <?php $navLink('email', '/admin/email.php', 'bi-envelope', 'Email'); ?>
            <?php $navLink('mailboxes', '/admin/integrations.php?tab=mailbox', 'bi-envelope-at', 'Student Mailboxes'); ?>
            <?php $navLink('chat', '/admin/integrations.php?tab=chat', 'bi-chat-dots', 'Chat'); ?>
            <?php $navLink('labs', '/admin/labs.php', 'bi-pc-display', 'Live Labs'); ?>
        <?php $sectionClose(); ?>
    <?php endif; ?>
</aside>
<?php // Drag handle for the sidebar width.
      // Hidden in rail mode. ?>
<div class="sidebar-resizer" id="nav-resizer" role="separator" aria-orientation="vertical"
     tabindex="0" aria-label="Resize navigation" title="Drag to resize, double-click to reset"
     aria-valuemin="180" aria-valuemax="480"></div>

<script nonce="<?= e(cspNonce()) ?>">
(function () {
    'use strict';
    var RAIL_KEY = 'lms:nav:rail';
    var COLLAPSED_KEY = 'lms:nav:collapsed';
    var WIDTH_KEY = 'lms:nav:width';
    var MIN_WIDTH = 180;
    var MAX_WIDTH = 480;
    var sidebar = document.getElementById('app-sidebar');
    if (!sidebar) { return; }

    // Email opens in its own window; normal navigation if the popup is blocked.
    var mailLink = sidebar.querySelector('[data-mail-popout]');
    if (mailLink) {
        mailLink.addEventListener('click', function (e) {
            var w = window.open('/mail.php?popout=1', 'lmsmail',
                'width=1080,height=760,menubar=no,toolbar=no,location=no');
            if (w) { e.preventDefault(); w.focus(); }
        });
    }

    // Expandable nav items toggle their sub-list in place.
    //  data-nav-expand-default="0"  start collapsed
    //  data-nav-expand-persist="0"  do not remember the choice (chapters)
    Array.prototype.forEach.call(sidebar.querySelectorAll('.nav-expand-item[data-nav-expand]'), function (item) {
        var key = 'lms:nav:expand:' + item.getAttribute('data-nav-expand');
        var persist = item.getAttribute('data-nav-expand-persist') !== '0';
        var toggle = item.querySelector('.nav-expand-toggle');
        var open = item.getAttribute('data-nav-expand-default') !== '0';
        if (persist) {
            try {
                var saved = window.localStorage.getItem(key);
                if (saved !== null) { open = saved === '1'; }
            } catch (e) {}
        }
        function apply(o) {
            item.classList.toggle('collapsed', !o);
            if (toggle) { toggle.setAttribute('aria-expanded', o ? 'true' : 'false'); }
        }
        apply(open);
        if (toggle) {
            toggle.addEventListener('click', function () {
                open = item.classList.contains('collapsed');
                apply(open);
                if (persist) {
                    try { window.localStorage.setItem(key, open ? '1' : '0'); } catch (e) {}
                }
            });
        }
    });

    // Each discussion channel opens in its own chat-sized window.
    var discItem = sidebar.querySelector('.nav-expand-item[data-nav-expand="discussions"]');
    if (discItem) {
        Array.prototype.forEach.call(discItem.querySelectorAll('a.discussion-open'), function (a) {
            a.addEventListener('click', function (ev) {
                var tok = a.getAttribute('data-token');
                var w = window.open('/courses/discussion.php?c=' + tok, 'discwin_' + tok,
                    'width=460,height=720,menubar=no,toolbar=no,location=no,resizable=yes,scrollbars=yes');
                if (w) { ev.preventDefault(); w.focus(); }
            });
        });
    }

    function readCollapsed() {
        try {
            var raw = window.localStorage.getItem(COLLAPSED_KEY);
            return raw ? raw.split(',').filter(Boolean) : [];
        } catch (e) { return []; }
    }
    function writeCollapsed(list) {
        try { window.localStorage.setItem(COLLAPSED_KEY, list.join(',')); } catch (e) {}
    }

    // Restore section states synchronously (elements above already parsed).
    var collapsed = readCollapsed();
    var groups = sidebar.querySelectorAll('.nav-group');
    Array.prototype.forEach.call(groups, function (group) {
        var key = group.getAttribute('data-nav-group');
        var isCollapsed = collapsed.indexOf(key) !== -1;
        if (isCollapsed) { group.classList.add('collapsed'); }
        var btn = group.querySelector('.nav-section');
        if (btn) {
            btn.setAttribute('aria-expanded', isCollapsed ? 'false' : 'true');
            btn.addEventListener('click', function () {
                var nowCollapsed = group.classList.toggle('collapsed');
                btn.setAttribute('aria-expanded', nowCollapsed ? 'false' : 'true');
                var list = readCollapsed().filter(function (k) { return k !== key; });
                if (nowCollapsed) { list.push(key); }
                writeCollapsed(list);
            });
        }
    });

    // Restore and wire the icon-only rail toggle.
    var railToggle = document.getElementById('rail-toggle');
    function applyRail(on) {
        sidebar.classList.toggle('is-rail', on);
        if (railToggle) {
            var icon = railToggle.querySelector('i');
            if (icon) {
                icon.className = on ? 'bi bi-chevron-double-right' : 'bi bi-chevron-double-left';
            }
            var label = on ? 'Expand navigation' : 'Collapse navigation';
            railToggle.setAttribute('aria-label', label);
            railToggle.setAttribute('title', label);
        }
    }
    var railOn = false;
    try { railOn = window.localStorage.getItem(RAIL_KEY) === '1'; } catch (e) {}
    applyRail(railOn);
    if (railToggle) {
        railToggle.addEventListener('click', function () {
            railOn = !sidebar.classList.contains('is-rail');
            applyRail(railOn);
            try { window.localStorage.setItem(RAIL_KEY, railOn ? '1' : '0'); } catch (e) {}
        });
    }

    // ------------------------------------------------------- resizable width
    // Setting --nav-width on the sidebar keeps the choice local to the learner;
    // clearing it falls back to the Branding default.
    var resizer = document.getElementById('nav-resizer');
    function clampWidth(px) {
        return Math.max(MIN_WIDTH, Math.min(MAX_WIDTH, Math.round(px)));
    }
    function currentWidth() {
        return sidebar.getBoundingClientRect().width;
    }
    function applyWidth(px) {
        sidebar.style.setProperty('--nav-width', px + 'px');
        if (resizer) { resizer.setAttribute('aria-valuenow', String(px)); }
    }
    function storeWidth(px) {
        try { window.localStorage.setItem(WIDTH_KEY, String(px)); } catch (e) {}
    }

    var savedWidth = 0;
    try { savedWidth = parseInt(window.localStorage.getItem(WIDTH_KEY) || '', 10); } catch (e) {}
    if (savedWidth) { applyWidth(clampWidth(savedWidth)); }

    if (resizer) {
        var dragging = false;
        var startX = 0;
        var startWidth = 0;

        function endDrag(ev) {
            if (!dragging) { return; }
            dragging = false;
            sidebar.classList.remove('is-resizing');
            resizer.classList.remove('is-dragging');
            document.body.classList.remove('is-nav-resizing');
            try { resizer.releasePointerCapture(ev.pointerId); } catch (e) {}
            storeWidth(clampWidth(currentWidth()));
        }

        resizer.addEventListener('pointerdown', function (ev) {
            if (sidebar.classList.contains('is-rail')) { return; }
            dragging = true;
            startX = ev.clientX;
            startWidth = currentWidth();
            sidebar.classList.add('is-resizing');
            resizer.classList.add('is-dragging');
            document.body.classList.add('is-nav-resizing');
            // Capture keeps the drag alive over the page content and iframes.
            try { resizer.setPointerCapture(ev.pointerId); } catch (e) {}
            ev.preventDefault();
        });
        resizer.addEventListener('pointermove', function (ev) {
            if (!dragging) { return; }
            applyWidth(clampWidth(startWidth + (ev.clientX - startX)));
        });
        resizer.addEventListener('pointerup', endDrag);
        resizer.addEventListener('pointercancel', endDrag);

        // Double-click hands the width back to the site default.
        resizer.addEventListener('dblclick', function () {
            sidebar.style.removeProperty('--nav-width');
            resizer.removeAttribute('aria-valuenow');
            try { window.localStorage.removeItem(WIDTH_KEY); } catch (e) {}
        });

        // The handle is focusable, so it can be moved without a mouse.
        resizer.addEventListener('keydown', function (ev) {
            if (sidebar.classList.contains('is-rail')) { return; }
            var step = ev.shiftKey ? 32 : 16;
            var next = null;
            if (ev.key === 'ArrowLeft') { next = currentWidth() - step; }
            else if (ev.key === 'ArrowRight') { next = currentWidth() + step; }
            else if (ev.key === 'Home') { next = MIN_WIDTH; }
            else if (ev.key === 'End') { next = MAX_WIDTH; }
            if (next === null) { return; }
            ev.preventDefault();
            next = clampWidth(next);
            applyWidth(next);
            storeWidth(next);
        });
    }
})();
</script>
