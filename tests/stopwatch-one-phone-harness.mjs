// One phone on the table (docs/features/stopwatch.md "One phone stays as it is") for tests/Controller/Stopwatch/StopwatchOnePhoneTest.php: the
// real page with every stopwatch script it names, the real Stimulus in jsdom, virtual time. {page, address, phoneMs, storage, steps} comes on stdin;
// printed is what the phone sent, to the letter, what it kept, what it told the lock screen and what it showed after each step.

import { readFileSync } from 'node:fs';
import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';
import { createVirtualClock, installVirtualClock } from './harness-clock.mjs';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulus = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;
const STAND_INS = {
    '@hotwired/turbo': 'export const visit = (url, options = {}) => { globalThis.visits.push([url, options]); }; export const connectStreamSource = () => {}; export const disconnectStreamSource = () => {};',
    bootstrap: `export class Modal {
        constructor(element) { this.element = element; }
        static getOrCreateInstance(element) { return new Modal(element); }
        static getInstance() { return null; }
        show() { throw new Error('Nothing else runs: nobody is asked'); }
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

const { page, address, phoneMs, storage, steps } = JSON.parse(readFileSync(0, 'utf8'));
const clock = createVirtualClock(phoneMs);
const { window } = new JSDOM('<!doctype html><html lang="en"><body></body></html>', { url: `https://example.test${address}`, pretendToBeVisual: true });
installVirtualClock(clock, [window]);

for (const name of ['window', 'document', 'localStorage', 'sessionStorage', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'MouseEvent', 'KeyboardEvent', 'history', 'DOMParser']) {
    Object.defineProperty(globalThis, name, { value: name === 'window' ? window : window[name], configurable: true, writable: true });
}

const device = { onLine: true, language: 'en-GB', userAgent: 'test' };
Object.defineProperty(window, 'navigator', { value: device, configurable: true });
Object.defineProperty(globalThis, 'navigator', { value: device, configurable: true });
let visibility = 'visible';
Object.defineProperty(window.document, 'visibilityState', { configurable: true, get: () => visibility });

// Five pictures a second are enough to read the digits, and a page nobody sees draws none
let waiting = [];
const draw = (callback) => (visibility === 'visible' ? clock.setTimeout(() => callback(clock.now()), 200) : waiting.push(callback));
globalThis.requestAnimationFrame = window.requestAnimationFrame = draw;

// The same ids every time
let drawn = 0;
const random = { getRandomValues: (bytes) => bytes.map((_, at) => { bytes[at] = (drawn += 37) % 256; return bytes[at]; }) };
Object.defineProperty(globalThis, 'crypto', { value: random, configurable: true });
Object.defineProperty(window, 'crypto', { value: random, configurable: true });

const requests = [];
// With the same clock switched on the page also asks whether somebody has joined (stopwatch_first_join_controller.js). Counted apart: it
// is no tap, and nothing else may be different
const asked = [];
const told = [];
const shown = [];
const errors = [];
globalThis.visits = [];
window.confirm = () => true;

// Everything that leaves the phone, whoever sends it
globalThis.fetch = window.fetch = async (url, { method = 'GET', headers = {}, body = null, credentials = null, redirect = null } = {}) => {
    if (!device.onLine) {
        throw new TypeError('Failed to fetch');
    }

    if (method === 'GET' && /^\/api\/stopwatch\/[0-9a-f-]{36}\/clock$/.test(String(url))) {
        asked.push(String(url));
        const answer = { stopwatchId: String(url).split('/')[3], isShared: false, serverNowMs: clock.now() };

        return { status: 200, ok: true, type: 'basic', json: async () => answer, text: async () => '' };
    }

    requests.push({ at: clock.now(), method, url: String(url), headers, body, credentials, redirect });

    return { status: 200, ok: true, type: 'basic', json: async () => ({ ok: true }), text: async () => '' };
};
device.sendBeacon = (url) => { requests.push({ at: clock.now(), method: 'BEACON', url: String(url) }); return true; };
globalThis.EventSource = window.EventSource = class { constructor(url) { requests.push({ at: clock.now(), method: 'LISTEN', url: String(url) }); } close() {} addEventListener() {} };

window.document.addEventListener('stopwatch:changed', ({ detail }) => told.push({ ...detail, at: undefined, ms: detail.at }));
Object.entries(storage).forEach(([key, value]) => window.localStorage.setItem(key, value));

const { Application } = await import('@hotwired/stimulus');
const holder = window.document.createElement('div');
holder.innerHTML = page;
const names = new Set([holder, ...holder.querySelectorAll('[data-controller]')].flatMap((element) => (element.dataset.controller ?? '').split(/\s+/)).filter((name) => name.startsWith('stopwatch')));
const application = new Application(window.document.documentElement);
application.handleError = (error) => errors.push(String(error?.stack ?? error));

for (const name of names) {
    application.register(name, (await import(`../assets/controllers/${name.replaceAll('-', '_')}_controller.js`)).default);
}

window.document.body.append(...holder.childNodes);
await application.start();
await clock.advance(20);

const element = (selector) => {
    const found = window.document.querySelector(selector);

    if (found === null || found.closest('.d-none') !== null) {
        throw new Error(`Not there to tap: ${selector}`);
    }

    return found;
};
const digits = () => ['hours', 'minutes', 'seconds'].map((name) => window.document.querySelector(`[data-stopwatch-target="${name}"]`).textContent).join(':');

const does = {
    wait: () => {},
    tap: (selector) => element(selector).click(),
    signal: (isThere) => {
        device.onLine = isThere;
        window.dispatchEvent(new window.Event(isThere ? 'online' : 'offline'));
    },
    look: (isSeen) => {
        visibility = isSeen ? 'visible' : 'hidden';
        waiting.splice(0).forEach(draw);
        window.document.dispatchEvent(new window.Event('visibilitychange'));
    },
    name: (name) => {
        const field = window.document.querySelector('[data-stopwatch-target="nameInput"]');
        field.value = name;
        field.dispatchEvent(new window.Event('blur'));
    },
};

for (const [does_, what, waitMs] of steps) {
    does[does_](what);
    await clock.advance(waitMs);
    shown.push(digits());
}

if (errors.length > 0) {
    throw new Error(errors[0]);
}

console.log(JSON.stringify({
    phoneMs: clock.now(),
    requests,
    asked: asked.length,
    told,
    shown,
    visits: globalThis.visits,
    address: window.location.pathname + window.location.search,
    storage: Object.fromEntries(Object.keys(window.localStorage).sort().map((key) => [key, window.localStorage.getItem(key)])),
}));
process.exit(0);
