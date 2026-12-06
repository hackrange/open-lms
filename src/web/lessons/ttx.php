<?php
/**
 * The student side of a live tabletop. No Next button on purpose: the
 * instructor moves the room.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Acl;

$user = Acl::requireAuth();

$pageTitle   = 'Tabletop exercise';
$currentPage = 'ttx';
require __DIR__ . '/../includes/layout/header.php';
?>

<div class="card">
    <h3><i class="bi bi-people"></i> Tabletop exercise</h3>

    <div id="ttxIdle">
        <p class="muted">
            Nothing is running for your class right now.  This page will come to life
            when your instructor starts the exercise, so you can leave it open.
        </p>
    </div>

    <div id="ttxJoin" style="display:none;">
        <p>Before you start, tell us which team you are sitting with.  One person per
           team enters the answers, and everybody argues about them first.</p>
        <p>
            <input type="text" id="ttxTeamName" maxlength="80" placeholder="Team 3">
            <button class="btn" type="button" id="ttxJoinBtn">Join</button>
        </p>
        <p class="muted" id="ttxJoinErr"></p>
    </div>

    <div id="ttxPlay" style="display:none;">
        <p class="muted" id="ttxCounter"></p>
        <div id="ttxInject"></div>
        <div id="ttxPrompt"></div>
        <div id="ttxOptions"></div>
        <p id="ttxSaveRow">
            <button class="btn" type="button" id="ttxSave">Lock in our answer</button>
            <span class="muted" id="ttxSaved"></span>
        </p>
        <div id="ttxReveal"></div>
    </div>
</div>

<script nonce="<?= e(cspNonce()) ?>">
(function () {
    var CSRF = <?= json_encode(csrfToken()) ?>;
    var TIER_LABEL = { best: 'Best', decent: 'Decent', poor: 'Poor', harmful: 'Harmful' };

    var elIdle    = document.getElementById('ttxIdle');
    var elJoin    = document.getElementById('ttxJoin');
    var elPlay    = document.getElementById('ttxPlay');
    var elCounter = document.getElementById('ttxCounter');
    var elInject  = document.getElementById('ttxInject');
    var elPrompt  = document.getElementById('ttxPrompt');
    var elOptions = document.getElementById('ttxOptions');
    var elReveal  = document.getElementById('ttxReveal');
    var elSaved   = document.getElementById('ttxSaved');
    var elSaveRow = document.getElementById('ttxSaveRow');

    var lastKey = '';
    var dirty   = false;   // the team has touched the form since the last save

    function esc(s) {
        return String(s === null || s === undefined ? '' : s)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
    }

    function post(body, done) {
        var fd = new FormData();
        fd.append('csrf_token', CSRF);
        Object.keys(body).forEach(function (k) {
            if (Array.isArray(body[k])) {
                body[k].forEach(function (v) { fd.append(k + '[]', v); });
            } else {
                fd.append(k, body[k]);
            }
        });
        fetch('/lessons/ttx-answer.php', { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(done)
            .catch(function () {});
    }

    document.getElementById('ttxJoinBtn').addEventListener('click', function () {
        var name = document.getElementById('ttxTeamName').value;
        post({ action: 'join', team: name }, function (r) {
            if (r && r.ok) { refresh(); }
            else { document.getElementById('ttxJoinErr').textContent = (r && r.error) || 'Could not join.'; }
        });
    });

    document.getElementById('ttxSave').addEventListener('click', function () {
        var qid = elOptions.getAttribute('data-q');
        var picked = Array.prototype.slice
            .call(elOptions.querySelectorAll('input:checked'))
            .map(function (i) { return i.value; });
        var textEl = elOptions.querySelector('textarea');

        post({ question_id: qid, options: picked, text: textEl ? textEl.value : '' }, function (r) {
            if (r && r.ok) {
                dirty = false;
                elSaved.textContent = 'Locked in.  You can change it until the question closes.';
            } else {
                elSaved.textContent = (r && r.error) || 'Could not save.';
            }
        });
    });

    function drawOptions(q, selected, text) {
        elOptions.setAttribute('data-q', q.id);

        if (q.qtype === 'text') {
            elOptions.innerHTML = '<p><textarea rows="3" style="width:100%;">'
                + esc(text) + '</textarea></p>';
        } else {
            var type = q.qtype === 'multi' ? 'checkbox' : 'radio';
            var html = '<ul>';
            q.options.forEach(function (o) {
                var on = selected.indexOf(o.id) !== -1;
                html += '<li><label><input type="' + type + '" name="ttxopt" value="' + o.id + '"'
                     + (on ? ' checked' : '') + '> ' + esc(o.label) + '</label></li>';
            });
            elOptions.innerHTML = html + '</ul>';
        }

        elOptions.addEventListener('change', function () { dirty = true; });
        elOptions.addEventListener('input', function () { dirty = true; });
    }

    function drawReveal(q, tally) {
        if (!q.reveal_html) { elReveal.innerHTML = ''; return; }

        var html = '<h4>Why</h4>' + q.reveal_html;

        if (q.options && q.options.length && q.options[0].tier) {
            html += '<table><tbody>';
            q.options.forEach(function (o, i) {
                var count = (tally && tally.options[i]) ? tally.options[i].count : 0;
                html += '<tr><td><strong>' + esc(TIER_LABEL[o.tier] || o.tier) + '</strong></td>'
                     + '<td>' + esc(o.label) + '<br><span class="muted">' + esc(o.rationale) + '</span></td>'
                     + '<td>' + count + ' team' + (count === 1 ? '' : 's') + '</td></tr>';
            });
            html += '</tbody></table>';
        }
        elReveal.innerHTML = html;
    }

    function draw(d) {
        if (!d.ok || !d.live) {
            elIdle.style.display = ''; elJoin.style.display = 'none'; elPlay.style.display = 'none';
            return;
        }
        elIdle.style.display = 'none';

        if (!d.team) {
            elJoin.style.display = ''; elPlay.style.display = 'none';
            return;
        }
        elJoin.style.display = 'none';
        elPlay.style.display = '';

        if (!d.question) { return; }

        elCounter.textContent = 'Question ' + d.index + ' of ' + d.total
            + (d.phase === 'revealed' ? '.  Locked.' : '.');

        // Redraw only when the question or phase changed, so a poll never wipes a selection.
        var key = d.question.id + ':' + d.phase;
        if (key !== lastKey) {
            lastKey = key;
            elInject.innerHTML = '<h4>' + esc(d.question.inject_title) + '</h4>' + d.question.inject_body;
            elPrompt.innerHTML = '<p><strong>' + esc(d.question.prompt) + '</strong>'
                + (d.question.qtype === 'multi'
                    ? ' <span class="muted">(pick ' + d.question.pick_count + ')</span>' : '')
                + '</p>';
            drawOptions(d.question, d.selected || [], d.text || '');
            dirty = false;
            elSaved.textContent = d.answered ? 'Answer recorded.' : '';
        }

        var locked = (d.phase === 'revealed');
        elSaveRow.style.display = locked ? 'none' : '';
        Array.prototype.forEach.call(elOptions.querySelectorAll('input,textarea'), function (i) {
            i.disabled = locked;
        });

        drawReveal(d.question, d.tally);
    }

    function refresh() {
        // Do not redraw while a team is mid-edit on an open question.
        if (dirty) { return; }
        fetch('/lessons/ttx-state.php', { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(draw)
            .catch(function () {});
    }

    refresh();
    setInterval(refresh, 3000);
})();
</script>

<?php require __DIR__ . '/../includes/layout/footer.php'; ?>
