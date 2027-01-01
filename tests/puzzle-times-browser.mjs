// One puzzle's times in steps in a real browser (tests/puzzle-times-page.mjs): the real Turbo, Stimulus, Live Component library and our
// scripts, unbundled; the page and the server are played here. CI runs it for pull requests that touch them
// (.github/workflows/puzzle-times-browser.yml).
//
// By hand: node tests/puzzle-times-browser.mjs [scenario ...]   Prints {scenario: "ok" | error} and fails on any error.
// LIBS=<node_modules>: where the libraries are. ASSETS=<folder>: the scripts of another version. SERVE=1 keeps the page open at the
// address it prints, for another browser: await run('itOpensFromBothEnds')
//
// Chrome by --remote-debugging-pipe: no package, no port.

import { spawn } from 'node:child_process';
import { existsSync, mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { createServer } from 'node:http';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { answer, drawnAnew, inThePage, page, TOTAL } from './puzzle-times-page.mjs';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const LIBS = path.resolve(process.env.LIBS ?? path.join(ROOT, 'node_modules'));
const FOLDERS = { '/assets/': path.resolve(process.env.ASSETS ?? path.join(ROOT, 'assets')), '/libs/': LIBS };
const CHROME = [process.env.CHROME_PATH, '/usr/bin/google-chrome', '/usr/bin/chromium', '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome']
    .find((file) => file && existsSync(file));

const IMPORTS = {
    '@hotwired/turbo': '/libs/@hotwired/turbo/dist/turbo.es2017-esm.js',
    '@hotwired/stimulus': '/libs/@hotwired/stimulus/dist/stimulus.js',
    '@symfony/ux-live-component': '/libs/@symfony/ux-live-component/dist/live_controller.js',
};
const PAGE = `<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Times</title>
<style>body{margin:0;font:16px sans-serif}[hidden]{display:none!important}table{border-spacing:0;width:100%}</style>
<script type="importmap">${JSON.stringify({ imports: IMPORTS })}</script>
<script type="module">
    import '@hotwired/turbo';
    import { Application } from '@hotwired/stimulus';
    import Live from '@symfony/ux-live-component';
    import TimesBoard from '/assets/controllers/times_board_controller.js';
    import LeaderboardWindow from '/assets/controllers/leaderboard_window_controller.js';
    import ShowMore from '/assets/controllers/show_more_controller.js';

    const application = Application.start();
    application.register('live', Live);
    application.register('times-board', TimesBoard);
    application.register('leaderboard-window', LeaderboardWindow);
    application.register('show-more', ShowMore);
    const server = { wait: 0, fails: false };
    const real = window.fetch;
    window.fetch = async (address, options) => {
        if (String(address.url ?? address).includes('/times-rows')) {
            await new Promise((resolve) => { setTimeout(resolve, server.wait); });
            if (server.fails) throw new TypeError('Failed to fetch');
        }
        return real(address, options);
    };
    const scenarios = (${inThePage})({ server, laysOut: true, TOTAL: ${TOTAL} });
    window.scenarios = Object.keys(scenarios);
    window.run = async (name) => {
        const errors = [];
        // Turbo passes a request that got no answer on
        const heard = (event) => event.reason?.message !== 'Failed to fetch' && errors.push(String(event.reason?.message ?? event.reason ?? event.message));
        window.addEventListener('error', heard);
        window.addEventListener('unhandledrejection', heard);
        await new Promise((resolve) => { setTimeout(resolve, 100); });
        await scenarios[name]().catch((error) => errors.push(error.message));
        return errors.join('; ') || 'ok';
    };
</script></head><body><main>${page()}</main></body></html>`;

const server = createServer(async (request, response) => {
    const { pathname, searchParams } = new URL(request.url, 'http://localhost');
    const send = (type, body) => response.writeHead(200, { 'Content-Type': type }).end(body);

    if (pathname === '/') return send('text/html; charset=utf-8', PAGE);
    if (pathname === '/times-rows') return send('text/vnd.turbo-stream.html; charset=utf-8', answer(searchParams));

    if (pathname.startsWith('/en/_components/PuzzleTimes')) {
        let sent = '';
        for await (const chunk of request) sent += chunk;

        return send('application/vnd.live-component+html', drawnAnew(pathname, sent));
    }

    const folder = Object.keys(FOLDERS).find((prefix) => pathname.startsWith(prefix));
    const file = folder ? path.join(FOLDERS[folder], path.normalize(pathname.slice(folder.length))) : null;

    return file !== null && existsSync(file) ? send('text/javascript', readFileSync(file)) : response.writeHead(404).end();
});
await new Promise((resolve) => { server.listen(0, '127.0.0.1', resolve); });
const ORIGIN = `http://127.0.0.1:${server.address().port}/`;

if (process.env.SERVE) {
    console.log(ORIGIN);
} else {
    if (CHROME === undefined) {
        console.error('No Chrome here (CHROME_PATH)');
        process.exit(2);
    }

    const profile = mkdtempSync(path.join(tmpdir(), 'puzzle-times-'));
    const chrome = spawn(CHROME, [
        '--headless=new', '--remote-debugging-pipe', '--mute-audio', '--no-first-run', '--hide-scrollbars', '--disable-gpu', '--window-size=390,800',
        '--host-resolver-rules=MAP * ~NOTFOUND , EXCLUDE 127.0.0.1', `--user-data-dir=${profile}`, ...(process.env.CI ? ['--no-sandbox'] : []), 'about:blank',
    ], { stdio: ['ignore', 'ignore', 'ignore', 'pipe', 'pipe'] });
    const waiting = new Map();
    let buffer = '';
    let nextId = 0;
    let sessionId;

    chrome.stdio[4].on('data', (chunk) => {
        buffer += chunk;
        const messages = buffer.split('\0');
        buffer = messages.pop();
        messages.map((text) => JSON.parse(text)).filter(({ id }) => id !== undefined).forEach(({ id, error, result }) => {
            const { resolve, reject } = waiting.get(id);
            waiting.delete(id);
            error ? reject(new Error(error.message)) : resolve(result);
        });
    });

    const send = (method, params = {}) => new Promise((resolve, reject) => {
        const id = ++nextId;
        waiting.set(id, { resolve, reject });
        chrome.stdio[3].write(`${JSON.stringify({ id, method, params, ...(sessionId ? { sessionId } : {}) })}\0`);
    });
    const evaluate = async (expression) => {
        const { result, exceptionDetails } = await send('Runtime.evaluate', { expression, awaitPromise: true, returnByValue: true });

        if (exceptionDetails) throw new Error(exceptionDetails.exception?.description ?? exceptionDetails.text);

        return result.value;
    };
    // Every scenario on a page of its own
    const open = async () => {
        await send('Page.navigate', { url: ORIGIN });
        for (let i = 0; i < 200; i++) {
            if (await evaluate('window.scenarios !== undefined').catch(() => false)) return;
            await new Promise((resolve) => { setTimeout(resolve, 50); });
        }
        throw new Error('The page never got ready');
    };
    const tooLong = setTimeout(() => { console.error('It takes too long'); chrome.kill(); process.exit(3); }, 120_000);
    const results = {};

    try {
        const { targetId } = await send('Target.createTarget', { url: 'about:blank' });
        ({ sessionId } = await send('Target.attachToTarget', { targetId, flatten: true }));
        await send('Emulation.setDeviceMetricsOverride', { width: 390, height: 800, deviceScaleFactor: 1, mobile: false });
        await open();

        for (const name of process.argv.length > 2 ? process.argv.slice(2) : await evaluate('window.scenarios')) {
            await open();
            results[name] = await evaluate(`window.run(${JSON.stringify(name)})`);
        }
    } catch (error) {
        results.browser = error.message;
    }

    clearTimeout(tooLong);
    const gone = new Promise((resolve) => { chrome.on('exit', resolve); });
    chrome.kill();
    await gone;
    rmSync(profile, { recursive: true, force: true, maxRetries: 5, retryDelay: 200 });
    server.close();
    console.log(JSON.stringify(results, null, 2));
    process.exitCode = Object.keys(results).length > 0 && Object.values(results).every((result) => result === 'ok') ? 0 : 1;
}
