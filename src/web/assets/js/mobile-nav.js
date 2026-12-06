/**
 * Off-canvas navigation drawer for narrow screens.
 *
 * Author: Tim Rice
 *
 * Slides in the sidebar rendered by layout/sidebar-nav.php, so there is one
 * navigation to keep in step with the ACL.
 */
(function () {
    'use strict';

    var app     = document.querySelector('.app');
    var sidebar = document.getElementById('app-sidebar');
    var toggle  = document.getElementById('nav-drawer-toggle');
    var scrim   = document.getElementById('nav-scrim');
    var closer  = document.getElementById('nav-drawer-close');

    // Signed-out pages use the auth layout, which has no sidebar at all.
    if (!app || !sidebar || !toggle) {
        return;
    }

    var narrow = window.matchMedia('(max-width: 800px)');

    function isOpen() {
        return app.classList.contains('nav-open');
    }

    function open() {
        app.classList.add('nav-open');
        document.body.classList.add('nav-drawer-open');
        toggle.setAttribute('aria-expanded', 'true');
        toggle.setAttribute('aria-label', 'Close navigation');
        // Move focus into the drawer for keyboard and screen reader users.
        var first = closer || sidebar.querySelector('a.nav-link');
        if (first) {
            first.focus();
        }
    }

    function close(returnFocus) {
        app.classList.remove('nav-open');
        document.body.classList.remove('nav-drawer-open');
        toggle.setAttribute('aria-expanded', 'false');
        toggle.setAttribute('aria-label', 'Open navigation');
        if (returnFocus) {
            toggle.focus();
        }
    }

    toggle.addEventListener('click', function () {
        if (isOpen()) {
            close(true);
        } else {
            open();
        }
    });

    if (closer) {
        closer.addEventListener('click', function () { close(true); });
    }
    if (scrim) {
        scrim.addEventListener('click', function () { close(true); });
    }

    document.addEventListener('keydown', function (ev) {
        if (ev.key === 'Escape' && isOpen()) {
            close(true);
        }
    });

    // Close on links that open a new tab or jump to an anchor on this page.
    sidebar.addEventListener('click', function (ev) {
        if (ev.target.closest('a')) {
            close(false);
        }
    });

    // Widening past the breakpoint re-docks the sidebar: drop the open state
    // and the scroll lock.
    function syncToWidth() {
        if (!narrow.matches && isOpen()) {
            close(false);
        }
    }
    if (typeof narrow.addEventListener === 'function') {
        narrow.addEventListener('change', syncToWidth);
    } else if (typeof narrow.addListener === 'function') {
        narrow.addListener(syncToWidth);
    }
}());
