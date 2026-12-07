/*
 * Backup and restore progress overlay: a circular ring with a live percentage.
 * Queues the job, polls /admin/backup.php?progress=<token>, and reloads when
 * the job is done or failed. Upload-and-restore sends the file with XHR.
 *
 * Author: Tim Rice
 */
(function () {
    'use strict';

    var LABELS = {
        starting:      'Starting',
        queued:        'Waiting to start',
        done:          'Done',
        check:         'Checking the backup',
        snapshot:      'Safety snapshot',
        verify:        'Checking the safety snapshot',
        rollback:      'Putting the previous data back',
        dump:          'Reading database',
        package:       'Packaging files',
        finalize:      'Compressing archive',
        extract:       'Extracting archive',
        restore:       'Restoring database',
        migrate:       'Applying migrations',
        restore_files: 'Restoring files',
        uploading:     'Uploading'
    };

    var overlay, ringEl, pctEl, titleEl, detailEl, poller = null;

    function el(tag, cls) { var n = document.createElement(tag); if (cls) { n.className = cls; } return n; }

    function build() {
        overlay = el('div', 'bk-overlay');
        var card = el('div', 'bk-card');
        ringEl = el('div', 'bk-ring');
        var inner = el('div', 'bk-ring-inner');
        pctEl = el('div', 'bk-pct');
        pctEl.textContent = '0%';
        inner.appendChild(pctEl);
        ringEl.appendChild(inner);
        titleEl = el('div', 'bk-title');
        detailEl = el('div', 'bk-detail');
        card.appendChild(ringEl);
        card.appendChild(titleEl);
        card.appendChild(detailEl);
        overlay.appendChild(card);
        document.body.appendChild(overlay);
    }

    function setPct(p, phase, detail) {
        p = Math.max(0, Math.min(100, Math.round(p)));
        ringEl.style.setProperty('--bk-deg', (p * 3.6) + 'deg');
        pctEl.textContent = p + '%';
        var label = phase ? (LABELS[phase] || phase) : '';
        if (label && detail) { detailEl.textContent = label + ': ' + detail; }
        else { detailEl.textContent = label || detail || ''; }
    }

    function show(title) {
        if (!overlay) { build(); }
        titleEl.textContent = title;
        setPct(0, 'starting', '');
        overlay.classList.add('open');
    }

    function hide() {
        if (overlay) { overlay.classList.remove('open'); }
        stopPoll();
    }

    function token() {
        var a = new Uint8Array(16);
        (window.crypto || window.msCrypto).getRandomValues(a);
        var s = '';
        for (var i = 0; i < a.length; i++) { s += ('0' + a[i].toString(16)).slice(-2); }
        return s;
    }

    function startPoll(tk, mapFn) {
        stopPoll();
        poller = setInterval(function () {
            fetch('/admin/backup.php?progress=' + tk, {
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                cache: 'no-store',
                credentials: 'same-origin'
            }).then(function (r) { return r.json(); }).then(function (j) {
                var p = (typeof j.percent === 'number') ? j.percent : 0;
                if (j.state === 'done' || j.state === 'error') {
                    // The page shows the outcome (success or failure) on reload.
                    stopPoll();
                    if (j.state === 'done') { setPct(100, 'done', ''); }
                    window.location.href = '/admin/backup.php';
                    return;
                }
                if (mapFn) { p = mapFn(p); }
                setPct(p, j.phase || '', j.detail || '');
            }).catch(function () { /* keep last value; a restore can sign this session out */ });
        }, 1000);
    }

    function stopPoll() { if (poller) { clearInterval(poller); poller = null; } }

    function mb(bytes) { return Math.round(bytes / 1048576); }

    /* A refused job leaves this page open, so its forms need the token the server just issued. */
    function absorbToken(t) {
        if (!t) { return; }
        document.querySelectorAll('input[name="csrf_token"]').forEach(function (i) { i.value = t; });
    }

    function handleUpload(form, title, tk) {
        var fileIn = form.querySelector('input[type=file]');
        if (!fileIn || !fileIn.files || !fileIn.files.length) { return false; } // let native "required" handle it

        var fd = new FormData(form);
        fd.set('progress_token', tk);
        show(title);

        var xhr = new XMLHttpRequest();
        xhr.open('POST', form.getAttribute('action') || '/admin/backup.php', true);
        xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');

        // Upload fills the first half of the ring, the polled restore the second.
        xhr.upload.addEventListener('progress', function (ev) {
            if (!ev.lengthComputable) { return; }
            setPct((ev.loaded / ev.total) * 50, 'uploading', mb(ev.loaded) + ' / ' + mb(ev.total) + ' MB');
        });
        xhr.upload.addEventListener('load', function () {
            setPct(50, 'uploading', 'Upload complete');
        });
        xhr.addEventListener('load', function () {
            absorbToken(xhr.getResponseHeader('X-CSRF-Token'));
            var res = {};
            try { res = JSON.parse(xhr.responseText); } catch (e) { res = {}; }
            if (xhr.status === 200 && res.status === 'queued' && res.token) {
                startPoll(res.token, function (p) { return 50 + p * 0.5; });
            } else {
                hide();
                window.alert(res && res.message ? res.message : 'Restore failed.');
            }
        });
        xhr.addEventListener('error', function () {
            hide();
            window.alert('Upload failed (network error). Please try again.');
        });
        xhr.send(fd);
        return true;
    }

    document.addEventListener('DOMContentLoaded', function () {
        document.addEventListener('submit', function (e) {
            var form = e.target;
            if (!form || !form.matches || !form.matches('form[data-bk]')) { return; }
            // If a confirm dialog guards this form, wait until it is confirmed.
            if (form.hasAttribute('data-confirm') && form.dataset.confirmed !== '1') { return; }

            var kind  = form.getAttribute('data-bk');
            var title = form.getAttribute('data-bk-title') || 'Working';
            var tk = token();

            if (kind === 'upload') {
                if (handleUpload(form, title, tk)) { e.preventDefault(); }
                return;
            }

            // create / restore: ask the server to queue the job, then follow it.
            e.preventDefault();
            var fd = new FormData(form);
            fd.set('progress_token', tk);
            show(title);
            fetch(form.getAttribute('action') || '/admin/backup.php', {
                method: 'POST',
                body: fd,
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin'
            }).then(function (r) {
                absorbToken(r.headers.get('X-CSRF-Token'));
                return r.json();
            }).then(function (res) {
                if (res.status === 'queued' && res.token) {
                    setPct(0, 'queued', '');
                    startPoll(res.token, null);
                } else {
                    hide();
                    window.alert(res && res.message ? res.message : 'Could not start. Please try again.');
                }
            }).catch(function () {
                hide();
                window.alert('Could not start (network error). Please try again.');
            });
        }, false);

        // A job is already waiting or running: show its progress again.
        var active = document.getElementById('bk-active');
        var running = active ? active.getAttribute('data-token') : '';
        if (running) {
            show('Backup or restore in progress');
            setPct(0, 'queued', '');
            startPoll(running, null);
        }
    });
})();
