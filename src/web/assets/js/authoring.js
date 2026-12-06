/*
 * Course authoring: drag-and-drop reordering of chapters and lessons.
 * Dragging is armed only while a grip handle is held. Lessons stay within
 * their chapter.
 *
 * Author: Tim Rice
 */
(function () {
    'use strict';

    var dragEl = null;

    /* Logs a warning when the server rejects the save. */
    function post(url, params) {
        var body = new URLSearchParams(params);
        return fetch(url, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded',
                'X-Requested-With': 'fetch'
            },
            body: body.toString(),
            credentials: 'same-origin'
        }).then(function (res) {
            if (!res.ok) {
                console.error('Reorder was not saved (HTTP ' + res.status + '). Reload the page.');
            }
            return res;
        });
    }

    /* The sibling the dragged element should sit before, by cursor position. */
    function referenceItem(container, itemSelector, y) {
        var items = container.querySelectorAll(':scope > ' + itemSelector + ':not(.dragging)');
        for (var i = 0; i < items.length; i++) {
            var box = items[i].getBoundingClientRect();
            if (y < box.top + box.height / 2) {
                return items[i];
            }
        }
        return null;
    }

    function ids(container, itemSelector, attr) {
        var out = [];
        container.querySelectorAll(':scope > ' + itemSelector).forEach(function (el) {
            out.push(el.getAttribute(attr));
        });
        return out.join(',');
    }

    function makeSortable(container, itemSelector, handleSelector, onReorder) {
        container.addEventListener('mousedown', function (e) {
            var handle = e.target.closest(handleSelector);
            if (!handle) {
                return;
            }
            var item = handle.closest(itemSelector);
            if (item && item.parentNode === container) {
                item.setAttribute('draggable', 'true');
            }
        });

        // A press without a drag should not leave the row armed.
        container.addEventListener('mouseup', function () {
            if (!dragEl) {
                container.querySelectorAll(':scope > [draggable="true"]').forEach(function (el) {
                    el.removeAttribute('draggable');
                });
            }
        });

        // Lesson dragstarts bubble up to the chapter list. Match only this
        // container's own items; closest() would grab the parent chapter.
        container.addEventListener('dragstart', function (e) {
            var item = e.target;
            if (!item.matches || !item.matches(itemSelector) || item.parentNode !== container) {
                return;
            }
            dragEl = item;
            item.classList.add('dragging');
            e.dataTransfer.effectAllowed = 'move';
            try { e.dataTransfer.setData('text/plain', ''); } catch (err) { /* Firefox */ }
        });

        container.addEventListener('dragover', function (e) {
            if (!dragEl || dragEl.parentNode !== container) {
                return; // a drag from another scope
            }
            e.preventDefault();
            var ref = referenceItem(container, itemSelector, e.clientY);
            if (ref === null) {
                container.appendChild(dragEl);
            } else if (ref !== dragEl) {
                container.insertBefore(dragEl, ref);
            }
        });

        container.addEventListener('drop', function (e) {
            if (dragEl && dragEl.parentNode === container) {
                e.preventDefault();
            }
        });

        container.addEventListener('dragend', function () {
            if (!dragEl) {
                return;
            }
            var finished = dragEl;
            var owner = finished.parentNode === container;
            finished.classList.remove('dragging');
            finished.removeAttribute('draggable');
            dragEl = null;
            if (owner) {
                onReorder(container);
            }
        });
    }

    document.addEventListener('DOMContentLoaded', function () {
        var list = document.getElementById('chapter-list');
        if (!list) {
            return;
        }
        // opaque public id, same as edit.php
        var course = list.getAttribute('data-course');
        var csrf = list.getAttribute('data-csrf');
        var url = '/courses/edit.php?c=' + encodeURIComponent(course);

        makeSortable(list, '.chapter-card', '.chapter-handle', function (c) {
            post(url, {
                action: 'reorder_chapters',
                order: ids(c, '.chapter-card', 'data-chapter-id'),
                csrf_token: csrf
            });
        });

        list.querySelectorAll('.lesson-list').forEach(function (ul) {
            makeSortable(ul, 'li', '.lesson-handle', function (c) {
                post(url, {
                    action: 'reorder_lessons',
                    chapter_id: c.getAttribute('data-chapter-id'),
                    order: ids(c, 'li', 'data-lesson-id'),
                    csrf_token: csrf
                });
            });
        });
    });
})();
