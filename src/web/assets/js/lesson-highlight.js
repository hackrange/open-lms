/*
 * Lessons opened from a course search result carry ?hl=word. This scrolls to
 * the first occurrence inside #lessonContent and highlights it.
 *
 * Author: Tim Rice
 */
(function () {
    'use strict';

    function run() {
        var params = new URLSearchParams(window.location.search);
        var term = (params.get('hl') || '').trim();
        if (term.length < 2) { return; }

        var container = document.getElementById('lessonContent');
        if (!container) { return; }

        var termLc = term.toLowerCase();

        // Collect the text nodes first so we do not walk a tree we are mutating.
        var walker = document.createTreeWalker(container, NodeFilter.SHOW_TEXT, {
            acceptNode: function (node) {
                if (!node.nodeValue || !node.nodeValue.trim()) {
                    return NodeFilter.FILTER_REJECT;
                }
                var tag = node.parentNode && node.parentNode.nodeName;
                if (tag === 'SCRIPT' || tag === 'STYLE' || tag === 'MARK') {
                    return NodeFilter.FILTER_REJECT;
                }
                return node.nodeValue.toLowerCase().indexOf(termLc) !== -1
                    ? NodeFilter.FILTER_ACCEPT
                    : NodeFilter.FILTER_REJECT;
            }
        });

        var node = walker.nextNode();
        if (!node) { return; } // term is not visible on this page (e.g. a caption)

        var text = node.nodeValue;
        var idx = text.toLowerCase().indexOf(termLc);
        var before = text.slice(0, idx);
        var match = text.slice(idx, idx + termLc.length);
        var after = text.slice(idx + termLc.length);

        var mark = document.createElement('mark');
        mark.className = 'search-hl';
        mark.textContent = match;

        var frag = document.createDocumentFragment();
        if (before) { frag.appendChild(document.createTextNode(before)); }
        frag.appendChild(mark);
        if (after) { frag.appendChild(document.createTextNode(after)); }
        node.parentNode.replaceChild(frag, node);

        var reduce = window.matchMedia &&
            window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        try {
            mark.scrollIntoView({ behavior: reduce ? 'auto' : 'smooth', block: 'center' });
        } catch (e) {
            mark.scrollIntoView();
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', run);
    } else {
        run();
    }
})();
