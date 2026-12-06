/**
 * Session clock in the header, and the heartbeat behind it.
 * Counts active time only; the server's total is authoritative.
 *
 * Author: Tim Rice
 */
(function () {
    'use strict';

    var clock = document.getElementById('session-clock');
    if (!clock) { return; }

    // Settings come from data attributes; the fallbacks cover a missing one.
    function num(name, fallback) {
        var v = parseInt(clock.getAttribute(name) || '', 10);
        return v > 0 ? v : fallback;
    }

    var BEAT_MS = num('data-beat', 60) * 1000;      // how often an active browser reports in
    var IDLE_MS = num('data-idle', 300) * 1000;     // silence this long and the clock stops

    // Input inside a lab console iframe never reaches this page, so allow a
    // longer (still bounded) silence while a frame has focus.
    var FRAME_MS = num('data-frame', 900) * 1000;
    var USE_MEDIA = clock.getAttribute('data-media') !== '0';

    var face  = clock.querySelector('.session-clock-time');
    var icon  = clock.querySelector('i');
    var token = clock.getAttribute('data-csrf') || '';
    var count = parseInt(clock.getAttribute('data-active') || '0', 10) || 0;

    var lastInput = Date.now();
    var ended = false;      // the session went away; nothing more to count

    /** Is the keyboard inside an embedded frame, such as a lab console? */
    function inFrame() {
        var el = document.activeElement;
        return !!el && el.tagName === 'IFRAME' && document.hasFocus();
    }

    /** Is a lesson video or recording actually playing? */
    function playing() {
        if (!USE_MEDIA) { return false; }
        var media = document.querySelectorAll('video, audio');
        for (var i = 0; i < media.length; i++) {
            if (!media[i].paused && !media[i].ended) { return true; }
        }
        return false;
    }

    function active() {
        if (ended) { return false; }
        // Playing media counts as activity, even behind another window.
        if (playing()) { return true; }
        if (document.visibilityState !== 'visible') { return false; }
        return (Date.now() - lastInput) < (inFrame() ? FRAME_MS : IDLE_MS);
    }

    function pad(n) { return n < 10 ? '0' + n : String(n); }

    function label(s) {
        var h = Math.floor(s / 3600);
        var m = Math.floor((s % 3600) / 60);
        return h > 0 ? h + ':' + pad(m) + ':' + pad(s % 60) : m + ':' + pad(s % 60);
    }

    function paint() {
        face.textContent = label(count);
        var running = active();
        clock.classList.toggle('is-paused', !running);
        if (icon) { icon.className = running ? 'bi bi-stopwatch' : 'bi bi-pause-circle'; }
        clock.title = ended
            ? 'Your session has ended. Reload the page to sign in again.'
            : (running
                ? 'Time you have been active this session. It pauses when you step away.'
                : 'Paused. The clock starts again when you do.');
    }

    // ------------------------------------------------------------- reporting

    function send(retry) {
        var body = new FormData();
        body.append('csrf_token', token);
        fetch('/heartbeat.php', {
            method: 'POST',
            credentials: 'same-origin',
            body: body
        }).then(function (r) {
            if (r.status === 401) { ended = true; paint(); return null; }
            // CSRF token rotated or expired: refresh it and retry once.
            if (r.status === 403 && !retry) { return refresh().then(function () { send(true); return null; }); }
            return r.ok ? r.json() : null;
        }).then(function (data) {
            if (data && typeof data.active === 'number') {
                count = data.active;
                paint();
            }
        }).catch(function () { /* a missed beat costs a minute, not the clock */ });
    }

    function refresh() {
        return fetch('/heartbeat.php', { credentials: 'same-origin' })
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (data) { if (data && data.token) { token = data.token; } })
            .catch(function () { /* the retry will simply fail too */ });
    }

    // ---------------------------------------------------------------- wiring

    function touch() { lastInput = Date.now(); }

    ['pointerdown', 'keydown', 'wheel', 'touchstart', 'scroll'].forEach(function (name) {
        window.addEventListener(name, touch, { passive: true });
    });

    // Pointer movement is noisy, so note it at most once a second.
    var lastMove = 0;
    window.addEventListener('pointermove', function () {
        var now = Date.now();
        if (now - lastMove > 1000) { lastMove = now; touch(); }
    }, { passive: true });

    document.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'visible') { touch(); }
        paint();
    });

    // Focus moving to a lab console fires no input event here.
    window.addEventListener('focus', touch);
    window.addEventListener('blur', function () { if (inFrame()) { touch(); } });

    // Tick the face locally so it moves every second; the beat corrects it.
    window.setInterval(function () {
        if (active()) { count += 1; }
        paint();
    }, 1000);

    window.setInterval(function () { if (active()) { send(false); } }, BEAT_MS);

    // First beat right away.
    send(false);
    paint();
}());
