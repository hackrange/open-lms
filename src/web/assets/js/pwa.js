/**
 * Registers the service worker.
 *
 * Author: Tim Rice
 *
 * Its own file so the CSP needs no inline script.
 */
(function () {
    'use strict';

    if (!('serviceWorker' in navigator)) {
        return;
    }

    window.addEventListener('load', function () {
        navigator.serviceWorker.register('/sw.js').catch(function () {
            /* Nothing to do: the site is unchanged without a worker. */
        });
    });

    /* In the installed app, keep same-site target="_blank" links inside the app;
     * a separate browser window would not carry the sign-in. */
    var standalone = (window.matchMedia && window.matchMedia('(display-mode: standalone)').matches)
        || window.navigator.standalone === true;
    if (standalone) {
        document.addEventListener('click', function (ev) {
            var a = ev.target && ev.target.closest ? ev.target.closest('a[target="_blank"]') : null;
            if (a && a.origin === window.location.origin) {
                a.removeAttribute('target');
            }
        }, true);
    }

    /* Signing out ends this device's notifications too. */
    document.addEventListener('click', function (ev) {
        var a = ev.target && ev.target.closest ? ev.target.closest('a[href="/auth/logout.php"]') : null;
        if (!a || ev.defaultPrevented || ev.button !== 0 || ev.metaKey || ev.ctrlKey || ev.shiftKey) {
            return;
        }
        ev.preventDefault();
        var go = function () { window.location.href = a.href; };
        // Never hold sign-out hostage to the worker: go after a second regardless.
        var timer = setTimeout(go, 1000);
        navigator.serviceWorker.getRegistration().then(function (reg) {
            return reg && reg.pushManager ? reg.pushManager.getSubscription() : null;
        }).then(function (sub) {
            return sub ? sub.unsubscribe() : null;
        }).catch(function () {
            /* Signing out matters more than this. */
        }).then(function () {
            clearTimeout(timer);
            go();
        });
    });
}());
