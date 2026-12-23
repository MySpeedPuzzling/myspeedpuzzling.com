// The page of a solve recorded in advance: the page the server made (on stdin) in jsdom, its real Stimulus controller, its
// real outboxes (in memory) and a small server - for tests/OnlineAdvance/AdvancePageScriptTest.php. Prints {scenario: 'ok' |
// why not} as JSON. Only the camera and the picture grabber are stand-ins.

import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';
import { createVirtualClock } from './harness-clock.mjs';

const require = createRequire(import.meta.url);
const { JSDOM, VirtualConsole } = require('jsdom');
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;

registerHooks({
    resolve(specifier, context, nextResolve) {
        return specifier === '@hotwired/stimulus' ? { url: stimulusUrl, format: 'module', shortCircuit: true } : nextResolve(specifier, context);
    },
});

const html = readFileSync(0, 'utf8');
const T0 = Date.UTC(2026, 9, 1, 10, 0, 0);
const MINUTE = 60_000;
const LIMIT = 120 * MINUTE;
// Half an hour on the phone; how long makes no difference to the page (the server decides when another try may be given)
const OFFLINE = 20_000;
const clock = createVirtualClock(T0);
const performanceNow = () => clock.now() - T0;
// Minutes that pass without firing the page's timers one by one (it draws ten times a second): added to Date.now only
let skippedMs = 0;
Date.now = () => clock.now() + skippedMs;
Object.assign(globalThis, {
    setTimeout: clock.setTimeout, clearTimeout: clock.clearTimeout, setInterval: clock.setInterval, clearInterval: clock.clearTimeout,
    requestAnimationFrame: clock.requestAnimationFrame, cancelAnimationFrame: clock.cancelAnimationFrame,
});
Object.defineProperty(globalThis, 'performance', { value: { now: performanceNow, timeOrigin: T0 }, configurable: true });

// What a listener threw: jsdom tells it here only
const thrown = [];
const virtualConsole = new VirtualConsole();
virtualConsole.on('jsdomError', (error) => {
    if (error.type === 'unhandled-exception') thrown.push(String(error.cause?.stack ?? error));
});
const { window } = new JSDOM('<body></body>', { url: 'https://msp.test/en/compete/x/advance/r', virtualConsole });

for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

Object.assign(window, { setTimeout: clock.setTimeout, clearTimeout: clock.clearTimeout, setInterval: clock.setInterval, clearInterval: clock.clearTimeout, scrollTo() {} });
URL.createObjectURL = () => 'blob:picture';
URL.revokeObjectURL = () => {};

const { Application } = await import(stimulusUrl);
const { default: AdvanceRunController } = await import('../assets/controllers/advance_run_controller.js');

/** The server as far as the page sees it: the runs of one person, the newest first */
function createServer(runs) {
    const server = { runs, offline: false, calls: [], events: new Map() };
    const state = () => {
        const [newest] = server.runs;
        const view = newest === undefined ? null : { ...newest, anotherTry: newest.anotherTry === true };

        if (view !== null && view.status === 'prepared') {
            view.consent = [...server.events.values()].some((event) => event.type === 'consent.given' && event.runId === view.id);
        }

        return {
            serverNowMs: clock.now(), round: { id: 'round', name: 'Round 1', minutesLimit: 120, startsAtMs: T0 + 1e9 }, problem: null, from: null,
            frameEveryMs: 10000, asksFirstTry: server.asksFirstTry === true, run: view, goneRuns: server.runs.slice(1).map((one) => one.id),
        };
    };
    const refuse = (error) => [409, { error, state: state() }];
    const answers = {
        state: () => [200, state()],
        time: () => [200, { serverNowMs: clock.now() }],
        prepare() {
            if (server.runs[0]?.status !== 'prepared') server.runs.unshift(run({ id: `r${server.runs.length + 1}`, status: 'prepared' }));

            return [200, state()];
        },
        events({ runId, events }) {
            for (const event of events) server.events.set(event.id, { ...event, runId });
            const taps = [...server.events.values()].filter((event) => event.type === 'finish.button');
            const of = server.runs.find((one) => one.id === runId);
            const tap = taps.find((event) => event.runId === runId);
            if (of && tap) of.finish = { eventId: tap.id, momentMs: tap.clientMs, lastMomentMs: tap.clientMs };

            return [200, { acks: events.map((event) => event.id), refused: [] }];
        },
        media: () => [503, { error: 'later' }],
        start() {
            if (server.losesConsent) {
                // What it held (or just took) is gone: a fact of its own, not of the page
                server.losesConsent = false;
                server.events.clear();
            }
            if (!state().run.consent) return refuse('no_consent');
            Object.assign(server.runs[0], { status: 'running', startedAtMs: clock.now() + 10000, endsAtMs: clock.now() + 10000 + LIMIT });

            return [200, state()];
        },
        'first-try'({ runId, firstTry }) {
            Object.assign(server.runs.find((one) => one.id === runId), { firstTry });

            return [200, state()];
        },
        send({ runId, firstTry = null }) {
            if (server.runs[0].id !== runId) return refuse('replaced');
            if (server.runs[0].finish === null) return refuse('no_done');
            Object.assign(server.runs[0], { status: 'sent', firstTry });

            return [200, state()];
        },
    };

    globalThis.fetch = window.fetch = async (url, init = {}) => {
        const name = String(url).split('/').at(-1).split('?')[0];
        const body = init.body ? JSON.parse(init.body) : null;
        if (server.offline) throw new TypeError('Failed to fetch');
        server.calls.push(name === 'events' ? `events:${body.events.map((event) => event.type).join(',')}` : name);
        const [status, answer] = (answers[name] ?? (() => [404, { error: name }]))(body);

        return new Response(JSON.stringify(answer), { status, headers: { 'Content-Type': 'application/json' } });
    };
    server.state = state;

    return server;
}

function run(extra = {}) {
    return {
        id: 'r1', status: 'running', code: 'K7MP', codeValidUntilMs: clock.now() + LIMIT, codeValid: true, boxPicture: true, consent: true, startedAtMs: null, endsAtMs: null,
        deviceId: window.localStorage.getItem('msp-compete:device') ?? 'a', finish: null, pieces: null, measure: null, anotherTry: false, reason: null, official: false, result: null, video: null, firstTry: null, ...extra,
    };
}

const running = (extra = {}) => run({ startedAtMs: clock.now() - 10 * MINUTE, endsAtMs: clock.now() - 10 * MINUTE + LIMIT, ...extra });

async function open(runs, { remembered = {}, asksFirstTry = false } = {}) {
    for (const [id, progress] of Object.entries(remembered)) {
        window.localStorage.setItem(`msp-advance:${id}`, JSON.stringify({ taps: [], pieces: null, ...progress }));
    }

    const server = Object.assign(createServer(runs), { asksFirstTry });
    window.document.documentElement.innerHTML = new window.DOMParser().parseFromString(html, 'text/html').documentElement.innerHTML;
    const element = window.document.querySelector('[data-controller~="advance-run"]');
    element.dataset.advanceRunUrlsValue = JSON.stringify(Object.fromEntries(['state', 'time', 'prepare', 'start', 'events', 'media', 'send', 'first-try'].map((name) => [name === 'first-try' ? 'firstTry' : name, `https://msp.test/api/${name}`])));
    element.querySelector('[data-advance-run-target~="initialState"]').textContent = JSON.stringify(server.state());

    const errors = [];
    const application = new Application(window.document.documentElement);
    application.handleError = (error, message) => errors.push(`${message}: ${error?.stack ?? error}`);
    application.register('advance-run', AdvanceRunController);
    await application.start();
    await clock.advance(2000);
    const controller = application.getControllerForElementAndIdentifier(element, 'advance-run');
    assert.ok(controller, `the page starts: ${errors.join('; ')}`);
    const camera = { status: 'live', facing: 'back', stream: null, stopped: 0, async open() { this.status = 'live'; }, reopen() {}, stop() { this.stopped += 1; this.status = 'idle'; } };
    controller.camera = camera;
    controller.grabber = { still: async () => null, timelapse: async () => null };
    await clock.advance(200);

    const page = {
        server, controller, camera, errors,
        step: () => element.dataset.step,
        shows: (name) => [...element.querySelectorAll(`[data-advance-show="${name}"]`)].some((one) => one.closest('[hidden]') === null),
        button: (name) => element.querySelector(`[data-advance-button="${name}"]`),
        async tap(target) {
            (typeof target === 'string' ? element.querySelector(target) : target).click();
            await clock.advance(1500);
        },
        notice: () => controller.noticeTarget.hidden ? null : controller.noticeTarget.textContent,
        async close() {
            await application.stop();
            controller.disconnect();
            assert.deepEqual([...errors, ...thrown.splice(0)], []);
            assert.deepEqual(clock.errors.splice(0), []);
        },
    };

    return page;
}

const DONE = '[data-action*="advance-run#finish"]';
const scenarios = {
    async 'the consent of this try: given before the code, there before the start'() {
        const page = await open([]);
        assert.equal(page.step(), 'prepare');
        assert.equal(page.button('prepare').disabled, true);
        await page.tap('#advance-consent');
        await page.tap(page.button('prepare'));
        assert.equal(page.step(), 'ready');
        assert.equal(page.shows('consentAgain'), false);
        assert.equal(page.shows('earlierGone'), false);
        await page.tap(page.button('start'));
        assert.equal(page.server.runs[0].status, 'running');
        assert.ok(page.server.calls.indexOf('events:consent.given') < page.server.calls.indexOf('start'), page.server.calls.join(' '));
        await page.close();
    },

    async 'a consent lost on its way is said again by itself, then the clock starts'() {
        const page = await open([run({ status: 'prepared' })], { remembered: { r1: { consent: true } } });
        assert.equal(page.step(), 'ready');
        assert.equal(page.shows('consentAgain'), false, 'this device knows it');
        assert.equal(page.button('start').disabled, false);
        await page.tap(page.button('start'));
        assert.equal(page.server.runs[0].status, 'running');
        await page.close();
    },

    async 'a Start refused for want of the consent: the box stands there at once, with the refusal'() {
        // The page believed the server had it - or said it again itself, and that was lost too
        for (const remembered of [{ r1: { consent: true } }, {}]) {
            const page = await open([run({ status: 'prepared' })], { remembered });
            if (remembered.r1 === undefined) {
                await page.tap('#advance-consent-again');
            }
            page.server.losesConsent = true;
            await page.tap(page.button('start'));
            assert.equal(page.server.runs[0].status, 'prepared');
            assert.notEqual(page.notice(), null);
            assert.equal(page.shows('consentAgain'), true, 'at the first tap');
            assert.equal(document.querySelector('#advance-consent-again').checked, false, 'a consent is never ticked for them');
            assert.equal(page.button('start').disabled, true);
            await page.tap('#advance-consent-again');
            await page.tap(page.button('start'));
            assert.equal(page.server.runs[0].status, 'running');
            await page.close();
            window.localStorage.clear();
        }
    },

    async '"Was this your first try?": asked before the sending, never answered for them, changed afterwards'() {
        const done = () => running({ finish: { eventId: 'e', momentMs: clock.now(), lastMomentMs: clock.now() } });
        const answers = (page) => [...page.controller.element.querySelectorAll(`[data-advance-step="${page.step()}"] [data-advance-first-try]`)];
        const pressed = (page) => answers(page).map((button) => button.getAttribute('aria-pressed'));

        for (const [asks, tapped] of [[false, false], [true, false], [true, true]]) {
            const page = await open([done()], { remembered: { r1: { taps: [{ id: 'e', ms: clock.now() }] } }, asksFirstTry: asks });
            await clock.advance(15_000);
            assert.equal(page.step(), 'check');
            assert.equal(page.shows('firstTry'), asks);
            assert.deepEqual(pressed(page), ['false', 'false'], 'nothing is chosen for them');
            if (tapped) {
                await page.tap(answers(page)[1]);
                await page.tap(answers(page)[0]);
                assert.deepEqual(pressed(page), ['true', 'false']);
                assert.equal(page.server.calls.includes('first-try'), false, 'it goes with the recording');
            }
            await page.tap(page.button('send'));
            assert.equal(page.step(), 'sent');
            assert.equal(page.server.runs[0].firstTry, tapped ? true : null);
            assert.equal(page.shows('firstTry'), asks);

            if (asks) {
                await page.tap(answers(page)[1]);
                assert.equal(page.server.runs[0].firstTry, false);
                assert.deepEqual(pressed(page), ['false', 'true']);
            }

            await page.close();
            window.localStorage.clear();
        }
    },

    async 'once the result is on the profile the page says what it says - no question any more'() {
        const official = (onProfile) => running({ status: 'accepted', official: true, finish: { eventId: 'e', momentMs: 1, lastMomentMs: 1 }, firstTry: false, onProfile });
        const said = (page) => page.controller.element.querySelector('[data-advance-step="official"] [data-advance-field="onProfile"]').textContent;
        const link = (page) => page.controller.element.querySelector('[data-advance-step="official"] [data-advance-result-link]');
        const page = await open([official(null)], { asksFirstTry: true });
        assert.equal(page.step(), 'official');
        assert.deepEqual([page.shows('firstTry'), page.shows('onProfile')], [true, false], 'on its way: the answer still counts');

        // It arrives while the page is open and looked at (jsdom's is hidden)
        Object.defineProperty(window.document, 'visibilityState', { configurable: true, value: 'visible' });
        page.server.runs[0].onProfile = { says: 'first', url: '/en/result/1' };
        await clock.advance(16_000);
        assert.deepEqual([page.shows('firstTry'), page.shows('onProfile'), said(page)], [false, true, 'On your profile this result is marked as your first try.']);
        assert.deepEqual([link(page).hidden, link(page).getAttribute('href')], [false, '/en/result/1']);
        const readsThen = page.server.calls.length;
        await clock.advance(60_000);
        assert.equal(page.server.calls.length, readsThen, 'nothing more to wait for');
        await page.close();

        // It never gets there (an event that is not public yet): not asked for ever - once more when the page is shown again
        const waiting = await open([official(null)], { asksFirstTry: true });
        // The run read again - the page's clock asks for the time by itself after a skip
        const reads = () => waiting.server.calls.filter((call) => call === 'state').length;
        skippedMs = 4 * MINUTE;
        const asked = reads();
        await clock.advance(16_000);
        assert.ok(reads() > asked, 'still waited for');
        skippedMs = 5 * MINUTE;
        const given = reads();
        await clock.advance(31_000);
        assert.equal(reads(), given, 'given up');
        waiting.server.runs[0].onProfile = { says: 'not_first', url: '/en/result/1' };
        window.document.dispatchEvent(new window.Event('visibilitychange'));
        await clock.advance(1000);
        assert.deepEqual([waiting.shows('firstTry'), waiting.shows('onProfile')], [false, true]);
        delete window.document.visibilityState;
        await waiting.close();

        for (const [says, words] of [['not_first', /not marked/], ['taken', /already recorded/], ['gone', /any more/], ['refused', /couldn't be added/], ['teammates', /a teammate's profile/]]) {
            const other = await open([official({ says, url: null })], { asksFirstTry: true });
            assert.deepEqual([other.shows('firstTry'), other.shows('onProfile'), link(other).hidden], [false, true, true]);
            assert.match(said(other), words);
            await other.close();
        }
    },

    async 'where nobody knows of a consent it is asked once more - nobody is locked out, nothing starts without it'() {
        const page = await open([run({ status: 'prepared' })]);
        assert.equal(page.shows('consentAgain'), true);
        assert.equal(page.button('start').disabled, true);
        await page.tap('#advance-consent-again');
        assert.equal(page.button('start').disabled, false);
        await page.tap(page.button('start'));
        assert.equal(page.server.runs[0].status, 'running');
        await page.close();
    },

    async 'Done counts a completed tap, at its touch: a touch alone or a scroll begun on it records nothing, a keyboard counts now'() {
        const page = await open([running()]);
        const done = window.document.querySelector(DONE);
        assert.match(done.dataset.action, /pointerdown->advance-run#pressDone pointercancel->advance-run#cancelDone click->advance-run#finish/);
        const fire = (type, init = {}) => {
            const event = new window.MouseEvent(type, { bubbles: true, cancelable: true, ...init });
            Object.defineProperty(event, 'timeStamp', { value: performance.now() });
            done.dispatchEvent(event);
        };
        const taps = () => page.controller.progress.taps.map((tap) => tap.ms);

        fire('pointerdown', { button: 0 });
        await clock.advance(3000);
        fire('pointerdown', { button: 0 });
        await clock.advance(120);
        fire('pointercancel');
        await clock.advance(3000);
        assert.equal(page.step(), 'running', 'a touch or a scroll is no Done');
        assert.deepEqual(taps(), []);

        const touchedAt = performance.now();
        fire('pointerdown', { button: 0 });
        await clock.advance(180);
        fire('click', { detail: 1 });
        fire('click', { detail: 1 });
        assert.equal(page.step(), 'undo');
        assert.deepEqual(taps(), [Math.round(page.controller.clock.toServerMs(touchedAt))], 'the touch\'s moment, not the lift - and one Done');
        await page.close();

        // A keyboard (a click without a pointer): now
        window.localStorage.clear();
        const keyboard = await open([running()]);
        const keyAt = performance.now();
        window.document.querySelector(DONE).click();
        assert.equal(keyboard.step(), 'undo');
        assert.deepEqual(keyboard.controller.progress.taps.map((tap) => tap.ms), [Math.round(keyboard.controller.clock.toServerMs(keyAt))]);
        await keyboard.close();
    },

    async 'offline over the other try, Done tapped first: it is sent, and said that the organiser decides'() {
        const page = await open([running()]);
        assert.equal(page.step(), 'running');
        page.server.offline = true;
        await clock.advance(OFFLINE);
        await page.tap(DONE);
        page.server.runs[0].anotherTry = true;
        await clock.advance(20_000);
        assert.equal(page.step(), 'check');
        page.server.offline = false;
        window.dispatchEvent(new window.Event('online'));
        await clock.advance(20_000);
        assert.equal(page.step(), 'check');
        assert.equal(page.shows('stillCounts'), true);
        assert.equal(page.shows('startAgain'), true);
        assert.notEqual(page.server.runs[0].finish, null);
        await page.tap([...window.document.querySelectorAll('[data-action*="advance-run#send"]')].find((one) => one.closest('[hidden]') === null));
        assert.equal(page.step(), 'sent');
        assert.equal(page.shows('sentLate'), true);
        await page.close();
    },

    async 'offline over the other try, the word of it first: the clock runs on, Done counts'() {
        const page = await open([running()]);
        page.server.offline = true;
        await clock.advance(OFFLINE);
        page.server.runs[0].anotherTry = true;
        page.server.offline = false;
        window.dispatchEvent(new window.Event('online'));
        await clock.advance(20_000);
        assert.equal(page.step(), 'running', 'nothing is taken from them');
        assert.equal(page.shows('stillCounts'), true);
        await page.tap(DONE);
        assert.equal(page.step(), 'undo');
        await clock.advance(15_000);
        assert.equal(page.step(), 'check');
        assert.notEqual(page.server.runs[0].finish, null);
        await page.close();
    },

    async 'the new try begun on another device: the finished one counts no more, said plainly and for good'() {
        const page = await open([running()]);
        page.server.offline = true;
        await clock.advance(OFFLINE);
        await page.tap(DONE);
        page.server.runs[0].anotherTry = true;
        page.server.runs.unshift(run({ id: 'r2', status: 'prepared', deviceId: 'b' }));
        page.server.offline = false;
        window.dispatchEvent(new window.Event('online'));
        await clock.advance(20_000);
        assert.equal(page.controller.runId, 'r2');
        assert.equal(page.shows('earlierGone'), true);
        await clock.advance(OFFLINE);
        assert.equal(page.shows('earlierGone'), true);
        await page.close();
    },

    async '"Start again instead": warned before the tap, nothing to say after it'() {
        const page = await open([running({ anotherTry: true, finish: { eventId: 'e', momentMs: T0, lastMomentMs: T0 } })], { remembered: { r1: { taps: [{ id: 'e', ms: T0 }] } } });
        assert.equal(page.step(), 'check');
        await page.tap('[data-action*="advance-run#startAgain"]');
        assert.equal(page.step(), 'prepare');
        await page.tap('[data-action*="advance-run#backToSolve"]');
        assert.equal(page.step(), 'check', 'tapped by mistake: nothing is lost yet');
        await page.tap('[data-action*="advance-run#startAgain"]');
        assert.equal(page.shows('earlierLost'), true);
        await page.tap('[data-advance-step="prepare"] [data-action*="advance-run#openCamera"]');
        await page.tap('#advance-consent');
        await page.tap(page.button('prepare'));
        assert.equal(page.controller.runId, 'r2');
        assert.equal(page.shows('earlierGone'), false);
        assert.equal(window.localStorage.getItem('msp-advance:r1'), null);
        await page.close();
    },

    async 'a refused solve and its other try: the reason is there, its end was said before'() {
        const page = await open([running({ status: 'refused', reason: 'The puzzle was open.', anotherTry: true })], { remembered: { r1: { taps: [{ id: 'e', ms: T0 }] } } });
        assert.equal(page.step(), 'prepare');
        assert.equal(page.shows('reason'), true);
        assert.equal(page.shows('earlierLost'), false);
        await page.tap('#advance-consent');
        await page.tap(page.button('prepare'));
        assert.equal(page.shows('earlierGone'), false);
        await page.close();
    },

    async 'the page goes away while a step of it fails: the camera and the screen are let go'() {
        const page = await open([running()]);
        const { controller, camera } = page;
        let detached = false;
        controller.timelapse.flush = () => {
            throw new Error('the last bundle');
        };
        controller.wakeLock.detach = () => {
            detached = true;
        };
        controller.disconnect();
        assert.equal(camera.stopped, 1);
        assert.equal(detached, true);
        assert.equal(controller.events.closed, true);
        assert.equal(controller.media.closed, true);
    },
};

const results = {};

for (const [name, scenario] of Object.entries(scenarios)) {
    window.localStorage.clear();

    try {
        await scenario();
        results[name] = 'ok';
    } catch (error) {
        results[name] = String(error?.stack ?? error).slice(0, 1200);
    }

    clock.reset?.();
    skippedMs = 0;
}

process.stdout.write(JSON.stringify(results), () => process.exit(0));
