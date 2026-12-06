/*
 * In-LMS mail client. Talks to mail-api.php (JSON), mail-body.php (sandboxed
 * message body) and mail-send.php (compose/reply). No inline handlers, so it
 * satisfies the strict CSP.
 *
 * Author: Tim Rice
 */
(function () {
    'use strict';

    var app = document.getElementById('mailapp');
    if (!app) { return; }
    var ME = (app.getAttribute('data-me') || '').toLowerCase();
    var PAGE = 50;

    var state = {
        folder: 'inbox',
        folderName: 'Inbox',
        search: '',
        skip: 0,
        messages: [],
        currentId: null,
        more: false,
        loading: false,
        selected: {},
        lastPicked: null,
        folders: []
    };
    var dragIds = [];

    var el = {
        folders: document.getElementById('mail-folders'),
        list: document.getElementById('mail-list'),
        listInner: document.getElementById('mail-list-inner'),
        more: document.getElementById('mail-more'),
        empty: document.getElementById('mail-empty'),
        msg: document.getElementById('mail-msg'),
        frame: document.getElementById('mail-frame'),
        subject: document.getElementById('msg-subject'),
        from: document.getElementById('msg-from'),
        fromAddr: document.getElementById('msg-fromaddr'),
        to: document.getElementById('msg-to'),
        date: document.getElementById('msg-date'),
        attachments: document.getElementById('msg-attachments'),
        outlook: document.getElementById('msg-outlook'),
        searchInput: document.getElementById('mail-search'),
        searchForm: document.getElementById('mail-search-form'),
        selectAll: document.getElementById('mail-selectall'),
        selCount: document.getElementById('mail-selcount'),
        bulk: document.getElementById('mail-bulk'),
        moveTo: document.getElementById('mail-moveto')
    };

    function csrf() {
        var o = document.getElementById('mail-compose-overlay');
        return o ? (o.getAttribute('data-csrf') || '') : '';
    }

    /** Keep the page's CSRF token current from each server reply; this window outlives page load. */
    function absorbCsrf(r) {
        var t = r.headers.get('X-CSRF-Token');
        var o = document.getElementById('mail-compose-overlay');
        if (t && o && t !== o.getAttribute('data-csrf')) {
            o.setAttribute('data-csrf', t);
        }
        return r;
    }

    // -------------------------------------------------------------- helpers
    function fmtDate(iso, withTime) {
        if (!iso) { return ''; }
        var d = new Date(iso);
        if (isNaN(d.getTime())) { return ''; }
        var now = new Date();
        var opts;
        if (withTime) {
            opts = { month: 'short', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit' };
        } else if (d.toDateString() === now.toDateString()) {
            opts = { hour: 'numeric', minute: '2-digit' };
        } else {
            opts = { month: 'short', day: 'numeric' };
        }
        return d.toLocaleString(undefined, opts);
    }

    function apiUrl(params) {
        var q = Object.keys(params).map(function (k) {
            return encodeURIComponent(k) + '=' + encodeURIComponent(params[k]);
        }).join('&');
        return '/mail-api.php?' + q;
    }

    function getJson(url) {
        return fetch(url, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
            .then(absorbCsrf)
            .then(function (r) { return r.json().then(function (j) { return { ok: r.ok, body: j }; }); });
    }

    // -------------------------------------------------------------- folders
    function loadFolders() {
        getJson(apiUrl({ action: 'folders' })).then(function (res) {
            el.folders.textContent = '';
            if (!res.ok || !res.body.folders) { return; }
            res.body.folders.forEach(function (f) {
                var b = document.createElement('button');
                b.type = 'button';
                b.className = 'mail-folder' + (isActiveFolder(f.id, f.name) ? ' active' : '');
                b.setAttribute('data-id', f.id);
                b.setAttribute('data-name', f.name);
                var name = document.createElement('span');
                name.textContent = f.name;
                b.appendChild(name);
                if (f.unread > 0) {
                    var badge = document.createElement('span');
                    badge.className = 'badge';
                    badge.textContent = f.unread;
                    b.appendChild(badge);
                }
                b.addEventListener('click', function () {
                    state.folder = f.id;
                    state.folderName = f.name;
                    state.search = '';
                    el.searchInput.value = '';
                    clearSelection();
                    markActiveFolder();
                    loadList(true);
                });
                // Dropping messages on a folder moves them there.
                b.addEventListener('dragover', function (ev) {
                    if (dragIds.length === 0) { return; }
                    ev.preventDefault();
                    ev.dataTransfer.dropEffect = 'move';
                    b.classList.add('drop-target');
                });
                b.addEventListener('dragleave', function () { b.classList.remove('drop-target'); });
                b.addEventListener('drop', function (ev) {
                    b.classList.remove('drop-target');
                    if (dragIds.length === 0) { return; }
                    ev.preventDefault();
                    // Move what was dragged, which may differ from the selection.
                    var ids = dragIds.slice();
                    dragIds = [];
                    clearSelection();
                    ids.forEach(function (id) { setSelected(id, true); });
                    syncSelectionUi();
                    bulk('move', { folder: f.id });
                });
                el.folders.appendChild(b);
            });
            state.folders = res.body.folders;
            fillMoveMenu();
        });
    }

    /** The "move to" picker mirrors the folder list, minus where we already are. */
    function fillMoveMenu() {
        if (!el.moveTo) { return; }
        el.moveTo.textContent = '';
        var first = document.createElement('option');
        first.value = '';
        first.textContent = 'Move to...';
        el.moveTo.appendChild(first);
        state.folders.forEach(function (f) {
            if (f.id === state.folder) { return; }
            var o = document.createElement('option');
            o.value = f.id;
            o.textContent = f.name;
            el.moveTo.appendChild(o);
        });
    }

    function isActiveFolder(id, name) {
        if (id === state.folder) { return true; }
        return state.folder === 'inbox' && (name || '').toLowerCase() === 'inbox';
    }

    function markActiveFolder() {
        Array.prototype.forEach.call(el.folders.children, function (b) {
            b.classList.toggle('active', isActiveFolder(b.getAttribute('data-id'), b.getAttribute('data-name')));
        });
    }

    // ---------------------------------------------------------- message list
    function loadList(reset) {
        if (state.loading) { return; }
        state.loading = true;
        if (reset) {
            state.skip = 0;
            state.messages = [];
            state.more = false;
            state.selected = {};
            state.lastPicked = null;
            syncSelectionUi();
            el.listInner.textContent = '';
            if (el.list) { el.list.scrollTop = 0; }
        }
        var params = state.search
            ? { action: 'list', search: state.search }
            : { action: 'list', folder: state.folder, skip: state.skip };
        el.more.hidden = true;
        el.more.textContent = 'Loading...';
        getJson(apiUrl(params)).then(function (res) {
            state.loading = false;
            el.more.textContent = 'Load more';
            if (!res.ok) {
                if (reset) { el.listInner.textContent = ''; }
                var err = document.createElement('div');
                err.style.padding = '14px';
                err.className = 'muted';
                err.textContent = (res.body && res.body.error) ? res.body.error : 'Could not load messages.';
                el.listInner.appendChild(err);
                return;
            }
            var msgs = res.body.messages || [];
            if (reset && msgs.length === 0) {
                var none = document.createElement('div');
                none.style.padding = '14px';
                none.className = 'muted';
                none.textContent = 'No messages.';
                el.listInner.appendChild(none);
            }
            msgs.forEach(function (m) {
                state.messages.push(m);
                el.listInner.appendChild(renderRow(m));
            });
            state.more = !!res.body.more;
            el.more.hidden = !state.more;
        }, function () {
            state.loading = false;
            el.more.textContent = 'Load more';
        });
    }

    function renderRow(m) {
        // A div, not a button: the row holds its own checkbox.
        var row = document.createElement('div');
        row.className = 'mail-row' + (m.unread ? ' unread' : '');
        row.setAttribute('data-id', m.id);
        row.setAttribute('role', 'button');
        row.setAttribute('tabindex', '0');
        row.draggable = true;

        var pick = document.createElement('input');
        pick.type = 'checkbox';
        pick.className = 'mail-row-pick';
        pick.setAttribute('aria-label', 'Select message');
        pick.checked = !!state.selected[m.id];
        pick.addEventListener('click', function (ev) {
            ev.stopPropagation();          // picking is not opening
            toggleSelect(m.id, pick.checked, ev.shiftKey);
        });
        row.appendChild(pick);

        var main = document.createElement('div');
        main.className = 'mail-row-main';

        var top = document.createElement('div');
        top.className = 'mail-row-top';
        var from = document.createElement('span');
        from.className = 'mail-row-from';
        // In Sent/Drafts (message is from the signed-in user), show who it went TO.
        var outgoing = ME !== '' && (m.fromAddr || '').toLowerCase() === ME;
        from.textContent = outgoing ? ('To: ' + (m.to || '')) : m.from;
        var date = document.createElement('span');
        date.className = 'mail-row-date';
        date.textContent = fmtDate(m.date, false);
        top.appendChild(from);
        top.appendChild(date);

        var subj = document.createElement('div');
        subj.className = 'mail-row-subject';
        if (m.hasAttach) {
            var clip = document.createElement('i');
            clip.className = 'bi bi-paperclip';
            subj.appendChild(clip);
            subj.appendChild(document.createTextNode(' '));
        }
        subj.appendChild(document.createTextNode(m.subject || '(no subject)'));

        var prev = document.createElement('div');
        prev.className = 'mail-row-preview';
        prev.textContent = m.preview || '';

        main.appendChild(top);
        main.appendChild(subj);
        main.appendChild(prev);
        row.appendChild(main);
        row.addEventListener('click', function () { openMessage(m, row); });
        row.addEventListener('dblclick', function () {
            // Drafts open in the composer either way, never in their own window.
            if (inDrafts()) { openMessage(m, row); return; }
            openMessageWindow(m.id);
        });
        row.addEventListener('keydown', function (ev) {
            if (ev.key === 'Enter' || ev.key === ' ') { ev.preventDefault(); openMessage(m, row); }
        });
        // Dragging a selected row carries the whole selection.
        row.addEventListener('dragstart', function (ev) {
            var ids = state.selected[m.id] ? selectedIds() : [m.id];
            dragIds = ids;
            row.classList.add('dragging');
            try {
                ev.dataTransfer.effectAllowed = 'move';
                ev.dataTransfer.setData('text/plain', ids.join(' '));
            } catch (e) { /* older browsers */ }
        });
        row.addEventListener('dragend', function () {
            dragIds = [];
            row.classList.remove('dragging');
        });
        return row;
    }

    // ------------------------------------------------------------ selection
    function selectedIds() {
        return Object.keys(state.selected);
    }

    function rowFor(id) {
        return el.listInner.querySelector('.mail-row[data-id="' + cssEscape(id) + '"]');
    }

    /** Pick or unpick one message. With shift, the whole range since the last pick follows. */
    function toggleSelect(id, on, withShift) {
        var idx = state.messages.findIndex(function (m) { return m.id === id; });
        if (withShift && state.lastPicked !== null && idx > -1) {
            var from = Math.min(idx, state.lastPicked);
            var to   = Math.max(idx, state.lastPicked);
            for (var i = from; i <= to; i++) {
                setSelected(state.messages[i].id, on);
            }
        } else {
            setSelected(id, on);
        }
        if (idx > -1) { state.lastPicked = idx; }
        syncSelectionUi();
    }

    function setSelected(id, on) {
        if (on) { state.selected[id] = true; } else { delete state.selected[id]; }
        var row = rowFor(id);
        if (row) {
            row.classList.toggle('picked', !!on);
            var box = row.querySelector('.mail-row-pick');
            if (box) { box.checked = !!on; }
        }
    }

    function clearSelection() {
        selectedIds().forEach(function (id) { setSelected(id, false); });
        state.lastPicked = null;
        syncSelectionUi();
    }

    function syncSelectionUi() {
        var n = selectedIds().length;
        if (el.bulk) { el.bulk.hidden = n === 0; }
        if (el.list) { el.list.classList.toggle('has-selection', n > 0); }
        if (el.selCount) {
            el.selCount.textContent = n === 0 ? 'Select all' : (n + ' selected');
        }
        if (el.selectAll) {
            el.selectAll.checked = n > 0 && n === state.messages.length;
            el.selectAll.indeterminate = n > 0 && n < state.messages.length;
        }
    }

    // --------------------------------------------------------- bulk actions
    /** Run one operation over the current selection, then refresh what changed. */
    function bulk(op, extra) {
        var ids = selectedIds();
        if (ids.length === 0) { return Promise.resolve(); }
        var fd = new FormData();
        fd.append('csrf_token', csrf());
        fd.append('op', op);
        ids.forEach(function (id) { fd.append('ids[]', id); });
        if (extra) {
            Object.keys(extra).forEach(function (k) { fd.append(k, extra[k]); });
        }
        return fetch('/mail-actions.php', { method: 'POST', credentials: 'same-origin', body: fd })
            .then(absorbCsrf)
            .then(function (r) { return r.json().then(function (j) { return { ok: r.ok, body: j }; }); })
            .then(function (res) {
                if (!res.ok || !res.body.ok) {
                    window.alert((res.body && res.body.error)
                        ? res.body.error
                        : 'Some messages could not be updated.');
                }
                // Read state changes in place; anything that moves leaves the view.
                if (op === 'read' || op === 'unread') {
                    ids.forEach(function (id) {
                        var row = rowFor(id);
                        if (row) { row.classList.toggle('unread', op === 'unread'); }
                    });
                    clearSelection();
                    loadFolders();
                    return;
                }
                if (op === 'flag' || op === 'unflag') {
                    ids.forEach(function (id) {
                        var row = rowFor(id);
                        if (row) { row.classList.toggle('flagged', op === 'flag'); }
                    });
                    clearSelection();
                    return;
                }
                ids.forEach(function (id) {
                    var row = rowFor(id);
                    if (row && row.parentNode) { row.parentNode.removeChild(row); }
                    if (state.currentId === id) {
                        state.currentId = null;
                        el.msg.hidden = true;
                        el.empty.hidden = false;
                    }
                });
                state.messages = state.messages.filter(function (m) { return ids.indexOf(m.id) === -1; });
                clearSelection();
                loadFolders();
            })
            .catch(function () { window.alert('Could not reach the mail service.'); });
    }

    function wireBulk() {
        Array.prototype.forEach.call(document.querySelectorAll('[data-bulk]'), function (b) {
            b.addEventListener('click', function () {
                var op = b.getAttribute('data-bulk');
                if (op === 'delete' && !window.confirm('Delete the selected messages? They move to Deleted Items.')) {
                    return;
                }
                bulk(op);
            });
        });
        if (el.selectAll) {
            el.selectAll.addEventListener('change', function () {
                if (el.selectAll.checked) {
                    state.messages.forEach(function (m) { setSelected(m.id, true); });
                } else {
                    clearSelection();
                }
                syncSelectionUi();
            });
        }
        if (el.moveTo) {
            el.moveTo.addEventListener('change', function () {
                var dest = el.moveTo.value;
                el.moveTo.selectedIndex = 0;
                if (dest) { bulk('move', { folder: dest }); }
            });
        }
        var fwd = document.getElementById('mail-bulk-forward');
        if (fwd) {
            fwd.addEventListener('click', function () {
                var ids = selectedIds();
                if (ids.length === 0) { return; }
                openCompose('forwardMany', {
                    title: 'Forward ' + ids.length + ' message' + (ids.length === 1 ? '' : 's'),
                    subject: '',
                    to: '',
                    cc: '',
                    id: ids.join(',')
                });
            });
        }
    }

    // -------------------------------------------------------------- reading
    /** Is the folder on show the one holding messages that are not finished? */
    function inDrafts() {
        return (state.folderName || '').toLowerCase() === 'drafts';
    }

    /** Open a draft in the composer to carry on writing. */
    function openDraft(m, row) {
        Array.prototype.forEach.call(el.listInner.querySelectorAll('.mail-row'), function (r) {
            r.classList.remove('active');
        });
        row.classList.add('active');
        getJson(apiUrl({ action: 'draft', id: m.id })).then(function (res) {
            if (!res.ok || !window.LmsMailCompose) {
                window.alert((res.body && res.body.error) ? res.body.error : 'Could not open that draft.');
                return;
            }
            window.LmsMailCompose.openDraft(res.body);
        });
    }

    function openMessage(m, row) {
        if (inDrafts()) { openDraft(m, row); return; }
        state.currentId = m.id;
        Array.prototype.forEach.call(el.listInner.querySelectorAll('.mail-row'), function (r) {
            r.classList.remove('active');
        });
        row.classList.add('active');
        if (row.classList.contains('unread')) {
            row.classList.remove('unread');
            decrementUnread();
        }

        el.empty.hidden = true;
        el.msg.hidden = false;
        el.subject.textContent = m.subject || '(no subject)';
        el.from.textContent = m.from || '';
        el.fromAddr.textContent = m.fromAddr ? '<' + m.fromAddr + '>' : '';
        el.to.textContent = '';
        el.date.textContent = fmtDate(m.date, true);
        el.attachments.textContent = '';
        el.frame.src = '/mail-body.php?m=' + encodeURIComponent(m.id);

        if (m.hasAttach) { loadAttachments(m.id); }

        // Full headers (To / Cc / webLink) for the reading pane and reply.
        getJson(apiUrl({ action: 'message', id: m.id })).then(function (res) {
            if (!res.ok) { return; }
            var d = res.body;
            m._to = d.toAddrs || '';
            m._cc = d.ccAddrs || '';
            m._toDisplay = d.to || '';
            el.to.textContent = d.to ? ('To: ' + d.to) : '';
            if (d.webLink) { el.outlook.href = d.webLink; el.outlook.hidden = false; }
            else { el.outlook.hidden = true; }
        });
    }

    function fmtSize(n) {
        if (!n) { return ''; }
        if (n < 1024) { return n + ' B'; }
        if (n < 1048576) { return (n / 1024).toFixed(0) + ' KB'; }
        return (n / 1048576).toFixed(1) + ' MB';
    }

    function loadAttachments(msgId) {
        getJson(apiUrl({ action: 'attachments', id: msgId })).then(function (res) {
            if (!res.ok || msgId !== state.currentId) { return; }
            (res.body.attachments || []).forEach(function (a) {
                var li = document.createElement('li');
                var link = document.createElement('a');
                link.href = '/mail-attachment.php?m=' + encodeURIComponent(msgId) + '&a=' + encodeURIComponent(a.id);
                link.setAttribute('download', a.name);
                var icon = document.createElement('i');
                icon.className = 'bi bi-paperclip';
                link.appendChild(icon);
                link.appendChild(document.createTextNode(' ' + a.name + (a.size ? ' (' + fmtSize(a.size) + ')' : '')));
                li.appendChild(link);
                el.attachments.appendChild(li);
            });
        });
    }

    function decrementUnread() {
        Array.prototype.forEach.call(el.folders.children, function (b) {
            if (b.getAttribute('data-id') === state.folder) {
                var badge = b.querySelector('.badge');
                if (badge) {
                    var n = parseInt(badge.textContent, 10) - 1;
                    if (n > 0) { badge.textContent = n; } else { badge.remove(); }
                }
            }
        });
    }

    function currentMessage() {
        for (var i = 0; i < state.messages.length; i++) {
            if (state.messages[i].id === state.currentId) { return state.messages[i]; }
        }
        return null;
    }

    // -------------------------------------------------------------- compose
    function openCompose(mode, prefill) {
        if (window.LmsMailCompose) { window.LmsMailCompose.open(mode, prefill); }
    }

    function replyPrefix(mode) {
        var m = currentMessage();
        if (!m) { return null; }
        var subj = m.subject || '';
        if (mode === 'forward') {
            return { title: 'Forward', subject: /^fw:/i.test(subj) ? subj : 'FW: ' + subj, to: '', cc: '', id: m.id };
        }
        var re = /^re:/i.test(subj) ? subj : 'RE: ' + subj;
        if (mode === 'replyAll') {
            var to = m.fromAddr || '';
            if (m._to) { to = to ? to + ', ' + m._to : m._to; }
            return { title: 'Reply all', subject: re, to: to, cc: m._cc || '', id: m.id };
        }
        return { title: 'Reply', subject: re, to: m.fromAddr || '', cc: '', id: m.id };
    }

    function openMessageWindow(id) {
        // Size the window to the screen.
        var w = Math.min(Math.max(window.screen.availWidth - 260, 760), 1200);
        var h = Math.max(window.screen.availHeight - 140, 620);
        window.open('/mail-view.php?m=' + encodeURIComponent(id), 'lmsmail_' + Math.abs(hashCode(id)),
            'width=' + w + ',height=' + h + ',menubar=no,toolbar=no,location=no,resizable=yes,scrollbars=yes');
    }
    function hashCode(s) {
        var h = 0, i;
        for (i = 0; i < s.length; i++) { h = ((h << 5) - h + s.charCodeAt(i)) | 0; }
        return h;
    }

    // -------------------------------------------------------------- wiring
    document.getElementById('mail-compose').addEventListener('click', function () {
        openCompose('new', { title: 'New message' });
    });
    document.getElementById('mail-refresh').addEventListener('click', function () {
        loadFolders();
        loadList(true);
    });

    // Refresh the Drafts folder when a draft is saved or discarded.
    window.addEventListener('lms-mail-drafts-changed', function () {
        loadFolders();
        if (inDrafts()) { loadList(true); }
    });
    function loadNextPage() {
        if (state.loading || !state.more || state.search) { return; }
        state.skip += PAGE;
        loadList(false);
    }
    el.more.addEventListener('click', loadNextPage);

    // Auto-load the next page as the list nears the bottom.
    if (el.list) {
        el.list.addEventListener('scroll', function () {
            if (el.list.scrollTop + el.list.clientHeight >= el.list.scrollHeight - 240) {
                loadNextPage();
            }
        });
    }

    var popoutBtn = document.getElementById('msg-popout');
    if (popoutBtn) {
        popoutBtn.addEventListener('click', function () {
            if (state.currentId) { openMessageWindow(state.currentId); }
        });
    }

    var deleteBtn = document.getElementById('msg-delete');
    if (deleteBtn) {
        deleteBtn.addEventListener('click', function () {
            if (!state.currentId) { return; }
            if (!window.confirm('Delete this message? It will move to Deleted Items.')) { return; }
            deleteMessage(state.currentId);
        });
    }

    function deleteMessage(id) {
        var fd = new FormData();
        fd.append('csrf_token', csrf());
        fd.append('id', id);
        fetch('/mail-delete.php', { method: 'POST', credentials: 'same-origin', body: fd })
            .then(absorbCsrf)
            .then(function (r) { return r.json().then(function (j) { return { ok: r.ok, body: j }; }); })
            .then(function (res) {
                if (!res.ok || !res.body.ok) {
                    window.alert((res.body && res.body.error) ? res.body.error : 'Could not delete the message.');
                    return;
                }
                var row = el.listInner.querySelector('.mail-row[data-id="' + cssEscape(id) + '"]');
                if (row) {
                    if (row.classList.contains('unread')) { decrementUnread(); }
                    row.parentNode.removeChild(row);
                }
                state.messages = state.messages.filter(function (m) { return m.id !== id; });
                if (state.currentId === id) {
                    state.currentId = null;
                    el.msg.hidden = true;
                    el.empty.hidden = false;
                }
            })
            .catch(function () { window.alert('Could not delete the message.'); });
    }

    function cssEscape(s) {
        if (window.CSS && window.CSS.escape) { return window.CSS.escape(s); }
        return s.replace(/["\\]/g, '\\$&');
    }

    // A pop-out window tells us when it deletes a message, so the list stays in sync.
    window.addEventListener('message', function (e) {
        if (e.origin !== window.location.origin || !e.data || !e.data.lmsMailDeleted) { return; }
        var id = e.data.lmsMailDeleted;
        var row = el.listInner.querySelector('.mail-row[data-id="' + cssEscape(id) + '"]');
        if (row) {
            if (row.classList.contains('unread')) { decrementUnread(); }
            row.parentNode.removeChild(row);
        }
        state.messages = state.messages.filter(function (m) { return m.id !== id; });
        if (state.currentId === id) {
            state.currentId = null;
            el.msg.hidden = true;
            el.empty.hidden = false;
        }
    });

    el.searchForm.addEventListener('submit', function (e) {
        e.preventDefault();
        state.search = el.searchInput.value.trim();
        loadList(true);
    });

    Array.prototype.forEach.call(document.querySelectorAll('[data-reply]'), function (btn) {
        btn.addEventListener('click', function () {
            var p = replyPrefix(btn.getAttribute('data-reply'));
            if (p) { openCompose(btn.getAttribute('data-reply'), p); }
        });
    });

    // ------------------------------------------------------------- signature
    function wireSignature() {
        var overlay = document.getElementById('mail-sig-overlay');
        var btn = document.getElementById('mail-signature-btn');
        if (!overlay || !btn) { return; }
        var body = document.getElementById('sig-body');
        var newBox = document.getElementById('sig-new');
        var replyBox = document.getElementById('sig-reply');
        var status = document.getElementById('sig-status');

        function show(open) { overlay.hidden = !open; }

        btn.addEventListener('click', function () {
            status.textContent = '';
            fetch('/mail-signature.php', { credentials: 'same-origin' })
                .then(absorbCsrf)
                .then(function (r) { return r.json(); })
                .then(function (p) {
                    body.innerHTML = p.signature || '';
                    newBox.checked = p.sign_new !== false;
                    replyBox.checked = p.sign_reply !== false;
                    show(true);
                    body.focus();
                })
                .catch(function () { window.alert('Could not load your signature.'); });
        });
        document.getElementById('sig-close').addEventListener('click', function () { show(false); });
        Array.prototype.forEach.call(overlay.querySelectorAll('[data-sigcmd]'), function (b) {
            b.addEventListener('click', function () {
                body.focus();
                var cmd = b.getAttribute('data-sigcmd');
                if (cmd === 'createLink') {
                    var url = window.prompt('Link URL:', 'https://');
                    if (url) { document.execCommand('createLink', false, url); }
                } else {
                    document.execCommand(cmd, false, null);
                }
            });
        });
        document.getElementById('sig-save').addEventListener('click', function () {
            var fd = new FormData();
            fd.append('csrf_token', csrf());
            fd.append('signature', body.innerHTML);
            if (newBox.checked) { fd.append('sign_new', '1'); }
            if (replyBox.checked) { fd.append('sign_reply', '1'); }
            status.textContent = 'Saving...';
            status.className = 'mail-compose-status';
            fetch('/mail-signature.php', { method: 'POST', credentials: 'same-origin', body: fd })
                .then(absorbCsrf)
                .then(function (r) { return r.json(); })
                .then(function (p) {
                    // Show what was stored, so the sender sees what the sanitizer removed.
                    body.innerHTML = p.signature || '';
                    if (window.LmsMailCompose && window.LmsMailCompose.setSignature) {
                        window.LmsMailCompose.setSignature(p);
                    }
                    status.textContent = 'Saved.';
                    status.className = 'mail-compose-status ok';
                })
                .catch(function () {
                    status.textContent = 'Could not save.';
                    status.className = 'mail-compose-status error';
                });
        });
    }

    // --------------------------------------------------------------- headers
    function wireHeaders() {
        var overlay = document.getElementById('mail-headers-overlay');
        var btn = document.getElementById('msg-headers');
        if (!overlay || !btn) { return; }
        var out = document.getElementById('headers-text');
        var status = document.getElementById('headers-status');
        var raw = '';   // what "Copy all" hands over: the headers as they are written

        /** A message rather than headers: prose, in the plain treatment. */
        function say(text) {
            raw = '';
            out.className = 'mail-headers is-plain';
            out.textContent = text;
        }

        /** One striped row per header, so a wrapped value cannot read as a new one. */
        function render(hs) {
            out.className = 'mail-headers';
            out.textContent = '';
            hs.forEach(function (h) {
                var row = document.createElement('div');
                row.className = 'mail-hdr-row';
                var name = document.createElement('span');
                name.className = 'mail-hdr-name';
                name.textContent = h.name;
                var val = document.createElement('span');
                val.className = 'mail-hdr-val';
                val.textContent = h.value;
                row.appendChild(name);
                row.appendChild(val);
                out.appendChild(row);
            });
            raw = hs.map(function (h) { return h.name + ': ' + h.value; }).join('\n');
        }

        btn.addEventListener('click', function () {
            if (!state.currentId) { return; }
            say('Loading...');
            status.textContent = '';
            overlay.hidden = false;
            getJson(apiUrl({ action: 'headers', id: state.currentId })).then(function (res) {
                if (!res.ok) {
                    say((res.body && res.body.error) ? res.body.error : 'Could not load the headers.');
                    return;
                }
                var hs = res.body.headers || [];
                if (hs.length === 0) {
                    // Only delivered mail has these; a message written here has none.
                    say('No internet headers on this message. Sent and draft messages do not carry them.');
                    return;
                }
                render(hs);
            });
        });
        document.getElementById('headers-close').addEventListener('click', function () { overlay.hidden = true; });
        document.getElementById('headers-copy').addEventListener('click', function () {
            var text = raw || out.textContent || '';
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(text).then(function () {
                    status.textContent = 'Copied.';
                    status.className = 'mail-compose-status ok';
                }, function () {
                    status.textContent = 'Could not copy.';
                    status.className = 'mail-compose-status error';
                });
            }
        });
    }

    // ----------------------------------------------------------- shortcuts
    // Ignored while focus is in a field.
    function typingInField(t) {
        if (!t) { return false; }
        var tag = (t.tagName || '').toLowerCase();
        return tag === 'input' || tag === 'textarea' || tag === 'select' || t.isContentEditable;
    }

    document.addEventListener('keydown', function (ev) {
        if (ev.ctrlKey || ev.metaKey || ev.altKey || typingInField(ev.target)) { return; }
        var overlay = document.getElementById('mail-compose-overlay');
        if (overlay && !overlay.hidden) { return; }
        var k = ev.key;
        if (k === '/') { ev.preventDefault(); el.searchInput.focus(); return; }
        if (k === 'c') { ev.preventDefault(); openCompose('new', { title: 'New message' }); return; }
        if (k === 'Escape') { clearSelection(); return; }
        if (selectedIds().length > 0) {
            if (k === '#' || k === 'Delete') { ev.preventDefault(); bulk('delete'); return; }
            if (k === 'e') { ev.preventDefault(); bulk('archive'); return; }
            if (k === 'i') { ev.preventDefault(); bulk('read'); return; }
            if (k === 'u') { ev.preventDefault(); bulk('unread'); return; }
        }
    });

    // Initial load.
    wireBulk();
    wireSignature();
    wireHeaders();
    syncSelectionUi();
    loadFolders();
    loadList(true);
})();
