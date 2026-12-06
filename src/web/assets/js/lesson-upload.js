/*
 * Lesson editor save with resumable uploads.
 *
 * Author: Tim Rice
 *
 * Each file goes up first, in resumable pieces through LmsUpload
 * (chunked-upload.js). Its media id goes into the slot's picker and the form
 * then saves as a small ordinary post. With JavaScript off the files post inline.
 */
(function () {
    'use strict';

    var form = document.getElementById('lesson-edit-form');
    if (!form || !window.LmsUpload || !window.FormData) { return; }

    /* Every file input in the editor, and the field that names an already
     * uploaded file for the same slot. */
    var SLOTS = [
        { input: 'media_file',       field: 'media_id',          multi: false, kinds: '' },
        { input: 'captions_file',    field: 'captions_media_id', multi: false, kinds: 'caption' },
        { input: 'media_files',      field: 'existing_media',    multi: true,  kinds: '' },
        { input: 'attachment_files', field: 'attachment_ids',    multi: true,  kinds: 'pdf,file' }
    ];

    var wrap   = document.getElementById('lesson-upload-progress');
    var bar    = document.getElementById('lesson-upload-bar');
    var pct    = document.getElementById('lesson-upload-pct');
    var note   = document.getElementById('lesson-upload-note');
    var msg    = document.getElementById('lesson-upload-msg');
    var btn    = document.getElementById('lesson-save-btn');
    var cancel = document.getElementById('lesson-upload-cancel');

    var control = {};
    var saving  = false;   // set once the files are up and the form may post itself

    function mb(b) { return b / 1048576; }
    function alertBox(kind, text) {
        var d = document.createElement('div');
        d.className = 'alert alert-' + kind;
        d.textContent = text;
        msg.textContent = '';
        msg.appendChild(d);
    }
    function show(text) { note.textContent = text; }

    /** Name the uploaded asset in the slot's picker, so the save attaches it. */
    function record(slot, id, label) {
        var el = document.getElementById(slot.field) || form.querySelector('[name="' + slot.field + '"]');
        if (!slot.multi && el && el.tagName === 'SELECT') {
            var opt = document.createElement('option');
            opt.value = String(id);
            opt.textContent = label;
            el.appendChild(opt);
            el.value = String(id);
            return;
        }
        // Multi-value slots, and slots with no picker on the page, take a hidden field.
        var hidden = document.createElement('input');
        hidden.type  = 'hidden';
        hidden.name  = slot.multi ? slot.field + '[]' : slot.field;
        hidden.value = String(id);
        form.appendChild(hidden);
    }

    /** The files waiting to go up, in the order the author would expect. */
    function pending() {
        var list = [];
        SLOTS.forEach(function (slot) {
            var input = document.getElementById(slot.input);
            if (!input || !input.files) { return; }
            for (var i = 0; i < input.files.length; i++) {
                list.push({ slot: slot, input: input, file: input.files[i] });
            }
        });
        return list;
    }

    /** Upload them one after another; a slow uplink shares badly. */
    function upload(list, index) {
        if (index >= list.length) { return Promise.resolve(); }
        var item  = list[index];
        var total = list.length;
        var label = total > 1 ? 'File ' + (index + 1) + ' of ' + total + ': ' + item.file.name : item.file.name;

        pct.textContent = label;
        return window.LmsUpload.send(item.file, {
            control: control,
            kinds: item.slot.kinds,
            onNotice: show,
            onProgress: function (sent, size, bps) {
                var p = size > 0 ? Math.round((sent / size) * 100) : 0;
                bar.style.width = p + '%';
                pct.textContent = label + ' - ' + p + '% (' + mb(sent).toFixed(1) + ' / ' + mb(size).toFixed(1) + ' MB'
                    + (bps > 0 ? ', ' + mb(bps).toFixed(1) + ' MB/s' : '') + ')';
            }
        }).then(function (id) {
            record(item.slot, id, item.file.name + ' [#' + id + ']');
            return upload(list, index + 1);
        });
    }

    form.addEventListener('submit', function (e) {
        if (saving) { return; }            // the save that follows the uploads
        var list = pending();
        if (list.length === 0) { return; } // nothing to send first: save normally
        e.preventDefault();

        msg.textContent = '';
        show('');
        wrap.hidden = false;
        cancel.hidden = false;
        bar.style.width = '0%';
        btn.disabled = true;

        upload(list, 0).then(function () {
            // Clear the file inputs, or the save would upload the files a second time.
            list.forEach(function (item) { item.input.value = ''; });
            show('');
            pct.textContent = 'Saving the lesson...';
            cancel.hidden = true;
            saving = true;
            form.submit();
        }, function (err) {
            btn.disabled = false;
            cancel.hidden = true;
            show('');
            alertBox('error', (err && err.message) ? err.message : 'Upload failed.');
        });
    });

    cancel.addEventListener('click', function () {
        control.cancel();
        cancel.hidden = true;
        btn.disabled = false;
        show('Cancelled. The part already sent is kept for a day, so choosing the same'
           + ' file again carries on from here.');
    });
})();
