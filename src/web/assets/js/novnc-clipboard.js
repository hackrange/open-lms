// Clipboard panel for a noVNC console: paste local text into the VM, and see
// text copied inside the VM.
//
// CSP-safe: elements are built with createElement + element.style only.
//
// Usage:
//   import { createClipboard } from '/assets/js/novnc-clipboard.js';
//   const clip = createClipboard(document.getElementById('bar'));
//   // inside your connect(): after `rfb = new RFB(...)`
//   clip.setRfb(rfb);
//   rfb.addEventListener('clipboard', e => clip.showFromVm((e.detail && e.detail.text) || ''));
//
// Author: Tim Rice

export function createClipboard(barEl) {
    let rfb = null;

    const style = (el, props) => { Object.assign(el.style, props); return el; };
    const mkBtn = (label, primary) => {
        const b = style(document.createElement('button'), {
            background: primary ? '#d71105' : '#000',
            color: '#fff',
            border: primary ? '1px solid #d71105' : '1px solid #666',
            borderRadius: '4px', padding: '.35rem .7rem', cursor: 'pointer',
            fontSize: '.82rem', fontWeight: primary ? '700' : '500',
        });
        b.type = 'button';
        b.textContent = label;
        return b;
    };

    // toolbar toggle
    const toggle = mkBtn('Clipboard');

    // floating panel
    const panel = style(document.createElement('div'), {
        position: 'fixed', right: '12px', top: '52px', zIndex: '60', width: 'min(440px, 92vw)',
        background: '#161616', border: '1px solid #3a3a3a', borderRadius: '6px', padding: '10px',
        boxShadow: '0 8px 28px rgba(0,0,0,.55)', display: 'none', color: '#eee',
        font: '13px system-ui,-apple-system,Segoe UI,Roboto,sans-serif',
    });
    const hint = style(document.createElement('div'), { color: '#9aa', fontSize: '12px', marginBottom: '6px' });
    hint.textContent = 'Paste text here, click into the VM where you want it, then "Send to VM" to type it in. '
                     + '(The VMs have no shared clipboard, so the text is typed as keystrokes.)';

    const ta = style(document.createElement('textarea'), {
        width: '100%', boxSizing: 'border-box', background: '#0e0e0e', color: '#eee',
        border: '1px solid #333', borderRadius: '4px', padding: '6px',
        font: '13px ui-monospace,SFMono-Regular,Menlo,monospace', resize: 'vertical',
    });
    ta.rows = 5;
    ta.setAttribute('aria-label', 'Console clipboard');

    const actions = style(document.createElement('div'), { display: 'flex', gap: '6px', marginTop: '6px', flexWrap: 'wrap' });
    const sendBtn = mkBtn('Send to VM', true);
    const pasteBtn = mkBtn('Paste from my clipboard');
    const copyBtn = mkBtn('Copy');
    const closeBtn = mkBtn('Close');
    actions.append(sendBtn, pasteBtn, copyBtn, closeBtn);
    panel.append(hint, ta, actions);
    document.body.appendChild(panel);
    if (barEl) { barEl.appendChild(toggle); }

    const setOpen = (open) => {
        panel.style.display = open ? 'block' : 'none';
        if (open) { ta.focus(); }
    };
    toggle.addEventListener('click', () => setOpen(panel.style.display === 'none'));
    closeBtn.addEventListener('click', () => setOpen(false));

    // "Send to VM" types the text as keystrokes; QEMU's VNC has no guest clipboard
    // sync. Keysym-only events let the server apply shift.
    const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
    let typing = false;
    const typeToVm = async () => {
        if (!rfb || !ta.value || typing) { return; }
        typing = true;
        const original = sendBtn.textContent;
        sendBtn.textContent = 'Typing...';
        sendBtn.disabled = true;
        try {
            for (const ch of ta.value) {
                let keysym;
                if (ch === '\n' || ch === '\r') { keysym = 0xff0d; }        // Return
                else if (ch === '\t') { keysym = 0xff09; }                  // Tab
                else {
                    const cp = ch.codePointAt(0);
                    keysym = cp <= 0xff ? cp : (0x01000000 + cp);
                }
                try { rfb.sendKey(keysym); } catch (e) { break; }           // down+up tap
                await sleep(8);
            }
        } finally {
            typing = false;
            sendBtn.textContent = original;
            sendBtn.disabled = false;
        }
    };
    sendBtn.addEventListener('click', typeToVm);
    pasteBtn.addEventListener('click', async () => {
        try { ta.value = await navigator.clipboard.readText(); ta.focus(); }
        catch (e) { ta.focus(); /* clipboard-read blocked: user can paste manually */ }
    });
    copyBtn.addEventListener('click', async () => {
        try { await navigator.clipboard.writeText(ta.value); }
        catch (e) { ta.select(); try { document.execCommand('copy'); } catch (_) {} }
    });

    return {
        setRfb(r) { rfb = r; },
        // Text the guest copied (from the RFB 'clipboard' event); surfaces the panel.
        showFromVm(text) {
            if (typeof text !== 'string' || text === '') { return; }
            ta.value = text;
            setOpen(true);
        },
    };
}
