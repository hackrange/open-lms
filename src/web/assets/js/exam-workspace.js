// RHEL exam workspace: embedded noVNC console, countdown, grade + end controls.
// Config is seeded on window.__EXAM__ by the page (server-side); the login cookie
// is never here -- the /pve-vnc/ proxy injects it. noVNC is self-hosted.
import RFB from '/assets/js/novnc/core/rfb.js';
import { createClipboard } from '/assets/js/novnc-clipboard.js?v=3';

const CFG = window.__EXAM__ || {};
const $ = (id) => document.getElementById(id);

// ---- console (noVNC) -------------------------------------------------------
let rfb = null;
const clip = createClipboard($('exbar'));
function setCStat(t, c) { const e = $('cstat'); if (e) { e.textContent = 'console: ' + t; e.style.color = c || '#9a9a9a'; } }

function connectConsole() {
  if (!CFG.ws) { setCStat('starting VM…', '#f0c000'); return; }
  const url = `wss://${location.host}/pve-vnc/${CFG.ws.ticket}`
            + `?port=${encodeURIComponent(CFG.ws.port)}`
            + `&vncticket=${encodeURIComponent(CFG.ws.vncticket)}`;
  setCStat('connecting…', '#f0c000');
  if (rfb) { try { rfb.disconnect(); } catch (e) {} rfb = null; }
  rfb = new RFB($('screen'), url, { credentials: { password: CFG.ws.vncticket } });
  rfb.scaleViewport = true;
  rfb.resizeSession = false;
  rfb.focusOnClick = true;
  clip.setRfb(rfb);
  rfb.addEventListener('clipboard', (e) => clip.showFromVm((e.detail && e.detail.text) || ''));
  rfb.addEventListener('connect', () => setCStat('connected', '#3dd68c'));
  rfb.addEventListener('disconnect', (e) =>
    setCStat((e.detail && e.detail.clean) ? 'disconnected' : 'lost — reload to reconnect', '#ff8a8a'));
  rfb.addEventListener('securityfailure', () => setCStat('auth expired — reload', '#ff8a8a'));
}

// If the VM was still booting when the page loaded (no ws config), poll status
// and reload once it is ready so the console can attach.
function waitForConsole() {
  if (CFG.ws) return;
  let tries = 0;
  const iv = setInterval(async () => {
    tries++;
    try {
      const s = await (await fetch(statusUrl(), { credentials: 'same-origin' })).json();
      if (s && s.active) { clearInterval(iv); location.reload(); }
    } catch (e) {}
    if (tries > 40) clearInterval(iv);
  }, 6000);
}

// ---- countdown -------------------------------------------------------------
let secsLeft = Number(CFG.secondsLeft || 0);
let autoGraded = false;
function fmt(s) {
  s = Math.max(0, s | 0);
  const h = Math.floor(s / 3600), m = Math.floor((s % 3600) / 60), ss = s % 60;
  const p = (n) => String(n).padStart(2, '0');
  return h > 0 ? `${h}:${p(m)}:${p(ss)}` : `${p(m)}:${p(ss)}`;
}
function tickTimer() {
  const el = $('timer');
  if (!el) return;
  el.textContent = fmt(secsLeft);
  el.classList.toggle('warn', secsLeft <= 600 && secsLeft > 120);
  el.classList.toggle('crit', secsLeft <= 120);
  if (secsLeft <= 0 && !autoGraded) {
    autoGraded = true;
    el.textContent = 'time up';
    doGrade(true);
  }
  if (secsLeft > 0) secsLeft--;
}

// ---- helpers ---------------------------------------------------------------
function statusUrl() { return `/lessons/exam-status.php?c=${encodeURIComponent(CFG.lessonTok)}`; }
function form(extra) {
  const b = new URLSearchParams();
  b.set('csrf_token', CFG.csrf || '');
  b.set('c', String(CFG.lessonTok));
  for (const k in (extra || {})) b.set(k, extra[k]);
  return b;
}
function overlay(html) {
  $('overlayCard').innerHTML = html;
  $('overlay').style.display = 'flex';
}
function closeOverlay() { $('overlay').style.display = 'none'; }

// ---- grade -----------------------------------------------------------------
function renderScorecard(card) {
  if (!card || typeof card.percent === 'undefined') return;
  $('scorePct').textContent = card.percent;
  $('scoreEarned').textContent = card.points_earned;
  $('scoreTotal').textContent = card.points_total;
  const v = $('scoreVerdict');
  v.textContent = card.passed ? 'PASS' : 'NOT YET';
  v.className = 'verdict ' + (card.passed ? 'pass' : 'fail');
  $('score').style.display = 'block';
  (card.tasks || []).forEach((t) => {
    const el = document.querySelector(`.task[data-task="${CSS.escape(t.id)}"]`);
    if (!el) return;
    el.classList.remove('pass', 'fail');
    el.classList.add(t.passed ? 'pass' : 'fail');
    el.querySelector('.res').textContent = t.passed
      ? `✓ ${t.earned}/${t.points}` : `✗ 0/${t.points}`;
  });
}

async function pollForScore(deadlineMs) {
  while (Date.now() < deadlineMs) {
    await new Promise((r) => setTimeout(r, 8000));
    try {
      const s = await (await fetch(statusUrl(), { credentials: 'same-origin' })).json();
      if (s && s.scorecard) { renderScorecard(s.scorecard); return true; }
      if (s && !s.grading) break;
    } catch (e) {}
  }
  return false;
}

async function doGrade(auto) {
  const btn = $('grade');
  btn.disabled = true;
  overlay('<h3>Grading…</h3><p class="muted">The VM is rebooted so only changes that persist are counted. '
        + 'This takes a few minutes — keep this tab open.</p>');
  try {
    const res = await fetch(CFG.endpoints.grade, {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: form().toString(),
    });
    const data = await res.json();
    if (data.ok && data.scorecard) {
      renderScorecard(data.scorecard);
      closeOverlay();
    } else if (data.grading) {
      // another grade run is already going; poll for its result
      overlay('<h3>Grading in progress…</h3><p class="muted">Waiting for the result…</p>');
      if (await pollForScore(Date.now() + 6 * 60000)) closeOverlay();
      else overlay('<h3>Still grading</h3><p class="muted">Taking longer than expected. Try Grade again shortly.</p>'
                 + '<button id="ovok">OK</button>');
    } else {
      overlay('<h3>Grading failed</h3><p class="muted">' + (data.error || 'Please try again.') + '</p>'
            + '<button id="ovok">OK</button>');
    }
  } catch (e) {
    // request dropped (proxy/browser). The server keeps grading; poll for it.
    overlay('<h3>Grading…</h3><p class="muted">Connection interrupted; waiting for the result…</p>');
    if (await pollForScore(Date.now() + 6 * 60000)) closeOverlay();
    else overlay('<h3>Still grading</h3><p class="muted">Try Grade again in a minute.</p><button id="ovok">OK</button>');
  } finally {
    btn.disabled = false;
    const ok = $('ovok'); if (ok) ok.addEventListener('click', closeOverlay);
  }
}

// ---- end -------------------------------------------------------------------
function doEnd() {
  overlay('<h3>End the exam?</h3>'
        + '<p class="muted">This resets your VM and releases it. Grade first if you want a score.</p>'
        + '<button id="ovyes" style="background:#3a1010;border:1px solid #5a2020;color:#eee">End &amp; release</button>'
        + '<button id="ovno">Cancel</button>');
  $('ovno').addEventListener('click', closeOverlay);
  $('ovyes').addEventListener('click', async () => {
    $('ovyes').disabled = true; $('ovyes').textContent = 'Ending…';
    try {
      await fetch(CFG.endpoints.end, {
        method: 'POST', credentials: 'same-origin',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: form().toString(),
      });
    } catch (e) {}
    location.href = CFG.backUrl || '/';
  });
}

// ---- self-check checkboxes (client-only, persisted per attempt) ------------
function initChecks() {
  const key = `examChecks:${CFG.attemptId}`;
  let saved = {};
  try { saved = JSON.parse(localStorage.getItem(key) || '{}'); } catch (e) {}
  document.querySelectorAll('.task').forEach((el) => {
    const id = el.getAttribute('data-task');
    const cb = el.querySelector('.tick');
    if (!cb) return;
    cb.checked = !!saved[id];
    el.classList.toggle('done', cb.checked);
    cb.addEventListener('change', () => {
      saved[id] = cb.checked;
      el.classList.toggle('done', cb.checked);
      try { localStorage.setItem(key, JSON.stringify(saved)); } catch (e) {}
    });
  });
}

// ---- wire up ---------------------------------------------------------------
initChecks();
$('grade').addEventListener('click', () => doGrade(false));
$('end').addEventListener('click', doEnd);
$('cad').addEventListener('click', () => rfb && rfb.sendCtrlAltDel());
connectConsole();
waitForConsole();
tickTimer();
setInterval(tickTimer, 1000);
