<?php
/**
 * Tabletop console: pick a scenario, run it live, and drive the room.
 *
 * The view redraws itself from admin/ttx-state.php; the run row on the
 * server is the only source of truth.
 *
 * Expects $editId and $canAdminGroups.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);
if (!defined('APP_ROOT')) { return; }

use Lms\TtxService;

$liveRun  = TtxService::liveRunForGroup($editId);
$catalog  = TtxService::catalog();
$scenarioOf = $liveRun !== null ? TtxService::scenario((int) $liveRun['scenario_id']) : null;
?>

<div class="card">
    <h3><i class="bi bi-easel"></i> Tabletop exercise</h3>

    <?php if ($liveRun === null): ?>

        <?php if ($catalog === []): ?>
            <p class="muted">
                No scenario has been published yet.  A scenario becomes selectable here once
                it is loaded and its status is set to published.
            </p>
        <?php else: ?>
            <p class="muted">
                Pick a scenario and start it when the class is ready.  Students see nothing
                until you start, and the room moves only when you move it.
            </p>

            <table>
                <thead>
                    <tr>
                        <th>Scenario</th>
                        <th>From week</th>
                        <th>Difficulty</th>
                        <th>Length</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($catalog as $s): ?>
                        <tr>
                            <td>
                                <strong><?= e($s['title']) ?></strong><br>
                                <span class="muted"><?= e($s['summary']) ?></span>
                            </td>
                            <td><?= e((string) $s['min_week']) ?></td>
                            <td><?= e($s['difficulty']) ?></td>
                            <td><?= e((string) $s['duration_minutes']) ?> min</td>
                            <td>
                                <button class="btn ttx-start" type="button"
                                        data-scenario="<?= e((string) $s['id']) ?>">
                                    Start
                                </button>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>

    <?php else: ?>

        <p class="muted">
            Running <strong><?= e($scenarioOf['title'] ?? 'scenario') ?></strong>.
            <span id="ttxCounter"></span>
            <span id="ttxTeams"></span>
        </p>

        <div id="ttxInject"></div>
        <div id="ttxPrompt"></div>
        <div id="ttxTally"></div>
        <div id="ttxReveal"></div>
        <div id="ttxHints"></div>

        <div id="ttxNav" style="display:flex; gap:12px; flex-wrap:wrap; margin-top:16px;">
            <button class="btn btn-secondary" type="button" id="ttxBack">
                <i class="bi bi-arrow-left"></i> Back
            </button>
            <button class="btn" type="button" id="ttxReveal2">
                <i class="bi bi-eye"></i> Lock and reveal
            </button>
            <button class="btn" type="button" id="ttxNext">
                Next question <i class="bi bi-arrow-right"></i>
            </button>
            <button class="btn btn-secondary" type="button" id="ttxClose">
                <i class="bi bi-flag"></i> End exercise
            </button>
        </div>

    <?php endif; ?>
</div>

<script nonce="<?= e(cspNonce()) ?>">
(function () {
    var CSRF    = <?= json_encode(csrfToken()) ?>;
    var GROUP   = <?= json_encode((int) $editId) ?>;
    var RUN     = <?= json_encode($liveRun !== null ? (int) $liveRun['id'] : 0) ?>;
    var TIER_LABEL = { best: 'Best', decent: 'Decent', poor: 'Poor', harmful: 'Harmful' };

    function post(body, done) {
        var fd = new FormData();
        fd.append('csrf_token', CSRF);
        Object.keys(body).forEach(function (k) { fd.append(k, body[k]); });
        fetch('/admin/ttx-control.php', { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(done)
            .catch(function () {});
    }

    // Starting reloads once, because the whole view changes shape.
    Array.prototype.forEach.call(document.querySelectorAll('.ttx-start'), function (b) {
        b.addEventListener('click', function () {
            b.disabled = true;
            post({ action: 'start', scenario_id: b.getAttribute('data-scenario'), group_id: GROUP },
                function () { window.location.reload(); });
        });
    });

    if (!RUN) { return; }

    var elInject  = document.getElementById('ttxInject');
    var elPrompt  = document.getElementById('ttxPrompt');
    var elTally   = document.getElementById('ttxTally');
    var elReveal  = document.getElementById('ttxReveal');
    var elHints   = document.getElementById('ttxHints');
    var elCounter = document.getElementById('ttxCounter');
    var elTeams   = document.getElementById('ttxTeams');

    function esc(s) {
        return String(s === null || s === undefined ? '' : s)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
    }

    function draw(d) {
        if (!d.ok) { return; }

        elCounter.textContent = d.index ? ('Question ' + d.index + ' of ' + d.total + '.') : '';
        elTeams.textContent   = d.teams.length
            ? (' ' + d.teams.length + ' team' + (d.teams.length === 1 ? '' : 's') + ' joined.')
            : ' No teams have joined yet.';

        if (d.status === 'closed') {
            elPrompt.innerHTML = '<p><strong>The exercise has ended.</strong>  '
                + 'Students can still reread it with every reveal visible.</p>';
            elInject.innerHTML = ''; elTally.innerHTML = ''; elReveal.innerHTML = ''; elHints.innerHTML = '';
            document.getElementById('ttxNav').style.display = 'none';
            return;
        }
        if (!d.question) { return; }

        var q = d.question;
        elInject.innerHTML = '<h4>' + esc(q.inject_title) + '</h4>' + q.inject_body;
        elPrompt.innerHTML = '<p><strong>' + esc(q.prompt) + '</strong>'
            + (q.qtype === 'multi' ? ' <span class="muted">(pick ' + q.pick_count + ')</span>' : '')
            + '</p>';

        // Bars stay grey until the reveal, so a projected console never hints at the answer.
        var t = d.tally || { options: [], answered: 0, teamCount: 0 };
        var max = 1;
        t.options.forEach(function (o) { if (o.count > max) { max = o.count; } });

        var html = '<p class="muted">' + t.answered + ' of ' + t.teamCount + ' teams answered.</p><table><tbody>';
        t.options.forEach(function (o, i) {
            var opt  = q.options[i] || {};
            var pct  = Math.round((o.count / max) * 100);
            var tier = opt.tier ? ' <strong>' + esc(TIER_LABEL[opt.tier] || opt.tier) + '</strong>' : '';
            html += '<tr><td>' + esc(o.option.label) + tier
                 + (opt.rationale ? '<br><span class="muted">' + esc(opt.rationale) + '</span>' : '')
                 + '</td><td style="width:30%;">'
                 + '<div style="background:var(--muted);opacity:.25;height:10px;width:' + pct + '%;"></div>'
                 + '</td><td style="width:120px;">' + o.count
                 + (o.teams.length ? ' <span class="muted">' + esc(o.teams.join(', ')) + '</span>' : '')
                 + '</td></tr>';
        });
        html += '</tbody></table>';

        if (t.texts && t.texts.length) {
            html += '<ul>';
            t.texts.forEach(function (x) {
                html += '<li><strong>' + esc(x.team) + ':</strong> ' + esc(x.text) + '</li>';
            });
            html += '</ul>';
        }
        elTally.innerHTML = html;

        elReveal.innerHTML = q.reveal_html ? ('<blockquote>' + q.reveal_html + '</blockquote>') : '';

        // Hints are for the facilitator's eyes and never leave this page.
        elHints.innerHTML = (q.hint_ladder && q.hint_ladder.length)
            ? '<p class="muted"><i class="bi bi-lightbulb"></i> If the room stalls: '
              + q.hint_ladder.map(esc).join(' &rarr; ') + '</p>'
            : '';

        document.getElementById('ttxReveal2').disabled = (d.phase === 'revealed');
    }

    function refresh() {
        fetch('/admin/ttx-state.php?run=' + RUN, { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(draw)
            .catch(function () {});
    }

    document.getElementById('ttxReveal2').addEventListener('click', function () {
        post({ action: 'reveal', run_id: RUN }, refresh);
    });
    document.getElementById('ttxNext').addEventListener('click', function () {
        post({ action: 'advance', run_id: RUN }, refresh);
    });
    document.getElementById('ttxBack').addEventListener('click', function () {
        post({ action: 'back', run_id: RUN }, refresh);
    });
    document.getElementById('ttxClose').addEventListener('click', function () {
        if (window.confirm('End the exercise for this class?')) {
            post({ action: 'close', run_id: RUN }, refresh);
        }
    });

    refresh();
    setInterval(refresh, 3000);
})();
</script>
