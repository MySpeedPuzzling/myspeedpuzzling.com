// "Finished is whole on the first screen" of the compete page, measured by a real browser (docs/features/
// online-competitions/venue-parts.md §2 "As built: hearing the hosts"): jsdom has no layout. The page is the one
// tests/Controller/Compete/CompetePageLayoutTest.php rendered into var/compete-layout/<locale>.html, with the built CSS
// (public/build) and without its scripts; this puts it into the states of the solve and looks where things stand. CI runs
// it for pull requests that touch the page (.github/workflows/compete-layout.yml), on a computer: bin/worktree phpunit
// tests/Controller/Compete/CompetePageLayoutTest.php && node tests/compete-layout.mjs
//
// Chrome by --remote-debugging-pipe: no package, no port. Prints {scenario: "ok" | error} and fails on any error;
// LAYOUT_PICTURES=<folder> keeps a picture of every scenario too (LAYOUT_LOCALES=en,de for some languages).

import { spawn } from 'node:child_process';
import { createServer } from 'node:http';
import { existsSync, mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const PAGES = path.join(ROOT, 'var/compete-layout');
const PICTURES = process.env.LAYOUT_PICTURES ?? null;
const CHROME = [process.env.CHROME_PATH, '/usr/bin/google-chrome', '/usr/bin/chromium', '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome']
    .find((file) => file && existsSync(file));

if (CHROME === undefined) {
    console.error('No Chrome here (CHROME_PATH)');
    process.exit(2);
}

// ---- the page, its styles and the modules under test

const TYPES = { '.html': 'text/html; charset=utf-8', '.css': 'text/css', '.js': 'text/javascript', '.woff2': 'font/woff2', '.woff': 'font/woff', '.svg': 'image/svg+xml' };
const server = createServer((request, response) => {
    const { pathname } = new URL(request.url, 'http://localhost');
    const page = pathname.match(/^\/page\/([a-z]{2})$/);
    const file = page !== null ? path.join(PAGES, `${page[1]}.html`)
        : /^\/(build|fonts)\//.test(pathname) ? path.join(ROOT, 'public', path.normalize(pathname))
            : pathname.startsWith('/assets/') ? path.join(ROOT, path.normalize(pathname)) : null;

    if (file === null || !existsSync(file)) {
        response.writeHead(404).end();

        return;
    }

    const body = page === null
        ? readFileSync(file)
        : readFileSync(file, 'utf8').replace(/<script\b(?![^>]*application\/json)[^>]*>[\s\S]*?<\/script>/g, '');
    response.writeHead(200, { 'Content-Type': TYPES[page === null ? path.extname(file) : '.html'] ?? 'application/octet-stream' }).end(body);
});
await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
const ORIGIN = `http://127.0.0.1:${server.address().port}`;

// ---- Chrome

const profile = mkdtempSync(path.join(tmpdir(), 'compete-layout-'));
const chrome = spawn(CHROME, [
    '--headless=new', '--remote-debugging-pipe', '--mute-audio', '--no-first-run', '--hide-scrollbars', '--disable-gpu',
    '--host-resolver-rules=MAP * ~NOTFOUND , EXCLUDE 127.0.0.1', `--user-data-dir=${profile}`,
    ...(process.env.CI ? ['--no-sandbox'] : []), 'about:blank',
], { stdio: ['ignore', 'ignore', 'ignore', 'pipe', 'pipe'] });
const waiting = new Map();
const events = [];
let buffer = '';
let nextId = 0;

chrome.stdio[4].on('data', (chunk) => {
    buffer += chunk;
    const messages = buffer.split('\0');
    buffer = messages.pop();

    for (const text of messages) {
        const message = JSON.parse(text);

        if (message.id !== undefined) {
            const { resolve, reject } = waiting.get(message.id);
            waiting.delete(message.id);
            message.error ? reject(new Error(message.error.message)) : resolve(message.result);
        } else {
            events.filter((event) => event.method === message.method).forEach((event) => event.resolve(message.params));
        }
    }
});

let sessionId;
const send = (method, params = {}) => new Promise((resolve, reject) => {
    const id = ++nextId;
    waiting.set(id, { resolve, reject });
    chrome.stdio[3].write(`${JSON.stringify({ id, method, params, ...(sessionId ? { sessionId } : {}) })}\0`);
});
const once = (method) => new Promise((resolve) => {
    const event = { method, resolve: (params) => { events.splice(events.indexOf(event), 1); resolve(params); } };
    events.push(event);
});
const inPage = async (run, ...args) => {
    const { result, exceptionDetails } = await send('Runtime.evaluate', { expression: `(${run})(...${JSON.stringify(args)})`, awaitPromise: true, returnByValue: true });

    if (exceptionDetails) {
        throw new Error(exceptionDetails.exception?.description ?? exceptionDetails.text);
    }

    return result.value;
};

// ---- the page in a state of the solve - what the controller paints (compete_controller.js, compete_video_page.js)

async function paint({ screen = 'running', camera = true, puzzle = true, picture = true, clock = '12:34', limit = 60, hosts = 'none', banner = null, name = 'Ida', digit = '3', stillToSolve = false, hostsLive = true }) {
    const { clockText, shortClock } = await import('/assets/online/compete_flow.js');
    const { chooseTranslation } = await import('/assets/translation_choice.js');
    const root = document.querySelector('.compete');
    const texts = JSON.parse(root.dataset.competeTextsValue);
    const show = (part, on) => root.querySelectorAll(`[data-compete-show="${part}"]`).forEach((node) => { node.hidden = !on; });
    const field = (part, text) => {
        // A text the rendered page does not have (var/compete-layout older than the template) would measure an empty row
        if (typeof text !== 'string') {
            throw new Error(`no text for ${part} - render the pages again (CompetePageLayoutTest)`);
        }

        root.querySelectorAll(`[data-compete-field="${part}"]`).forEach((node) => { node.textContent = text; });
    };
    const fill = (text, params) => Object.entries(params).reduce((done, [key, value]) => done.replace(`%${key}%`, value), text);

    // The clock's form follows the round's limit, never the time: 12:34 up to an hour, 00:12:34 in a longer round
    const limitMs = limit * 60_000;
    const elapsedMs = clock.split(':').reduce((sum, part) => sum * 60 + Number(part), 0) * 1000;
    const extra = elapsedMs >= limitMs;

    Object.assign(root.dataset, {
        screen, camera: camera ? 'live' : 'off', cameraMode: camera ? 'required' : 'none', puzzle: puzzle ? '1' : '0',
        go: screen === 'countdown' && digit === '0' ? '1' : '0', stillToSolve: stillToSolve ? '1' : '0', hostsLive: hostsLive ? '1' : '0',
        clock: shortClock(limitMs) ? 'short' : 'long', extra: extra ? 'on' : 'off', connection: hosts === 'offline' || banner === 'offline' ? 'offline' : 'online', hosts,
    });
    root.querySelectorAll('[data-compete-screen]').forEach((node) => { node.hidden = node.dataset.competeScreen !== screen; });
    root.querySelector('[data-compete-target="cameraBox"]').hidden = !camera;
    root.querySelectorAll('[data-puzzle-card="card"]').forEach((card) => {
        card.hidden = !puzzle;
        card.querySelector('[data-puzzle-card="box"]').hidden = !picture;
        card.querySelector('[data-puzzle-card="name"]').textContent = 'A quite long name of a puzzle with 500 pieces of many colours';
        card.querySelector('[data-puzzle-card="meta"]').textContent = 'Ravensburger · 500';
    });
    field('countdown', digit === '0' ? texts.go : digit);
    field('elapsed', clockText(elapsedMs, { limitMs }));
    field('remaining', extra ? fill(texts.extra_left, { time: clockText(12 * 60_000, { limitMs }) }) : fill(texts.left, { time: clockText(limitMs - elapsedMs, { limitMs, ceil: true }) }));
    show('extraTime', extra);
    field('statusCamera', camera ? texts.status_camera_ok : '');
    field('statusConnection', hosts === 'offline' || banner === 'offline' ? texts.status_offline : texts.status_online);
    // The head's fullest and emptiest form: photos on their way, the video that a simple timer joins only when asked
    show('statusPending', camera && banner !== 'reload');
    field('statusPendingCount', '12');
    field('statusPending', camera && banner !== 'reload' ? fill(chooseTranslation(texts.status_pending.message, 12, texts.status_pending.locale), { count: '12' }) : '');
    field('videoStatus', camera || !['none', 'hear'].includes(hosts) ? texts.video_status_live : '');
    show('keepOpen', true);

    show('wakeTap', banner === 'reload');
    show('wakeTapStart', screen === 'countdown');
    show('wakeTapTimeUp', screen !== 'countdown');
    show('offline', hosts === 'offline' || banner === 'offline');
    show('videoRetry', hosts === 'lost');
    show('cameraAlert', banner === 'camera');
    show('clockAlert', banner === 'clock');

    // What stands under the screen: the second device's card and a message with its button
    show('devices', true);
    const message = root.querySelector('[data-compete-panel="messages"]');
    message.hidden = screen !== 'countdown';
    message.innerHTML = '<button type="button" class="btn btn-primary">OK</button>';

    show('hostsVoice', ['talking', 'quiet', 'not_live'].includes(hosts));
    show('hostsSilenced', hosts === 'silenced');
    show('hostsTap', hosts === 'tap');
    show('hostsHear', hosts === 'hear');
    show('hostsNote', hosts === 'lost' || hosts === 'offline');
    field('hostsLine', hosts === 'talking' ? fill(texts.video_hosts_talking_name, { name }) : texts[`video_hosts_${hosts === 'not_live' ? 'not_live' : 'quiet'}`]);
    field('hostsNoteTitle', hosts === 'lost' ? fill(texts.video_hosts_lost_name, { name }) : texts.video_hosts_offline);
    field('hostsNoteText', hosts === 'lost' ? texts.video_hosts_lost_solving : texts.video_hosts_offline_help);
}

function measure() {
    const root = document.querySelector('.compete');
    const rect = (selector) => {
        const node = document.querySelector(selector);

        if (node === null || node.getClientRects().length === 0) {
            return null;
        }

        const { top, bottom, left, right, height } = node.getBoundingClientRect();

        return { top, bottom, left, right, height };
    };
    // How many lines the words stand in
    const lines = (selector) => {
        // Without the icon before them
        const words = document.createRange();
        words.selectNode(document.querySelector(selector).lastChild);

        return new Set([...words.getClientRects()].map(({ top }) => Math.round(top))).size;
    };
    const running = `[data-compete-screen="${root.dataset.screen}"]`;
    // Everything to tap (`row`: of the hosts' row), and what a thumb hits in the head
    const taps = [...root.querySelectorAll('button, a, summary, input')].filter((node) => node.getClientRects().length > 0).map((node) => {
        const { top, bottom, left, right } = node.getBoundingClientRect();

        return { text: node.textContent.trim().replace(/\s+/g, ' '), top, bottom, left, right, row: node.closest('.compete-hosts') !== null };
    });
    const retry = document.querySelector('.compete-video-retry');
    const retryBox = retry.getClientRects().length > 0 ? retry.getBoundingClientRect() : null;
    const retryHit = retryBox === null ? null : [...Array(160).keys()].filter((y) => document.elementFromPoint((retryBox.left + retryBox.right) / 2, y) === retry).length;
    const cut = [...document.querySelectorAll(`${running} .compete-hosts *`)]
        .filter((node) => node.childElementCount === 0 && node.getClientRects().length > 0 && (node.scrollWidth > node.clientWidth + 1 || node.scrollHeight > node.clientHeight + 2) && getComputedStyle(node).display !== 'inline')
        .map((node) => node.textContent);

    return {
        height: window.innerHeight,
        width: window.innerWidth,
        page: document.documentElement.scrollWidth,
        taps,
        retryHit,
        number: rect(`${running} .compete-countdown`),
        caption: rect(`${running} .compete-clock-caption`),
        wordsShown: getComputedStyle(document.querySelector(`${running} .compete-clock-caption`)).visibility === 'visible',
        after: rect('.compete-hosts--after'),
        finish: rect(`${running} .compete-finish`),
        clock: rect(`${running} .compete-clock`),
        row: rect(`${running} .compete-hosts`),
        help: rect(`${running} .compete-hosts__help`),
        off: rect(`${running} .compete-hosts__switch`),
        asked: lines('.compete-banner--wake [data-compete-show="wakeTapTimeUp"]'),
        cameraAsked: lines('.compete-banner--camera [data-compete-show="cameraAlertOff"]'),
        banners: Math.max(0, ...[...document.querySelectorAll('.compete-banner')].filter((node) => node.getClientRects().length > 0).map((node) => node.getBoundingClientRect().bottom)),
        font: document.fonts.check('16px Rubik') && getComputedStyle(root).fontFamily.includes('Rubik'),
        camera: rect('.compete-camera'),
        cut,
        // The bar's words: only the photos to send may be cut
        head: [...document.querySelectorAll('.compete-status-camera, .compete-status-connection, .compete-video-status, .compete-video-retry')]
            .filter((node) => node.getClientRects().length > 0 && ((node.scrollWidth > node.clientWidth + 1 && !node.matches('button')) || node.getBoundingClientRect().bottom > document.querySelector('.compete-bar').getBoundingClientRect().bottom)).map((node) => node.textContent),
    };
}

// The real hear_help.js on the page: opened from the row, both steps
async function help(step) {
    const { HearHelp } = await import('/assets/online/hear_help.js');
    window.hearHelp?.close();
    const root = document.querySelector('.compete');
    window.hearHelp = new HearHelp({ root, sound: { play() {}, stop() {} }, help: { silent: 'iphone', volume: 'phone' } });
    window.hearHelp.update('running', true);
    root.querySelector('[data-compete-screen="running"] [data-hear-open]').click();

    if (step !== 'help') {
        window.hearHelp.played();
    }

    if (step === 'nothing heard') {
        root.querySelector('[data-hear-answer="no"]').click();
    }

    const dialog = document.querySelector('[data-hear-help]');
    const box = dialog.getBoundingClientRect();
    const buttons = [...dialog.querySelectorAll('button')].filter((node) => node.getClientRects().length > 0).map((node) => {
        const { top, bottom, left, right } = node.getBoundingClientRect();

        return { text: node.textContent.trim(), top, bottom, left, right, whole: node.scrollWidth <= node.clientWidth + 1 };
    });
    const finish = root.querySelector('[data-compete-screen="running"] .compete-finish').getBoundingClientRect();
    const clock = root.querySelector('[data-compete-screen="running"] .compete-clock').getBoundingClientRect();

    return {
        box: { top: box.top, bottom: box.bottom, left: box.left, right: box.right }, buttons,
        clock: { top: clock.top, bottom: clock.bottom, left: clock.left, right: clock.right },
        finish: { top: finish.top, bottom: finish.bottom, left: finish.left, right: finish.right }, height: window.innerHeight,
    };
}

// ---- what must hold

const SIZES = [[320, 460], [320, 640], [360, 560], [360, 640], [390, 664], [390, 844], [667, 331], [568, 320], [844, 390], [1280, 800]];
// The phone's own edges in the app: the bar with the time, the line at the bottom, the notch at the side
const INSETS = { '390x844': { top: 47, bottom: 34 }, '844x390': { bottom: 21, left: 47, right: 47 } };
const HOSTS = ['none', 'talking', 'quiet', 'not_live', 'silenced', 'tap', 'lost', 'offline'];
// [time, the round's limit in minutes]: a short round and its extra time, a longer round before and after its first hour
const CLOCKS = [['12:34', 60], ['59:59', 60], ['59:59', 80], ['1:00:00', 80], ['1:02:34', 80], ['1:02:34', 55], ['1:32:34', 80]];
const LOCALES = (process.env.LAYOUT_LOCALES ?? 'en,de,fr,es,cs,ja').split(',');
const results = {};
const px = (value) => Math.round(value * 10) / 10;
const check = (scenario, problems) => { results[scenario] = problems.length === 0 ? 'ok' : problems.join(' | '); };
const picture = async (name) => {
    if (PICTURES !== null) {
        const { data } = await send('Page.captureScreenshot', { format: 'png' });
        writeFileSync(path.join(PICTURES, `${name.replace(/[^a-z0-9]+/gi, '-')}.png`), Buffer.from(data, 'base64'));
    }
};

// The waiting page: whatever the event is called, with and without the person's own picture, a stage on air and a to-do that
// is still open, the screen with the countdown has its room
const lobby = `const lobby = () => {
    const root = document.querySelector('.compete');
    const one = (selector) => root.querySelector(selector);
    const [camera, setup, name, slot] = ['.compete-camera', '.compete-lobby-setup', '.compete-lobby-top__name', '[data-compete-lobby-top-slot]'].map(one);
    const todo = setup.querySelector('[data-compete-todo="camera"]');
    const before = [root.dataset.screen, camera.hidden, setup.hidden, todo.hidden, name.textContent];
    const screens = [...root.querySelectorAll('[data-compete-screen]')].map((screen) => [screen, screen.hidden]);
    const problems = [];
    const stage = document.createElement('section');
    stage.className = 'compete-live-stage';
    stage.innerHTML = '<div style="aspect-ratio: 16 / 9"></div>';
    slot.append(stage);
    root.dataset.screen = 'waiting';
    screens.forEach(([screen]) => { screen.hidden = screen.dataset.competeScreen !== 'waiting'; });
    const names = ['Online Cup', 'Northern Lakes Online Jigsaw Puzzle Championship 2027', 'Online Puzzle '.repeat(18).slice(0, 250), 'Puzzlemeisterschaftsqualifikationsrunde'.repeat(3), '全国オンラインジグソーパズル選手権大会二〇二七年冬季予選'];

    for (const called of names) {
        for (const [picture, onAir, open] of [[0, 0, 0], [1, 0, 0], [0, 1, 0], [1, 1, 0], [1, 0, 1], [1, 1, 1]]) {
            name.textContent = called;
            camera.hidden = !picture;
            stage.hidden = !onAir;
            setup.hidden = todo.hidden = !open;
            const where = called.slice(0, 12) + (picture ? ', own picture' : '') + (onAir ? ', on air' : '') + (open ? ', to-do open' : '');
            const [main, top, own] = ['.compete-main', '.compete-lobby-top', '.compete-camera'].map((selector) => one(selector).getBoundingClientRect());

            if (main.width < 300 || main.right > innerWidth + 0.5 || document.documentElement.scrollWidth > innerWidth) {
                problems.push(where + ': the screen stands from ' + Math.round(main.left) + ' to ' + Math.round(main.right) + ' px, the page is ' + document.documentElement.scrollWidth + ' px wide');
            }

            const meet = (a, b) => a.right > b.left + 0.5 && a.left < b.right - 0.5 && a.top < b.bottom - 0.5 && a.bottom > b.top + 0.5;

            if (meet(main, own) || (open && meet(top, own))) {
                problems.push(where + ': the own picture lies over something');
            }

            if (picture && !open && (own.left < top.left || own.right > top.right || own.bottom > top.bottom)) {
                problems.push(where + ': the own picture is not on the top');
            }

            const range = document.createRange();
            range.selectNodeContents(name);
            const box = name.getBoundingClientRect();

            if (!onAir && !open && (box.left < top.left || box.right > top.right || box.bottom > top.bottom)) {
                problems.push(where + ': the name stands out of its card');
            }

            // Line by line: a short one may stand beside the picture; what the three lines cut off is not seen
            if (picture && [...range.getClientRects()].some((line) => line.top < box.bottom - 1 && meet(line, own))) {
                problems.push(where + ': the name goes under the own picture');
            }
        }
    }

    stage.remove();
    [root.dataset.screen, camera.hidden, setup.hidden, todo.hidden, name.textContent] = before;
    before[0] === undefined && delete root.dataset.screen;
    screens.forEach(([screen, hidden]) => { screen.hidden = hidden; });

    return problems;
}`;

// The waiting page with the names on the cards (voices_first.js) - it hides the strip for the line of an empty one
const stripAway = `const stripAway = () => {
    const root = document.querySelector('.compete');
    const part = (name) => root.querySelector('[data-compete-show="' + name + '"]');
    const screen = root.dataset.screen;
    const screens = [...root.querySelectorAll('[data-compete-screen]')].map((one) => [one, one.hidden]);
    const parts = ['videoStrip', 'videoStripTiles', 'videoStripAway'].map(part);
    const widthOf = () => document.documentElement.scrollWidth;
    const tiles = part('videoStripTiles');
    root.dataset.screen = 'waiting';
    screens.forEach(([one]) => { one.hidden = one.dataset.competeScreen !== 'waiting'; });
    const width = widthOf();
    parts.forEach((one) => { one.hidden = false; });
    part('videoStripTitle').hidden = true;
    tiles.innerHTML = '<div class="compete-video-tile is-without-picture"><video></video><span class="compete-video-tile-name">Bartholomew Featherstonehaugh-Cholmondeley</span></div>';
    const problems = [];
    const line = part('videoStripAway');
    const card = tiles.firstElementChild.getBoundingClientRect();
    const name = tiles.querySelector('span').getBoundingClientRect();

    if (line.getBoundingClientRect().height < 10 || card.height < 40) {
        problems.push('the strip is gone');
    }

    if (line.scrollWidth > line.clientWidth || widthOf() > width) {
        problems.push('the line is ' + line.scrollWidth + ' px in ' + line.clientWidth + ', the page ' + widthOf() + ' px instead of ' + width);
    }

    if (name.top < card.top || name.bottom > card.bottom) {
        problems.push('a long name stands from ' + (name.top - card.top) + ' to ' + (name.bottom - card.top) + ' px in a card of ' + card.height);
    }

    tiles.innerHTML = '';
    parts.forEach((one) => { one.hidden = true; });
    part('videoStripTitle').hidden = false;
    screens.forEach(([one, hidden]) => { one.hidden = hidden; });
    screen === undefined ? delete root.dataset.screen : root.dataset.screen = screen;

    return problems;
}`;

try {
    const { targetInfos } = await send('Target.getTargets');
    ({ sessionId } = await send('Target.attachToTarget', { targetId: targetInfos.find((target) => target.type === 'page').targetId, flatten: true }));
    await send('Page.enable');
    await send('Emulation.setEmulatedMedia', { features: [{ name: 'prefers-color-scheme', value: process.env.LAYOUT_SCHEME ?? 'light' }] });
    PICTURES !== null && mkdirSync(PICTURES, { recursive: true });

    for (const locale of LOCALES) {
        const loaded = once('Page.loadEventFired');
        await send('Page.navigate', { url: `${ORIGIN}/page/${locale}` });
        await loaded;
        await inPage(`async () => { ${paint}; ${measure}; ${help}; ${lobby}; ${stripAway}; Object.assign(window, { paint, measure, help, lobby, stripAway }); document.head.insertAdjacentHTML('beforeend', '<style>*, *::before, *::after { transition: none !important; animation: none !important; }</style>'); await document.fonts.ready; }`);

        for (const width of [1000, 1440]) {
            await send('Emulation.setDeviceMetricsOverride', { width, height: 800, deviceScaleFactor: 1, mobile: false });
            check(`${locale} ${width}x800 waiting: the screen has its room`, await inPage('() => window.lobby()'));
        }

        for (const [width, height] of SIZES) {
            await send('Emulation.setDeviceMetricsOverride', { width, height, deviceScaleFactor: 1, mobile: width < 1000 });
            const insets = INSETS[`${width}x${height}`] ?? {};
            await send('Emulation.setSafeAreaInsetsOverride', { insets });
            check(`${locale} ${width}x${height} waiting: the screen has its room`, await inPage('() => window.lobby()'));
            check(`${locale} ${width}x${height} waiting, the others' cameras let go for the voices: the strip stays, the line is whole`, await inPage('() => window.stripAway()'));

            for (const [camera, puzzle] of [[true, true], [true, false], [false, true], [false, false]]) {
                const where = `${locale} ${width}x${height} ${camera ? 'camera' : 'timer'}${puzzle ? '' : ' without a puzzle'}`;
                const problems = [];

                let rest = null;
                let partOfRest = null;
                // The same round before and after its limit: "Time is up" moves nothing either
                const places = new Map();

                for (const [clock, limit] of CLOCKS) {
                    const part = `${limit} ${clock.split(':').reduce((sum, value) => sum * 60 + Number(value), 0) >= limit * 60}`;

                    if (part !== partOfRest) {
                        // Within a round nothing moves, at its first hour neither; the extra time has a line of its own
                        [rest, partOfRest] = [null, part];
                    }

                    // A row in every state, a reload in the middle of the run, the connection gone without a host
                    for (const [hosts, banner] of [...(camera ? HOSTS : [...HOSTS, 'hear']).map((state) => [state, null]), ['none', 'reload'], ['none', 'offline'], ['talking', 'camera'], ['talking', 'clock']].filter(([, banner]) => camera || banner !== 'camera')) {
                        const state = `${clock} of ${limit} ${hosts}${banner === null ? '' : ` + ${banner}`}`;
                        await inPage('(input) => window.paint(input)', { camera, puzzle, clock, limit, hosts, banner });
                        const at = await inPage('() => window.measure()');

                        if (at.finish.top < 0 || at.finish.bottom > at.height - (insets.bottom ?? 0)) {
                            problems.push(`${state}: Finished ends at ${px(at.finish.bottom)} of ${at.height - (insets.bottom ?? 0)}`);
                        }

                        // One height in every state; a thumb's height or more
                        if (at.row === null || at.row.height < 48 || px(at.row.height) !== px((rest ?? at).row.height)) {
                            problems.push(`${state}: the row is ${px(at.row?.height ?? 0)} px high`);
                        }

                        // "?" is hit by a thumb and ends before "Sound off"
                        if (at.help !== null && (at.help.right - at.help.left < 48 || at.help.height < 48 || at.help.right > at.off.left)) {
                            problems.push(`${state}: "?" is ${px(at.help.right - at.help.left)} x ${px(at.help.height)}`);
                        }

                        // "Tap here" is short: one line, on the narrowest phones two
                        if (banner === 'reload' && at.asked > (width < 360 ? 2 : 1)) {
                            problems.push(`${state}: "Tap here" stands in ${at.asked} lines`);
                        }

                        // A banner never covers the clock, "?" or "Sound off"
                        if (at.banners > at.row.top + 0.5) {
                            problems.push(`${state}: the banner ends at ${px(at.banners)}, the row begins at ${px(at.row.top)}`);
                        }

                        if (!at.font) {
                            problems.push('not the page\'s own font');
                        }

                        if (at.page > at.width) {
                            problems.push(`${state}: the page is ${at.page} px wide`);
                        }

                        if (at.head.length > 0) {
                            problems.push(`${state}: cut in the head: ${at.head.join(' / ')}`);
                        }

                        if (at.cut.length > 0) {
                            problems.push(`${state}: cut: ${at.cut.join(' / ')}`);
                        }

                        // "Try again" in the head: a thumb's height
                        if (at.retryHit !== null && at.retryHit < 44) {
                            problems.push(`${state}: "Try again" is hit on ${at.retryHit} px`);
                        }

                        if (banner === 'camera' && at.cameraAsked > (width < 600 && height > width ? 2 : 1)) {
                            problems.push(`${state}: the camera banner stands in ${at.cameraAsked} lines`);
                        }

                        rest ??= at;

                        if (px(places.get(limit) ?? at.finish.top) !== px(at.finish.top)) {
                            problems.push(`${state}: Finished moves from ${px(places.get(limit))} to ${px(at.finish.top)} with the time`);
                        }

                        places.set(limit, places.get(limit) ?? at.finish.top);

                        if (px(at.row.top) !== px(rest.row.top)) {
                            problems.push(`${state}: the row moves from ${px(rest.row.top)} to ${px(at.row.top)}`);
                        }

                        if (px(at.finish.top) !== px(rest.finish.top) || px(at.clock.top) !== px(rest.clock.top)) {
                            problems.push(`${state}: Finished moves from ${px(rest.finish.top)} to ${px(at.finish.top)}`);
                        }

                        if (clock === '12:34' || (hosts === 'talking' && clock !== '59:59')) {
                            await picture(`${where} ${hosts} ${banner ?? ''}${clock === '12:34' ? '' : ` at ${clock}`}`);
                        }
                    }
                }

                check(`${where}: Finished is whole and stands still`, problems);

                // The countdown and GO: the row stands where it will while puzzling, so a tap meant for it never lands on
                // Finished - and the number is whole under it
                const start = [];
                await inPage('(input) => window.paint(input)', { camera, puzzle, hosts: 'talking' });
                const solving = await inPage('() => window.measure()');
                await picture(`${where} start 2 just after`);

                // A secret puzzle has a placeholder; one without a picture has none once its name comes - at GO or later
                if (puzzle) {
                    await inPage('(input) => window.paint(input)', { camera, puzzle, picture: false, hosts: 'talking' });
                    const revealed = await inPage('() => window.measure()');

                    if (px(revealed.row.top) !== px(solving.row.top) || px(revealed.finish.top) !== px(solving.finish.top)) {
                        start.push(`the name of a puzzle without a picture moves the row from ${px(solving.row.top)} to ${px(revealed.row.top)}, Finished from ${px(solving.finish.top)} to ${px(revealed.finish.top)}`);
                    }
                }

                for (const digit of ['10', '3', '0']) {
                    for (const [hosts, banner] of [...(camera ? HOSTS : [...HOSTS, 'hear']).map((state) => [state, null]), ['none', 'reload'], ['talking', 'clock']]) {
                        const state = `${digit === '0' ? 'GO' : digit} ${hosts}${banner === null ? '' : ` + ${banner}`}`;
                        await inPage('(input) => window.paint(input)', { screen: 'countdown', camera, puzzle, hosts, banner, digit });
                        const at = await inPage('() => window.measure()');

                        if (at.row === null || px(at.row.top) !== px(solving.row.top) || px(at.row.height) !== px(solving.row.height)) {
                            start.push(`${state}: the row stands at ${px(at.row?.top ?? 0)}, while puzzling at ${px(solving.row.top)}`);
                        }

                        for (const tap of at.taps) {
                            if (tap.bottom > solving.finish.top && tap.top < solving.finish.bottom && tap.right > solving.finish.left && tap.left < solving.finish.right) {
                                start.push(`${state}: "${tap.text}" stands where Finished comes`);
                            }
                        }

                        if (at.taps.filter((tap) => !tap.row && tap.top >= at.caption.bottom - 0.5).length < 2) {
                            start.push(`${state}: the message and the second device do not stand under the number`);
                        }

                        if (['talking', 'silenced', 'tap', 'hear'].includes(hosts) && at.taps.every((tap) => !tap.row)) {
                            start.push(`${state}: nothing to tap`);
                        }

                        if (at.number.top < at.row.bottom - 0.5 || at.caption.bottom > at.height - (insets.bottom ?? 0) || at.number.left < 0 || at.number.right > at.width) {
                            start.push(`${state}: the number from ${px(at.number.top)}, its words to ${px(at.caption.bottom)} of ${at.height}`);
                        }

                        if (at.wordsShown !== (digit !== '0')) {
                            start.push(`${state}: the words under the number ${at.wordsShown ? 'still stand' : 'are missing'}`);
                        }

                        if (at.banners > at.row.top + 0.5) {
                            start.push(`${state}: the banner ends at ${px(at.banners)}, the row begins at ${px(at.row.top)}`);
                        }

                        if (at.page > at.width || at.cut.length > 0 || at.head.length > 0) {
                            start.push(`${state}: ${at.page} px wide, cut: ${[...at.cut, ...at.head].join(' / ')}`);
                        }

                        if (digit !== '10' || hosts === 'talking') {
                            await picture(`${where} start ${digit === '0' ? '1 GO' : digit === '3' ? '0' : digit} ${hosts} ${banner ?? ''}`);
                        }
                    }
                }

                check(`${where}: the hosts' row stands still at GO`, start);

                // After the round without a host heard ("This round is over"), or with the round still to solve offline: no row, not
                // even an empty one - but while a voice is heard it is there to silence it, and while a host is live to take
                // "Sound off" back
                const over = [];

                for (const [hosts, stillToSolve, hostsLive] of [['none', false, false], ['none', true, false], ['quiet', true, true], ['not_live', true, false], ['silenced', true, false], ['silenced', true, true], ['talking', true, true]]) {
                    await inPage('(input) => window.paint(input)', { screen: 'after', camera, puzzle, hosts, stillToSolve, hostsLive });
                    const { after } = await inPage('() => window.measure()');

                    if (hosts === 'talking' || (hosts === 'silenced' && hostsLive) ? after === null : after !== null) {
                        over.push(`${hosts}${stillToSolve ? ', still to solve' : ''}${hostsLive ? ', a host live' : ''}: the row takes ${px(after?.height ?? 0)} px`);
                    }
                }

                check(`${where}: no empty row after the round`, over);
            }

            // "?" while puzzling: the buttons of both steps in view, Finished free
            await inPage('(input) => window.paint(input)', { hosts: 'talking' });

            for (const step of ['help', 'question', 'nothing heard']) {
                const at = await inPage('(step) => window.help(step)', step);
                const problems = at.buttons.filter((button) => button.bottom > Math.min(at.height, at.box.bottom) || button.top < at.box.top || button.right > at.box.right || !button.whole)
                    .map((button) => `"${button.text}" ends at ${px(button.bottom)}, the help at ${px(at.box.bottom)}`);
                const covers = (part) => at.box.right > part.left && at.box.left < part.right && at.box.bottom > part.top;

                if (at.buttons.length !== 2) {
                    problems.push(`${at.buttons.length} buttons`);
                }

                for (const part of ['finish', 'clock']) {
                    if (covers(at[part])) {
                        problems.push(`the help ends at ${px(at.box.bottom)} and covers ${part} from ${px(at[part].top)}`);
                    }
                }

                check(`${locale} ${width}x${height} "Can't hear?" ${step}: its buttons in view, Finished free`, problems);
                await picture(`${locale} ${width}x${height} help ${step}`);
            }

            await inPage('() => window.hearHelp.close()');
        }
    }
} finally {
    const gone = new Promise((resolve) => chrome.once('exit', resolve));
    chrome.kill();
    await gone;
    server.close();
    rmSync(profile, { recursive: true, force: true, maxRetries: 5 });
}

const failed = Object.entries(results).filter(([, result]) => result !== 'ok');
failed.forEach(([scenario, result]) => console.log(`${scenario}\n    ${result.split(' | ').join('\n    ')}`));
console.log(`${Object.keys(results).length - failed.length} of ${Object.keys(results).length} ok`);
process.exitCode = failed.length === 0 ? 0 : 1;
