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

function showRetry(on) { const b = $('cretry'); if (b) b.hidden = !on; }

function connectConsole() {
  if (!CFG.ws) {
    if (Number(CFG.secondsLeft || 0) > 0) scheduleConsole();
    else setCStat('closed, time is up', '#f0c000');
    return;
  }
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
  rfb.addEventListener('connect', () => { consoleTries = 0; showRetry(false); setCStat('connected', '#3dd68c'); });
  const mine = rfb;
  rfb.addEventListener('disconnect', (e) => {
    // A console that was replaced says nothing.
    if (rfb !== mine) return;
    rfb = null;
    setCStat((e.detail && e.detail.clean) ? 'disconnected' : 'lost, press Retry console', '#ff8a8a');
    showRetry(true);
  });
  rfb.addEventListener('securityfailure', () => { setCStat('session expired, press Retry console', '#ff8a8a'); showRetry(true); });
}

// No console yet: ask for one again in place, a bounded number of times. The page is never reloaded.
const CONSOLE_DELAYS = [4, 6, 10, 15, 20, 30];
const CONSOLE_MAX_TRIES = 15;
let consoleTries = 0;
let consoleTimer = null;
let consoleBusy = false;

function scheduleConsole() {
  clearTimeout(consoleTimer);
  showRetry(true);
  if (consoleTries >= CONSOLE_MAX_TRIES) {
    setCStat('not available, press Retry console', '#ff8a8a');
    return;
  }
  const wait = CONSOLE_DELAYS[Math.min(consoleTries, CONSOLE_DELAYS.length - 1)];
  setCStat(`not ready, retrying in ${wait} s`, '#f0c000');
  consoleTimer = setTimeout(() => requestConsole(false), wait * 1000);
}

async function requestConsole(manual) {
  if (consoleBusy) return;
  clearTimeout(consoleTimer);
  if (manual) consoleTries = 0;
  if (secsLeft <= 0) { showRetry(false); setCStat('closed, time is up', '#f0c000'); return; }
  consoleBusy = true;
  consoleTries++;
  setCStat('not ready, retrying…', '#f0c000');
  let s = null;
  try {
    const res = await fetch(CFG.endpoints.status, {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: form({ console: '1' }).toString(),
    });
    s = await res.json();
  } catch (e) {}
  consoleBusy = false;
  if (s && s.ws) { CFG.ws = s.ws; showRetry(false); connectConsole(); return; }
  if (s && s.ok && !s.active) {
    showRetry(!s.expired);
    setCStat(s.expired ? 'closed, time is up' : 'closed, no active exam', '#f0c000');
    return;
  }
  scheduleConsole();
}

// A result stored before this page loaded is drawn again.
async function showStoredScore() {
  try {
    const s = await (await fetch(statusUrl(), { credentials: 'same-origin' })).json();
    if (s && s.scorecard && $('score').style.display !== 'block') renderScorecard(s.scorecard);
  } catch (e) {}
}

// ---- countdown -------------------------------------------------------------
let secsLeft = Number(CFG.secondsLeft || 0);
// Counted from the clock, so a tab the browser slowed down still ends on time.
const endsAt = Date.now() + secsLeft * 1000;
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
  secsLeft = Math.max(0, Math.ceil((endsAt - Date.now()) / 1000));
  el.textContent = fmt(secsLeft);
  el.classList.toggle('warn', secsLeft <= 600 && secsLeft > 120);
  el.classList.toggle('crit', secsLeft <= 120);
  if (secsLeft <= 0 && !autoGraded) {
    autoGraded = true;
    el.textContent = 'time up';
    doGrade(true);
  }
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
    } else if (data.expired) {
      // The server stopped accepting grades for this attempt.
      overlay('<h3>Time is up</h3><p class="muted" id="ovmsg"></p><button id="ovback">Back to the lesson</button>');
      $('ovmsg').textContent = data.error || 'The exam time is over.';
      $('ovback').addEventListener('click', () => { location.href = CFG.backUrl || '/'; });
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
$('cretry').addEventListener('click', () => requestConsole(true));
tickTimer();
connectConsole();
showStoredScore();
setInterval(tickTimer, 1000);
