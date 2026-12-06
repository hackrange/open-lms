/*
 * Resumable uploads: the browser half of /media-upload.php.
 *
 * Author: Tim Rice
 *
 * Sends a file in pieces; picking the same file again resumes it. A caller
 * passes a File and gets a media asset id back.
 *
 *   LmsUpload.send(file, {
 *       kinds:      'caption',                    // optional, narrows what is accepted
 *       onProgress: function (sent, total, bps) {},
 *       onNotice:   function (text) {},           // resuming, retrying, and so on
 *       control:    controlObject                 // optional, .cancel() stops it
 *   }).then(function (mediaId) { ... })
 */
(function () {
    'use strict';

    var ENDPOINT     = '/media-upload.php';
    var MAX_ATTEMPTS = 6;      // per piece, before giving up on a stalled network
    var MAX_RESYNCS  = 50;     // corrections from the server before we stop trusting it
    var BACKOFF_MS   = [1000, 2000, 4000, 8000, 15000, 30000];

    /* ---------------------------------------------------------------- csrf */
    function readToken() {
        var i = document.querySelector('input[name="csrf_token"]');
        return i ? i.value : '';
    }

    /* Keep every form on the page on the live token (see Security::sendCsrfHeader). */
    function absorbToken(xhr) {
        var t = xhr.getResponseHeader('X-CSRF-Token');
        if (!t) { return; }
        document.querySelectorAll('input[name="csrf_token"]').forEach(function (i) { i.value = t; });
    }

    /* ------------------------------------------------------- fingerprinting */
    function hex(buffer) {
        var b = new Uint8Array(buffer), s = '', i;
        for (i = 0; i < b.length; i++) { s += ('0' + b[i].toString(16)).slice(-2); }
        return s;
    }

    /* Stable name for the file without reading it. The server scopes it to one account. */
    function fingerprint(file) {
        var basis = file.name + '|' + file.size + '|' + (file.lastModified || 0);
        if (window.crypto && window.crypto.subtle && window.TextEncoder) {
            try {
                return window.crypto.subtle
                    .digest('SHA-256', new TextEncoder().encode(basis))
                    .then(function (buf) { return hex(buf); })
                    .catch(function () { return weakPrint(basis, file); });
            } catch (e) { /* fall through */ }
        }
        return Promise.resolve(weakPrint(basis, file));
    }

    /* Enough to tell one of an author's own files from another without SubtleCrypto. */
    function weakPrint(basis, file) {
        var h1 = 5381, h2 = 52711, i, c;
        for (i = 0; i < basis.length; i++) {
            c  = basis.charCodeAt(i);
            h1 = ((h1 * 33) ^ c) >>> 0;
            h2 = ((h2 * 31) + c) >>> 0;
        }
        var s = ('00000000' + h1.toString(16)).slice(-8)
              + ('00000000' + h2.toString(16)).slice(-8)
              + file.size.toString(36)
              + (file.lastModified || 0).toString(36);
        return s.replace(/[^A-Za-z0-9]/g, '').slice(0, 64);
    }

    /* ------------------------------------------------------------ requests */
    /* Resolves with {code, body} for any server answer, even a refusal.
     * Rejects only when the network never answered. */
    function post(fields, blob, control, onUploadProgress) {
        return new Promise(function (resolve, reject) {
            var fd = new FormData(), k;
            for (k in fields) {
                if (Object.prototype.hasOwnProperty.call(fields, k)) { fd.append(k, fields[k]); }
            }
            fd.append('csrf_token', readToken());
            if (blob) { fd.append('chunk', blob, 'chunk'); }

            var xhr = new XMLHttpRequest();
            xhr.open('POST', ENDPOINT, true);
            xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
            xhr.setRequestHeader('Accept', 'application/json');
            if (control) { control._xhr = xhr; }

            if (onUploadProgress) {
                xhr.upload.addEventListener('progress', function (ev) {
                    if (ev.lengthComputable) { onUploadProgress(ev.loaded); }
                });
            }
            xhr.addEventListener('load', function () {
                absorbToken(xhr);
                var body = {};
                try { body = JSON.parse(xhr.responseText); } catch (e) { body = {}; }
                resolve({ code: xhr.status, body: body, raw: xhr.responseText });
            });
            xhr.addEventListener('error',   function () { reject(new Error('network')); });
            xhr.addEventListener('timeout', function () { reject(new Error('timeout')); });
            xhr.addEventListener('abort',   function () { reject(new Error('cancelled')); });
            xhr.send(fd);
        });
    }

    function wait(ms) {
        return new Promise(function (resolve) { window.setTimeout(resolve, ms); });
    }

    function cancelled(control) {
        return !!(control && control.cancelledFlag);
    }

    /* --------------------------------------------------------------- send */
    function send(file, opts) {
        opts = opts || {};
        var control  = opts.control || {};
        var notice   = opts.onNotice   || function () {};
        var progress = opts.onProgress || function () {};

        control.cancelledFlag = false;
        control.cancel = function () {
            control.cancelledFlag = true;
            if (control._xhr) { try { control._xhr.abort(); } catch (e) { /* already done */ } }
        };

        var chunkBytes = 8388608;
        var sent       = 0;
        var resyncs    = 0;
        var startedAt  = Date.now();
        var baseline   = 0;   // bytes the server already had, which we did not send

        /* A refusal that is about this file, not about the connection. */
        function fail(message) {
            var e = new Error(message || 'Upload failed.');
            e.handled = true;
            return Promise.reject(e);
        }

        function rate() {
            var secs = (Date.now() - startedAt) / 1000;
            return secs > 0 ? (sent - baseline) / secs : 0;
        }

        function begin(print) {
            return post({
                action:      'begin',
                name:        file.name,
                size:        String(file.size),
                fingerprint: print
            }, null, control).then(function (res) {
                if (res.code === 403 && res.body && res.body.message) { return fail(res.body.message); }
                if (res.code !== 200 || !res.body || res.body.status !== 'ok') {
                    return fail((res.body && res.body.message) || 'The server would not start the upload.');
                }
                chunkBytes = res.body.chunk_bytes || chunkBytes;
                sent       = baseline = Math.min(res.body.received || 0, file.size);
                if (sent > 0) {
                    notice('Resuming at ' + Math.round((sent / file.size) * 100) + '% (the server already has '
                         + (sent / 1048576).toFixed(1) + ' MB of this file).');
                }
                progress(sent, file.size, 0);
                return res.body.upload;
            });
        }

        /* One piece, with its own retries. Resolves when the whole file is up. */
        function pump(upload, attempt) {
            if (cancelled(control)) { return fail('Upload cancelled.'); }
            if (sent >= file.size)  { return Promise.resolve(upload); }

            var end   = Math.min(sent + chunkBytes, file.size);
            var slice = file.slice(sent, end);
            var base  = sent;

            return post({ action: 'chunk', upload: upload, offset: String(base) }, slice, control,
                function (loaded) { progress(Math.min(base + loaded, file.size), file.size, rate()); }
            ).then(function (res) {
                if (res.code === 200 && res.body.status === 'ok') {
                    sent = res.body.received;
                    progress(sent, file.size, rate());
                    return pump(upload, 0);
                }
                // The server knows where the file ends; carry on from its count.
                if (res.code === 409 && typeof res.body.received === 'number') {
                    if (++resyncs > MAX_RESYNCS) { return fail(res.body.message || 'The upload kept slipping.'); }
                    sent = res.body.received;
                    progress(sent, file.size, rate());
                    return pump(upload, 0);
                }
                // Upload is gone from the server: start a fresh one.
                if (res.code === 410) {
                    notice('Starting the upload again.');
                    return fingerprint(file).then(begin).then(function (u) { return pump(u, 0); });
                }
                if (res.code >= 500) { return retry(upload, attempt, 'The server stumbled.'); }
                return fail(res.body.message || 'The upload was refused.');
            }, function (err) {
                if (err.message === 'cancelled' || cancelled(control)) { return fail('Upload cancelled.'); }
                return retry(upload, attempt, 'The connection dropped.');
            });
        }

        /* Wait, then ask the server how much it holds and carry on from there. */
        function retry(upload, attempt, why) {
            if (attempt >= MAX_ATTEMPTS) {
                return fail(why + ' The upload stopped after ' + (MAX_ATTEMPTS + 1)
                          + ' attempts. Press Upload again to carry on from where it got to.');
            }
            var delay = BACKOFF_MS[Math.min(attempt, BACKOFF_MS.length - 1)];
            notice(why + ' Trying again in ' + Math.round(delay / 1000) + 's (attempt '
                 + (attempt + 2) + ' of ' + (MAX_ATTEMPTS + 1) + ').');
            return wait(delay).then(function () {
                if (cancelled(control)) { return fail('Upload cancelled.'); }
                return post({ action: 'status', upload: upload }, null, control)
                    .then(function (res) {
                        if (res.code === 200 && typeof res.body.received === 'number') {
                            sent = res.body.received;
                            progress(sent, file.size, rate());
                            return pump(upload, attempt + 1);
                        }
                        // The upload is gone, so there is nothing to resume.
                        if (res.code === 410) {
                            return fingerprint(file).then(begin).then(function (u) { return pump(u, 0); });
                        }
                        return pump(upload, attempt + 1);
                    }, function () {
                        return retry(upload, attempt + 1, 'Still no answer.');
                    });
            });
        }

        function finish(upload) {
            notice('Finishing on the server...');
            var fields = { action: 'finish', upload: upload };
            if (opts.kinds) { fields.kinds = opts.kinds; }
            return post(fields, null, control).then(function (res) {
                if (res.code === 200 && res.body.status === 'ok') { return res.body.id; }
                if (res.code === 409 && typeof res.body.received === 'number' && res.body.received < file.size) {
                    // Fewer bytes than we thought. Send the rest and try again.
                    if (++resyncs > MAX_RESYNCS) { return fail(res.body.message || 'The upload kept slipping.'); }
                    sent = res.body.received;
                    return pump(upload, 0).then(function () { return finish(upload); });
                }
                return fail(res.body.message || 'The server could not store the file.');
            }, function () {
                return fail('The connection dropped while finishing. Press Upload again to carry on.');
            });
        }

        return fingerprint(file)
            .then(begin)
            .then(function (upload) {
                return pump(upload, 0).then(function () { return finish(upload); });
            });
    }

    window.LmsUpload = { send: send };
})();
