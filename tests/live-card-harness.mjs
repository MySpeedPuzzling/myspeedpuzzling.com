// The stopwatch on the apps' lock screen for tests/LiveCardScriptTest.php: the pure module (assets/live_card.js), then the real
// stopwatch page and the real bridge element (stopwatch_controller.js, native_live_card_controller.js, Hotwire's bridge library,
// Stimulus) in jsdom with an app made up here. Time is virtual (harness-clock.mjs), Turbo and Bootstrap's window are
// stand-ins. Prints {scenario: "ok" | error} as JSON.

import assert from 'node:assert/strict';
import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { readFileSync } from 'node:fs';
import { pathToFileURL } from 'node:url';
import { createVirtualClock, installVirtualClock } from './harness-clock.mjs';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const packageFile = (name, file) => pathToFileURL(path.join(path.dirname(require.resolve(`${name}/package.json`)), file)).href;

const REAL = {
    '@hotwired/stimulus': packageFile('@hotwired/stimulus', 'dist/stimulus.js'),
    '@hotwired/hotwire-native-bridge': pathToFileURL(require.resolve('@hotwired/hotwire-native-bridge')).href,
};
const STAND_INS = {
    '@hotwired/turbo': 'export const visit = (url, options) => { globalThis.visits.push(url); };',
    bootstrap: `const open = new Map();
        export class Modal {
            constructor(element) { this.element = element; }
            static getOrCreateInstance(element) { if (!open.has(element)) { open.set(element, new Modal(element)); } return open.get(element); }
            static getInstance(element) { return open.get(element) ?? null; }
            show() { this.element.classList.add('show'); }
            hide() { this.element.classList.remove('show'); this.element.dispatchEvent(new window.Event('hidden.bs.modal')); }
            dispose() { open.delete(this.element); }
        }`,
};

registerHooks({
    resolve(specifier, context, nextResolve) {
        if (REAL[specifier]) {
            return { url: REAL[specifier], format: 'module', shortCircuit: true };
        }

        return STAND_INS[specifier] ? { url: `stand-in:${specifier}`, format: 'module', shortCircuit: true } : nextResolve(specifier, context);
    },
    load(url, context, nextLoad) {
        return url.startsWith('stand-in:') ? { format: 'module', source: STAND_INS[url.slice(9)], shortCircuit: true } : nextLoad(url, context);
    },
});

const T0 = Date.parse('2026-12-30T10:00:00Z');
const MINUTE = 60_000;
const HOUR = 60 * MINUTE;
const ME = '019b2a00-0000-7000-8000-00000000000a';
const FIRST = '019b2a00-0000-7000-8000-000000000001';
const SECOND = '019b2a00-0000-7000-8000-000000000002';
const STRANGERS = '019b2a00-0000-7000-8000-0000000000ff';

const clock = createVirtualClock(T0);
const { window } = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://msp.test/en/stopwatch', pretendToBeVisual: true });
installVirtualClock(clock, [window]);
const device = { userAgent: 'MySpeedPuzzling iOS/1.6.0; Hotwire Native iOS; bridge-components: [live-card app-settings]', onLine: true, language: 'en-GB' };
Object.defineProperty(window, 'navigator', { value: device, configurable: true });
Object.defineProperty(globalThis, 'navigator', { value: device, configurable: true });
for (const name of ['document', 'localStorage', 'sessionStorage', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'MouseEvent', 'KeyboardEvent', 'history']) {
    Object.defineProperty(globalThis, name, { value: window[name], configurable: true, writable: true });
}
globalThis.window = window;
globalThis.visits = [];
window.isNativeApp = true;

const card = await import('../assets/live_card.js');
const { Application } = await import('@hotwired/stimulus');
const { default: Stopwatch } = await import('../assets/controllers/stopwatch_controller.js');
const { default: LiveCard } = await import('../assets/controllers/native_live_card_controller.js');

const WHEN = { result: 'in the result', started: 'started %time%', continued: 'continued %time%', stopped: 'stopped %time%', stoppedOn: 'stopped on %date%' };
const WORDS = { running: 'Running', stopped: 'Stopped', stoppedLine: 'Stopped: %time%', best: 'Your best', bestLine: 'Your best: %time%', open: 'Open', continue: 'Continue' };
const MARKET = { name: null, title: 'Autumn Market, 1000 pieces', shortTitle: 'Autumn Market', bestSeconds: 4865, stoppedAtMs: null };
const PLAIN = { name: null, title: 'Stopwatch', shortTitle: 'Stopwatch', bestSeconds: null, stoppedAtMs: null };

// --- The app ---

const app = { messages: [], behaviour: 'answers', allowed: true, tap: null };

window.HotwireNative.web.setAdapter({
    platform: 'ios',
    supportedComponents: ['live-card', 'app-settings'],
    supportsComponent: () => true,
    receive(message) {
        if (app.behaviour === 'throws') {
            throw new Error('The app broke');
        }

        app.messages.push(JSON.parse(JSON.stringify({ id: message.id, component: message.component, event: message.event, data: message.data, at: clock.now() })));

        if (app.behaviour === 'answers' && message.event === 'connect') {
            const tap = app.tap;
            app.tap = null;
            clock.setTimeout(() => window.HotwireNative.web.receive({ id: message.id, component: 'live-card', event: 'connect', data: { allowed: app.allowed, tap } }), 5);
        }
    },
});

const heard = (event) => app.messages.filter((message) => message.event === event).map((message) => message.data);
const lastCard = () => heard('show').at(-1)?.card;
const appSays = (event, data) => window.HotwireNative.web.receive({ id: app.messages.filter((message) => message.event === event).at(-1).id, component: 'live-card', event, data });

// --- The page ---

const attributes = (prefix, values) => Object.entries(values).map(([name, value]) => ` data-${prefix}-${name}-value="${String(typeof value === 'object' ? JSON.stringify(value) : value).replace(/&/g, '&amp;').replace(/"/g, '&quot;')}"`).join('');

function page({ own = null, rows = [], facts = {}, shown = true, element = true, name = '', together = false, withoutCard = [] } = {}) {
    const iso = (at) => (at === null ? '' : new Date(at).toISOString());
    const row = (entry) => `<li data-stopwatch-shelf-id="${entry.id}" data-stopwatch-shelf-title="${entry.title}" data-stopwatch-shelf-running="${entry.running ? 1 : 0}" data-stopwatch-shelf-lap-count="${entry.laps}" data-stopwatch-shelf-total-ms="${entry.totalMs}" data-stopwatch-shelf-last-start="${iso(entry.lastStartAt)}">
        <button id="continue-${entry.id}" data-action="stopwatch#continueOther" data-stopwatch-stopwatch-id-param="${entry.id}" data-stopwatch-url-param="/en/stopwatch/${entry.id}"></button>
        <button id="stop-${entry.id}" data-action="stopwatch#stopOther" data-stopwatch-stopwatch-id-param="${entry.id}"></button></li>`;

    return `<div data-controller="stopwatch"${attributes('stopwatch', {
        status: own === null ? '' : (own.status ?? (own.running ? 'running' : 'paused')),
        'stopwatch-id': own?.id ?? '',
        'total-milliseconds': own?.totalMs ?? 0,
        'last-start': own?.running ? iso(own.lastStartAt) : '',
        'server-now': iso(clock.now()),
        'lap-count': own?.laps ?? 0,
        'finish-url-template': '/en/save-stopwatch/__STOPWATCH_ID__',
        'reset-url': '/en/stopwatch',
        'page-url-template': '/en/stopwatch/__STOPWATCH_ID__',
        'fallback-title': 'Autumn Market',
        'label-switch-one': '%title% is still running',
        'label-needs-connection': 'Needs the connection',
        ...(together ? { 'puzzle-before-start': true, 'when-texts': WHEN } : {}),
    })}>
        <h2 data-stopwatch-target="nameDisplay"><button data-action="stopwatch#editName"><span data-stopwatch-target="titleText">${name || 'Autumn Market'}</span></button></h2>
        <input class="d-none" data-stopwatch-target="nameInput" data-action="blur->stopwatch#saveName" value="${name}">
        <p><span data-stopwatch-target="hours">00</span><span data-stopwatch-target="minutes">00</span><span data-stopwatch-target="seconds">00</span></p>
        <button id="start" data-stopwatch-target="startBtn" data-action="stopwatch#start"></button>
        <button id="stop" data-stopwatch-target="pauseBtn" data-action="stopwatch#pause"></button>
        <button id="continue" data-stopwatch-target="resumeBtn" data-action="stopwatch#resume"></button>
        ${together ? `<button id="zero" data-action="stopwatch#backToZero" data-stopwatch-confirm-param="Back to 0:00?" data-native-confirm-button="Back"></button>
            <div data-stopwatch-target="people"><a id="people" data-stopwatch-target="peopleLink" data-url="/en/stopwatch-people/00000000-0000-0000-0000-000000000000" data-new-url="/en/stopwatch-people/new" data-action="stopwatch#openPeople" href="#"><small data-stopwatch-target="peopleWhen"></small></a></div>
            <p class="d-none" data-stopwatch-target="prepared"></p>` : ''}
        <label data-stopwatch-target="wakeLockToggle"><input type="checkbox" id="awake" data-stopwatch-target="wakeLockCheckbox" data-action="stopwatch#toggleWakeLock"></label>
        <div class="d-none" data-stopwatch-target="syncStatus"><span data-stopwatch-target="syncText"></span></div>
        <ul>${rows.map(row).join('')}</ul>
        <div id="question" data-stopwatch-target="switchDialog"><b data-stopwatch-target="switchTitle"></b>
            <button id="stop-other" data-action="stopwatch#switchPause"></button><button id="keep-both" data-action="stopwatch#switchKeep"></button></div>
    </div>${element ? bridge({ facts, shown, more: withoutCard.length > 0 ? { 'without-card': withoutCard } : {} }) : ''}`;
}

const bridge = ({ facts = {}, shown = true, mode = 'stopwatch', more = {} } = {}) => `<div id="card" data-controller="native-live-card" data-action="change->native-live-card#switched"${attributes('native-live-card', {
    mode,
    'player-id': ME,
    shown,
    'server-now': clock.now(),
    facts: { '': MARKET, ...facts },
    words: WORDS,
    'page-url-template': '/en/stopwatch/__STOPWATCH_ID__',
    'new-url': '/en/stopwatch?new=1',
    ...more,
})}><p id="forbidden" data-native-live-card-target="forbidden" hidden></p>
    <input type="checkbox" name="lock_screen[stopwatch]" checked><input type="checkbox" name="lock_screen[best_time]" checked>
    <input type="checkbox" name="lock_screen[competitions]" checked></div>`;

const ROUND = {
    v: 1,
    id: 'round-1',
    kind: 'round',
    rev: 2,
    title: 'Puzzle Cup',
    left: { label: 'Your table', text: 'A 14' },
    right: { label: 'Round 2 starts in', clock: { mode: 'down', atMs: T0 + 10 * MINUTE } },
    progress: { fromMs: T0, toMs: T0 + HOUR },
    button: 'Find my table',
    action: 'open',
    path: '/en/events/puzzle-cup',
    line: { title: 'Round 2: table A 14', text: 'Pairs, 90 minutes' },
    goneAtMs: T0 + 2 * HOUR,
};
const everyPageWith = (values) => `<div data-controller="native-live-card"${attributes('native-live-card', { ended: [], ...values })}></div>`;

const server = { sent: [], up: true, status: 200, answer: { ok: true } };
window.fetch = async (url, options) => {
    if (!server.up || !device.onLine) {
        throw new TypeError('Failed to fetch');
    }
    server.sent.push({ url, body: JSON.parse(options.body) });

    return { status: server.status, type: 'basic', ok: server.status < 300, json: async () => server.answer };
};

// One application for all pages, as in the apps: Turbo changes the page inside it
const application = new Application(document.documentElement);
application.handleError = (error) => { throw error; };
application.register('stopwatch', Stopwatch);
application.register('native-live-card', LiveCard);
await application.start();

async function open(html) {
    document.body.innerHTML = html;
    await clock.advance(20);
}

const click = async (id, wait = 20) => {
    document.getElementById(id).click();
    await clock.advance(wait);
};
const outbox = () => JSON.parse(window.localStorage.getItem('stopwatch-outbox') ?? '[]').map(({ action, stopwatchId, at, body }) => ({ action, stopwatchId, at, body }));
const digits = () => ['hours', 'minutes', 'seconds'].map((name) => document.querySelector(`[data-stopwatch-target="${name}"]`).textContent).join(':');
const hour = (at) => new Intl.DateTimeFormat('en-GB', { hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }).format(at);
const isAsked = () => document.getElementById('question').classList.contains('show');

const stopped = (id, more = {}) => ({ id, title: 'Winter Village', running: false, laps: 1, totalMs: 10 * MINUTE, lastStartAt: null, ...more });
const running = (id, more = {}) => ({ id, title: 'Winter Village', running: true, laps: 1, totalMs: 0, lastStartAt: clock.now() - 10 * MINUTE, ...more });

// The browser's screen lock: how often it was asked for, how many are held. It takes them from a page that is hidden
function screenLock() {
    const lock = { asked: 0, refuses: false, takesAtOnce: false, held: new Set() };
    const letGo = (sentinel) => {
        if (!sentinel.released) {
            sentinel.released = true;
            lock.held.delete(sentinel);
            sentinel.dispatchEvent(new window.Event('release'));
        }
    };
    lock.takeAll = () => [...lock.held].forEach(letGo);
    device.wakeLock = {
        async request() {
            lock.asked += 1;
            if (lock.refuses) {
                throw new window.DOMException('Power saving', 'NotAllowedError');
            }
            const sentinel = Object.assign(new window.EventTarget(), { released: false, release: async () => letGo(sentinel) });
            lock.held.add(sentinel);
            if (lock.takesAtOnce) {
                window.setTimeout(() => letGo(sentinel), 1);
            }

            return sentinel;
        },
    };

    return lock;
}

let isHidden = false;
Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => (isHidden ? 'hidden' : 'visible') });

async function hide(lock, hidden) {
    isHidden = hidden;
    if (hidden) {
        lock.takeAll();
    }
    document.dispatchEvent(new window.Event('visibilitychange'));
    await clock.advance(20);
}
const isAwakeOn = () => document.getElementById('awake').checked;

// A whole session with the thumb, the network gone for its second half: what is kept, sent and shown
async function session(element) {
    const from = clock.now();
    await open(page({ element }));
    await clock.advance(1000);
    await click('start');
    await clock.advance(65_432);
    await click('stop');
    device.onLine = false;
    await clock.advance(5000);
    await click('continue');
    await clock.advance(30_007);
    await click('stop');
    const id = outbox()[0].stopwatchId;
    const facts = { kept: outbox(), anchor: JSON.parse(window.localStorage.getItem('stopwatch-anchors'))[id], digits: digits() };
    device.onLine = true;
    window.dispatchEvent(new window.Event('online'));
    await clock.advance(50);

    // The id has random bits: the same tap, not the same id. Moments count from the session's begin
    return JSON.parse(JSON.stringify({ ...facts, sent: server.sent, left: outbox() }).replaceAll(id, 'ID'), (key, value) => (typeof value === 'number' && value > T0 / 2 ? value - from : value));
}

const compose = (more) => card.composeStopwatchCard({
    stopwatchId: FIRST,
    state: { status: 'running', laps: 1, totalMs: 0, lastStartAt: T0 },
    stoppedAt: null,
    name: null,
    facts: MARKET,
    words: WORDS,
    path: `/en/stopwatch/${FIRST}`,
    ...more,
});

// The quiet element every page of a signed-in player has in the iPhone app
const everyPage = `<div data-controller="native-live-card" data-native-live-card-player-id-value="${ME}" data-native-live-card-register-url-value="/native/live-card/register" data-native-live-card-csrf-token-value="csrf"></div>`;
const START_TOKEN = { installationId: 'install-0001', environment: 'sandbox', cardId: null, token: 'ab'.repeat(40) };
const SECRET = 'cd'.repeat(32);

const scenarios = {
    // --- "Display always on": what the player wants, not what the browser holds just now ---

    async 'the phone locked and back: asked for again, the switch stays on all the time'() {
        const lock = screenLock();
        await open(page());
        assert.deepEqual([lock.asked, isAwakeOn()], [0, false]);
        await click('start');
        assert.deepEqual([lock.asked, lock.held.size, isAwakeOn()], [1, 1, true]);

        for (const asked of [2, 3]) {
            await hide(lock, true);
            assert.deepEqual([lock.held.size, isAwakeOn()], [0, true]);
            await hide(lock, false);
            assert.deepEqual([lock.asked, lock.held.size, isAwakeOn()], [asked, 1, true]);
        }
    },

    async 'switched on before Start it stays on over a locked phone too'() {
        const lock = screenLock();
        await open(page());
        await click('awake');
        await hide(lock, true);
        await hide(lock, false);
        assert.deepEqual([lock.asked, lock.held.size, isAwakeOn()], [2, 1, true]);
        await click('start');
        assert.deepEqual([lock.asked, lock.held.size, isAwakeOn()], [2, 1, true]);
    },

    async 'Stop lets it go, Continue asks again, also right after Stop'() {
        const lock = screenLock();
        await open(page({ own: running(FIRST) }));
        assert.deepEqual([lock.asked, isAwakeOn()], [1, true]);
        await click('stop');
        assert.deepEqual([lock.held.size, isAwakeOn()], [0, false]);
        await hide(lock, true);
        await hide(lock, false);
        assert.equal(lock.asked, 1, 'a stopped clock lets the screen sleep');
        await click('continue');
        assert.deepEqual([lock.asked, lock.held.size, isAwakeOn()], [2, 1, true]);
        document.getElementById('stop').click();
        await click('continue');
        assert.deepEqual([lock.asked, lock.held.size, isAwakeOn()], [3, 1, true]);
    },

    async 'switched off it stays off: over a locked phone, Stop, Continue and Back, until it is switched on'() {
        const lock = screenLock();
        await open(page({ own: running(FIRST) }));
        await click('awake');
        assert.deepEqual([lock.held.size, isAwakeOn()], [0, false]);
        await hide(lock, true);
        await hide(lock, false);
        await click('stop');
        await click('continue');
        // Turbo's Back puts a copy of the page there
        const copy = document.querySelector('[data-controller="stopwatch"]').cloneNode(true);
        await open('');
        document.body.append(copy);
        await clock.advance(20);
        assert.deepEqual([lock.asked, isAwakeOn()], [1, false]);
        await click('awake');
        await click('stop');
        await click('continue');
        assert.deepEqual([lock.asked, lock.held.size, isAwakeOn()], [3, 1, true]);
    },

    async 'refused: the switch says off, the clock runs, and the way back asks once more'() {
        const lock = screenLock();
        lock.refuses = true;
        await open(page());
        const tappedAt = clock.now();
        await click('start');
        assert.equal(server.sent[0].body.tappedMsAgo, 0);
        assert.deepEqual([lock.asked, isAwakeOn()], [1, false]);
        await click('awake');
        assert.deepEqual([lock.asked, isAwakeOn()], [2, false]);
        await clock.advance(1000 - (clock.now() - tappedAt) + 20);
        assert.equal(digits(), '00:00:01');
        lock.refuses = false;
        await hide(lock, true);
        await hide(lock, false);
        assert.deepEqual([lock.asked, isAwakeOn()], [3, true]);
    },

    async 'a phone that froze the page says "visible" first and tells of the lost lock after it: asked for again, every time'() {
        const lock = screenLock();
        await open(page({ own: running(FIRST) }));

        for (const asked of [2, 3, 4]) {
            await hide(lock, false);
            assert.deepEqual([lock.asked, isAwakeOn()], [asked - 1, true], 'the lost one still looks held');
            lock.takeAll();
            assert.equal(isAwakeOn(), true);
            await clock.advance(20);
            assert.deepEqual([lock.asked, lock.held.size, isAwakeOn()], [asked, 1, true]);
        }
    },

    async 'power saving in the middle: asked once more, refused, off'() {
        const lock = screenLock();
        await open(page({ own: running(FIRST) }));
        lock.refuses = true;
        lock.takeAll();
        await clock.advance(5000);
        assert.deepEqual([lock.asked, isAwakeOn()], [2, false]);
    },

    async 'granted and taken at once: asked once more, then off, never for ever'() {
        const lock = screenLock();
        lock.takesAtOnce = true;
        await open(page({ own: running(FIRST) }));
        await clock.advance(5000);
        assert.deepEqual([lock.asked, lock.held.size, isAwakeOn()], [2, 0, false]);
        lock.takesAtOnce = false;
        await hide(lock, true);
        await hide(lock, false);
        assert.deepEqual([lock.asked, lock.held.size, isAwakeOn()], [3, 1, true]);
    },

    async 'refused after a reload: the next tap on the page asks, not after it was switched off'() {
        const lock = screenLock();
        const tap = async (selector) => {
            document.querySelector(selector).dispatchEvent(new window.Event('pointerup', { bubbles: true }));
            await clock.advance(20);
        };
        lock.refuses = true;
        await open(page({ own: running(FIRST) }));
        assert.deepEqual([lock.asked, isAwakeOn()], [1, false]);
        lock.refuses = false;
        await tap('#awake');
        assert.deepEqual([lock.asked, isAwakeOn()], [1, false], 'its own click would turn it off again');
        await tap('h2');
        assert.deepEqual([lock.asked, lock.held.size, isAwakeOn()], [2, 1, true]);
        await tap('h2');
        assert.equal(lock.asked, 2, 'held: nothing to ask for');
        await click('awake');
        await tap('h2');
        assert.deepEqual([lock.asked, lock.held.size, isAwakeOn()], [2, 0, false]);
        await click('awake');
        await click('stop');
        await tap('h2');
        assert.deepEqual([lock.asked, lock.held.size], [3, 0], 'a stopped clock lets the screen sleep');
    },

    async 'a page that was left holds nothing and asks for nothing'() {
        const lock = screenLock();
        await open(page({ own: running(FIRST) }));
        const copy = document.querySelector('[data-controller="stopwatch"]').cloneNode(true);
        await open('');
        assert.equal(lock.held.size, 0);
        await hide(lock, true);
        await hide(lock, false);
        assert.equal(lock.asked, 1);
        document.body.append(copy);
        await clock.advance(20);
        await hide(lock, true);
        await hide(lock, false);
        assert.deepEqual([lock.asked, lock.held.size, isAwakeOn()], [3, 1, true], 'after Back one page asks, not two');
    },

    async 'a browser without it: no switch, and Start as ever'() {
        await open(page());
        await click('start');
        assert.equal(document.querySelector('[data-stopwatch-target="wakeLockToggle"]').classList.contains('d-none'), true);
        assert.equal(server.sent.length, 1);
    },

    // --- A stopwatch for several people (docs/features/stopwatch.md "Together") ---

    async 'a prepared one starts under its own id, and the server gets the same request as from any Start'() {
        await open(page({ own: { id: SECOND, status: 'not_started', totalMs: 0, laps: 0 }, together: true }));
        assert.equal(document.getElementById('people').getAttribute('href'), `/en/stopwatch-people/${SECOND}`);
        assert.equal(document.querySelector('small').textContent, 'in the result');
        assert.equal(document.getElementById('start').classList.contains('d-none'), false);
        const tappedAt = clock.now();
        await click('start');
        assert.deepEqual(server.sent, [{ url: '/api/stopwatch/start', body: { stopwatchId: SECOND, puzzleId: null, tappedMsAgo: 0 } }]);
        assert.equal(lastCard().id, `stopwatch-${SECOND}`);
        assert.equal(document.querySelector('small').textContent, `started ${hour(tappedAt)}`);
        assert.equal(document.querySelector('[data-stopwatch-target="prepared"]').classList.contains('d-none'), true);
    },

    async 'back to 0:00: the old card goes, the clock waits under a new id and runs from there'() {
        await open(page({ own: { id: FIRST, running: true, lastStartAt: clock.now() - MINUTE, totalMs: 0, laps: 2 }, together: true }));
        assert.equal(document.querySelector('small').textContent, `continued ${hour(clock.now() - MINUTE)}`);
        device.onLine = false;
        const stoppedAt = clock.now();
        await click('stop');
        assert.equal(document.querySelector('small').textContent, `stopped ${hour(stoppedAt)}`);
        window.confirm = () => true;
        await click('zero');
        assert.equal(heard('end').at(-1).id, `stopwatch-${FIRST}`);
        assert.equal(digits(), '00:00:00');
        const newId = outbox().at(-1).body.newStopwatchId;
        assert.notEqual(newId, FIRST);
        assert.equal(document.getElementById('people').getAttribute('href'), `/en/stopwatch-people/${newId}`);
        assert.equal(document.querySelector('small').textContent, 'in the result');
        await click('start');
        assert.equal(lastCard().id, `stopwatch-${newId}`);
        device.onLine = true;
        window.dispatchEvent(new window.Event('online'));
        await clock.advance(50);
        assert.deepEqual(server.sent.map(({ url }) => url), [`/api/stopwatch/${FIRST}/pause`, `/api/stopwatch/${FIRST}/back-to-zero`, '/api/stopwatch/start']);
        assert.deepEqual(server.sent[1].body, { newStopwatchId: newId });
        assert.equal(server.sent[2].body.stopwatchId, newId);
    },

    async 'the window of the people waits for a Start that is on its way'() {
        server.up = false;
        await open(page({ together: true }));
        assert.equal(document.getElementById('people').getAttribute('href'), '/en/stopwatch-people/new');
        await click('start');
        const opened = [];
        document.addEventListener('click', (event) => {
            if (event.target.id === 'people' && !event.defaultPrevented) {
                opened.push([event.target.getAttribute('href'), server.sent.length]);
                event.preventDefault();
            }
        });
        await click('people');
        assert.deepEqual(opened, []);
        server.up = true;
        await click('people', 100);
        const id = server.sent[0].body.stopwatchId;
        assert.deepEqual(opened, [[`/en/stopwatch-people/${id}`, 1]]);
    },

    // --- The card ---

    async 'the card of the contract, running'() {
        assert.deepEqual(compose(), {
            v: 1,
            id: `stopwatch-${FIRST}`,
            kind: 'stopwatch',
            rev: 2,
            title: 'Autumn Market, 1000 pieces',
            left: { label: 'Running', clock: { mode: 'up', atMs: T0 } },
            right: { label: 'Your best', text: '1:21:05' },
            progress: { fromMs: T0, toMs: T0 + 4_865_000 },
            note: null,
            button: 'Open',
            action: 'open',
            path: `/en/stopwatch/${FIRST}`,
            line: { title: 'Autumn Market', text: 'Your best: 1:21:05' },
            goneAtMs: null,
        });
    },

    // The server composes the same card for a push (StopwatchCardComposerTest reads the same file)
    async 'the cards the server composes are the same'() {
        const { stopwatchId, path: address, words, cases } = JSON.parse(readFileSync(new URL('./fixtures/live-card-cases.json', import.meta.url), 'utf8'));
        assert.ok(cases.length > 0);

        for (const it of cases) {
            assert.deepEqual(card.composeStopwatchCard({
                stopwatchId,
                state: { status: it.lastStartAtMs === null ? 'paused' : 'running', laps: it.laps, totalMs: it.totalMs, lastStartAt: it.lastStartAtMs },
                stoppedAt: it.stoppedAtMs,
                name: it.facts.name,
                facts: it.facts,
                words,
                path: address,
            }), it.card, it.name);
        }
    },

    async 'breaks are taken out of the clock and every moment is a whole number'() {
        const running = compose({ state: { status: 'running', laps: 3, totalMs: 1_234_567.8, lastStartAt: T0 + 0.4 } });
        assert.equal(running.left.clock.atMs, T0 - 1_234_567);
        assert.equal(running.progress.fromMs, running.left.clock.atMs);
        assert.equal(running.rev, 6);
        assert.ok([running.left.clock.atMs, running.progress.toMs].every(Number.isInteger));
    },

    async 'stopped: the time, Continue, gone after two hours'() {
        const it = compose({ state: { status: 'paused', laps: 2, totalMs: 2_712_999, lastStartAt: null }, stoppedAt: T0 });
        assert.deepEqual(it.left, { label: 'Stopped', text: '45:12' });
        assert.deepEqual([it.rev, it.progress, it.button, it.action, it.goneAtMs], [5, null, 'Continue', 'continue', T0 + 2 * HOUR]);
        assert.deepEqual(it.line, { title: 'Autumn Market', text: 'Stopped: 45:12' });
        assert.deepEqual(it.right, { label: 'Your best', text: '1:21:05' });
    },

    async 'without a best time, with an own name, and never too long'() {
        const it = compose({ facts: PLAIN, name: 'Evening race' });
        assert.deepEqual([it.title, it.right, it.progress, it.line], ['Evening race', null, null, { title: 'Evening race', text: 'Running' }]);

        const path = `/ja/${'%E3%82%B9'.repeat(30)}/${FIRST}`;
        const long = compose({ facts: { ...MARKET, title: '組'.repeat(300), shortTitle: '組'.repeat(300) }, path });
        assert.ok(new TextEncoder().encode(JSON.stringify(long)).length < 3000);
        assert.equal([card.cardTime(59), card.cardTime(3600), card.cardTime(36_000)].join(' '), '0:59 1:00:00 10:00:00');
    },

    // --- The page tells the app ---

    async 'an app that throws or never answers changes nothing about the taps'() {
        const results = {};

        for (const behaviour of ['no element', 'answers', 'throws', 'hangs']) {
            await fresh();
            app.behaviour = behaviour;
            results[behaviour] = await session(behaviour !== 'no element');
        }

        // Only when the taps were: the start 1.02 s in, 65.452 s of the first lap, 30.027 s of the second
        const plain = results['no element'];
        assert.deepEqual(plain.kept.map((item) => item.action), ['resume', 'pause']);
        assert.equal(plain.kept.at(-1).body.shownTotalMs, 65_452 + 30_027);
        assert.equal(plain.digits, '00:01:35');
        assert.deepEqual(plain.left, []);
        assert.deepEqual(plain.sent.map((request) => request.url.split('/').at(-1)), ['start', 'pause', 'resume', 'pause']);
        for (const behaviour of ['answers', 'throws', 'hangs']) {
            assert.deepEqual(results[behaviour], plain, behaviour);
        }
    },

    async 'the tap is kept before the app hears of it, and the card carries its moment'() {
        await open(page());
        assert.deepEqual(app.messages.map((message) => message.event), ['connect', 'tap'], 'nothing runs: no card');
        server.up = false;
        const tappedAt = clock.now();
        document.getElementById('start').click();
        assert.equal(outbox()[0].at, tappedAt);
        assert.equal(heard('show').length, 0, 'told in a later turn');
        await clock.advance(20);
        assert.equal(lastCard().left.clock.atMs, tappedAt);
        assert.equal(heard('show').at(-1).tapped, true);
        assert.equal(lastCard().id, `stopwatch-${outbox()[0].stopwatchId}`);
        assert.equal(lastCard().path, `/en/stopwatch/${outbox()[0].stopwatchId}`);
    },

    async 'offline the card follows every tap'() {
        device.onLine = false;
        await open(page());
        await click('start');
        await clock.advance(10_000);
        const stoppedAt = clock.now();
        await click('stop');
        assert.deepEqual([lastCard().action, lastCard().rev, lastCard().goneAtMs], ['continue', 3, stoppedAt + 2 * HOUR]);
        assert.equal(heard('show').at(-1).tapped, false);
        await click('continue');
        assert.deepEqual([lastCard().action, lastCard().rev, heard('show').at(-1).tapped], ['open', 4, true]);
        assert.equal(outbox().length, 3);
    },

    async 'a page that opens shows its stopwatch, not as a tap'() {
        const lastStartAt = clock.now() - 10 * MINUTE;
        await open(page({ own: running(FIRST, { lastStartAt, laps: 2, totalMs: 5000 }), facts: { [FIRST]: MARKET } }));
        assert.equal(heard('show').length, 1);
        assert.equal(heard('show')[0].tapped, false);
        assert.equal(lastCard().left.clock.atMs, lastStartAt - 5000);

        await fresh();
        const stoppedAtMs = clock.now() - HOUR;
        await open(page({ own: stopped(FIRST), facts: { [FIRST]: { ...MARKET, stoppedAtMs } } }));
        assert.equal(lastCard().goneAtMs, stoppedAtMs + 2 * HOUR);

        await fresh();
        await open(page({ own: stopped(FIRST), facts: { [FIRST]: { ...MARKET, stoppedAtMs: clock.now() - 3 * HOUR } } }));
        assert.equal(heard('show').length, 0, 'stopped long ago');
    },

    async 'a tap made before the script of the card was there is told as one'() {
        await open(page({ element: false }));
        await click('start');
        assert.equal(app.messages.length, 0);
        document.body.insertAdjacentHTML('beforeend', bridge());
        await clock.advance(20);
        assert.deepEqual(heard('show').map((data) => data.tapped), [true]);
        // The app comes back to the page: nothing was tapped meanwhile
        document.dispatchEvent(new window.Event('native:restore'));
        await clock.advance(20);
        assert.deepEqual(heard('show').map((data) => data.tapped), [true, false]);
    },

    async 'a start this phone slept through takes the place of an older card, once'() {
        await open(page({ own: running(FIRST), facts: { [FIRST]: MARKET } }));
        assert.equal(lastCard().id, `stopwatch-${FIRST}`);
        window.sessionStorage.setItem('stopwatch-carried-start', JSON.stringify(SECOND));
        await open(page({ own: running(SECOND), rows: [running(FIRST)], facts: { [FIRST]: MARKET, [SECOND]: MARKET } }));
        assert.deepEqual([heard('show').at(-1).tapped, lastCard().id], [true, `stopwatch-${SECOND}`]);
        const shown = heard('show').filter((data) => data.tapped).length;
        await open(page({ own: running(SECOND), rows: [running(FIRST)], facts: { [FIRST]: MARKET, [SECOND]: MARKET } }));
        assert.equal(heard('show').filter((data) => data.tapped).length, shown, 'the next page says "opened"');
    },

    async 'a new name keeps the number, taken away it is the puzzle again'() {
        await open(page({ own: running(FIRST), facts: { [FIRST]: { ...MARKET, name: 'Old name' } }, name: 'Old name' }));
        const rename = async (name) => {
            document.querySelector('h2 button').click();
            const input = document.querySelector('input[data-stopwatch-target]');
            input.value = name;
            input.dispatchEvent(new window.Event('blur'));
            await clock.advance(20);
        };
        const rev = lastCard().rev;
        assert.equal(lastCard().title, 'Old name');
        await rename('Evening race');
        assert.deepEqual([lastCard().title, lastCard().rev, heard('show').at(-1).tapped], ['Evening race', rev, false]);
        await rename('');
        assert.equal(lastCard().title, 'Autumn Market, 1000 pieces');
    },

    async 'reset and a stopwatch that is over take the card away'() {
        await open(page({ own: running(FIRST), facts: { [FIRST]: MARKET } }));
        document.dispatchEvent(new CustomEvent('stopwatch:changed', { cancelable: true, detail: { cause: 'over', stopwatchId: FIRST } }));
        await clock.advance(20);
        assert.deepEqual(heard('end').map((data) => data.id), [`stopwatch-${FIRST}`]);

        // Saved, reset or deleted elsewhere: the next page of the stopwatches does not list it
        await fresh();
        await open(page({ own: running(FIRST), facts: { [FIRST]: MARKET } }));
        await clock.advance(MINUTE);
        await open(page());
        assert.deepEqual(heard('end').map((data) => data.id), [`stopwatch-${FIRST}`]);
    },

    async 'a row stopped or stopped elsewhere is put right on the card'() {
        await open(page({ own: running(SECOND), facts: { [SECOND]: PLAIN } }));
        await clock.advance(MINUTE);
        await open(page({ rows: [stopped(SECOND)], facts: { [SECOND]: { ...PLAIN, stoppedAtMs: clock.now() - 1000 } } }));
        assert.deepEqual([lastCard().id, lastCard().action], [`stopwatch-${SECOND}`, 'continue']);
    },

    async 'somebody joined it: the card from before goes, and no tap, look or start slept through brings one'() {
        await open(page({ own: running(FIRST), facts: { [FIRST]: MARKET } }));
        assert.equal(lastCard().id, `stopwatch-${FIRST}`);
        const shown = heard('show').length;
        const shared = { own: running(FIRST), facts: { [FIRST]: MARKET }, withoutCard: [FIRST] };
        await open(page(shared));
        assert.deepEqual(heard('end').map((data) => data.id), [`stopwatch-${FIRST}`]);
        // The app comes back to the page
        document.dispatchEvent(new window.Event('native:restore'));
        await clock.advance(20);
        assert.equal(heard('end').length, 2);
        await click('stop');
        await clock.advance(MINUTE);
        await click('continue');
        assert.equal(server.sent.length, 2, 'the taps count as ever');
        window.sessionStorage.setItem('stopwatch-carried-start', JSON.stringify(FIRST));
        await open(page(shared));
        assert.equal(heard('show').length, shown);
    },

    async 'the card of another stopwatch stays while one of several phones is open, and the other way round'() {
        await open(page({ own: running(SECOND), facts: { [SECOND]: PLAIN } }));
        const own = { rows: [running(SECOND)], facts: { [FIRST]: MARKET, [SECOND]: PLAIN }, withoutCard: [FIRST] };
        await open(page({ ...own, own: running(FIRST) }));
        await click('stop');
        assert.equal(heard('end').filter((data) => data.id === `stopwatch-${SECOND}`).length, 0);
        await click(`stop-${SECOND}`);
        assert.deepEqual([lastCard().id, lastCard().action], [`stopwatch-${SECOND}`, 'continue'], 'and it is told what happens to it');

        // Joined while its card stood there, and another page is opened first
        await fresh();
        await open(page({ own: running(FIRST), facts: { [FIRST]: MARKET } }));
        await open(page({ own: running(SECOND), rows: [running(FIRST)], facts: { [FIRST]: MARKET, [SECOND]: PLAIN }, withoutCard: [FIRST] }));
        assert.deepEqual([heard('end').map((data) => data.id), lastCard().id], [[`stopwatch-${FIRST}`], `stopwatch-${SECOND}`]);
    },

    async 'switched off: no card, but the app\'s taps still count'() {
        app.tap = { action: 'start', id: null, atMs: clock.now() - 2000 };
        const tappedAt = app.tap.atMs;
        server.up = false;
        await open(page({ shown: false }));
        assert.equal(heard('show').length, 0);
        assert.deepEqual(outbox().map((item) => [item.action, item.at]), [['start', tappedAt]]);
    },

    // --- Taps the app noted ---

    async 'a noted start is the moment of the stopwatch, once'() {
        server.up = false;
        const tap = { action: 'start', id: null, atMs: clock.now() - 4000 };
        app.tap = tap;
        await open(page());
        assert.deepEqual(outbox().map((item) => [item.action, item.at]), [['start', tap.atMs]]);
        assert.deepEqual([lastCard().left.clock.atMs, heard('show').at(-1).tapped], [tap.atMs, true]);
        await clock.advance(20);
        assert.equal(digits(), '00:00:04');
        appSays('tap', tap);
        await clock.advance(20);
        assert.equal(outbox().length, 1);
        assert.deepEqual(globalThis.visits, []);
    },

    async 'too old, broken or not ours: nothing happens'() {
        await open(page({ own: stopped(FIRST), facts: { [FIRST]: MARKET } }));
        for (const tap of [
            { action: 'continue', id: `stopwatch-${FIRST}`, atMs: clock.now() - 10 * MINUTE - 1 },
            { action: 'stop', id: `stopwatch-${FIRST}`, atMs: clock.now() },
            { action: 'continue', id: 'round-7', atMs: clock.now() },
            { action: 'continue', id: `stopwatch-${FIRST}`, atMs: 'now' },
            { action: 'continue', id: null, atMs: clock.now() },
            null,
        ]) {
            appSays('tap', tap);
        }
        await clock.advance(20);
        assert.deepEqual([outbox(), server.sent, globalThis.visits], [[], [], []]);
    },

    async 'a noted Continue runs from its moment, not twice and not before the last Stop'() {
        server.up = false;
        const facts = { [FIRST]: { ...MARKET, stoppedAtMs: clock.now() - 5 * MINUTE } };
        await open(page({ own: stopped(FIRST), facts }));
        appSays('tap', { action: 'continue', id: `stopwatch-${FIRST}`, atMs: clock.now() - 6 * MINUTE });
        assert.deepEqual(outbox(), [], 'stopped again after it, elsewhere');
        const at = clock.now() - 3000;
        appSays('tap', { action: 'continue', id: `stopwatch-${FIRST}`, atMs: at });
        await clock.advance(20);
        assert.deepEqual(outbox(), [{ action: 'resume', stopwatchId: FIRST, at, body: { lap: 1 } }]);
        // It runs: another Continue has nothing to do
        appSays('tap', { action: 'continue', id: `stopwatch-${FIRST}`, atMs: clock.now() });
        await clock.advance(20);
        assert.equal(outbox().length, 1);
    },

    async 'while another one runs the noted start asks like a finger'() {
        server.up = false;
        await open(page({ rows: [running(SECOND)], facts: { [SECOND]: PLAIN } }));
        appSays('tap', { action: 'start', id: null, atMs: clock.now() - 2000 });
        assert.ok(isAsked());
        assert.deepEqual(outbox(), []);
        await clock.advance(3000);
        const answeredAt = clock.now();
        await click('stop-other');
        assert.deepEqual(outbox().map((item) => [item.action, item.at]), [['pause', answeredAt], ['start', answeredAt]]);
        assert.deepEqual(heard('show').at(-1).tapped, true);
        assert.notEqual(lastCard().id, `stopwatch-${SECOND}`);
    },

    async 'a start on the page of another stopwatch goes along to a fresh one'() {
        server.up = false;
        const atMs = clock.now() - 1000;
        app.tap = { action: 'start', id: null, atMs };
        await open(page({ own: running(FIRST), facts: { [FIRST]: MARKET } }));
        assert.deepEqual(globalThis.visits, ['/en/stopwatch?new=1']);
        assert.deepEqual(outbox(), []);
        await open(page());
        assert.deepEqual(outbox().map((item) => [item.action, item.at]), [['start', atMs]]);
    },

    async 'Continue of somebody else\'s stopwatch leads nowhere'() {
        await open(page());
        appSays('tap', { action: 'continue', id: `stopwatch-${STRANGERS}`, atMs: clock.now() });
        assert.deepEqual(globalThis.visits, [`/en/stopwatch/${STRANGERS}`], 'the server opens it only for its owner');
        // It sent us to our own page
        await open(page());
        assert.deepEqual([outbox(), server.sent, globalThis.visits.length], [[], [], 1]);
    },

    async 'a noted Continue of a row, and offline'() {
        server.up = false;
        await open(page({ rows: [stopped(SECOND)], facts: { [SECOND]: { ...PLAIN, name: 'Border first' } } }));
        const atMs = clock.now();
        appSays('tap', { action: 'continue', id: `stopwatch-${SECOND}`, atMs });
        await clock.advance(20);
        assert.deepEqual(outbox(), [{ action: 'resume', stopwatchId: SECOND, at: atMs, body: { lap: 1 } }]);
        assert.deepEqual([globalThis.visits, lastCard().title, heard('show').at(-1).tapped], [[`/en/stopwatch/${SECOND}`], 'Border first', true]);

        await fresh();
        device.onLine = false;
        await open(page({ own: running(FIRST), facts: { [FIRST]: MARKET } }));
        appSays('tap', { action: 'start', id: null, atMs: clock.now() });
        assert.deepEqual(globalThis.visits, []);
        assert.equal(document.querySelector('[data-stopwatch-target="syncText"]').textContent, 'Needs the connection');
    },

    // --- Other pages ---

    async 'every other page only ends what was saved, and never takes a tap'() {
        await open(`<div data-controller="native-live-card" data-native-live-card-ended-value='["stopwatch-${FIRST}"]'></div>`);
        assert.deepEqual(app.messages.map((message) => [message.event, message.data.id]), [['end', `stopwatch-${FIRST}`]]);
    },

    async 'a round of today is shown on every page, its moments on the clock of the phone'() {
        const opened = clock.now();
        await open(everyPageWith({ round: ROUND, 'server-now': opened + 5000 }));
        // The phone is 5 seconds behind our server (and the page took a moment to come)
        const { card: shown, tapped } = heard('show')[0];
        const behind = shown.goneAtMs - ROUND.goneAtMs;
        assert.ok(behind <= -4900 && behind >= -5000, String(behind));
        assert.equal(tapped, false);
        assert.deepEqual(shown, {
            ...ROUND,
            right: { ...ROUND.right, clock: { mode: 'down', atMs: ROUND.right.clock.atMs + behind } },
            progress: { fromMs: ROUND.progress.fromMs + behind, toMs: ROUND.progress.toMs + behind },
            goneAtMs: ROUND.goneAtMs + behind,
        });

        await fresh();
        await open(bridge({ mode: 'settings', more: { round: ROUND } }));
        const field = document.querySelector('[name="lock_screen[competitions]"]');
        field.checked = false;
        field.dispatchEvent(new window.Event('change', { bubbles: true }));
        await clock.advance(20);
        assert.deepEqual([heard('show'), heard('end').map((data) => data.id)], [[], ['round-1']]);
    },

    async 'settings: said when the phone forbids it, a switch turned off acts at once'() {
        await open(page({ own: running(FIRST), facts: { [FIRST]: MARKET } }));
        app.allowed = false;
        await open(bridge({ mode: 'settings' }));
        assert.equal(document.getElementById('forbidden').hidden, false);

        const turnOff = async (name) => {
            const field = document.querySelector(`[name="lock_screen[${name}]"]`);
            field.checked = false;
            field.dispatchEvent(new window.Event('change', { bubbles: true }));
            await clock.advance(20);
        };
        await turnOff('best_time');
        assert.deepEqual([lastCard().right, lastCard().progress, lastCard().line.text], [null, null, 'Running']);
        await turnOff('stopwatch');
        assert.deepEqual(heard('end').map((data) => data.id), [`stopwatch-${FIRST}`]);

        // A tap handed out here is not lost: it goes along to the stopwatch
        appSays('tap', { action: 'start', id: null, atMs: clock.now() });
        assert.deepEqual(globalThis.visits, ['/en/stopwatch?new=1']);
    },

    // --- An iPhone's tokens ---

    async 'a token is registered, tried again while the server is away, and the app gets its secret'() {
        server.up = false;
        await open(everyPage);
        assert.deepEqual(app.messages.map((message) => message.event), ['token']);
        appSays('token', START_TOKEN);
        await clock.advance(20);
        await clock.advance(4000);
        assert.equal(server.sent.length, 0);

        server.up = true;
        server.answer = { registered: true, secret: SECRET };
        await clock.advance(2000);
        assert.deepEqual(server.sent, [{ url: '/native/live-card/register', body: START_TOKEN }]);
        assert.deepEqual(heard('secret').map((data) => data.secret), [SECRET]);
        assert.equal(window.localStorage.getItem('live-card-tokens'), null, 'nothing of it stays');

        // Of a card: nothing to hand back
        server.answer = { registered: true };
        appSays('token', { ...START_TOKEN, cardId: `stopwatch-${FIRST}` });
        await clock.advance(200_000);
        assert.equal(server.sent.length, 2);
        assert.equal(heard('secret').length, 1);
    },

    async 'a token that did not get through waits for the next page, only of the same player'() {
        const waiting = { ...START_TOKEN, cardId: `stopwatch-${FIRST}` };
        window.localStorage.setItem('live-card-tokens', JSON.stringify({ playerId: ME, waiting: { [waiting.cardId]: { body: waiting, triedAt: clock.now() - 1000 } } }));
        await open(everyPage);
        assert.equal(server.sent.length, 0, 'another page is at it');

        await clock.advance(40_000);
        await open(everyPage.replace(ME, 'somebody'));
        assert.equal(server.sent.length, 0);

        await open(everyPage);
        assert.deepEqual(server.sent.map((request) => request.body), [waiting]);
        assert.equal(window.localStorage.getItem('live-card-tokens'), null);
    },

    async 'a refused token is not asked again, one the session could not send is'() {
        for (const [status, stays] of [[422, false], [404, false], [403, true], [401, true]]) {
            server.sent = [];
            server.status = status;
            window.localStorage.clear();
            await open(everyPage);
            appSays('token', START_TOKEN);
            await clock.advance(200_000);
            assert.equal(server.sent.length, 1, String(status));
            assert.equal(window.localStorage.getItem('live-card-tokens') !== null, stays, String(status));
        }
        assert.equal(heard('secret').length, 0);
    },

    async 'without the address (Android, a guest) no token is asked for'() {
        await open('<div data-controller="native-live-card"></div>');
        assert.deepEqual(app.messages, []);
    },

    async 'one that never ran has no card before its Start, and one like any other after it'() {
        await open(page({ own: { id: FIRST, status: 'not_started', running: false, laps: 0, totalMs: 0, lastStartAt: null } }));
        assert.equal(heard('show').length + heard('end').length, 0);

        const tappedAt = clock.now();
        await click('start');
        const { card: shown, tapped } = heard('show').at(-1);
        assert.deepEqual([tapped, shown.rev, shown.left.clock.atMs, shown.action], [true, 2, tappedAt, 'open']);
        assert.equal(shown.id, `stopwatch-${server.sent[0].body.stopwatchId}`, 'the one the tap started');
    },

    async 'a card of another account is not this page\'s'() {
        window.localStorage.setItem(card.MEMORY_KEY, JSON.stringify({ playerId: 'somebody', id: SECOND, running: true, rev: 2, at: T0 - HOUR, goneAtMs: null, card: {} }));
        await open(page());
        assert.equal(heard('end').length, 0);
    },
};

async function fresh() {
    document.body.innerHTML = '';
    await clock.advance(50);
    window.localStorage.clear();
    window.sessionStorage.clear();
    clock.reset();
    app.messages = [];
    app.behaviour = 'answers';
    app.allowed = true;
    app.tap = null;
    server.sent = [];
    server.up = true;
    server.answer = { ok: true };
    server.status = 200;
    device.onLine = true;
    delete device.wakeLock;
    isHidden = false;
    globalThis.visits = [];
}

const results = {};

for (const [name, scenario] of Object.entries(scenarios)) {
    await fresh();

    try {
        await scenario();
        assert.deepEqual(clock.errors, [], 'an error in a timer');
        results[name] = 'ok';
    } catch (error) {
        results[name] = String(error.stack ?? error).slice(0, 1500);
    }
}

process.stdout.write(JSON.stringify(results));
process.exit(0);
