/**
 * Keeps the sidebar's unread bubbles current without a reload.
 *
 * Author: Tim Rice
 *
 * Elements marked data-unread="<key>" hold one bubble each. Polls
 * /nav-unread.php every 20 seconds while the tab is visible, shows a corner
 * notice when a count rises, and puts the total in the page title.
 */
(function () {
    'use strict';

    var POLL_MS = 20000;
    var nodes = document.querySelectorAll('[data-unread]');
    if (!nodes.length || !window.fetch) { return; }

    var baseTitle = document.title.replace(/^\(\d+\+?\)\s+/, '');
    var timer = null;
    var stopped = false;

    // What a rise in each top-level count is called in the notice.
    var LABELS = { chat: 'New chat message', disc: 'New discussion post', mail: 'New email' };

    /** Count currently drawn for a key, read from its bubble. */
    function drawn(el) {
        var b = el.querySelector(':scope > .nav-unread');
        if (!b) { return 0; }
        var n = parseInt(b.getAttribute('data-count') || b.textContent, 10);
        return isNaN(n) ? 0 : n;
    }

    var last = {};
    nodes.forEach(function (el) { last[el.getAttribute('data-unread')] = drawn(el); });

    function setBubble(el, n) {
        var b = el.querySelector(':scope > .nav-unread');
        if (n <= 0) {
            if (b) { b.remove(); }
            return;
        }
        if (!b) {
            b = document.createElement('span');
            b.className = 'nav-unread';
            // A toggle keeps its caret last; a plain link takes the bubble at the end.
            var caret = el.querySelector(':scope > .nav-expand-caret');
            el.insertBefore(b, caret);
        }
        b.textContent = n > 99 ? '99+' : String(n);
        b.title = n + ' unread';
        b.setAttribute('data-count', String(n));
    }

    var box = null;
    function notice(text, to) {
        if (!box) {
            box = document.createElement('div');
            box.className = 'nav-unread-notices';
            box.setAttribute('role', 'status');
            box.setAttribute('aria-live', 'polite');
            document.body.appendChild(box);
        }
        var n = document.createElement(to ? 'a' : 'div');
        n.className = 'nav-unread-notice';
        if (to) {
            n.href = to.href;
            // Follow the sidebar link: webmail opens in its own tab, so does this.
            if (to.target) { n.target = to.target; n.rel = 'noopener noreferrer'; }
        }
        var icon = document.createElement('i');
        icon.className = 'bi bi-bell';
        icon.setAttribute('aria-hidden', 'true');
        var span = document.createElement('span');
        span.textContent = text;
        n.appendChild(icon);
        n.appendChild(span);
        box.appendChild(n);
        setTimeout(function () { n.classList.add('is-leaving'); }, 6000);
        setTimeout(function () { n.remove(); }, 6600);
    }

    /** Where a notice for this top-level key should lead: the first link that rose. */
    function riseLink(prefix, counts) {
        var hit = null;
        nodes.forEach(function (el) {
            var k = el.getAttribute('data-unread');
            if (!hit && k.indexOf(prefix + ':') === 0 && (counts[k] || 0) > (last[k] || 0) && el.href) {
                hit = el;
            }
        });
        if (hit) { return { href: hit.getAttribute('href'), target: hit.getAttribute('target') || '', name: hit.getAttribute('title') || '' }; }
        var top = document.querySelector('[data-unread="' + prefix + '"]');
        return top && top.href ? { href: top.getAttribute('href'), target: top.getAttribute('target') || '', name: '' } : null;
    }

    function apply(counts) {
        var rises = [];
        Object.keys(LABELS).forEach(function (k) {
            if (counts[k] !== undefined && counts[k] > (last[k] || 0)) { rises.push(k); }
        });
        rises.forEach(function (k) {
            var to = riseLink(k, counts);
            var text = LABELS[k] + (to && to.name ? ' in ' + to.name : '');
            // Chat opens in a new tab through chat-open.php, so its notice is not a link.
            notice(text, k === 'chat' ? null : to);
        });

        nodes.forEach(function (el) {
            var k = el.getAttribute('data-unread');
            var n = counts[k] !== undefined ? counts[k] : 0;
            if (n !== (last[k] || 0) || n !== drawn(el)) { setBubble(el, n); }
            last[k] = n;
        });

        var total = (counts.chat || 0) + (counts.disc || 0) + (counts.mail || 0);
        document.title = total > 0 ? '(' + (total > 99 ? '99+' : total) + ') ' + baseTitle : baseTitle;
    }

    function poll() {
        timer = null;
        if (stopped || document.hidden) { return; }
        fetch('/nav-unread.php', { credentials: 'same-origin', headers: { 'Accept': 'application/json' }, cache: 'no-store' })
            .then(function (res) {
                // Signed out: stop asking. The next page load starts over.
                if (res.status === 401) { stopped = true; return null; }
                return res.ok ? res.json() : null;
            })
            .then(function (data) {
                if (data && data.ok && data.counts) { apply(data.counts); }
            })
            .catch(function () { /* offline or a deploy in progress; try again next time */ })
            .then(schedule);
    }

    function schedule() {
        if (stopped || timer !== null || document.hidden) { return; }
        timer = setTimeout(poll, POLL_MS);
    }

    document.addEventListener('visibilitychange', function () {
        if (document.hidden) {
            if (timer !== null) { clearTimeout(timer); timer = null; }
        } else if (timer === null) {
            poll();
        }
    });

    schedule();
}());
