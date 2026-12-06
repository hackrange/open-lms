<?php
/**
 * "Building your lab" progress page shown by guac-launch.php. Calls the
 * launcher again with ?go=1 to build the lab, then hands off to the boot page.
 * The broker reports no progress, so the bar is paced against $expectSeconds.
 *
 * Expects $lesson, $goUrl, $expectSeconds, $firstLaunch, $labKind.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);
if (!defined('APP_ROOT')) { return; }

// 'at' is the fraction of the expected time at which a step turns active.
$steps = [];
if ($labKind === 'static') {
    $steps[] = ['at' => 0.0, 'text' => 'Signing you in to the lab'];
} else {
    $steps[] = ['at' => 0.0, 'text' => 'Finding a lab server with room for you'];
    if ($firstLaunch) {
        $steps[] = ['at' => 0.04, 'text' => 'Creating your personal lab accounts (first launch only)'];
    }
    $steps[] = ['at' => $firstLaunch ? 0.85 : 0.08,
                'text' => $labKind === 'group' ? 'Starting your lab machines' : 'Starting your lab machine'];
    $steps[] = ['at' => $firstLaunch ? 0.97 : 0.8, 'text' => 'Connecting you to the lab'];
}

$hint = $firstLaunch
    ? 'Your first launch builds your own lab accounts, so it can take 2 to 3 minutes. Later launches are much faster.'
    : 'This usually takes under a minute.';

$nonce = cspNonce();
$cfg = json_encode(
    ['go' => $goUrl, 'expect' => $expectSeconds, 'at' => array_column($steps, 'at')],
    JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES
);

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Building your lab…</title>
    <style nonce="<?= e($nonce) ?>">
        :root { --bg: #fff; --fg: #0E0E0E; --muted: #5f6368; --track: #ececec; --accent: #D71105;
                --ok: #1e8e3e; --card: #fff; --border: #e3e3e3; }
        @media (prefers-color-scheme: dark) {
            :root { --bg: #121212; --fg: #f1f1f1; --muted: #a0a0a0; --track: #2c2c2c; --card: #1b1b1b;
                    --border: #333; --ok: #4cc26b; }
        }
        * { box-sizing: border-box; }
        body { font-family: system-ui, -apple-system, Segoe UI, Roboto, sans-serif; margin: 0;
               min-height: 100vh; display: flex; align-items: center; justify-content: center;
               background: var(--bg); color: var(--fg); padding: 16px; }
        .card { width: 100%; max-width: 480px; background: var(--card); border: 1px solid var(--border);
                border-radius: 10px; padding: 28px 26px 22px; }
        .head { display: flex; align-items: center; gap: 14px; }
        .wheel { flex: none; width: 34px; height: 34px; border: 3px solid var(--track);
                 border-top-color: var(--accent); border-radius: 50%; animation: r 0.8s linear infinite; }
        .wheel.done { animation: none; border-color: var(--ok); position: relative; }
        .wheel.done::after { content: ""; position: absolute; left: 10px; top: 4px; width: 8px; height: 15px;
                             border: solid var(--ok); border-width: 0 3px 3px 0; transform: rotate(45deg); }
        .wheel.fail { animation: none; border-color: var(--accent); }
        @keyframes r { to { transform: rotate(360deg); } }
        h1 { font-size: 1.2rem; margin: 0; }
        .sub { color: var(--muted); font-size: 0.85rem; margin-top: 2px; }
        .bar { height: 10px; background: var(--track); border-radius: 5px; overflow: hidden; margin: 20px 0 6px; }
        .fill { height: 100%; width: 0; background: var(--accent); border-radius: 5px; transition: width 0.6s ease;
                background-image: linear-gradient(45deg, rgba(255,255,255,.18) 25%, transparent 25%,
                    transparent 50%, rgba(255,255,255,.18) 50%, rgba(255,255,255,.18) 75%, transparent 75%);
                background-size: 20px 20px; animation: stripes 1s linear infinite; }
        .fill.done { background-color: var(--ok); animation: none; }
        @keyframes stripes { to { background-position: 20px 0; } }
        .meta { display: flex; justify-content: space-between; color: var(--muted); font-size: 0.8rem; }
        ol { list-style: none; padding: 0; margin: 18px 0 0; }
        li { display: flex; align-items: center; gap: 10px; padding: 5px 0; color: var(--muted); font-size: 0.92rem; }
        li::before { content: ""; flex: none; width: 14px; height: 14px; border-radius: 50%;
                     border: 2px solid var(--track); }
        li.active { color: var(--fg); font-weight: 600; }
        li.active::before { border-color: var(--track); border-top-color: var(--accent); animation: r 0.8s linear infinite; }
        li.done { color: var(--fg); }
        li.done::before { border-color: var(--ok); background: var(--ok); }
        .hint { margin: 16px 0 0; font-size: 0.85rem; color: var(--muted); }
        .err { display: none; margin-top: 16px; color: var(--accent); font-weight: 600; }
        .actions { display: none; margin-top: 14px; gap: 10px; flex-wrap: wrap; }
        .btn { display: inline-block; padding: 10px 18px; background: var(--accent); color: #fff;
               text-decoration: none; border: 0; border-radius: 6px; font-weight: 600; font-size: 0.95rem;
               cursor: pointer; font-family: inherit; }
        @media (prefers-reduced-motion: reduce) {
            .wheel, li.active::before, .fill { animation-duration: 3s; }
        }
    </style>
</head>
<body>
    <div class="card">
        <div class="head">
            <div class="wheel" id="wheel" aria-hidden="true"></div>
            <div>
                <h1 id="title">Building your lab…</h1>
                <div class="sub"><?= e((string) $lesson['title']) ?></div>
            </div>
        </div>

        <div class="bar" role="progressbar" aria-label="Lab build progress" aria-valuemin="0"
             aria-valuemax="100" aria-valuenow="0" id="bar"><div class="fill" id="fill"></div></div>
        <div class="meta"><span id="pct">0%</span><span id="clock">0:00 elapsed</span></div>

        <ol id="steps">
            <?php foreach ($steps as $s): ?><li><?= e($s['text']) ?></li><?php endforeach; ?>
        </ol>

        <p class="hint" id="hint" aria-live="polite"><?= e($hint) ?> Please keep this window open.</p>
        <p class="err" id="err" role="alert"></p>
        <div class="actions" id="actions">
            <a class="btn" id="openBtn" href="#">Open your lab</a>
        </div>
        <noscript><p class="err" style="display:block;">JavaScript is required to start the lab.</p></noscript>
    </div>
    <script nonce="<?= e($nonce) ?>">
        (function () {
            var cfg = <?= $cfg ?>;
            var started = Date.now();
            var finished = false;
            var steps = document.querySelectorAll('#steps li');
            var el = function (id) { return document.getElementById(id); };

            // Paced bar: eases toward 95%, about 90% at the expected time.
            function paced(sec) { return 95 * (1 - Math.exp(-2.3 * sec / cfg.expect)); }

            function setBar(pct) {
                el('fill').style.width = pct.toFixed(1) + '%';
                el('pct').textContent = Math.floor(pct) + '%';
                el('bar').setAttribute('aria-valuenow', String(Math.floor(pct)));
            }

            function setSteps(frac, allDone) {
                var active = -1;
                for (var i = 0; i < cfg.at.length; i++) { if (frac >= cfg.at[i]) { active = i; } }
                for (var j = 0; j < steps.length; j++) {
                    steps[j].className = allDone || j < active ? 'done' : (j === active ? 'active' : '');
                }
            }

            var slowShown = false;
            function tick() {
                if (finished) { return; }
                var sec = (Date.now() - started) / 1000;
                var m = Math.floor(sec / 60), s = Math.floor(sec % 60);
                el('clock').textContent = m + ':' + (s < 10 ? '0' : '') + s + ' elapsed';
                setBar(paced(sec));
                setSteps(Math.min(sec / cfg.expect, 0.999), false);
                if (!slowShown && sec > cfg.expect * 1.4) {
                    slowShown = true;
                    el('hint').textContent = 'This is taking longer than usual, but your lab is still being built. Please keep this window open.';
                }
            }
            tick();
            var timer = setInterval(tick, 500);

            function fail(msg) {
                finished = true;
                clearInterval(timer);
                el('wheel').className = 'wheel fail';
                el('title').textContent = 'Your lab did not start';
                el('fill').style.animation = 'none';
                el('hint').style.display = 'none';
                el('err').textContent = msg;
                el('err').style.display = 'block';
                var btn = el('openBtn');
                btn.textContent = 'Try again';
                btn.href = location.href;
                el('actions').style.display = 'flex';
            }

            function ready(next) {
                finished = true;
                clearInterval(timer);
                setBar(100);
                setSteps(1, true);
                el('fill').className = 'fill done';
                el('wheel').className = 'wheel done';
                el('title').textContent = 'Your lab is ready';
                el('hint').textContent = 'Opening your lab…';
                el('openBtn').href = next;
                location.replace(next);
                // Fallback button where the browser blocks a scripted navigation (iOS Safari).
                setTimeout(function () { el('actions').style.display = 'flex'; }, 1500);
            }

            fetch(cfg.go, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
                .then(function (res) {
                    return res.json().catch(function () { return null; }).then(function (data) {
                        if (data && data.ok && typeof data.next === 'string' && data.next.indexOf('/lessons/') === 0) {
                            ready(data.next);
                        } else {
                            fail((data && data.message) || 'The lab could not be started right now. Please try again shortly.');
                        }
                    });
                })
                .catch(function () {
                    fail('We lost contact with the server while building your lab. Please try again.');
                });
        })();
    </script>
</body>
</html>
