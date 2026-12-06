/**
 * Notifications on by default for each device, as far as a browser allows.
 *
 * Author: Tim Rice
 *
 * On every signed-in page: subscribe silently if permission is granted,
 * re-send an existing subscription once per session, or show a one-tap banner
 * if never asked ("Not now" hides it for 30 days). Left alone when blocked or
 * turned off from the profile page (localStorage "lms-push-off").
 */
(function () {
    'use strict';

    var cfg = document.getElementById('push-auto');
    if (!cfg || document.getElementById('push-setup')) { return; }
    if (!('serviceWorker' in navigator) || !('PushManager' in window) || !('Notification' in window)) { return; }

    var csrf   = cfg.getAttribute('data-csrf') || '';
    var appKey = cfg.getAttribute('data-vapid') || '';
    var SNOOZE_MS = 30 * 24 * 3600 * 1000;

    function store(kind) {
        try { return window[kind]; } catch (e) { return null; }
    }
    function get(kind, k) {
        var s = store(kind);
        try { return s ? s.getItem(k) : null; } catch (e) { return null; }
    }
    function set(kind, k, v) {
        var s = store(kind);
        try { if (s) { s.setItem(k, v); } } catch (e) { /* private mode */ }
    }

    if (get('localStorage', 'lms-push-off') === '1') { return; }
    if (Notification.permission === 'denied') { return; }

    function toBytes(b64url) {
        var b64 = (b64url + '==='.slice((b64url.length + 3) % 4)).replace(/-/g, '+').replace(/_/g, '/');
        var raw = atob(b64);
        var out = new Uint8Array(raw.length);
        for (var i = 0; i < raw.length; i++) { out[i] = raw.charCodeAt(i); }
        return out;
    }
    function keyOf(sub, name) {
        var k = sub.getKey && sub.getKey(name);
        if (!k) { return ''; }
        return btoa(String.fromCharCode.apply(null, new Uint8Array(k)))
            .replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
    }

    /** Tell the server about this device's subscription. */
    function register(sub) {
        var body = new FormData();
        body.append('endpoint', sub.endpoint);
        body.append('p256dh', keyOf(sub, 'p256dh'));
        body.append('auth', keyOf(sub, 'auth'));
        body.append('csrf_token', csrf);
        return fetch('/push-subscribe.php', { method: 'POST', credentials: 'same-origin', body: body })
            .then(function (r) {
                if (r.ok) { set('sessionStorage', 'lms-push-synced', sub.endpoint); }
            });
    }

    function subscribe(reg) {
        return reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: toBytes(appKey) })
            .then(register);
    }

    function banner(reg) {
        var snoozed = parseInt(get('localStorage', 'lms-push-snooze') || '0', 10);
        if (snoozed && Date.now() - snoozed < SNOOZE_MS) { return; }

        var bar = document.createElement('div');
        bar.className = 'push-banner';
        bar.setAttribute('role', 'region');
        bar.setAttribute('aria-label', 'Notifications');

        var text = document.createElement('span');
        text.className = 'push-banner-text';
        var icon = document.createElement('i');
        icon.className = 'bi bi-bell';
        icon.setAttribute('aria-hidden', 'true');
        text.appendChild(icon);
        text.appendChild(document.createTextNode(' Get notified about new messages and email on this device.'));

        var on = document.createElement('button');
        on.type = 'button';
        on.className = 'btn btn-sm';
        on.textContent = 'Turn on notifications';

        var later = document.createElement('button');
        later.type = 'button';
        later.className = 'btn btn-sm btn-secondary';
        later.textContent = 'Not now';

        bar.appendChild(text);
        bar.appendChild(on);
        bar.appendChild(later);
        document.body.appendChild(bar);

        later.addEventListener('click', function () {
            set('localStorage', 'lms-push-snooze', String(Date.now()));
            bar.remove();
        });
        on.addEventListener('click', function () {
            on.disabled = true;
            later.disabled = true;
            // Called straight from the tap, which Safari requires.
            Notification.requestPermission().then(function (perm) {
                if (perm === 'granted') {
                    return subscribe(reg);
                }
                if (perm === 'default') {
                    // Dismissed without choosing: ask again another day.
                    set('localStorage', 'lms-push-snooze', String(Date.now()));
                }
                return null;
            }).catch(function () { /* try again next visit */ }).then(function () {
                bar.remove();
            });
        });
    }

    navigator.serviceWorker.ready.then(function (reg) {
        return reg.pushManager.getSubscription().then(function (sub) {
            if (sub) {
                if (get('sessionStorage', 'lms-push-synced') !== sub.endpoint) { return register(sub); }
                return null;
            }
            if (Notification.permission === 'granted') {
                return subscribe(reg);
            }
            banner(reg);
            return null;
        });
    }).catch(function () { /* no worker yet; the next page tries again */ });
}());
