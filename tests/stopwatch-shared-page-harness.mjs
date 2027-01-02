// The real pages of one clock on several phones with the real stopwatch script, for tests/Controller/Stopwatch/SharedStopwatchScriptTest.php:
// what is on the screen after each tap, of this phone and of somebody else's. {pages: {name: {html, address}}, phoneMs} comes on stdin,
// {scenario: "ok" | error} is printed. One window for all scenarios, each begins with an empty storage and its own page.

import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';
import { createVirtualClock, installVirtualClock } from './harness-clock.mjs';
import { createServer } from './stopwatch-same-clock-server.mjs';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulus = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;
const STAND_INS = {
    '@hotwired/turbo': 'export const visit = (url, options = {}) => { globalThis.visits.push([url, options.action ?? null]); }; export const connectStreamSource = () => {}; export const disconnectStreamSource = () => {};',
    bootstrap: `export class Modal {
        static getOrCreateInstance() { return { show() { globalThis.questions++; }, hide() {} }; }
        static getInstance() { return null; }
    }`,
};

registerHooks({
    resolve(specifier, context, nextResolve) {
        if (specifier === '@hotwired/stimulus') {
            return { url: stimulus, format: 'module', shortCircuit: true };
        }

        return STAND_INS[specifier] ? { url: `stand-in:${specifier}`, format: 'module', shortCircuit: true } : nextResolve(specifier, context);
    },
    load(url, context, nextLoad) {
        return url.startsWith('stand-in:') ? { format: 'module', source: STAND_INS[url.slice(9)], shortCircuit: true } : nextLoad(url, context);
    },
});

const MINUTE = 60_000;
const { pages, phoneMs } = JSON.parse(readFileSync(0, 'utf8'));
const time = createVirtualClock(phoneMs);
const { window } = new JSDOM('<!doctype html><html lang="en"><body></body></html>', { url: 'https://example.test/', pretendToBeVisual: true });
installVirtualClock(time, [window]);

for (const name of ['window', 'document', 'localStorage', 'sessionStorage', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'MouseEvent', 'KeyboardEvent', 'history', 'DOMParser']) {
    Object.defineProperty(globalThis, name, { value: name === 'window' ? window : window[name], configurable: true, writable: true });
}

const device = { onLine: true, language: 'en-GB', userAgent: 'test' };
Object.defineProperty(window, 'navigator', { value: device, configurable: true });
Object.defineProperty(globalThis, 'navigator', { value: device, configurable: true });
globalThis.requestAnimationFrame = window.requestAnimationFrame = (callback) => time.setTimeout(() => callback(time.now()), 500);
window.confirm = () => true;

let server = null;
let me = null;
let requests = [];
let told = [];
globalThis.visits = [];
globalThis.questions = 0;
const errors = [];

globalThis.fetch = window.fetch = async (url, { body = null } = {}) => {
    if (!device.onLine) throw new TypeError('Failed to fetch');

    const address = String(url);
    requests.push([address, body === null ? null : JSON.parse(body)]);
    // Back takes a little longer, as on a real line: the offset of the two clocks is no whole millisecond then
    const way = (ms) => new Promise((resolve) => time.setTimeout(resolve, ms));
    await way(50);
    const data = address.endsWith('/taps') ? server.hear(me, JSON.parse(body)) : (address.includes('/clock') ? server.answer(me) : { ok: true });
    await way(51);
    const response = { status: 200, ok: true, type: 'basic', json: async () => structuredClone(data) };

    return { ...response, clone: () => response };
};
window.document.addEventListener('stopwatch:changed', ({ detail }) => told.push([detail.cause, detail.state?.status ?? null]));

const { Application } = await import('@hotwired/stimulus');
const application = new Application(window.document.documentElement);
application.handleError = (error) => errors.push(String(error?.stack ?? error));
application.register('stopwatch', (await import('../assets/controllers/stopwatch_controller.js')).default);
await application.start();

const $ = (selector) => window.document.querySelector(selector);
const target = (name) => $(`[data-stopwatch-target="${name}"]`);
const isShown = (element) => element !== null && element.closest('.d-none') === null;
const shown = () => ['startBtn', 'pauseBtn', 'resumeBtn', 'finishLink', 'late', 'leave', 'prepared'].filter((name) => isShown(target(name)));
const digits = () => ['hours', 'minutes', 'seconds'].map((name) => target(name).textContent).join(':');
const line = () => target('peopleWhen').textContent.trim();
const sync = () => (isShown(target('syncStatus')) ? target('syncText').textContent : null);
const tap = (name) => {
    assert.ok(isShown(target(name)), `${name} is not there to tap`);
    target(name).click();
};
/** Another phone */
const other = (who, action, { agoMs = 0 } = {}) => server.hear(who, { id: `${who}-${action}-${time.now()}`, on: server.answer(who).tapId, action, atMs: time.now() - agoMs });

/** Opens one of the pages, its clock as the server had it when PHP drew it */
const open = async (name) => {
    window.document.body.replaceChildren();
    await time.advance(50);
    window.localStorage.clear();
    window.sessionStorage.clear();
    window.history.replaceState(null, '', pages[name].address);
    [requests, told, globalThis.visits, globalThis.questions, device.onLine] = [[], [], [], 0, true];
    const holder = window.document.createElement('div');
    holder.innerHTML = pages[name].html;
    const element = holder.querySelector('[data-controller~="stopwatch"]');
    const shared = JSON.parse(element.dataset.stopwatchSharedValue ?? 'null');

    if (shared !== null) {
        // The page comes now, whenever that is
        server = createServer(time, shared.clock.stopwatchId, shared.clock.mark);
        me = shared.me;
        shared.clock.serverNowMs = time.now();
        element.dataset.stopwatchSharedValue = JSON.stringify(shared);
    }

    window.document.body.append(...holder.childNodes);
    await time.advance(1000);

    return shared;
};
const eva = (shared) => Object.keys(shared.names).find((key) => key !== 'owner' && shared.names[key] === pages.names.eva);

const results = {};
const scenario = async (name, run) => {
    try {
        await run();
        assert.deepEqual([errors.splice(0), time.errors?.splice(0) ?? []], [[], []]);
        results[name] = 'ok';
    } catch (error) {
        results[name] = error.message;
    }
};

await scenario('a tap of this phone', async () => {
    const shared = await open('owner');
    assert.deepEqual(shown(), ['startBtn', 'prepared']);
    requests = [];
    tap('startBtn');
    assert.deepEqual([digits(), shown()], ['00:00:00', ['pauseBtn']], 'at once');
    await time.advance(65_000);
    assert.equal(digits(), '00:01:05');
    assert.match(line(), /^Started by you, \d\d:\d\d$/);
    tap('pauseBtn');
    assert.deepEqual([digits(), shown()], ['00:01:05', ['resumeBtn', 'finishLink']]);
    assert.match(line(), /^Stopped by you, /);
    await time.advance(5000);
    const taps = requests.filter(([address]) => address.endsWith('/taps')).map(([address, body]) => [address, body.action]);
    assert.deepEqual(taps, [[`/api/stopwatch/${shared.clock.stopwatchId}/taps`, 'start'], [`/api/stopwatch/${shared.clock.stopwatchId}/taps`, 'stop']]);
    assert.ok(requests.every(([address]) => /\/(taps|clock)$/.test(address)), 'nothing goes the way of one phone');
    assert.deepEqual(told.filter(([cause]) => cause !== 'opened'), [['started', 'running'], ['stopped', 'paused']]);
    assert.equal(window.localStorage.getItem('stopwatch-anchors'), '{}');
});

await scenario('a page opened while it runs', async () => {
    await open('running');
    assert.match(line(), /^Started by you, \d\d:\d\d$/, 'the words of the server stay');
});

await scenario('a tap of somebody else', async () => {
    const shared = await open('owner');
    other(eva(shared), 'start');
    await time.advance(3500);
    assert.deepEqual([shown(), digits()], [['pauseBtn'], '00:00:03']);
    assert.match(line(), new RegExp(`^Started by ${pages.names.eva}, `));
    await time.advance(MINUTE);
    told = [];
    other(eva(shared), 'stop');

    while (!isShown(target('finishLink'))) await time.advance(50);

    assert.deepEqual(told, [['opened', 'paused']], 'to the card it is no tap of this phone');
    // The finger was on its way to Stop
    const click = new window.MouseEvent('click', { bubbles: true, cancelable: true });
    target('finishLink').dispatchEvent(click);
    tap('resumeBtn');
    assert.deepEqual([click.defaultPrevented, shown()], [true, ['resumeBtn', 'finishLink']]);
    await time.advance(1100);
    assert.match(line(), new RegExp(`^Stopped by ${pages.names.eva}, `));
    tap('resumeBtn');
    assert.deepEqual(shown(), ['pauseBtn']);
    assert.match(line(), /^Continued by you, /);
    await time.advance(1000);
});

await scenario('how long the taps of others need, for an admin', async () => {
    const shared = await open('admin');
    const lag = () => target('tapLag').textContent;
    const news = () => window.document.dispatchEvent(new window.CustomEvent('mercure:message', { detail: { type: 'stopwatch', stopwatchId: shared.clock.stopwatchId, goesOnAs: null, tappedAtMs: server.answer(me).tappedAtMs } }));
    await time.advance(200);
    other('owner', 'start');
    await time.advance(300);
    news();
    assert.match(lag(), /^Last 20 taps of others: until the news typical 0\.3 s, worst 0\.3 s \(1\)$/);
    await time.advance(200);
    assert.match(lag(), /until the screen typical 0\.[45] s, worst 0\.[45] s \(1\)$/);

    // A tap of one's own, and one from before the phone was looked at again
    tap('pauseBtn');
    await time.advance(200);
    news();
    window.document.dispatchEvent(new window.Event('visibilitychange'));
    other('owner', 'continue', { agoMs: 100 });
    await time.advance(500);
    news();
    await time.advance(5000);
    assert.match(lag(), /\(1\); until the screen .* \(1\)$/);

    // Its phone had no signal: that is not how long a tap needs
    await time.advance(30_000);
    other('owner', 'stop', { agoMs: 20_000 });
    await time.advance(4000);
    assert.match(lag(), /until the screen typical 0\.[45] s, worst 0\.[45] s \(1\), 1 over 10 s$/);
});

await scenario('a Stop that came late', async () => {
    const shared = await open('owner');
    tap('startBtn');
    await time.advance(12 * MINUTE);
    other(eva(shared), 'stop', { agoMs: 10 * MINUTE });
    await time.advance(4500);
    assert.deepEqual([shown(), digits()], [['late'], '00:02:00']);
    assert.match(target('lateGoesTo').textContent, /^The clock goes to 0:12:0\d$/);
    assert.equal(target('lateIsRight').textContent, `${pages.names.eva}’s stop is right`);
    assert.equal(target('lateStoppedAt').textContent, '0:02:00, 10 minutes ago');
    assert.equal(line(), `${pages.names.eva} stopped at 0:02:00`);
    // Heard once, not with every second, and no tip for keys that do nothing now
    const heard = target('lateAnnounce');
    let changes = 0;
    const watch = new window.MutationObserver((records) => { changes += records.length; });
    watch.observe(heard, { childList: true, characterData: true, subtree: true });
    assert.equal(heard.textContent, `${pages.names.eva} stopped at 0:02:00. The clock has gone back. Are you still puzzling?`);
    assert.equal(isShown(target('keyboardHint')), false);
    const before = target('lateGoesTo').textContent;
    await time.advance(2000);
    assert.notEqual(target('lateGoesTo').textContent, before, 'it counts on');

    // The keys belong to Start and Stop, they answer no question
    window.document.body.dispatchEvent(new window.KeyboardEvent('keydown', { key: ' ', bubbles: true, cancelable: true }));
    assert.deepEqual(shown(), ['late']);

    target('late').querySelector('.btn-success').click();
    assert.deepEqual(shown(), ['pauseBtn']);
    assert.match(digits(), /^00:12:0\d$/);
    await time.advance(3000);
    assert.match(digits(), /^00:12:\d\d$/);
    assert.equal(line(), 'Continued by you', 'the moment of the Stop is no time to say');
    assert.deepEqual([changes, heard.textContent, isShown(target('keyboardHint'))], [1, '', true]);
    watch.disconnect();

    other(eva(shared), 'stop', { agoMs: 11_000 });
    await time.advance(4500);
    assert.deepEqual(shown(), ['late']);
    target('late').querySelector('.btn-outline-primary').click();
    assert.deepEqual(shown(), ['resumeBtn', 'finishLink']);
    await time.advance(4000);
    assert.deepEqual(shown(), ['resumeBtn', 'finishLink']);
});

await scenario('a Stop of the owner that came late, on the phone of who joined', async () => {
    await open('joined');
    tap('startBtn');
    await time.advance(5 * MINUTE);
    other('owner', 'stop', { agoMs: 2 * MINUTE });
    await time.advance(4500);
    assert.deepEqual([shown(), digits()], [['late', 'leave'], '00:03:00']);
    assert.equal(target('lateIsRight').textContent, `${pages.names.owner}’s stop is right`);
    target('late').querySelector('.btn-success').click();
    await time.advance(3000);
    assert.deepEqual(shown(), ['pauseBtn']);
    assert.match(digits(), /^00:05:0\d$/);
});

await scenario('without a signal', async () => {
    const shared = await open('owner');
    tap('startBtn');
    await time.advance(3 * MINUTE);
    device.onLine = false;
    window.dispatchEvent(new window.Event('offline'));
    await time.advance(200);
    other(eva(shared), 'stop');
    await time.advance(2 * MINUTE);
    tap('pauseBtn');
    assert.deepEqual([digits(), sync()], ['00:05:00', 'You’re offline. Your taps are saved on this device, the others see them later.']);
    await time.advance(MINUTE);
    device.onLine = true;
    window.dispatchEvent(new window.Event('online'));
    await time.advance(1000);
    assert.deepEqual([digits(), shown()], ['00:03:00', ['resumeBtn', 'finishLink']]);
    assert.equal(sync(), `${pages.names.eva} stopped at 0:03:00. This device showed 0:05:00.`);
    await time.advance(10_000);
    assert.equal(sync(), null);

    // Continue on both phones without hearing of each other, one Stop: the card never stays on a state that did not count
    told = [];
    device.onLine = false;
    tap('resumeBtn');
    other(eva(shared), 'continue');
    other(eva(shared), 'stop');
    device.onLine = true;
    window.dispatchEvent(new window.Event('online'));
    await time.advance(1000);
    assert.deepEqual(told.map(([cause]) => cause), ['started', 'opened']);
});

await scenario('another name, and somebody saved it', async () => {
    const shared = await open('owner');
    tap('startBtn');
    await time.advance(5000);
    // Somebody is writing: not under their hands
    $('[data-action~="stopwatch#editName"]').click();
    server.change({ mark: 'another' });
    await time.advance(8000);
    assert.deepEqual(globalThis.visits, []);
    target('nameInput').dispatchEvent(new window.Event('blur'));
    await time.advance(1500);
    const page = `/en/stopwatch/${shared.clock.stopwatchId}`;
    assert.deepEqual(globalThis.visits, [[page, 'replace']]);

    await open('owner');
    tap('startBtn');
    await time.advance(2000);
    other(eva(shared), 'stop');
    server.change({ status: 'finished', savedBy: eva(shared) });
    await time.advance(3500);
    assert.deepEqual([globalThis.visits, told.at(-1)[0]], [[[page, 'replace']], 'over']);
});

await scenario('a name written here asks for no other page', async () => {
    await open('owner');
    tap('startBtn');
    await time.advance(3000);
    $('[data-action~="stopwatch#editName"]').click();
    target('nameInput').value = 'Kitchen table';
    target('nameInput').dispatchEvent(new window.Event('blur'));
    server.change({ mark: 'another' });
    await time.advance(8000);
    assert.deepEqual([globalThis.visits, target('titleText').textContent], [[], 'Kitchen table']);
    server.change({ mark: 'somebody new' });
    await time.advance(4000);
    assert.equal(globalThis.visits.length, 1);
});

await scenario('"Done" waits for the taps', async () => {
    await open('owner');
    tap('startBtn');
    await time.advance(5000);
    tap('pauseBtn');
    const click = new window.MouseEvent('click', { bubbles: true, cancelable: true });
    target('finishLink').dispatchEvent(click);
    assert.deepEqual([click.defaultPrevented, globalThis.visits], [true, []]);
    await time.advance(1000);
    assert.deepEqual(globalThis.visits, [[target('finishLink').getAttribute('href'), null]]);
});

await scenario('back to 0:00 asks the server first', async () => {
    await open('owner');
    tap('startBtn');
    await time.advance(5000);
    tap('pauseBtn');
    await time.advance(2000);
    device.onLine = false;
    $('[data-action="stopwatch#backToZero"]').click();
    await time.advance(500);
    assert.deepEqual([shown(), globalThis.visits], [['resumeBtn', 'finishLink'], []]);
    device.onLine = true;
    $('[data-action="stopwatch#backToZero"]').click();
    await time.advance(500);
    const [, { newStopwatchId }] = requests.find(([address]) => address.endsWith('/back-to-zero'));
    assert.deepEqual(globalThis.visits, [[`/en/stopwatch/${newStopwatchId}`, 'replace']]);
});

await scenario('who joined sees the same, and leaves when it stands', async () => {
    const shared = await open('joined');
    assert.match(requests[0][0], new RegExp(`/clock\\?person=${shared.me}$`));
    assert.deepEqual(shown(), ['startBtn', 'leave']);
    tap('startBtn');
    assert.deepEqual(shown(), ['pauseBtn']);
    await time.advance(MINUTE);
    other('owner', 'stop');
    await time.advance(3500);
    assert.deepEqual(shown(), ['resumeBtn', 'finishLink', 'leave']);
    assert.match(line(), new RegExp(`^Stopped by ${pages.names.owner}, `));
});

await scenario('a start of one\'s own asks nothing about a shared one', async () => {
    await open('list');
    assert.ok($('[data-stopwatch-shelf-shared][data-stopwatch-shelf-running="1"]') !== null);
    tap('startBtn');
    await time.advance(1000);
    assert.equal(globalThis.questions, 0);
    assert.deepEqual(requests.map(([address]) => address), ['/api/stopwatch/start']);
});

console.log(JSON.stringify(results));
process.exit(0);
