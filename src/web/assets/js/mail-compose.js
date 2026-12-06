/*
 * Reusable compose/reply overlay for the in-LMS mail client. Exposes
 * window.LmsMailCompose.open(mode, prefill). Used by mail.js (the app) and by
 * the single-message pop-out (mail-view.php). No inline handlers (strict CSP).
 *
 * prefill: { title, to, cc, subject, id }
 *
 * Author: Tim Rice
 */
(function () {
    'use strict';

    var overlay = document.getElementById('mail-compose-overlay');
    if (!overlay) { return; }

    /** Read the CSRF token when needed; a compose window outlives page load and the token rotates. */
    function csrf() {
        return overlay.getAttribute('data-csrf') || '';
    }

    /** Pick up the current token from a server reply. */
    function absorbCsrf(r) {
        var t = r.headers.get('X-CSRF-Token');
        if (t && t !== overlay.getAttribute('data-csrf')) {
            overlay.setAttribute('data-csrf', t);
        }
        return r;
    }

    var cTitle = document.getElementById('compose-title');
    var cMode = document.getElementById('compose-mode');
    var cId = document.getElementById('compose-id');
    var cTo = document.getElementById('compose-to');
    var cCc = document.getElementById('compose-cc');
    var cSubject = document.getElementById('compose-subject');
    var cBody = document.getElementById('compose-body');
    var cStatus = document.getElementById('compose-status');
    var cFiles = document.getElementById('compose-files');
    var cAttachList = document.getElementById('compose-attach-list');
    var attachBtn = document.getElementById('compose-attach-btn');
    var cSave = document.getElementById('compose-save');
    var cDiscard = document.getElementById('compose-discard');
    var cDraftId = document.getElementById('compose-draft-id');

    var files = [];   // File objects staged for this message

    // ------------------------------------------------------------- drafting
    // Autosave shortly after typing stops, and again on the way out.
    var SAVE_AFTER_MS = 2500;
    var saveTimer = null;
    var dirty = false;
    var saving = false;

    function hasContent() {
        return (cTo.value.trim() !== '' || cCc.value.trim() !== ''
             || cSubject.value.trim() !== '' || cBody.textContent.trim() !== '');
    }

    function draftFields() {
        var fd = new FormData();
        fd.append('csrf_token', csrf());
        fd.append('draft_id', cDraftId.value);
        fd.append('mode', cMode.value);
        fd.append('id', cId.value);
        fd.append('to', cTo.value);
        fd.append('cc', cCc.value);
        fd.append('subject', cSubject.value);
        fd.append('body', cBody.innerHTML);
        if (signatureInserted) { fd.append('sig_included', '1'); }
        return fd;
    }

    function saveDraft(announce) {
        if (saving || !hasContent()) { return; }
        saving = true;
        dirty = false;
        if (announce) { setStatus('Saving...', ''); }
        fetch('/mail-draft.php', { method: 'POST', credentials: 'same-origin', body: draftFields() })
            .then(absorbCsrf)
            .then(function (r) { return r.json().then(function (j) { return { ok: r.ok, body: j }; }); })
            .then(function (res) {
                saving = false;
                if (res.ok && res.body.ok) {
                    cDraftId.value = res.body.id || cDraftId.value;
                    cDiscard.hidden = false;
                    setStatus('Saved ' + new Date().toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' }), 'ok');
                    draftsChanged();
                } else {
                    dirty = true;   // it did not save, so it is still unsaved
                    setStatus((res.body && res.body.error) ? res.body.error : 'Could not save the draft.', 'error');
                }
            })
            .catch(function () {
                saving = false;
                dirty = true;
                setStatus('Could not save the draft.', 'error');
            });
    }

    function scheduleSave() {
        dirty = true;
        if (saveTimer) { window.clearTimeout(saveTimer); }
        saveTimer = window.setTimeout(function () { saveDraft(false); }, SAVE_AFTER_MS);
    }

    /** Save on the way out. sendBeacon survives the page going away; fetch does not. */
    function saveOnExit() {
        if (!dirty || saving || !hasContent()) { return; }
        dirty = false;
        if (navigator.sendBeacon) {
            navigator.sendBeacon('/mail-draft.php', draftFields());
        } else {
            saveDraft(false);
        }
    }

    function discardDraft() {
        if (!window.confirm('Throw this message away? A saved draft is deleted too.')) { return; }
        var id = cDraftId.value;
        dirty = false;
        if (saveTimer) { window.clearTimeout(saveTimer); }
        if (id === '') { resetDraft(); close(); return; }
        var fd = new FormData();
        fd.append('csrf_token', csrf());
        fd.append('action', 'discard');
        fd.append('draft_id', id);
        fetch('/mail-draft.php', { method: 'POST', credentials: 'same-origin', body: fd })
            .then(absorbCsrf)
            .then(function () { resetDraft(); draftsChanged(); close(); })
            .catch(function () { setStatus('Could not delete the draft.', 'error'); });
    }

    function resetDraft() {
        cDraftId.value = '';
        dirty = false;
        cDiscard.hidden = true;
        if (saveTimer) { window.clearTimeout(saveTimer); saveTimer = null; }
    }

    function setStatus(text, kind) {
        cStatus.className = 'mail-compose-status' + (kind ? ' ' + kind : '');
        cStatus.textContent = text;
    }

    /** Tell the mail client its Drafts folder is out of date. */
    function draftsChanged() {
        var target = windowMode && window.opener ? window.opener : window;
        try { target.dispatchEvent(new CustomEvent('lms-mail-drafts-changed')); } catch (e) { /* nothing listening */ }
    }

    function fmtSize(n) {
        if (n < 1024) { return n + ' B'; }
        if (n < 1048576) { return (n / 1024).toFixed(0) + ' KB'; }
        return (n / 1048576).toFixed(1) + ' MB';
    }

    function renderFiles() {
        cAttachList.textContent = '';
        files.forEach(function (f, idx) {
            var li = document.createElement('li');
            var name = document.createElement('span');
            name.textContent = f.name + ' (' + fmtSize(f.size) + ')';
            var rm = document.createElement('button');
            rm.type = 'button';
            rm.className = 'mail-attach-remove';
            rm.setAttribute('aria-label', 'Remove attachment');
            rm.textContent = '×';
            rm.addEventListener('click', function () {
                files.splice(idx, 1);
                renderFiles();
            });
            li.appendChild(name);
            li.appendChild(rm);
            cAttachList.appendChild(li);
        });
    }

    /** The signature, fetched once per page and refreshed when it is edited. */
    var sig = null;
    function setSignature(p) { sig = p || null; }
    function loadSignature() {
        if (sig !== null) { return Promise.resolve(sig); }
        return fetch('/mail-signature.php', { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (p) { sig = p; return sig; })
            .catch(function () { sig = { signature: '', sign_new: false, sign_reply: false }; return sig; });
    }

    /** Place the signature in a fresh compose window, caret above it. */
    function applySignature(mode) {
        // A handed-over message already has its signature.
        if (windowMode) { return; }
        loadSignature().then(function (p) {
            if (!p || !p.signature) { return; }
            var wanted = mode === 'new' ? p.sign_new !== false : p.sign_reply !== false;
            if (!wanted) { return; }
            var pad = document.createElement('div');
            pad.innerHTML = '<br>';
            var block = document.createElement('div');
            block.style.color = '#444';
            block.innerHTML = p.signature;
            cBody.appendChild(pad);
            cBody.appendChild(block);
            signatureInserted = true;
            try {
                var r = document.createRange();
                r.setStart(pad, 0);
                r.collapse(true);
                var sel = window.getSelection();
                sel.removeAllRanges();
                sel.addRange(r);
            } catch (e) { /* caret placement is a nicety, not a requirement */ }
        });
    }

    var signatureInserted = false;

    function open(mode, prefill) {
        prefill = prefill || {};
        cMode.value = mode || 'new';
        cId.value = prefill.id || '';
        cTo.value = prefill.to || '';
        cCc.value = prefill.cc || '';
        cSubject.value = prefill.subject || '';
        cBody.innerHTML = prefill.body || '';
        // A resumed draft already carries its signature and quoted original.
        signatureInserted = !!prefill.signed;
        files = [];
        renderFiles();
        resetDraft();
        cDraftId.value = prefill.draftId || '';
        cDiscard.hidden = cDraftId.value === '';
        setStatus('', '');
        cTitle.textContent = prefill.title || 'New message';
        overlay.hidden = false;
        centerOnce();
        if (!prefill.body) { applySignature(cMode.value === 'new' ? 'new' : 'reply'); }
        if (mode && mode !== 'new') { cBody.focus(); }
        else { cTo.focus(); }
    }

    function close() {
        // Closing keeps the draft; Discard is what throws it away.
        saveOnExit();
        if (windowMode) { window.close(); return; }
        overlay.hidden = true;
    }

    // ------------------------------------------------- its own browser window
    var windowMode = false;

    /**
     * Hand this message to a real window and shut the floating one. The draft
     * goes through sessionStorage, not the URL (too long, and kept in history).
     */
    function popOut() {
        // File objects cannot be handed to another window.
        if (files.length > 0 &&
            !window.confirm('Attachments cannot move to the new window. Open it anyway and attach them again there?')) {
            return;
        }
        var draft = {
            mode: cMode.value,
            id: cId.value,
            to: cTo.value,
            cc: cCc.value,
            subject: cSubject.value,
            body: cBody.innerHTML,
            title: cTitle.textContent,
            signed: signatureInserted,
            // same draft, not a second one
            draftId: cDraftId.value
        };
        if (saveTimer) { window.clearTimeout(saveTimer); saveTimer = null; }
        dirty = false;
        var key = 'lmsdraft:' + Date.now() + ':' + Math.random().toString(36).slice(2);
        try {
            window.sessionStorage.setItem(key, JSON.stringify(draft));
        } catch (e) {
            window.alert('This browser will not allow the message to be moved to a new window.');
            return;
        }
        var w = Math.min(Math.max(window.screen.availWidth - 260, 720), 1200);
        var h = Math.max(window.screen.availHeight - 160, 560);
        var win = window.open(
            '/mail-compose-window.php?k=' + encodeURIComponent(key),
            'lmscompose_' + key,
            'width=' + w + ',height=' + h + ',menubar=no,toolbar=no,location=no,resizable=yes,scrollbars=yes'
        );
        if (!win) {
            window.alert('Allow pop-up windows for this site to open a message in its own window.');
            return;
        }
        try { win.focus(); } catch (e) { /* focus is a courtesy */ }
        overlay.hidden = true;   // the floating copy is done; the window owns it now
    }

    /** Fill and show the composer as the whole window, from a handed-over draft. */
    function openWindowMode(draft) {
        windowMode = true;
        document.body.classList.add('mail-compose-standalone');
        open(draft.mode || 'new', draft);
        // open() clears the body; this draft already includes any signature.
        cBody.innerHTML = draft.body || '';
        signatureInserted = !!draft.signed;
        cDraftId.value = draft.draftId || '';
        cDiscard.hidden = cDraftId.value === '';
        var pop = document.getElementById('compose-popout');
        if (pop) { pop.hidden = true; }        // already where it was going
        cBody.focus();
    }

    /** Pick up a draft saved earlier, as a message being written afresh. */
    function openDraft(d) {
        open('new', {
            title: 'Draft',
            to: d.to || '',
            cc: d.cc || '',
            subject: d.subject || '',
            body: d.body || '',
            signed: true,
            draftId: d.id || ''
        });
    }

    // ---- Draggable / resizable window -------------------------------------
    var box = overlay.querySelector('.mail-compose');
    var head = document.getElementById('compose-head') || overlay.querySelector('.mail-compose-head');
    var positioned = false;

    function centerOnce() {
        if (positioned || !box) { return; }
        var w = box.offsetWidth || 620;
        var h = box.offsetHeight || 500;
        box.style.left = Math.max(8, Math.round((window.innerWidth - w) / 2)) + 'px';
        box.style.top = Math.max(8, Math.round((window.innerHeight - h) / 3)) + 'px';
        positioned = true;
    }

    if (head && box) {
        var dragging = false, offX = 0, offY = 0;
        head.addEventListener('mousedown', function (e) {
            if (e.target.closest('.mail-compose-close')) { return; }
            dragging = true;
            offX = e.clientX - box.offsetLeft;
            offY = e.clientY - box.offsetTop;
            e.preventDefault();
        });
        document.addEventListener('mousemove', function (e) {
            if (!dragging) { return; }
            var x = Math.min(Math.max(0, e.clientX - offX), window.innerWidth - 80);
            var y = Math.min(Math.max(0, e.clientY - offY), window.innerHeight - 40);
            box.style.left = x + 'px';
            box.style.top = y + 'px';
        });
        document.addEventListener('mouseup', function () { dragging = false; });
    }

    /** The whole message, with the token as it stands at this moment. */
    function sendFields() {
        var fd = new FormData();
        fd.append('csrf_token', csrf());
        fd.append('mode', cMode.value);
        fd.append('id', cId.value);
        // The server clears the draft after sending.
        fd.append('draft_id', cDraftId.value);
        fd.append('to', cTo.value);
        fd.append('cc', cCc.value);
        fd.append('subject', cSubject.value);
        fd.append('body', cBody.innerHTML);
        // Signature is already in the body; the server must not add another.
        if (signatureInserted) { fd.append('sig_included', '1'); }
        files.forEach(function (f) { fd.append('attachments[]', f, f.name); });
        return fd;
    }

    function send(e) {
        e.preventDefault();
        // No autosave behind a message on its way out.
        if (saveTimer) { window.clearTimeout(saveTimer); saveTimer = null; }
        dirty = false;
        setStatus('Sending...', '');
        post(true);
    }

    /**
     * Send the message. A 403 means the CSRF token rotated; the refusal carries
     * the current one and nothing was sent, so one retry is safe.
     */
    function post(mayRetry) {
        fetch('/mail-send.php', { method: 'POST', credentials: 'same-origin', body: sendFields() })
            .then(absorbCsrf)
            .then(function (r) {
                return r.json().then(function (j) { return { ok: r.ok, status: r.status, body: j }; });
            })
            .then(function (res) {
                if (res.ok && res.body.ok) {
                    cStatus.className = 'mail-compose-status ok';
                    cStatus.textContent = 'Sent.';
                    resetDraft();   // nothing left to save on the way out
                    draftsChanged();
                    setTimeout(close, 700);
                    return;
                }
                if (res.status === 403 && mayRetry) {
                    post(false);
                    return;
                }
                cStatus.className = 'mail-compose-status error';
                cStatus.textContent = (res.body && res.body.error) ? res.body.error : 'Could not send.';
            })
            .catch(function () {
                cStatus.className = 'mail-compose-status error';
                cStatus.textContent = 'Could not send.';
            });
    }

    document.getElementById('compose-close').addEventListener('click', close);
    overlay.addEventListener('click', function (e) { if (e.target === overlay) { close(); } });
    document.getElementById('compose-form').addEventListener('submit', send);

    cSave.addEventListener('click', function () {
        if (saveTimer) { window.clearTimeout(saveTimer); saveTimer = null; }
        if (!hasContent()) { setStatus('Nothing to save yet.', ''); return; }
        saveDraft(true);
    });
    cDiscard.addEventListener('click', discardDraft);

    [cTo, cCc, cSubject].forEach(function (f) { f.addEventListener('input', scheduleSave); });
    cBody.addEventListener('input', scheduleSave);

    window.addEventListener('beforeunload', saveOnExit);

    attachBtn.addEventListener('click', function () { cFiles.click(); });
    cFiles.addEventListener('change', function () {
        Array.prototype.forEach.call(cFiles.files, function (f) { files.push(f); });
        cFiles.value = '';
        renderFiles();
    });

    Array.prototype.forEach.call(overlay.querySelectorAll('.mail-compose-toolbar [data-cmd]'), function (btn) {
        btn.addEventListener('mousedown', function (e) {
            e.preventDefault();
            var cmd = btn.getAttribute('data-cmd');
            if (cmd === 'createLink') {
                var url = window.prompt('Link URL');
                if (url) { document.execCommand('createLink', false, url); }
            } else {
                document.execCommand(cmd, false, null);
            }
        });
    });

    var popBtn = document.getElementById('compose-popout');
    if (popBtn) { popBtn.addEventListener('click', popOut); }

    window.LmsMailCompose = {
        open: open,
        openDraft: openDraft,
        close: close,
        setSignature: setSignature,
        openWindowMode: openWindowMode
    };
})();
