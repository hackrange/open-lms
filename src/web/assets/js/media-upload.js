/*
 * Media library upload. Sends the file in resumable pieces through LmsUpload
 * (chunked-upload.js). With JavaScript off the form posts the file in one request.
 *
 * Author: Tim Rice
 */
(function () {
    'use strict';

    var form = document.getElementById('media-upload-form');
    if (!form || !window.LmsUpload || !window.FormData) { return; }

    var fileIn = document.getElementById('media-file');
    var wrap   = document.getElementById('upload-progress');
    var bar    = document.getElementById('upload-bar');
    var pct    = document.getElementById('upload-pct');
    var note   = document.getElementById('upload-note');
    var msg    = document.getElementById('upload-msg');
    var btn    = document.getElementById('media-upload-btn');
    var cancel = document.getElementById('upload-cancel');

    function mb(bytes) { return bytes / 1048576; }
    function alertBox(kind, text) {
        var d = document.createElement('div');
        d.className = 'alert alert-' + kind;
        d.textContent = text;
        msg.textContent = '';
        msg.appendChild(d);
    }
    function eta(sent, total, bps) {
        if (bps <= 0 || sent >= total) { return ''; }
        var secs = Math.round((total - sent) / bps);
        if (secs < 90) { return ', about ' + secs + 's left'; }
        return ', about ' + Math.round(secs / 60) + ' min left';
    }

    var control = {};

    form.addEventListener('submit', function (e) {
        if (!fileIn.files || !fileIn.files.length) { return; } // let native "required" handle it
        e.preventDefault();

        var file = fileIn.files[0];
        msg.textContent = '';
        note.textContent = '';
        wrap.hidden = false;
        cancel.hidden = false;
        bar.style.width = '0%';
        pct.textContent = '0%';
        btn.disabled = true;

        window.LmsUpload.send(file, {
            control: control,
            onNotice: function (text) { note.textContent = text; },
            onProgress: function (sent, total, bps) {
                var p = total > 0 ? Math.round((sent / total) * 100) : 0;
                bar.style.width = p + '%';
                pct.textContent = p + '%  (' + mb(sent).toFixed(1) + ' / ' + mb(total).toFixed(1) + ' MB'
                    + (bps > 0 ? ', ' + mb(bps).toFixed(1) + ' MB/s' : '') + eta(sent, total, bps) + ')';
            }
        }).then(function (id) {
            bar.style.width = '100%';
            pct.textContent = '100%';
            note.textContent = '';
            cancel.hidden = true;
            alertBox('success', 'Uploaded (asset #' + id + '). Refreshing the library...');
            // Fetch the page afresh, never reload(): a reload would resubmit the form post.
            window.setTimeout(function () {
                window.location.assign(window.location.pathname + window.location.search);
            }, 800);
        }, function (err) {
            btn.disabled = false;
            cancel.hidden = true;
            wrap.hidden = false;   // leave the bar showing how far it got
            note.textContent = '';
            alertBox('error', (err && err.message) ? err.message : 'Upload failed.');
        });
    });

    cancel.addEventListener('click', function () {
        control.cancel();
        cancel.hidden = true;
        btn.disabled = false;
        note.textContent = 'Cancelled. The part already sent is kept for a day, so'
                         + ' choosing the same file again carries on from here.';
    });
})();
