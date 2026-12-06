<?php
/**
 * Full-screen VM practice-lab workspace: noVNC console, countdown and End Lab
 * control. The ungraded sibling of exam-workspace.php.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Acl;
use Lms\CourseService;
use Lms\LessonService;
use Lms\RhelExamService;

$user = Acl::requireAuth();
$uid  = (int) $user['id'];

$lesson = LessonService::getByPublicId((string) ($_GET['c'] ?? ''));
if ($lesson === null) {
    http_response_code(404);
    exit('Lab not found.');
}
$content = LessonService::content($lesson);
if (empty($content['lab']['enabled']) || (string) ($content['lab']['type'] ?? '') !== 'vm') {
    http_response_code(404);
    exit('This lesson has no VM lab.');
}
$course = CourseService::getById((int) $lesson['course_id']);
if ($course === null || !CourseService::canViewContent($uid, $course)) {
    http_response_code(403);
    exit('You do not have access to this lab.');
}

$assignment = RhelExamService::currentAssignment($uid, (int) $lesson['id']);
if ($assignment === null) {
    // No active session: allocate one first.
    redirect('/lessons/vmlab-start.php?id=' . (int) $lesson['id']);
}

// Time is up: no console, and nothing to wait for.
if ((string) $assignment['state'] === 'active' && RhelExamService::timeUp($assignment)) {
    RhelExamService::sweep();
    redirect(lessonUrl($lesson));
}
$console     = RhelExamService::console($uid, (int) $lesson['id']); // null while the VM boots
$secondsLeft = (int) (RhelExamService::secondsLeft($assignment) ?? 0);
$lessonBack  = lessonUrl($lesson);

$nonce = cspNonce();
$cfg = [
    'novncBase'   => '/assets/js/novnc',
    'ws'          => $console === null ? null : [
        'ticket'    => (string) $console['ticket'],
        'port'      => (string) $console['port'],
        'vncticket' => (string) $console['vncticket'],
    ],
    'secondsLeft' => $secondsLeft,
    'csrf'        => csrfToken(),
    'lessonTok'   => LessonService::publicId($lesson),
    'backUrl'     => $lessonBack,
    'endpoints'   => ['end' => '/lessons/vmlab-end.php', 'status' => '/lessons/vmlab-status.php'],
];
$cfgJson = json_encode($cfg, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES);
// Console login hint; lab.login_user / lab.login_note override the default.
$loginUser = trim((string) ($content['lab']['login_user'] ?? '')) ?: RhelExamService::CONSOLE_USER;
$loginPass = trim((string) ($content['lab']['login_note'] ?? '')) ?: (RhelExamService::consolePass() ?: RhelExamService::CONSOLE_PASS_UNSET);

header('Content-Type: text/html; charset=utf-8');
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Practice lab — <?= e((string) $lesson['title']) ?></title>
<style nonce="<?= e($nonce) ?>">
  html,body { margin:0; height:100%; background:#0E0E0E; }
  #wrap { display:flex; flex-direction:column; height:100vh; color:#eee;
          font-family: system-ui,-apple-system,Segoe UI,Roboto,sans-serif; }
  #bar { display:flex; align-items:center; gap:.5rem; padding:.45rem .7rem;
         background:#161616; border-bottom:1px solid #2a2a2a; font-size:.85rem; }
  #bar .grow { flex:1; }
  #bar .title { font-weight:600; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; max-width:28vw; }
  #bar .hint { color:#9aa; font-size:.78rem; }
  #bar .hint code { color:#ffd; background:#232323; padding:.05rem .3rem; border-radius:3px; }
  #bar button { background:#232323; color:#eee; border:1px solid #3a3a3a;
                border-radius:4px; padding:.3rem .6rem; cursor:pointer; font-size:.8rem; }
  #bar button:hover { background:#2e2e2e; }
  #bar button.end { background:#4a1010; border-color:#7a2020; }
  #bar button.end:hover { background:#5c1414; }
  #timer { font-variant-numeric: tabular-nums; font-weight:600; }
  #timer.low { color:#f0c000; } #timer.crit { color:#d71105; }
  #status { font-weight:600; }
  #screen { flex:1; min-height:0; background:#000; }
  #booting { flex:1; display:flex; align-items:center; justify-content:center; color:#9aa; }
  #booting[hidden], #screen[hidden] { display:none; }
  @media (max-width:760px) {
    #bar { flex-wrap:wrap; }
    #bar .title { max-width:none; flex:1 1 100%; }
    #bar .grow { display:none; }
  }
</style>
</head>
<body>
<div id="wrap">
  <div id="bar">
    <span class="title"><?= e((string) $lesson['title']) ?></span>
    <span class="hint">login <code><?= e($loginUser) ?></code> / <code><?= e($loginPass) ?></code></span>
    <span class="grow"></span>
    <span id="status">connecting…</span>
    <span id="timer" title="Time left before this lab is recycled">—</span>
    <button id="cad" type="button" title="Send Ctrl-Alt-Del">Ctrl-Alt-Del</button>
    <button id="fit" type="button">Fit</button>
    <button id="reconnect" type="button">Reconnect</button>
    <button id="end" class="end" type="button">End lab</button>
    <a href="<?= e($lessonBack) ?>"><button type="button">Back</button></a>
  </div>
  <div id="booting" role="status"<?= $console === null ? '' : ' hidden' ?>>Your VM is starting. The console opens here when it is ready.</div>
  <div id="screen"<?= $console === null ? ' hidden' : '' ?>></div>
  <script type="module" nonce="<?= e($nonce) ?>">
    import RFB from '<?= e($cfg['novncBase']) ?>/core/rfb.js';
    import { createClipboard } from '/assets/js/novnc-clipboard.js?v=3';
    const CFG = <?= $cfgJson ?>;
    const screenEl = document.getElementById('screen');
    const statusEl = document.getElementById('status');
    const timerEl  = document.getElementById('timer');
    const clip = createClipboard(document.getElementById('bar'));
    const bootEl = document.getElementById('booting');
    let rfb = null, left = CFG.secondsLeft|0;

    function setStatus(t, c) { statusEl.textContent = t; statusEl.style.color = c || '#eee'; }
    function wsURL() {
      return `wss://${location.host}/pve-vnc/${CFG.ws.ticket}`
           + `?port=${encodeURIComponent(CFG.ws.port)}`
           + `&vncticket=${encodeURIComponent(CFG.ws.vncticket)}`;
    }
    function connect() {
      bootEl.hidden = true; screenEl.hidden = false;
      setStatus('connecting…', '#f0c000');
      if (rfb) { try { rfb.disconnect(); } catch (e) {} rfb = null; }
      rfb = new RFB(screenEl, wsURL(), { credentials: { password: CFG.ws.vncticket } });
      rfb.scaleViewport = true; rfb.resizeSession = false; rfb.focusOnClick = true;
      clip.setRfb(rfb);
      rfb.addEventListener('clipboard', (e) => clip.showFromVm((e.detail && e.detail.text) || ''));
      rfb.addEventListener('connect',    () => setStatus('connected', '#38b000'));
      rfb.addEventListener('disconnect', (e) =>
        setStatus((e.detail && e.detail.clean) ? 'disconnected — Reconnect to reopen'
                                               : 'connection lost — Reconnect', '#d71105'));
      rfb.addEventListener('securityfailure', () => setStatus('session expired — Reconnect', '#d71105'));
    }

    function fmt(s) { s = Math.max(0, s|0); const m = Math.floor(s/60); return m + ':' + String(s%60).padStart(2,'0'); }
    function paintTimer() {
      timerEl.textContent = fmt(left);
      timerEl.className = left <= 60 ? 'crit' : (left <= 300 ? 'low' : '');
    }
    setInterval(() => { left--; paintTimer(); if (left <= 0) { location.href = CFG.backUrl; } }, 1000);
    paintTimer();

    // Re-sync the timer from the server periodically (and detect an ended session).
    setInterval(async () => {
      try {
        const r = await fetch(`${CFG.endpoints.status}?c=${encodeURIComponent(CFG.lessonTok)}`, { credentials: 'same-origin' });
        const j = await r.json();
        if (!j.active) { location.href = CFG.backUrl; return; }
        if (typeof j.secondsLeft === 'number') { left = j.secondsLeft; paintTimer(); }
      } catch (e) {}
    }, 30000);

    // No console yet: ask for one again in place, a bounded number of times. No reload loop.
    const DELAYS = [4, 6, 10, 15, 20, 30], MAX_TRIES = 15;
    let tries = 0, retryTimer = null, busy = false;
    function scheduleConsole() {
      clearTimeout(retryTimer);
      if (tries >= MAX_TRIES) {
        setStatus('console not available, press Reconnect', '#d71105');
        bootEl.textContent = 'The console could not be opened. Press Reconnect to try again.';
        return;
      }
      const wait = DELAYS[Math.min(tries, DELAYS.length - 1)];
      setStatus(`console not ready, retrying in ${wait} s`, '#f0c000');
      retryTimer = setTimeout(() => requestConsole(false), wait * 1000);
    }
    async function requestConsole(manual) {
      if (busy) return;
      clearTimeout(retryTimer);
      if (manual) tries = 0;
      busy = true; tries++;
      setStatus('console not ready, retrying…', '#f0c000');
      let j = null;
      try {
        const body = new URLSearchParams({ c: CFG.lessonTok, csrf_token: CFG.csrf, console: '1' });
        j = await (await fetch(CFG.endpoints.status, { method: 'POST', credentials: 'same-origin', body })).json();
      } catch (e) {}
      busy = false;
      if (j && j.ws) { CFG.ws = j.ws; connect(); return; }
      if (j && j.ok && !j.active) { location.href = CFG.backUrl; return; }
      scheduleConsole();
    }

    // A used ticket cannot be reused, so Reconnect reloads once a console was attached.
    document.getElementById('reconnect').addEventListener('click', () => {
      if (CFG.ws) location.reload(); else requestConsole(true);
    });
    document.getElementById('cad').addEventListener('click', () => rfb && rfb.sendCtrlAltDel());
    document.getElementById('fit').addEventListener('click', () => { if (rfb) rfb.scaleViewport = true; });
    document.getElementById('end').addEventListener('click', async () => {
      if (!confirm('End this lab? Your VM will be wiped and returned to the pool.')) return;
      const body = new URLSearchParams({ c: CFG.lessonTok, csrf_token: CFG.csrf });
      try { await fetch(CFG.endpoints.end, { method: 'POST', credentials: 'same-origin', body }); } catch (e) {}
      location.href = CFG.backUrl;
    });

    if (CFG.ws) connect(); else scheduleConsole();
  </script>
</div>
</body>
</html>
