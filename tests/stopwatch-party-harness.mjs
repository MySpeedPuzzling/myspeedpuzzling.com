// The page of a stopwatch where everybody has their own time, for tests/StopwatchPartyScriptTest.php: the real controllers of the clock, of
// the list under it, of "Ida is done" and of the code (with the real @hotwired/stimulus) in jsdom. Time is virtual (harness-clock.mjs),
// Turbo's visit() only notes the address, a frame only counts how often it is drawn again. Prints {scenario: "ok" | error} as JSON.
//
// By hand: echo '[]' | node tests/stopwatch-party-harness.mjs (all), or '["countdown"]'

import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';
import { createVirtualClock, installVirtualClock } from './harness-clock.mjs';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;
const STAND_INS = {
    '@hotwired/turbo': 'export const visit = (url, options) => { globalThis.visits.push(url); }; export const connectStreamSource = () => {}; export const disconnectStreamSource = () => {};',
    bootstrap: 'export class Modal { static getOrCreateInstance() { return new Modal(); } static getInstance() { return null; } show() {} hide() {} dispose() {} }',
};

registerHooks({
    resolve(specifier, context, nextResolve) {
        if (specifier === '@hotwired/stimulus') {
            return { url: stimulusUrl, format: 'module', shortCircuit: true };
        }

        return STAND_INS[specifier] ? { url: `stand-in:${specifier}`, format: 'module', shortCircuit: true } : nextResolve(specifier, context);
    },
    load(url, context, nextLoad) {
        return url.startsWith('stand-in:') ? { format: 'module', source: STAND_INS[url.slice(9)], shortCircuit: true } : nextLoad(url, context);
    },
});

const T0 = Date.parse('2027-01-02T10:00:00Z');
const SHARED = '019b2a00-0000-7000-8000-000000000001';
const MINE = '019b2a00-0000-7000-8000-000000000002';
const NEXT = '019b2a00-0000-7000-8000-000000000003';
const IDA = '019b2a00-0000-7000-8000-0000000000aa';

const clock = createVirtualClock(T0);
const { window } = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://msp.test/en/stopwatch', pretendToBeVisual: true });
installVirtualClock(clock, [window]);
const device = { userAgent: 'Firefox', onLine: true, language: 'en-GB' };
Object.defineProperty(window, 'navigator', { value: device, configurable: true });
Object.defineProperty(globalThis, 'navigator', { value: device, configurable: true });
for (const name of ['document', 'localStorage', 'sessionStorage', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'MouseEvent', 'KeyboardEvent', 'history']) {
    Object.defineProperty(globalThis, name, { value: window[name], configurable: true, writable: true });
}
globalThis.window = window;
globalThis.visits = [];
let drawn = 0;
window.customElements.define('turbo-frame', class extends window.HTMLElement {
    reload() { drawn++; }
});
let submitted = 0;
window.confirm = () => true;
window.HTMLFormElement.prototype.requestSubmit = () => { submitted++; };

const { Application } = await import('@hotwired/stimulus');
const application = Application.start(document.documentElement);
for (const [name, file] of [['stopwatch', 'stopwatch'], ['stopwatch-party', 'stopwatch_party'], ['stopwatch-person-done', 'stopwatch_person_done'], ['stopwatch-code', 'stopwatch_code']]) {
    application.register(name, (await import(`../assets/controllers/${file}_controller.js`)).default);
}
const { carryStart, readAnchor, stopwatchOutbox, doneOutbox } = await import('../assets/stopwatch_sync.js');

// --- The server ---

let sent = [];
let party = {};
let answers = {};
window.fetch = async (url, options = {}) => {
    const isAsking = url.startsWith('/ask');
    if (!isAsking) {
        sent.push([url, options.body ? JSON.parse(options.body) : null]);
    }
    const status = isAsking ? (party === 404 ? 404 : 200) : answers[url] ?? 200;
    await new Promise((resolve) => setTimeout(resolve, 50));

    if (status === 0) {
        throw new TypeError('no network');
    }

    return { status, ok: status === 200, json: async () => (isAsking ? { stopwatchId: SHARED, startsAtMs: null, ownStopwatchId: SHARED, mark: 'a', serverNowMs: Date.now(), ...party } : { ok: true }) };
};

// What the card on the lock screen hears of
let told = [];
let toldByThePage = [];
document.addEventListener('stopwatch:changed', (event) => {
    told.push([event.detail.cause, event.detail.stopwatchId, (clock.now() - began) / 1000, event.detail.state?.lastStartAt ?? null]);
    event.preventDefault();
});
let began = 0;

// --- The page ---

const find = (selector) => document.querySelector(selector);
const shows = (selector) => !find(selector).classList.contains('d-none');
const clockShows = () => ['hours', 'minutes', 'seconds'].map((name) => find(`[data-stopwatch-target="${name}"]`).textContent).join(':');
const counts = () => (find('#timer').classList.contains('is-counting-down') ? find('#countdown').textContent : null);

async function page({ own = SHARED, status = 'not_started', startedAt = null, totalMs = 0, laps = startedAt === null ? 0 : 1, countdown = 4, beginsIn = 0, runsFor = null, showsTime = false } = {}) {
    document.body.innerHTML = '';
    await clock.advance(0);
    document.body.innerHTML = `<div data-controller="stopwatch" data-stopwatch-status-value="${status}" data-stopwatch-stopwatch-id-value="${own}" data-stopwatch-total-milliseconds-value="${totalMs}"
        data-stopwatch-last-start-value="${startedAt === null ? '' : new Date(startedAt).toISOString()}" data-stopwatch-server-now-value="${new Date(clock.now()).toISOString()}" data-stopwatch-lap-count-value="${laps}"
        data-stopwatch-finish-url-template-value="/en/save-stopwatch/__STOPWATCH_ID__" data-stopwatch-reset-url-value="/en/stopwatch" data-stopwatch-page-url-template-value="/en/stopwatch/__STOPWATCH_ID__"
        data-stopwatch-label-needs-connection-value="Needs the connection" data-stopwatch-countdown-value="${countdown}">
        <div id="timer" data-stopwatch-target="timer"><b id="countdown" data-stopwatch-target="countdown" data-get-ready="Get ready"></b>
            <span data-stopwatch-target="hours">00</span><span data-stopwatch-target="minutes">00</span><span data-stopwatch-target="seconds">00</span></div>
        <button id="start" data-stopwatch-target="startBtn" data-action="stopwatch#start"></button>
        <button id="stop" data-stopwatch-target="pauseBtn" data-action="stopwatch#pause"><span data-alone-words="Stop">I’m done</span></button>
        <button id="reset" data-action="stopwatch#reset" data-stopwatch-confirm-param="The others go on?" data-alone-question="Reset?"></button>
        <p id="ready" data-stopwatch-target="getReady"></p>
        <button id="continue" data-stopwatch-target="resumeBtn" data-action="stopwatch#resume"></button>
        <div class="d-none" id="note" data-stopwatch-target="syncStatus"><span data-stopwatch-target="syncText"></span></div>
        <div data-controller="stopwatch-party" data-stopwatch-party-own-value="${own}" data-stopwatch-party-id-value="${SHARED}" data-stopwatch-party-ask-url-value="/ask" data-page-url="/en/stopwatch/__STOPWATCH_ID__" data-action="stopwatch-party:over->stopwatch#partyIsOver stopwatch-party:gone->stopwatch#partyIsGone">
            <turbo-frame id="stopwatch-party"><div id="list" data-stopwatch-party-target="list" data-mark="a" data-begins-in="${beginsIn}">
                ${runsFor === null ? '' : `<p id="ida" data-controller="stopwatch-person-done" data-stopwatch-person-done-url-value="/done" data-stopwatch-person-done-person-value="${IDA}" data-stopwatch-person-done-runs-for-value="${runsFor}" data-stopwatch-person-done-shows-time-value="${showsTime}">
                    <span id="is-done" class="d-none" data-stopwatch-person-done-target="done"><span id="her-time" data-stopwatch-person-done-target="time"></span></span><button id="undo" class="d-none" data-stopwatch-person-done-target="done" data-action="stopwatch-person-done#undo"></button>
                    <button id="done" data-stopwatch-person-done-target="button" data-action="stopwatch-person-done#done"></button></p>`}
            </div></turbo-frame>
        </div>
        <div id="code" data-stopwatch-target="code"><div data-controller="stopwatch-code"><form data-stopwatch-code-target="form" data-action="turbo:submit-end->stopwatch-code#answered">
            <turbo-frame data-stopwatch-code-target="frame"></turbo-frame><button id="show-code" data-stopwatch-code-target="button"></button></form></div></div>
        <p id="mistake" class="d-none" data-stopwatch-target="mistake"><button id="zero" data-action="stopwatch#everybodyBackToZero" data-stopwatch-too-late-param="Too late"></button></p>
    </div>`;
    began = clock.now();
    drawn = 0;
    submitted = 0;
    told = [];
    sent = [];
    await clock.advance(200);
    toldByThePage = told.map(([cause, id]) => [cause, id]);
}

const message = (detail) => document.dispatchEvent(new CustomEvent('mercure:message', { detail }));

let isLocked = false;
Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => (isLocked ? 'hidden' : 'visible') });
const locked = async (is) => {
    isLocked = is;
    document.dispatchEvent(new window.Event('visibilitychange'));
    await clock.advance(20);
};
const heard = () => told.map(([cause, id]) => [cause, id]);
// Locked in the four seconds: the clock begins while nobody sees the page
async function beginsWhileLocked() {
    await page();
    told = [];
    find('#start').click();
    await clock.advance(1500);
    await locked(true);
    await clock.advance(10_000);
    assert.deepEqual(heard(), [], 'behind a locked screen nobody hears it');
}

const scenarios = {
    // The lock screen hears of it at the first look at the phone, and only then: a card swiped away stays away
    async lockedAtTheBegin() {
        await beginsWhileLocked();
        document.dispatchEvent(new CustomEvent('live-card:ready'));
        assert.deepEqual(heard(), [], 'not as an opened page either');
        await locked(false);
        assert.deepEqual(told.map(([cause, id, , at]) => [cause, id, at]), [['started', SHARED, began + 4200]]);
        assert.equal(clockShows(), '00:00:07');
        await locked(true);
        await clock.advance(60_000);
        await locked(false);
        assert.equal(told.length, 1, 'once');
    },

    async stoppedWhileLocked() {
        await beginsWhileLocked();
        find('#stop').click();
        await locked(false);
        assert.deepEqual(heard(), [['stopped', SHARED]]);
    },

    async backToZeroWhileLocked() {
        await beginsWhileLocked();
        party = 404;
        message({ type: 'stopwatch', stopwatchId: SHARED, goesOnAs: NEXT });
        await clock.advance(1000);
        await locked(false);
        assert.deepEqual(heard(), [['over', SHARED]]);
    },

    async leftWhileLocked() {
        await beginsWhileLocked();
        document.body.innerHTML = '';
        await clock.advance(0);
        await locked(false);
        assert.deepEqual(heard(), []);
    },

    // The page that waited for the start leads here (stopwatch_waiting_controller.js)
    async cameFromTheWaitingPage() {
        carryStart(sessionStorage, MINE);
        party = { ownStopwatchId: MINE };
        const runs = { own: MINE, status: 'running', startedAt: clock.now() - 30_000, countdown: 0 };
        await page(runs);
        assert.deepEqual(toldByThePage, [['started', MINE]]);
        await page(runs);
        assert.deepEqual(toldByThePage, [['opened', MINE]], 'Back or a reload says it no more');

        carryStart(sessionStorage, MINE);
        await page({ ...runs, own: SHARED });
        await page(runs);
        assert.deepEqual(toldByThePage, [['opened', MINE]], 'another page came between');

        carryStart(sessionStorage, MINE);
        await page({ own: MINE, status: 'paused', totalMs: 60_000, laps: 1, countdown: 0 });
        assert.deepEqual(toldByThePage, [['opened', MINE]], 'stopped meanwhile');

        localStorage.clear();
        carryStart(sessionStorage, MINE);
        isLocked = true;
        await page(runs);
        assert.deepEqual(toldByThePage, []);
        told = [];
        await locked(false);
        assert.deepEqual(heard(), [['started', MINE]]);
    },

    // The tap is the start less four seconds. Until then there is no clock: nothing to stop, and the lock screen is not told
    async countdown() {
        await page();
        assert.equal(submitted, 1, 'the code is asked for by itself');
        told = [];
        began = clock.now();
        find('#start').click();
        find('#start').click();
        document.dispatchEvent(new KeyboardEvent('keydown', { key: ' ', bubbles: true }));

        const seen = [];
        for (let step = 0; step < 4; step++) {
            await clock.advance(step === 0 ? 500 : 1000);
            seen.push([counts(), clockShows(), shows('#ready'), shows('#stop')]);
        }
        assert.deepEqual(seen, [['Get ready', '00:00:00', true, false], ['3', '00:00:00', true, false], ['2', '00:00:00', true, false], ['1', '00:00:00', true, false]]);
        assert.equal(find('#code'), null, 'the code is over with the start');
        assert.deepEqual(told, []);
        assert.equal(shows('#mistake'), false);

        await clock.advance(1600);
        assert.deepEqual([counts(), clockShows(), shows('#ready'), shows('#stop'), shows('#mistake')], [null, '00:00:01', false, true, true]);
        assert.deepEqual(told, [['started', SHARED, 4, began + 4000]], 'told once, when it begins');
        assert.deepEqual(sent, [['/api/stopwatch/start', { stopwatchId: SHARED, puzzleId: null, tappedMsAgo: 0 }]], 'the same request as any Start');
        assert.equal(readAnchor(localStorage, SHARED).lastStartAt, began + 4000);

        await clock.advance(60_000);
        assert.equal(shows('#mistake'), false, 'after a minute it is too late');
        find('#stop').click();
        assert.equal(told.at(-1)[0], 'stopped');
    },

    // Alone nothing is counted down
    async alone() {
        await page({ countdown: 0 });
        told = [];
        began = clock.now();
        find('#start').click();
        assert.deepEqual([counts(), shows('#stop')], [null, true]);
        assert.deepEqual(told, [['started', SHARED, 0, began]]);
        assert.equal('lead' in (stopwatchOutbox().items()[0] ?? {}), false);
    },

    // Who joined comes to the page while it is counted down
    async openedInTheCountdown() {
        party = { ownStopwatchId: MINE };
        await page({ own: MINE, status: 'running', startedAt: clock.now() + 2500, countdown: 0, beginsIn: 2500 });
        assert.deepEqual([counts(), shows('#stop'), told], ['3', false, []]);
        await clock.advance(2400);
        assert.deepEqual([counts(), shows('#stop')], [null, true]);
        assert.deepEqual(told.map(([cause, id]) => [cause, id]), [['started', MINE]]);
        assert.equal(drawn, 1, '"Everybody starts together" goes');
    },

    // Somebody else stopped: the list is drawn again, this clock and its card hear nothing
    async somebodyIsDone() {
        party = { ownStopwatchId: MINE };
        await page({ own: MINE, status: 'running', startedAt: clock.now() - 60_000 });
        told = [];
        party = { ownStopwatchId: MINE, mark: 'b' };
        message({ type: 'stopwatch', stopwatchId: NEXT });
        await clock.advance(200);
        assert.equal(drawn, 0, 'another stopwatch');
        message({ type: 'stopwatch', stopwatchId: SHARED });
        await clock.advance(200);
        assert.equal(drawn, 1);
        find('#list').dataset.mark = 'b';
        await clock.advance(120_000);
        assert.deepEqual([drawn, told, visits, shows('#stop')], [1, [], [], true]);
        assert.equal(readAnchor(localStorage, MINE).status, 'running');
    },

    // The list ended or this player was taken off: their own clock goes on
    async listIsGone() {
        party = { ownStopwatchId: MINE };
        await page({ own: MINE, status: 'running', startedAt: clock.now() - 60_000 });
        told = [];
        party = 404;
        message({ type: 'stopwatch', stopwatchId: SHARED });
        await clock.advance(2000);
        assert.deepEqual([find('#list'), told, visits, shows('#stop')], [null, [], [], true]);
    },

    // Back to 0:00 on the owner's phone: this part is over, and its player waits again
    async everybodyIsBack() {
        party = { ownStopwatchId: MINE };
        await page({ own: MINE, status: 'running', startedAt: clock.now() - 20_000 });
        told = [];
        party = { stopwatchId: NEXT, ownStopwatchId: null };
        message({ type: 'stopwatch', stopwatchId: SHARED, goesOnAs: NEXT });
        await clock.advance(1000);
        assert.deepEqual(told.map(([cause, id]) => [cause, id]), [['over', MINE]]);
        assert.deepEqual(visits, [`/en/stopwatch/${NEXT}`]);
        assert.equal(readAnchor(localStorage, MINE), null);
    },

    // The same on the owner's phone: only once the server did it
    async backToZero() {
        await page({ status: 'running', startedAt: clock.now() - 10_000 });
        told = [];
        const address = `/api/stopwatch/${SHARED}/back-to-zero`;

        for (const [status, words] of [[409, 'Too late'], [500, 'Needs the connection'], [0, 'Needs the connection']]) {
            answers[address] = status;
            find('#zero').click();
            await clock.advance(200);
            assert.equal(find('#note').textContent.trim(), words, String(status));
        }
        const tried = sent.map(([, body]) => body.newStopwatchId);
        assert.notEqual(tried[1], tried[0], 'refused is answered');
        assert.equal(tried[2], tried[1], 'no answer: it may have done it');
        assert.deepEqual([told, visits, stopwatchOutbox().items()], [[], [], []], 'nothing is kept for later');

        answers = {};
        find('#zero').click();
        await clock.advance(200);
        const { newStopwatchId } = sent.at(-1)[1];
        assert.equal(newStopwatchId, tried[1]);
        assert.deepEqual([told.map(([cause, id]) => [cause, id]), visits], [[['over', SHARED]], [`/en/stopwatch/${newStopwatchId}`]]);
    },

    // The server did it and the answer got lost: the question for the others says that the old one is gone
    async backToZeroWithoutAnAnswer() {
        await page({ status: 'running', startedAt: clock.now() - 10_000 });
        told = [];
        answers[`/api/stopwatch/${SHARED}/back-to-zero`] = 0;
        find('#zero').click();
        await clock.advance(200);
        party = 404;
        message({ type: 'stopwatch', stopwatchId: SHARED, goesOnAs: NEXT });
        await clock.advance(1000);
        assert.deepEqual([told.map(([cause, id]) => [cause, id]), visits], [[['over', SHARED]], [`/en/stopwatch/${sent.at(-1)[1].newStopwatchId}`]]);
    },

    // The owner's own clock is gone with it (deleted on another device): no clock runs on for nothing
    async ownersIsGone() {
        await page({ status: 'running', startedAt: clock.now() - 60_000 });
        told = [];
        party = 404;
        message({ type: 'stopwatch', stopwatchId: SHARED });
        await clock.advance(120_000);
        assert.deepEqual([told.map(([cause, id]) => [cause, id]), visits], [[['over', SHARED]], [`/en/stopwatch/${SHARED}`]]);
        assert.equal(readAnchor(localStorage, SHARED), null);
    },

    // Reset without a connection: the fresh stopwatch on this page is the player's own
    async freshWithoutAConnection() {
        await page({ status: 'paused', totalMs: 60_000, laps: 1, runsFor: 60_000 });
        assert.equal(find('#stop').textContent, 'I’m done');
        device.onLine = false;
        answers[`/api/stopwatch/${SHARED}/reset`] = 0;
        answers['/api/stopwatch/start'] = 0;
        find('#reset').click();
        await clock.advance(200);
        assert.deepEqual([find('#list'), find('#code'), find('#mistake'), find('#stop').textContent, find('#reset').getAttribute('data-stopwatch-confirm-param')], [null, null, null, 'Stop', 'Reset?']);
        told = [];
        began = clock.now();
        find('#start').click();
        assert.deepEqual([counts(), shows('#stop'), told.map(([cause, , at]) => [cause, at])], [null, true, [['started', 0]]], 'it starts at the tap');
        assert.equal('lead' in stopwatchOutbox().items().at(-1), false);
        device.onLine = true;
        answers = {};
        await clock.advance(120_000);
        assert.deepEqual([stopwatchOutbox().items(), visits], [[], []]);
    },

    // Back shows the line of five minutes ago, a line drawn anew has its own number
    async idaAfterBack() {
        await page({ status: 'running', startedAt: clock.now() - 60_000, runsFor: 60_000 });
        const kept = find('#ida').cloneNode(true);
        find('#ida').remove();
        await clock.advance(300_000);
        find('#list').append(kept);
        await clock.advance(0);
        find('#done').click();
        await clock.advance(200);
        assert.deepEqual(sent.at(-1), ['/done', { doneAfterMs: 360_200 }]);

        find('#undo').click();
        await clock.advance(200);
        const ida = find('#ida');
        ida.setAttribute('data-stopwatch-person-done-runs-for-value', '500000');
        ida.removeAttribute('data-began-for');
        ida.removeAttribute('data-began-at');
        await clock.advance(1000);
        find('#done').click();
        await clock.advance(200);
        assert.deepEqual(sent.at(-1), ['/done', { doneAfterMs: 501_000 }]);
    },

    // "Ida is done": the moment of the tap since the common start, and nothing about the own clock
    async idaIsDone() {
        await page({ status: 'running', startedAt: clock.now() - 60_000, runsFor: 60_000, showsTime: true });
        told = [];
        await clock.advance(4800);
        answers['/done'] = 503;
        find('#done').click();
        assert.deepEqual([shows('#is-done'), shows('#done'), find('#her-time').textContent], [true, false, '1:05']);
        await clock.advance(300);
        // Drawn again before it is sent: the tap is newer
        find('#is-done').classList.add('d-none');
        find('#ida').replaceWith(find('#ida').cloneNode(true));
        await clock.advance(0);
        assert.equal(shows('#is-done'), true);
        answers = {};
        await clock.advance(5000);
        assert.deepEqual(sent.at(-1), ['/done', { doneAfterMs: 65_000 }], 'the moment of the tap, whenever it is sent');
        assert.equal(drawn, 1, 'the list comes again once the server has it');

        answers['/done'] = 404;
        find('#undo').click();
        assert.equal(shows('#done'), true);
        await clock.advance(1000);
        assert.deepEqual(sent.at(-1), ['/done', { doneAfterMs: null }]);
        assert.deepEqual([drawn, doneOutbox().items(), told], [2, [], []], 'refused: the list shows what is true');
        assert.equal(readAnchor(localStorage, SHARED).status, 'running', 'her time is nothing about this clock');
    },

    // Offline at the start: nobody can be done before the server knows it
    async doneWaitsForTheStart() {
        await page({ runsFor: -1, showsTime: false });
        answers['/api/stopwatch/start'] = 503;
        find('#start').click();
        await clock.advance(6000);
        find('#done').click();
        await clock.advance(3000);
        assert.equal(sent.some(([url]) => url === '/done'), false);
        answers = {};
        await clock.advance(90_000);
        assert.deepEqual([sent.at(-2)[0], sent.at(-1)[0]], ['/api/stopwatch/start', '/done']);
    },

    async code() {
        await page();
        const answer = async (success) => {
            find('#code form').dispatchEvent(new CustomEvent('turbo:submit-end', { bubbles: true, detail: { success } }));
            await clock.advance(0);
        };
        assert.deepEqual([submitted, shows('#show-code')], [1, false]);
        await answer(false);
        assert.equal(shows('#show-code'), true, 'it did not come: the button');
        await clock.advance(60_000);
        await answer(true);
        assert.deepEqual([submitted, shows('#show-code')], [2, false]);
        await clock.advance(19 * 60_000);
        assert.equal(submitted, 2);
        await clock.advance(3 * 60_000);
        assert.equal(submitted, 3, 'before the half hour is over');

        // The session ended: the sign-in page with a 200
        const signInPage = async (submitter) => {
            find('#code form').dispatchEvent(new CustomEvent('turbo:submit-end', { bubbles: true, detail: { success: true, fetchResponse: { redirected: true }, formSubmission: { submitter } } }));
            const missing = new CustomEvent('turbo:frame-missing', { bubbles: true, cancelable: true });
            find('#code turbo-frame').dispatchEvent(missing);
            await clock.advance(0);

            return [missing.defaultPrevented, shows('#show-code'), visits.length];
        };
        assert.deepEqual(await signInPage(undefined), [true, true, 0], 'quiet by itself');
        assert.deepEqual(await signInPage(find('#show-code')), [true, true, 1], 'a tap leads to the sign-in');

        // An old token is refused, and its answer empties the place
        const frame = find('#code turbo-frame');
        frame.innerHTML = '<i></i>';
        find('#show-code').classList.add('d-none');
        await answer(false);
        assert.equal(shows('#show-code'), false, 'the one that is shown is still good');
        frame.innerHTML = '';
        frame.dispatchEvent(new CustomEvent('turbo:frame-render', { bubbles: true }));
        assert.equal(shows('#show-code'), true);
    },
};

const names = JSON.parse(readFileSync(0, 'utf8'));
const results = {};

for (const name of names.length > 0 ? names : Object.keys(scenarios)) {
    try {
        document.body.innerHTML = '';
        party = {};
        answers = {};
        // The outboxes live as long as the document: what the scenario before left on its way is let through first
        await clock.advance(1000);
        clock.reset(T0);
        localStorage.clear();
        isLocked = false;
        globalThis.visits = [];
        await scenarios[name]();
        if (clock.errors.length > 0) {
            throw clock.errors[0];
        }
        results[name] = 'ok';
    } catch (error) {
        results[name] = `${error?.stack ?? error}`.slice(0, 1500);
    }
}

process.stdout.write(JSON.stringify(results));
process.exit(0);
