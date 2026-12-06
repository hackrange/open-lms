/**
 * Turning push notifications on and off, from the profile page.
 *
 * Author: Tim Rice
 *
 * The browser owns the permission and the subscription; we only store the
 * endpoint. On iOS the site must be on the home screen first.
 */
(function () {
    'use strict';

    var box = document.getElementById('push-setup');
    if (!box) {
        return;
    }

    var btn    = document.getElementById('push-toggle');
    var status = document.getElementById('push-status');
    var csrf   = box.getAttribute('data-csrf') || '';
    var appKey = box.getAttribute('data-vapid') || '';

    function say(msg) {
        if (status) {
            status.textContent = msg;
        }
    }

    // The browser wants the VAPID public key as raw bytes, not base64url.
    function toBytes(b64url) {
        var b64 = (b64url + '==='.slice((b64url.length + 3) % 4)).replace(/-/g, '+').replace(/_/g, '/');
        var raw = atob(b64);
        var out = new Uint8Array(raw.length);
        for (var i = 0; i < raw.length; i++) {
            out[i] = raw.charCodeAt(i);
        }
        return out;
    }

    function keyOf(sub, name) {
        var k = sub.getKey && sub.getKey(name);
        if (!k) {
            return '';
        }
        return btoa(String.fromCharCode.apply(null, new Uint8Array(k)))
            .replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
    }

    function post(body) {
        body.append('csrf_token', csrf);
        return fetch('/push-subscribe.php', {
            method: 'POST',
            credentials: 'same-origin',
            body: body
        }).then(function (r) { return r.json(); });
    }

    if (!('serviceWorker' in navigator) || !('PushManager' in window)) {
        say('This browser cannot show notifications. On iPhone and iPad, add this site to your Home Screen first.');
        if (btn) { btn.disabled = true; }
        return;
    }

    function render(sub) {
        if (!btn) {
            return;
        }
        btn.disabled = false;
        if (sub) {
            btn.textContent = 'Turn off notifications on this device';
            say('Notifications are on for this device.');
        } else {
            btn.textContent = 'Turn on notifications on this device';
            say(Notification.permission === 'denied'
                ? 'This browser is blocking notifications. Allow them in its site settings, then reload.'
                : 'Notifications are off for this device.');
        }
    }

    navigator.serviceWorker.ready.then(function (reg) {
        reg.pushManager.getSubscription().then(render);

        if (!btn) {
            return;
        }
        btn.addEventListener('click', function () {
            btn.disabled = true;
            reg.pushManager.getSubscription().then(function (existing) {
                if (existing) {
                    var off = new FormData();
                    off.append('action', 'unsubscribe');
                    off.append('endpoint', existing.endpoint);
                    // Remembered so push-auto.js does not switch it back on.
                    try { localStorage.setItem('lms-push-off', '1'); } catch (e) { /* private mode */ }
                    return post(off)
                        .then(function () { return existing.unsubscribe(); })
                        .then(function () { render(null); });
                }

                return Notification.requestPermission().then(function (perm) {
                    if (perm !== 'granted') {
                        render(null);
                        return null;
                    }
                    return reg.pushManager.subscribe({
                        userVisibleOnly: true,
                        applicationServerKey: toBytes(appKey)
                    }).then(function (sub) {
                        var on = new FormData();
                        on.append('endpoint', sub.endpoint);
                        on.append('p256dh', keyOf(sub, 'p256dh'));
                        on.append('auth', keyOf(sub, 'auth'));
                        try { localStorage.removeItem('lms-push-off'); } catch (e) { /* private mode */ }
                        return post(on).then(function () { render(sub); });
                    });
                });
            }).catch(function () {
                say('That did not work. Reload the page and try again.');
                btn.disabled = false;
            });
        });
    });
}());
