<?php
/**
 * Course Teams discussion panel: create/reset channel (managers), a rich-text +
 * subject + emoji composer, chat-bubble message list, live polling with a chime
 * and browser notification, and a pop-out button.
 *
 * Expects: $course (array), $uid (int), $canManage (bool), $asManager (bool).
 * Optional: $teamsPopout (bool) when rendered on the standalone pop-out page.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);
if (!defined('APP_ROOT')) { return; }

use Lms\TeamsService;
use Lms\GraphService;

if (!TeamsService::isEnabled()) { return; }

$courseId   = (int) $course['id'];
$tChannel   = TeamsService::channelFor($courseId);
$tFlash      = $_SESSION['teams_flash'] ?? null;
unset($_SESSION['teams_flash']);
$tDeep       = $tChannel !== null ? (string) ($tChannel['web_url'] ?? '') : '';
$tToken      = $tChannel !== null ? TeamsService::tokenFor($courseId) : '';
$teamsPopout = $teamsPopout ?? false;
// Thread order from the learner's cookie; newest first by default.
$tSort = (($_COOKIE['disc_sort'] ?? '') === 'old') ? 'old' : 'new';
?>
<div class="card" id="discussion" style="margin-top:18px;">
    <div style="display:flex; align-items:center; justify-content:space-between; gap:10px; flex-wrap:wrap;">
        <h3 style="margin:0;"><i class="bi bi-chat-dots"></i> Discussion</h3>
        <div style="display:flex; gap:8px; flex-wrap:wrap;">
            <?php if ($tChannel !== null): ?>
                <button class="btn btn-secondary btn-sm" type="button" id="chatAlerts" title="Turn on sound and desktop notifications for new messages">
                    <i class="bi bi-bell"></i> Enable alerts
                </button>
            <?php endif; ?>
            <?php if ($tChannel !== null && !$teamsPopout): ?>
                <button class="btn btn-secondary btn-sm" type="button" id="chatPopout" title="Open in a separate window">
                    <i class="bi bi-window"></i> Pop out
                </button>
            <?php endif; ?>
            <?php if ($tDeep !== ''): ?>
                <a class="btn btn-secondary btn-sm" href="<?= e($tDeep) ?>" target="_blank" rel="noopener noreferrer">
                    <i class="bi bi-box-arrow-up-right"></i> Open in Teams</a>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($tFlash !== null): ?>
        <div class="alert <?= !empty($tFlash['ok']) ? 'alert-success' : 'alert-error' ?>" style="margin-top:10px;"><?= e((string) $tFlash['msg']) ?></div>
    <?php endif; ?>

    <?php if ($tChannel === null): ?>
        <?php if ($canManage): ?>
            <p class="muted" style="margin-top:10px;">Create a Teams channel so learners can chat here.</p>
            <form method="post" action="/courses/teams-post.php">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="create_channel">
                <input type="hidden" name="course_id" value="<?= e((string) $courseId) ?>">
                <button class="btn" type="submit"><i class="bi bi-plus-lg"></i> Create discussion channel</button>
            </form>
        <?php else: ?>
            <p class="muted" style="margin-top:10px;">The discussion for this course has not been set up yet.</p>
        <?php endif; ?>
    <?php else: ?>
        <?php if ($canManage): ?>
            <form method="post" action="/courses/teams-post.php" style="margin-top:8px;"
                  data-confirm="Unlink this course from its Teams channel? The channel itself is not deleted."
                  data-confirm-title="Reset channel link" data-confirm-button="Reset">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="reset_channel">
                <input type="hidden" name="course_id" value="<?= e((string) $courseId) ?>">
                <input type="hidden" name="return" value="<?= e($teamsPopout ? '/courses/discussion.php?c=' . $tToken : '/courses/view.php?c=' . \Lms\CourseService::publicId($courseId) . '#discussion') ?>">
                <button class="btn btn-secondary btn-sm" type="submit"><i class="bi bi-arrow-counterclockwise"></i> Reset channel link</button>
            </form>
        <?php endif; ?>

        <?php if (!GraphService::hasUserToken($uid)): ?>
            <div class="alert alert-info" style="margin-top:10px;">Sign in with Office 365 to read and post here. You can also open it in Teams above.</div>
        <?php else: ?>
            <?php
            $tError = '';
            $tThreads = [];
            $tUnread = 0;
            try {
                $tThreads = TeamsService::threads($uid, $courseId, 20);
                // Count before anything marks the discussion read.
                $tUnread = TeamsService::unreadCount($uid, $courseId, $tThreads);
            } catch (\Throwable $e) {
                $tError = TeamsService::friendlyError($e);
            }
            ?>
            <?php if ($tError !== ''): ?>
                <div class="alert alert-info" style="margin-top:10px;"><?= e($tError) ?></div>
            <?php endif; ?>

            <?php if ($tThreads !== []): ?>
                <div class="chat-sort">
                    <label for="chatSort" class="muted">Show</label>
                    <select id="chatSort" class="form-control">
                        <option value="new"<?= $tSort === 'new' ? ' selected' : '' ?>>Newest first</option>
                        <option value="old"<?= $tSort === 'old' ? ' selected' : '' ?>>Oldest first</option>
                    </select>
                </div>
            <?php endif; ?>

            <ul id="teamsMsgList" class="chat-list">
                <?php // threads() returns oldest first. ?>
                <?php foreach ($tSort === 'old' ? $tThreads : array_reverse($tThreads) as $tThread): ?>
                    <li class="chat-thread" data-thread-id="<?= e((string) $tThread['id']) ?>">
                        <?php $m = $tThread; $tIsReply = false; include __DIR__ . '/teams-message.php'; ?>
                        <ul class="chat-replies">
                            <?php foreach ($tThread['replies'] as $tReply): ?>
                                <li><?php $m = $tReply; $tIsReply = true; include __DIR__ . '/teams-message.php'; ?></li>
                            <?php endforeach; ?>
                        </ul>
                        <button class="btn btn-secondary btn-sm chat-reply-btn" type="button" data-reply-to="<?= e((string) $tThread['id']) ?>">
                            <i class="bi bi-reply"></i> Reply
                        </button>
                    </li>
                <?php endforeach; ?>
            </ul>
            <p class="muted" id="teamsEmpty" style="<?= ($tThreads === [] && $tError === '') ? '' : 'display:none;' ?>">No messages yet. Be the first to say hello.</p>

            <?php // Carries the token and CSRF for the "I have read this" ping. ?>
            <form id="chatReadForm" hidden>
                <?= csrfField() ?>
                <input type="hidden" name="course_token" value="<?= e($tToken) ?>">
            </form>

            <?php // Moved onto whichever message is being rewritten, so only one edit box exists. ?>
            <form method="post" action="/courses/teams-post.php" id="chatEditForm" class="chat-composer chat-edit-composer" hidden>
                <?= csrfField() ?>
                <input type="hidden" name="action" value="edit_message">
                <input type="hidden" name="course_token" value="<?= e($tToken) ?>">
                <?php if ($teamsPopout): ?><input type="hidden" name="return" value="/courses/discussion.php?c=<?= e($tToken) ?>"><?php endif; ?>
                <input type="hidden" name="message_id" id="chatEditId">
                <input type="hidden" name="parent_id" id="chatEditParent">
                <input type="hidden" name="message" id="chatEditMessage">
                <div class="chat-surface form-control" id="chatEditSurface" contenteditable="true" data-placeholder="Edit your message..."></div>
                <div style="margin-top:8px; display:flex; gap:8px;">
                    <button class="btn btn-sm" type="submit"><i class="bi bi-check-lg"></i> Save changes</button>
                    <button class="btn btn-secondary btn-sm" type="button" id="chatEditCancel">Cancel</button>
                </div>
            </form>

            <?php // Moved into whichever thread is being answered, so only one reply box exists. ?>
            <form method="post" action="/courses/teams-post.php" id="chatReplyForm" class="chat-composer chat-reply-composer" hidden>
                <?= csrfField() ?>
                <input type="hidden" name="action" value="post_reply">
                <input type="hidden" name="course_token" value="<?= e($tToken) ?>">
                <?php if ($teamsPopout): ?><input type="hidden" name="return" value="/courses/discussion.php?c=<?= e($tToken) ?>"><?php endif; ?>
                <input type="hidden" name="parent_id" id="chatReplyParent">
                <input type="hidden" name="message" id="chatReplyMessage">
                <div class="chat-surface form-control" id="chatReplySurface" contenteditable="true" data-placeholder="Write a reply..."></div>
                <div style="margin-top:8px; display:flex; gap:8px;">
                    <button class="btn btn-sm" type="submit"><i class="bi bi-reply"></i> Reply</button>
                    <button class="btn btn-secondary btn-sm" type="button" id="chatReplyCancel">Cancel</button>
                </div>
            </form>

                <form method="post" action="/courses/teams-post.php" id="chatForm" class="chat-composer">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="post_message">
                    <input type="hidden" name="course_token" value="<?= e($tToken) ?>">
                    <?php if ($teamsPopout): ?><input type="hidden" name="return" value="/courses/discussion.php?c=<?= e($tToken) ?>"><?php endif; ?>
                    <input type="hidden" name="message" id="chatMessage">
                    <input class="form-control" type="text" name="subject" id="chatSubject" maxlength="255" placeholder="Subject (optional)" style="margin-bottom:8px;">
                    <div class="chat-toolbar">
                        <button class="chat-btn" type="button" data-cmd="bold" title="Bold"><strong>B</strong></button>
                        <button class="chat-btn" type="button" data-cmd="italic" title="Italic"><em>I</em></button>
                        <button class="chat-btn" type="button" data-cmd="insertUnorderedList" title="List">&bull;</button>
                        <button class="chat-btn" type="button" data-cmd="createLink" title="Link"><i class="bi bi-link-45deg"></i></button>
                        <button class="chat-btn" type="button" id="emojiBtn" title="Emoji">&#128512;</button>
                        <div class="emoji-palette" id="emojiPalette" hidden></div>
                    </div>
                    <div class="chat-surface form-control" id="chatSurface" contenteditable="true" data-placeholder="Write a message..."></div>
                    <div style="margin-top:8px;"><button class="btn" type="submit"><i class="bi bi-send"></i> Post</button></div>
                </form>

            <script nonce="<?= e(cspNonce()) ?>">
            (function () {
                var chatToken = <?= json_encode($tToken) ?>;
                var chatCsrfName = <?= json_encode((string) \Lms\Config::get('security.csrf_token_name', 'csrf_token')) ?>;
                var chatCsrfToken = <?= json_encode(csrfToken()) ?>;
                var chatReturn = <?= json_encode($teamsPopout ? '/courses/discussion.php?c=' . $tToken : '') ?>;
                var chatCanEdit = <?= TeamsService::canEditMessages() ? 'true' : 'false' ?>;
                var list = document.getElementById('teamsMsgList');
                var empty = document.getElementById('teamsEmpty');
                var badge = document.getElementById('teamsUnread');
                if (!list) { return; }

                // ---- composer: toolbar, emoji, submit ----
                var form = document.getElementById('chatForm');
                var surface = document.getElementById('chatSurface');
                if (form && surface) {
                    Array.prototype.forEach.call(form.querySelectorAll('.chat-btn[data-cmd]'), function (b) {
                        b.addEventListener('click', function () {
                            surface.focus();
                            var cmd = b.getAttribute('data-cmd');
                            if (cmd === 'createLink') {
                                var url = window.prompt('Link URL:', 'https://');
                                if (url) { document.execCommand('createLink', false, url); }
                            } else { document.execCommand(cmd, false, null); }
                        });
                    });
                    var EMOJIS = ['😀','😁','😂','🤣','😊','😍','👍','🙏','🎉','🔥','✅','❌','❤️','👏','🤔','😅','🙌','💯','👀','😎','🥳','😢','😉','🚀','💡','⭐','✨','📌','👋','🙋'];
                    var palette = document.getElementById('emojiPalette');
                    var emojiBtn = document.getElementById('emojiBtn');
                    if (palette && emojiBtn) {
                        EMOJIS.forEach(function (em) {
                            var s = document.createElement('button'); s.type = 'button'; s.className = 'emoji-item'; s.textContent = em;
                            s.addEventListener('click', function () { surface.focus(); document.execCommand('insertText', false, em); palette.hidden = true; });
                            palette.appendChild(s);
                        });
                        emojiBtn.addEventListener('click', function () { palette.hidden = !palette.hidden; });
                        document.addEventListener('click', function (ev) {
                            if (!palette.hidden && ev.target !== emojiBtn && !emojiBtn.contains(ev.target) && !palette.contains(ev.target)) {
                                palette.hidden = true;
                            }
                        });
                    }
                    form.addEventListener('submit', function (ev) {
                        var html = surface.innerHTML.trim();
                        if (surface.textContent.trim() === '') { ev.preventDefault(); return; }
                        document.getElementById('chatMessage').value = html;
                    });
                }

                // ---- replies: one composer, moved into the thread being answered ----
                var replyForm = document.getElementById('chatReplyForm');
                var replySurface = document.getElementById('chatReplySurface');
                var replyParent = document.getElementById('chatReplyParent');
                function openReply(threadEl) {
                    if (!replyForm || !threadEl) { return; }
                    threadEl.appendChild(replyForm);
                    replyParent.value = threadEl.getAttribute('data-thread-id') || '';
                    replyForm.hidden = false;
                    replySurface.innerHTML = '';
                    replySurface.focus();
                }
                function closeReply() {
                    if (!replyForm) { return; }
                    replyForm.hidden = true;
                    replyParent.value = '';
                    replySurface.innerHTML = '';
                }
                // ---- editing your own: one composer, moved onto the message ----
                var editForm = document.getElementById('chatEditForm');
                var editSurface = document.getElementById('chatEditSurface');
                function openEdit(msgEl) {
                    if (!editForm || !msgEl) { return; }
                    var bubble = msgEl.querySelector('.chat-bubble');
                    var body = msgEl.querySelector('.chat-body');
                    if (!bubble || !body) { return; }
                    // A reply is addressed through its thread; a thread starter has no parent.
                    var thread = msgEl.closest('.chat-thread');
                    var isReply = !!msgEl.closest('.chat-replies');
                    document.getElementById('chatEditId').value = msgEl.getAttribute('data-msg-id') || '';
                    document.getElementById('chatEditParent').value =
                        isReply && thread ? (thread.getAttribute('data-thread-id') || '') : '';
                    bubble.appendChild(editForm);
                    editSurface.innerHTML = body.innerHTML;
                    editForm.hidden = false;
                    editSurface.focus();
                }
                function closeEdit() {
                    if (!editForm) { return; }
                    editForm.hidden = true;
                    editSurface.innerHTML = '';
                    document.getElementById('chatEditId').value = '';
                    document.getElementById('chatEditParent').value = '';
                }
                if (editForm) {
                    var editCancel = document.getElementById('chatEditCancel');
                    if (editCancel) { editCancel.addEventListener('click', closeEdit); }
                    editForm.addEventListener('submit', function (ev) {
                        if (editSurface.textContent.trim() === '' || document.getElementById('chatEditId').value === '') {
                            ev.preventDefault();
                            return;
                        }
                        document.getElementById('chatEditMessage').value = editSurface.innerHTML.trim();
                    });
                }

                list.addEventListener('click', function (ev) {
                    if (!ev.target.closest) { return; }
                    var btn = ev.target.closest('.chat-reply-btn');
                    if (btn) { openReply(btn.closest('.chat-thread')); return; }
                    var edit = ev.target.closest('.chat-edit-btn');
                    if (edit) { closeReply(); openEdit(edit.closest('.chat-msg')); }
                });
                if (replyForm) {
                    var replyCancel = document.getElementById('chatReplyCancel');
                    if (replyCancel) { replyCancel.addEventListener('click', closeReply); }
                    replyForm.addEventListener('submit', function (ev) {
                        if (replySurface.textContent.trim() === '' || replyParent.value === '') { ev.preventDefault(); return; }
                        document.getElementById('chatReplyMessage').value = replySurface.innerHTML.trim();
                    });
                }

                // ---- thread order ----
                // Already rendered in this order; this saves the choice and flips the view in place.
                var newestFirst = <?= $tSort === 'old' ? 'false' : 'true' ?>;
                var sortSel = document.getElementById('chatSort');
                if (sortSel) {
                    sortSel.addEventListener('change', function () {
                        newestFirst = sortSel.value !== 'old';
                        document.cookie = 'disc_sort=' + (newestFirst ? 'new' : 'old') + ';path=/;max-age=31536000;samesite=Lax'
                            + (location.protocol === 'https:' ? ';secure' : '');
                        var threads = Array.prototype.slice.call(list.querySelectorAll('li.chat-thread')).reverse();
                        threads.forEach(function (li) { list.appendChild(li); });
                    });
                }

                // ---- pop-out ----
                var popout = document.getElementById('chatPopout');
                if (popout) {
                    popout.addEventListener('click', function () {
                        window.open('/courses/discussion.php?c=' + chatToken, 'discwin_' + chatToken,
                            'width=460,height=720,menubar=no,toolbar=no,location=no,resizable=yes,scrollbars=yes');
                    });
                }

                // ---- live polling, chime, notification, unread bubble ----
                // A profile photo that fails to load reveals the initial.
                list.addEventListener('error', function (ev) {
                    var t = ev.target;
                    if (t && t.classList && t.classList.contains('chat-avatar-img')) { t.remove(); }
                }, true);

                var seen = {};
                Array.prototype.forEach.call(list.querySelectorAll('[data-msg-id]'), function (el) { seen[el.getAttribute('data-msg-id')] = true; });
                var loadedAt = Date.now();
                var unread = <?= (int) $tUnread ?>;
                var actx = null;
                function initAudio() { if (!actx) { try { actx = new (window.AudioContext || window.webkitAudioContext)(); } catch (e) { actx = null; } } if (actx && actx.state === 'suspended') { actx.resume(); } }
                document.addEventListener('click', initAudio);
                function chime() { if (!actx) { return; } try { var o = actx.createOscillator(), g = actx.createGain(); o.type = 'sine'; o.frequency.value = 660; g.gain.value = 0.08; o.connect(g); g.connect(actx.destination); o.start(); o.stop(actx.currentTime + 0.18); } catch (e) {} }
                function notify(m) { if (!('Notification' in window) || Notification.permission !== 'granted') { return; } try { var n = new Notification(m.author + (m.subject ? ' — ' + m.subject : ''), { body: (m.body || '').replace(/<[^>]+>/g, '').slice(0, 120) }); setTimeout(function () { n.close(); }, 6000); } catch (e) {} }
                function fmt(iso) { if (!iso) { return ''; } var d = new Date(iso); return isNaN(d) ? '' : d.toLocaleString([], { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' }); }
                function renderMsg(m, isReply) {
                    var wrap = document.createElement('div'); wrap.className = 'chat-msg' + (isReply ? ' chat-reply' : '');
                    wrap.setAttribute('data-msg-id', m.id); wrap.setAttribute('data-created', m.created || '');
                    var av = document.createElement('div'); av.className = 'chat-avatar'; av.textContent = (m.author || '?').charAt(0).toUpperCase();
                    if (m.authorId) { var im = document.createElement('img'); im.className = 'chat-avatar-img'; im.alt = ''; im.src = '/courses/teams-avatar.php?user=' + encodeURIComponent(m.authorId); av.appendChild(im); }
                    var bub = document.createElement('div'); bub.className = 'chat-bubble';
                    var meta = document.createElement('div'); meta.className = 'chat-meta';
                    var au = document.createElement('span'); au.className = 'chat-author'; au.textContent = m.author || 'Someone';
                    var tm = document.createElement('span'); tm.className = 'chat-time'; tm.textContent = fmt(m.created);
                    meta.appendChild(au); meta.appendChild(tm); bub.appendChild(meta);
                    if (m.subject) { var sj = document.createElement('div'); sj.className = 'chat-subject'; sj.textContent = m.subject; bub.appendChild(sj); }
                    var bd = document.createElement('div'); bd.className = 'chat-body lesson-text'; bd.innerHTML = m.body || ''; bub.appendChild(bd);
                    if (m.edited) { var ed = document.createElement('span'); ed.className = 'chat-edited muted'; ed.textContent = 'edited'; bub.appendChild(ed); }
                    // Delete form is built here, not cloned, so it carries a current CSRF token.
                    if (m.mine && chatCanEdit) { bub.appendChild(ownActions(m, isReply)); }
                    wrap.appendChild(av); wrap.appendChild(bub);
                    return wrap;
                }
                function ownActions(m, isReply) {
                    var box = document.createElement('div'); box.className = 'chat-own-actions';
                    var edit = document.createElement('button');
                    edit.type = 'button'; edit.className = 'chat-link chat-edit-btn'; edit.textContent = 'Edit';
                    box.appendChild(edit);
                    var f = document.createElement('form');
                    f.method = 'post'; f.action = '/courses/teams-post.php'; f.style.display = 'inline';
                    f.setAttribute('data-confirm', 'Delete this message? It disappears for everyone in the channel.');
                    f.setAttribute('data-confirm-title', 'Delete message');
                    f.setAttribute('data-confirm-button', 'Delete');
                    f.setAttribute('data-confirm-danger', '');
                    var fields = { action: 'delete_message', course_token: chatToken, message_id: m.id,
                                   parent_id: isReply ? (m.parentId || '') : '' };
                    fields[chatCsrfName] = chatCsrfToken;
                    if (chatReturn) { fields['return'] = chatReturn; }
                    Object.keys(fields).forEach(function (k) {
                        var i = document.createElement('input'); i.type = 'hidden'; i.name = k; i.value = fields[k]; f.appendChild(i);
                    });
                    var del = document.createElement('button');
                    del.type = 'submit'; del.className = 'chat-link chat-link-danger'; del.textContent = 'Delete';
                    f.appendChild(del); box.appendChild(f);
                    return box;
                }
                function renderThread(m) {
                    var li = document.createElement('li'); li.className = 'chat-thread'; li.setAttribute('data-thread-id', m.id);
                    li.appendChild(renderMsg(m, false));
                    var ul = document.createElement('ul'); ul.className = 'chat-replies'; li.appendChild(ul);
                    var btn = document.createElement('button'); btn.type = 'button'; btn.className = 'btn btn-secondary btn-sm chat-reply-btn';
                    btn.setAttribute('data-reply-to', m.id); btn.innerHTML = '<i class="bi bi-reply"></i> Reply';
                    li.appendChild(btn);
                    // Newest first means a new thread belongs at the top, not the bottom.
                    if (newestFirst && list.firstChild) { list.insertBefore(li, list.firstChild); } else { list.appendChild(li); }
                    return li;
                }
                function addReply(threadEl, r) {
                    var ul = threadEl.querySelector('.chat-replies');
                    if (!ul) { return; }
                    var li = document.createElement('li'); li.appendChild(renderMsg(r, true)); ul.appendChild(li);
                }
                // The server counts unread against this learner's last visit.
                function setBadge(n) {
                    if (!badge) { return; }
                    if (n > 0) { badge.textContent = n > 99 ? '99+' : String(n); badge.style.display = ''; }
                    else { badge.style.display = 'none'; }
                }
                var readForm = document.getElementById('chatReadForm');
                function markRead() {
                    if (!readForm) { return; }
                    fetch('/courses/teams-read.php', { method: 'POST', credentials: 'same-origin', body: new FormData(readForm) })
                        .catch(function () {});
                    setBadge(0);
                }
                setBadge(unread);
                // On screen means read. Watch the message list, not the card: a card taller
                // than the window would never reach the threshold.
                var inView = false;
                if ('IntersectionObserver' in window) {
                    new IntersectionObserver(function (es) {
                        es.forEach(function (en) {
                            inView = en.isIntersecting;
                            if (inView) { markRead(); }
                        });
                    }, { threshold: 0.1 }).observe(list);
                } else {
                    inView = true;
                    markRead();
                }
                var link = document.getElementById('discussionLink');
                if (link) { link.addEventListener('click', function () { markRead(); initAudio(); if ('Notification' in window && Notification.permission === 'default') { Notification.requestPermission(); } }); }
                // Browsers block sound until a user gesture, so one click enables the chime
                // and asks for desktop notifications.
                var alertsEnabled = false;
                var alertsBtn = document.getElementById('chatAlerts');
                if (alertsBtn) {
                    alertsBtn.addEventListener('click', function () {
                        alertsEnabled = !alertsEnabled;
                        if (alertsEnabled) {
                            initAudio();
                            if ('Notification' in window && Notification.permission === 'default') { Notification.requestPermission(); }
                            setTimeout(chime, 60);
                            alertsBtn.innerHTML = '<i class="bi bi-bell-fill"></i> Alerts on';
                        } else {
                            alertsBtn.innerHTML = '<i class="bi bi-bell-slash"></i> Alerts off';
                        }
                    });
                }
                // Chime only for messages that arrived after the page loaded.
                function announce(m) {
                    var t = Date.parse(m.created);
                    if (!isNaN(t) && t >= loadedAt - 5000 && alertsEnabled) { chime(); notify(m); }
                }
                function poll() {
                    fetch('/courses/teams-messages.php?c=' + chatToken, { credentials: 'same-origin' })
                        .then(function (r) { return r.ok ? r.json() : null; })
                        .then(function (data) {
                            if (!data || !data.messages) { return; }
                            var added = 0;
                            data.messages.forEach(function (m) {
                                if (!m.id) { return; }
                                var threadEl = list.querySelector('li.chat-thread[data-thread-id="' + m.id + '"]');
                                if (!threadEl) {
                                    seen[m.id] = true; threadEl = renderThread(m); added++;
                                    if (empty) { empty.style.display = 'none'; }
                                    announce(m);
                                }
                                (m.replies || []).forEach(function (r) {
                                    if (!r.id || seen[r.id]) { return; }
                                    seen[r.id] = true; addReply(threadEl, r); added++;
                                    announce(r);
                                });
                            });
                            if (inView) { if (added) { markRead(); } }
                            else { setBadge(data.unread || 0); }
                            // Scroll to whichever end the new message landed at.
                            if (added) { list.scrollTop = newestFirst ? 0 : list.scrollHeight; }
                        }).catch(function () {});
                }
                setInterval(poll, 15000);
            })();
            </script>
        <?php endif; ?>
    <?php endif; ?>
</div>
