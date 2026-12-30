// Runs a script in the page on screen of an Android WebView, through its DevTools port (Node 22+).
//   webview.mjs run <port> <part of the address> <wait ms>   the script comes from stdin (it may return a promise)
//   webview.mjs shot <port> <file.png>                       the page's own picture, without the native bars
import { writeFileSync } from 'node:fs';

const [mode, port, ...rest] = process.argv.slice(2);
const sleep = ms => new Promise(r => setTimeout(r, ms));
const decode = u => { try { return decodeURI(u); } catch { return u; } };
const value = r => r.result?.result?.value;

// Every tab of the app is a page here; the one on screen is not "empty". Nor is the closed side menu, which never answers
const pages = async () => (await fetch(`http://127.0.0.1:${port}/json`).then(r => r.json()).catch(() => []))
    .filter(p => p.type === 'page' && p.url && !p.url.includes('/side-menu') && JSON.parse(p.description || '{}').empty === false);

async function open(page) {
    const ws = new WebSocket(page.webSocketDebuggerUrl);
    await new Promise((ok, fail) => { ws.onopen = ok; ws.onerror = fail; });
    let id = 0;
    const waiting = {};
    ws.onmessage = m => { const d = JSON.parse(m.data); waiting[d.id]?.(d); };
    const send = (method, params) => Promise.race([
        sleep(20000).then(() => ({})),
        new Promise(r => { waiting[++id] = r; ws.send(JSON.stringify({ id, method, params })); }),
    ]);
    return { ws, send, run: expression => send('Runtime.evaluate', { expression, awaitPromise: true, returnByValue: true }) };
}

async function visible(part) {
    let seen = [];
    for (let i = 0; i < 30; i++) {
        seen = [];
        for (const page of await pages()) {
            const c = await open(page).catch(() => null);
            if (!c) continue;
            // The first page, left at once for the wanted one (a host, no path): its scripts are enough, not every photo
            const loaded = part.includes('/') ? 'document.readyState' : '(window.Turbo?.visit?"complete":document.readyState)';
            const state = value(await c.run(`[document.visibilityState,${loaded},location.href].join("|")`)) || '';
            seen.push(state);
            if (state.startsWith('visible|complete') && decode(state).includes(decode(part))) return c;
            c.ws.close();
        }
        await sleep(700);
    }
    console.error(`no page on screen with "${part}": ${JSON.stringify(seen)}`);
    process.exit(1);
}

if (mode === 'run') {
    const [part, wait] = rest;
    let script = '';
    for await (const chunk of process.stdin) script += chunk;
    const page = await visible(part);
    await sleep(Number(wait));
    const r = await page.run(script);
    page.ws.close();
    if (r.result?.exceptionDetails) {
        console.error(r.result.exceptionDetails.exception?.description?.slice(0, 400) ?? 'the script failed');
        process.exit(1);
    }
    console.log(JSON.stringify(value(r)));
} else {
    const page = await visible('');
    const shot = await page.send('Page.captureScreenshot', { format: 'png' });
    page.ws.close();
    writeFileSync(rest[0], Buffer.from(shot.result.data, 'base64'));
}
