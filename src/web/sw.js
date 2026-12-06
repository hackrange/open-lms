/**
 * Service worker.
 *
 * Author: Tim Rice
 *
 * Caches only the static files under /assets/. Every other response is
 * private to the signed-in user and must never be stored.
 * Asset URLs carry a ?v=<mtime> stamp, so a deploy never serves a stale entry.
 */
const CACHE = 'lms-assets-v1';

self.addEventListener('install', function () {
    self.skipWaiting();
});

self.addEventListener('activate', function (ev) {
    ev.waitUntil(
        caches.keys().then(function (keys) {
            return Promise.all(keys.filter(function (k) {
                return k !== CACHE;
            }).map(function (k) {
                return caches.delete(k);
            }));
        }).then(function () {
            return self.clients.claim();
        })
    );
});

self.addEventListener('fetch', function (ev) {
    var req = ev.request;
    if (req.method !== 'GET') {
        return;
    }

    var url = new URL(req.url);
    if (url.origin !== self.location.origin || url.pathname.indexOf('/assets/') !== 0) {
        return;
    }

    ev.respondWith(
        caches.match(req).then(function (hit) {
            return hit || fetch(req).then(function (res) {
                // Never cache an error page.
                if (res.ok && res.type === 'basic') {
                    var copy = res.clone();
                    caches.open(CACHE).then(function (c) {
                        c.put(req, copy);
                    });
                }
                return res;
            });
        })
    );
});

/* -------------------------------------------------------------------- push */
/*
 * The push itself is empty; ask the site what to show, identified by this
 * device's subscription (endpoint and auth secret) so no live session is needed.
 * A failed fetch shows a generic notice. An empty answer shows nothing.
 */
self.addEventListener('push', function (ev) {
    ev.waitUntil(
        self.registration.pushManager.getSubscription().then(function (sub) {
            var headers = { 'Accept': 'application/json' };
            var auth = sub && sub.getKey && sub.getKey('auth');
            if (sub && auth) {
                headers['X-Push-Endpoint'] = sub.endpoint;
                headers['X-Push-Auth'] = btoa(String.fromCharCode.apply(null, new Uint8Array(auth)))
                    .replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
            }
            return fetch('/push-pending.php', { credentials: 'include', headers: headers });
        }).then(function (res) {
            if (!res.ok) {
                throw new Error('pending unavailable');
            }
            return res.json();
        }).then(function (data) {
            var items = (data && data.items) || [];
            return Promise.all(items.map(function (it) {
                return self.registration.showNotification(it.title, {
                    body: it.body,
                    // Same tag replaces instead of stacking.
                    tag: it.kind + ':' + it.id,
                    data: { url: it.url },
                    icon: '/branding.php?asset=pwa-icon&size=192',
                    badge: '/branding.php?asset=pwa-icon&size=192'
                });
            }));
        }).catch(function () {
            // Could not read the message: show a notice with no detail.
            return self.registration.showNotification('New activity', {
                body: 'Open to see what is new.',
                tag: 'generic',
                data: { url: '/index.php' },
                icon: '/branding.php?asset=pwa-icon&size=192',
                badge: '/branding.php?asset=pwa-icon&size=192'
            });
        })
    );
});

/* Focus a tab that is already open rather than piling up new ones. */
self.addEventListener('notificationclick', function (ev) {
    ev.notification.close();
    var target = (ev.notification.data && ev.notification.data.url) || '/index.php';

    ev.waitUntil(
        self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(function (list) {
            for (var i = 0; i < list.length; i++) {
                var c = list[i];
                if (c.url.indexOf(self.location.origin) === 0 && 'focus' in c) {
                    if ('navigate' in c) {
                        return c.navigate(target).then(function (n) { return n ? n.focus() : c.focus(); });
                    }
                    return c.focus();
                }
            }
            return self.clients.openWindow(target);
        })
    );
});

/*
 * No pushsubscriptionchange handler on purpose: a worker has no CSRF token, and
 * push-subscribe.php must keep requiring one. A retired endpoint answers 410
 * and the next visit to the profile page registers a fresh one.
 */
