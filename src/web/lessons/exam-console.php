<?php
/**
 * Full-page noVNC console for an exam VM.  Opens a Proxmox vncproxy session
 * server-side, writes the /pve-vnc/ proxy maps, and points noVNC at
 * wss://<origin>/pve-vnc/<ticket>.  The browser gets only the ticket and the
 * per-VM vncticket; Apache injects the Proxmox cookie.
 *
 * Admin-gated harness.
 * TODO(exam-ui): replace the admin gate with the assignment lookup.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/init.php';

use Lms\Acl;
use Lms\PveBrokerClient;
use Lms\PveConsole;

$user = Acl::requireRole('admin');   // harness gate; see TODO(exam-ui) above
$uid  = (int) $user['id'];

$vmid = (int) ($_GET['vmid'] ?? 0);
if ($vmid < 9000 || $vmid > 9010) {
    http_response_code(400);
    exit('Invalid exam VM.');
}
if (!PveBrokerClient::isConfigured()) {
    http_response_code(503);
    exit('The exam broker is not configured on this server.');
}

$sess = PveConsole::open(\Lms\PveNodeService::primary(), $vmid, $uid);
if ($sess === null) {
    http_response_code(502);
    exit('Could not open a console for this VM (is it running?). Start it, then retry.');
}

$nonce = cspNonce();
$cfg = [
    'novncBase' => '/assets/js/novnc',
    'ticket'    => (string) $sess['ticket'],
    'port'      => (string) $sess['port'],
    'vncticket' => (string) $sess['vncticket'],
    'vmid'      => (int) $sess['vmid'],
];
$cfgJson = json_encode($cfg, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES);

header('Content-Type: text/html; charset=utf-8');
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Exam VM console — rhcsa-<?= e((string) ($vmid - 8999)) ?></title>
<style nonce="<?= e($nonce) ?>">
  html,body { margin:0; height:100%; background:#0E0E0E; }
  #wrap { display:flex; flex-direction:column; height:100vh; color:#eee;
          font-family: system-ui,-apple-system,Segoe UI,Roboto,sans-serif; }
  #bar { display:flex; align-items:center; gap:.5rem; padding:.45rem .7rem;
         background:#161616; border-bottom:1px solid #2a2a2a; font-size:.85rem; }
  #bar .grow { flex:1; }
  #bar button { background:#232323; color:#eee; border:1px solid #3a3a3a;
                border-radius:4px; padding:.3rem .6rem; cursor:pointer; font-size:.8rem; }
  #bar button:hover { background:#2e2e2e; }
  #status { font-weight:600; }
  #screen { flex:1; min-height:0; background:#000; }
</style>
</head>
<body>
<div id="wrap">
  <div id="bar">
    <span id="status">connecting…</span>
    <span class="grow"></span>
    <button id="cad" type="button" title="Send Ctrl-Alt-Del">Ctrl-Alt-Del</button>
    <button id="fit" type="button">Fit</button>
    <button id="reconnect" type="button">Reconnect</button>
  </div>
  <div id="screen"></div>
</div>
<script type="module" nonce="<?= e($nonce) ?>">
  import RFB from '<?= e($cfg['novncBase']) ?>/core/rfb.js';
  import { createClipboard } from '/assets/js/novnc-clipboard.js?v=3';
  const CFG = <?= $cfgJson ?>;
  const screenEl = document.getElementById('screen');
  const statusEl = document.getElementById('status');
  const clip = createClipboard(document.getElementById('bar'));
  let rfb = null;

  function setStatus(t, c) { statusEl.textContent = t; statusEl.style.color = c || '#eee'; }

  function wsURL() {
    return `wss://${location.host}/pve-vnc/${CFG.ticket}`
         + `?port=${encodeURIComponent(CFG.port)}`
         + `&vncticket=${encodeURIComponent(CFG.vncticket)}`;
  }

  function connect() {
    setStatus('connecting…', '#f0c000');
    if (rfb) { try { rfb.disconnect(); } catch (e) {} rfb = null; }
    rfb = new RFB(screenEl, wsURL(), { credentials: { password: CFG.vncticket } });
    rfb.scaleViewport = true;
    rfb.resizeSession = false;
    rfb.focusOnClick  = true;
    clip.setRfb(rfb);
    rfb.addEventListener('clipboard', (e) => clip.showFromVm((e.detail && e.detail.text) || ''));
    rfb.addEventListener('connect',    () => setStatus('connected', '#38b000'));
    rfb.addEventListener('disconnect', (e) =>
      setStatus((e.detail && e.detail.clean) ? 'disconnected — Reconnect to reopen'
                                             : 'connection lost — Reconnect', '#d71105'));
    rfb.addEventListener('securityfailure', (e) =>
      setStatus('auth failed: ' + ((e.detail && e.detail.reason) || 'ticket expired'), '#d71105'));
  }

  // A stale vncticket cannot be reused, so Reconnect re-boots via the server.
  document.getElementById('reconnect').addEventListener('click', () => location.reload());
  document.getElementById('cad').addEventListener('click', () => rfb && rfb.sendCtrlAltDel());
  document.getElementById('fit').addEventListener('click', () => { if (rfb) rfb.scaleViewport = true; });

  connect();
</script>
</body>
</html>
