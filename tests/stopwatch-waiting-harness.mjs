// Runs the real Stimulus controller of a stopwatch that waits for its start (assets/controllers/stopwatch_waiting_controller.js, with
// the real @hotwired/stimulus) in jsdom for tests/StopwatchWaitingScriptTest.php: what it asks the server and when, and where it goes. Time is
// virtual (tests/harness-clock.mjs), Turbo's visit() only notes the address. The scenarios' names come on stdin as a JSON list.
//
// By hand: echo '["news"]' | node tests/stopwatch-waiting-harness.mjs

import { readFileSync } from 'node:fs';
import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';
import { createVirtualClock, installVirtualClock } from './harness-clock.mjs';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;
const turboUrl = 'data:text/javascript,export const visit = (url, options) => globalThis.visited.push([url, options.action]); export const connectStreamSource = () => {}; export const disconnectStreamSource = () => {};';

registerHooks({
    resolve(specifier, context, nextResolve) {
        if (specifier === '@hotwired/stimulus') {
            return { url: stimulusUrl, format: 'module', shortCircuit: true };
        }

        if (specifier === '@hotwired/turbo') {
            return { url: turboUrl, format: 'module', shortCircuit: true };
        }

        return nextResolve(specifier, context);
    },
});

const dom = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://example.test/en/stopwatch/one', pretendToBeVisual: true });
const { window } = dom;

for (const name of ['window', 'document', 'localStorage', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

let locks = 0;
const lock = () => {
    locks++;
    const sentinel = new window.EventTarget();
    sentinel.released = false;
    sentinel.release = async () => {
        if (!sentinel.released) {
            sentinel.released = true;
            locks--;
            sentinel.dispatchEvent(new window.Event('release'));
        }
    };

    return Promise.resolve(sentinel);
};
Object.defineProperty(globalThis, 'navigator', { value: { wakeLock: { request: lock } }, configurable: true });

const clock = createVirtualClock();
installVirtualClock(clock, [window]);

const { Application } = await import(stimulusUrl);
const { default: StopwatchWaitingController } = await import('../assets/controllers/stopwatch_waiting_controller.js');

const application = Application.start(window.document.documentElement);
application.register('stopwatch-waiting', StopwatchWaitingController);

// The live stream of the page (mercure_hub_controller.js) with an EventSource the scenarios open and cut
class Stream extends window.EventTarget {
    static CONNECTING = 0;
    static OPEN = 1;
    static CLOSED = 2;
    readyState = Stream.CONNECTING;
    close() { this.readyState = Stream.CLOSED; }
}
globalThis.EventSource = class extends Stream {
    constructor(url) {
        super(url);
        stream = this;
    }
};
let stream = null;
const connected = () => {
    stream.readyState = Stream.OPEN;
    stream.dispatchEvent(new window.Event('open'));
};
const refused = () => {
    stream.readyState = Stream.CLOSED;
    stream.dispatchEvent(new window.Event('error'));
};
const { acquire } = await import('../assets/controllers/mercure_hub_controller.js');
let pages = 0;

// The server's clock is 5 s ahead of the phone's; an answer takes 200 ms there and 200 ms back
const AHEAD = 5000;
let asked = [];
let onTheWay = 0;
let answer = {};
const reply = (status, data) => ({ status, ok: status === 200, json: async () => data });
window.fetch = (url) => {
    const sentAt = Date.now();
    asked.push([url, sentAt - began]);
    onTheWay++;

    return new Promise((resolve, reject) => setTimeout(() => {
        const serverNowMs = Date.now() + AHEAD;
        const now = typeof answer === 'function' ? answer() : answer;
        setTimeout(() => {
            if (now === null) {
                reject(new TypeError('no network'));
            } else if (now.page) {
                resolve({ ...now.page, json: async () => JSON.parse('<!doctype html>') });
            } else if (typeof now === 'number') {
                resolve(reply(now, { ok: false }));
            } else {
                resolve(reply(200, { stopwatchId: 'one', startsAtMs: null, ownStopwatchId: null, mark: 'a', ...now, serverNowMs }));
            }
        }, 200);
    }, 200)).finally(() => { onTheWay--; });
};
// Time passes until it is so
const until = async (done, cap = 5000) => {
    for (const end = Date.now() + cap; !done(); await clock.advance(10)) {
        if (Date.now() > end) {
            throw new Error(`never so: ${done}`);
        }
    }
};
let began = 0;
const seconds = () => asked.map(([, at]) => Math.round(at / 100) / 10);

let visibility = 'visible';
Object.defineProperty(window.document, 'visibilityState', { get: () => visibility, configurable: true });

async function mount(joined, runsFor = null) {
    document.body.innerHTML = '';
    await clock.advance(0);
    clock.reset();
    window.localStorage.clear();
    globalThis.visited = [];
    answer = {};
    acquire(`https://hub.example.test/${++pages}`, {});
    connected();
    asked = [];
    onTheWay = 0;
    began = Date.now();
    document.body.innerHTML = `
        <div data-controller="stopwatch-waiting" data-stopwatch-waiting-id-value="one" data-stopwatch-waiting-joined-value="${joined}" data-stopwatch-waiting-url-value="/en/stopwatch/__STOPWATCH_ID__" data-stopwatch-waiting-ask-url-value="/ask"${runsFor === null ? '' : ` data-stopwatch-waiting-runs-for-value="${runsFor}"`}>
            <p>${'<b data-stopwatch-waiting-target="digits">00</b>'.repeat(3)}</p>
            <span data-stopwatch-waiting-target="says"></span><span data-stopwatch-waiting-target="signedOut" hidden></span><form data-stopwatch-waiting-target="leave" data-action="turbo:submit-start->stopwatch-waiting#leaves turbo:submit-end->stopwatch-waiting#stays"></form>
            <div data-stopwatch-waiting-target="wakeLock"><input type="checkbox" data-stopwatch-waiting-target="wakeLockCheckbox" data-action="stopwatch-waiting#toggleWakeLock"></div>
        </div>`;
    await clock.advance(0);
}

const tell = (detail) => document.dispatchEvent(new CustomEvent('mercure:message', { detail }));
const away = async (milliseconds) => {
    visibility = 'hidden';
    document.dispatchEvent(new Event('visibilitychange'));
    await clock.advance(milliseconds);
    visibility = 'visible';
    document.dispatchEvent(new Event('visibilitychange'));
    await clock.advance(0);
};

const scenarios = {
    // Android's web view draws every letter larger: a line of 100 px is 180 px high
    async largeLetters() {
        const measured = window.HTMLElement.prototype.getBoundingClientRect;
        window.HTMLElement.prototype.getBoundingClientRect = () => ({ height: 180 });
        const zoom = [];

        for (const joined of [false, true]) {
            await mount(joined);
            zoom.push(document.querySelector('p').style.getPropertyValue('--stopwatch-text-zoom'));
        }

        window.HTMLElement.prototype.getBoundingClientRect = measured;
        await mount(true);

        return { zoom, usual: document.querySelector('p').style.getPropertyValue('--stopwatch-text-zoom') };
    },

    // News of its own stopwatch only, and the page comes again only when something changed for this player
    async news() {
        await mount(true);
        await clock.advance(1000);
        tell({ type: 'stopwatch', stopwatchId: 'two', goesOnAs: null });
        tell({ type: 'import', stopwatchId: 'one' });
        tell('<turbo-stream></turbo-stream>');
        await clock.advance(1000);
        const others = asked.length;
        tell({ type: 'stopwatch', stopwatchId: 'one', goesOnAs: null });
        await clock.advance(1000);
        const same = [asked.length, visited.length];
        answer = { mark: 'b' };
        tell({ type: 'stopwatch', stopwatchId: 'one', goesOnAs: null });
        await clock.advance(60000);

        return { others, same, asked: asked.length, url: asked[0][0], visited };
    },

    // The stream is open, the message about the start never comes
    async lost() {
        await mount(true);
        await clock.advance(10000);
        const startsAt = Date.now() + 4000;
        answer = { ownStopwatchId: 'mine', startsAtMs: startsAt + AHEAD, mark: 'b' };
        await clock.advance(15000);
        const anchor = JSON.parse(window.localStorage.getItem('stopwatch-anchors')).mine;

        return { visited, at: seconds(), off: anchor.lastStartAt - startsAt, status: anchor.status, laps: anchor.laps };
    },

    async rhythm() {
        await mount(true);
        await clock.advance(120000);
        // It asks at moments of chance. Cut while an answer is on its way, it would count the three seconds from that answer
        await until(() => onTheWay === 0);
        const live = seconds();
        refused();
        asked = [];
        began = Date.now();
        await clock.advance(10000);
        const cut = seconds();
        answer = null;
        asked = [];
        began = Date.now();
        await clock.advance(60000);
        const silent = seconds();
        answer = {};
        asked = [];
        began = Date.now();
        acquire(`https://hub.example.test/${++pages}`, {});
        connected();
        await clock.advance(10000);

        return { live, cut, silent, opened: seconds(), visited };
    },

    // Nobody looks at it: it does not ask. Looked at again it asks at once
    async hidden() {
        await mount(true);
        await clock.advance(1000);
        const before = asked.length;
        await away(3600000);
        const after = asked.length;
        document.dispatchEvent(new CustomEvent('msp:shown-again'));
        await clock.advance(1000);

        return { before, after, again: asked.length, visited };
    },

    async endless() {
        await mount(true);
        refused();
        await clock.advance(12 * 3600000 + 10000);
        const all = asked.length;
        await clock.advance(3600000);

        return { all, later: asked.length - all };
    },

    async backToZero() {
        await mount(true);
        await clock.advance(1000);
        answer = { stopwatchId: 'three' };
        tell({ type: 'stopwatch', stopwatchId: 'one', goesOnAs: 'three' });
        await clock.advance(1000);

        return { visited };
    },

    async gone() {
        await mount(true);
        await clock.advance(1000);
        answer = 404;
        await clock.advance(60000);

        return { visited, asked: asked.length };
    },

    // "Leave this stopwatch": the server says 404 from then on, to a question on its way too, and nobody must hear that it is gone
    async leaves() {
        const form = (type, detail) => document.querySelector('form').dispatchEvent(new CustomEvent(type, { bubbles: true, detail }));
        const everyReason = async () => {
            tell({ type: 'stopwatch', stopwatchId: 'one', goesOnAs: null });
            document.dispatchEvent(new CustomEvent('msp:shown-again'));
            refused();
            await away(1000);
            await clock.advance(60_000);
        };
        const facts = {};

        // Tapped while a question is on its way, and between two of them
        for (const [name, tappedAt] of Object.entries({ onItsWay: 3600, between: 5000 })) {
            await mount(true);
            refused();
            await clock.advance(tappedAt);
            const before = asked.length;
            answer = 404;
            form('turbo:submit-start', {});
            await everyReason();
            form('turbo:submit-end', { success: true });
            await everyReason();
            facts[name] = { before, after: asked.length - before, visited };
        }

        // It does not get through: still in, so the start is seen
        await mount(true);
        refused();
        await clock.advance(5000);
        form('turbo:submit-start', {});
        await clock.advance(20_000);
        const before = asked.length;
        form('turbo:submit-end', { success: false });
        await clock.advance(1000);
        facts.failed = { atOnce: asked.length - before };
        answer = { ownStopwatchId: 'mine', startsAtMs: Date.now() + AHEAD };
        await clock.advance(4000);

        return { ...facts, failed: { ...facts.failed, visited } };
    },

    // The session is over: the address answers with the sign-in page. It waits on, says so after a few times, and takes it back
    async signedOut() {
        const says = () => ['says', 'signedOut', 'leave'].filter((name) => !document.querySelector(`[data-stopwatch-waiting-target="${name}"]`).hidden).join();
        const facts = {};

        for (const [name, page] of Object.entries({
            manual: { type: 'opaqueredirect', status: 0, ok: false },
            followed: { type: 'basic', status: 200, ok: true, redirected: true },
            somePage: { type: 'basic', status: 200, ok: true, redirected: false },
        })) {
            await mount(true);
            answer = { page };
            await clock.advance(5000);
            const early = says();
            await clock.advance(20000);
            const later = says();
            answer = {};
            await clock.advance(20000);
            facts[name] = { early, later, again: says(), visited };
        }

        return facts;
    },

    // Before "Join" there is nothing to miss
    async notJoined() {
        await mount(false);
        await away(60000);
        document.dispatchEvent(new CustomEvent('msp:shown-again'));
        tell({ type: 'stopwatch', stopwatchId: 'one', goesOnAs: null });
        await clock.advance(1000);

        return { asked: asked.length, visited };
    },

    // Slept through the start: the stopwatch's page tells the lock screen, once. A kept copy of this page says nothing again
    async carried() {
        await mount(true);
        const kept = document.body.firstElementChild.cloneNode(true);
        const carried = () => window.sessionStorage.getItem('stopwatch-carried-start');
        answer = () => ({ ownStopwatchId: 'mine', startsAtMs: began + AHEAD + 3000 });
        await away(20_000);
        await clock.advance(1000);
        const first = carried();
        window.sessionStorage.clear();
        document.body.innerHTML = '';
        await clock.advance(0);
        document.body.append(kept);
        await clock.advance(1000);

        return { first, again: carried(), visited };
    },

    // It runs already: the clock they would get, and it stands still once they leave
    async running() {
        await mount(false, 3_725_400);
        await clock.advance(2000);
        const read = () => [...document.querySelectorAll('b')].map((digit) => digit.textContent).join(':');
        const digits = read();
        // Back shows the same page again later
        const kept = document.body.firstElementChild.cloneNode(true);
        document.body.innerHTML = '';
        await clock.advance(298_000);
        document.body.append(kept);
        await clock.advance(1000);

        return { digits, later: read(), asked: asked.length };
    },

    async screen() {
        await mount(true);
        const box = document.querySelector('input');
        const on = [box.checked, locks];
        box.click();
        await clock.advance(0);
        const off = [box.checked, locks];
        box.click();
        await clock.advance(0);
        const again = [box.checked, locks];
        document.body.innerHTML = '';
        await clock.advance(0);
        const before = asked.length;
        tell({ type: 'stopwatch', stopwatchId: 'one', goesOnAs: null });
        await clock.advance(60000);

        return { on, off, again, left: locks, asked: asked.length - before, visited };
    },
};

const answers = [];

for (const name of JSON.parse(readFileSync(0, 'utf8'))) {
    try {
        const facts = await scenarios[name]();
        if (clock.errors.length > 0) {
            throw clock.errors[0];
        }
        answers.push(facts);
    } catch (error) {
        answers.push({ crashed: `${error?.stack ?? error}` });
    }
}

process.stdout.write(JSON.stringify(answers));
process.exit(0);
