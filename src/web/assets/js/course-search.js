/*
 * Live refinement for the in-course search results page (courses/search.php).
 *
 * Enhances the server-rendered search box: results update as the learner
 * types (JSON from courses/search-suggest.php) and the URL stays in sync.
 *
 * Author: Tim Rice
 */
(function () {
    'use strict';

    var results = document.getElementById('courseSearchResults');
    var form    = document.querySelector('form[data-course-search-inline]');
    if (!results || !form) { return; } // only on the results page

    var input   = document.getElementById('courseSearchInput');
    var list    = document.getElementById('courseSearchList');
    var count   = document.getElementById('courseSearchCount');
    var token   = results.getAttribute('data-course') || '';
    if (!input || !list || !count || !token) { return; }

    var MIN = 2;
    var controller = null;

    function debounce(fn, wait) {
        var t;
        return function () {
            var args = arguments, ctx = this;
            clearTimeout(t);
            t = setTimeout(function () { fn.apply(ctx, args); }, wait);
        };
    }

    function escapeRegExp(s) {
        return s.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    }

    /* Append `text` to `parent`, wrapping each query word in <mark>. Built from
     * text nodes and createElement, so nothing here can inject markup. */
    function appendHighlighted(parent, text, words) {
        if (!words.length) { parent.appendChild(document.createTextNode(text)); return; }
        var re = new RegExp('(' + words.map(escapeRegExp).join('|') + ')', 'ig');
        var last = 0, m;
        while ((m = re.exec(text)) !== null) {
            if (m.index > last) {
                parent.appendChild(document.createTextNode(text.slice(last, m.index)));
            }
            var mark = document.createElement('mark');
            mark.textContent = m[0];
            parent.appendChild(mark);
            last = m.index + m[0].length;
            if (m.index === re.lastIndex) { re.lastIndex++; } // guard zero-width
        }
        if (last < text.length) {
            parent.appendChild(document.createTextNode(text.slice(last)));
        }
    }

    /* Icon class comes from a fixed list, never from the response. */
    function iconFor(item) {
        var allowed = { 'bi-journal-text': 1, 'bi-book': 1 };
        var name = item && allowed[item.icon] ? item.icon : 'bi-journal-text';
        var i = document.createElement('i');
        i.className = 'bi ' + name;
        return i;
    }

    function renderResult(item, words) {
        var li = document.createElement('li');
        li.className = 'search-result';

        var a = document.createElement('a');
        a.className = 'search-result-link';
        a.href = item.url;

        var head = document.createElement('div');
        head.className = 'search-result-head';

        var type = document.createElement('span');
        type.className = 'search-result-type';
        type.appendChild(iconFor(item));
        type.appendChild(document.createTextNode(' ' + (item.type || '')));
        head.appendChild(type);

        if (item.chapter) {
            var chap = document.createElement('span');
            chap.className = 'search-result-chapter';
            var ci = document.createElement('i');
            ci.className = 'bi bi-folder2';
            chap.appendChild(ci);
            chap.appendChild(document.createTextNode(' ' + item.chapter));
            head.appendChild(chap);
        }
        a.appendChild(head);

        var title = document.createElement('div');
        title.className = 'search-result-title';
        appendHighlighted(title, item.title || '', words);
        a.appendChild(title);

        if (item.snippet) {
            var snip = document.createElement('div');
            snip.className = 'search-result-snippet';
            appendHighlighted(snip, item.snippet, words);
            a.appendChild(snip);
        }

        li.appendChild(a);
        return li;
    }

    function setCountMessage(html) {
        count.innerHTML = html;
    }

    function escapeHtml(s) {
        return s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
    }

    function render(data) {
        var q = (data.query || '').trim();
        var words = data.words || [];
        var items = data.results || [];

        while (list.firstChild) { list.removeChild(list.firstChild); }

        if (!q || !words.length) {
            setCountMessage('Type at least two characters to search.');
            return;
        }
        if (!items.length) {
            setCountMessage('Nothing in this course matches <strong>' + escapeHtml(q) + '</strong>.');
            return;
        }
        var n = items.length;
        setCountMessage(n + ' result' + (n === 1 ? '' : 's') +
            ' match' + (n === 1 ? 'es' : '') + ' <strong>' + escapeHtml(q) + '</strong>.');

        var frag = document.createDocumentFragment();
        items.forEach(function (item) { frag.appendChild(renderResult(item, words)); });
        list.appendChild(frag);
    }

    function syncUrl(q) {
        try {
            var url = '/courses/search.php?c=' + encodeURIComponent(token) +
                (q ? '&q=' + encodeURIComponent(q) : '');
            window.history.replaceState(null, '', url);
        } catch (e) { /* history unavailable */ }
    }

    var run = debounce(function () {
        var q = input.value.trim();
        syncUrl(q);
        if (q.length < MIN) { render({ query: q, words: [], results: [] }); return; }

        if (controller) { controller.abort(); }
        controller = ('AbortController' in window) ? new AbortController() : null;

        var url = '/courses/search-suggest.php?c=' + encodeURIComponent(token) +
            '&q=' + encodeURIComponent(q);
        fetch(url, {
            headers: { 'Accept': 'application/json' },
            credentials: 'same-origin',
            signal: controller ? controller.signal : undefined
        })
            .then(function (r) { return r.ok ? r.json() : { query: q, words: [], results: [] }; })
            .then(function (data) { render(data); })
            .catch(function () { /* aborted or transient - keep current results */ });
    }, 200);

    input.addEventListener('input', run);
    form.addEventListener('submit', function (e) { e.preventDefault(); run(); });
    input.focus();
})();
