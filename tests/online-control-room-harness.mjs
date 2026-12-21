// The control room of an online round as the server rendered it (on stdin: a JSON object of pages by scenario), its real
// Stimulus controller (assets/controllers/online_control_controller.js) connected in jsdom - for
// tests/Controller/OnlineRounds/OnlineControlRoomScriptTest.php. The stopwatch's routes answer what the harness says,
// nothing else is answered (the polls and the stream stay pending). Prints what each step left on the page, as JSON.

import { readFileSync } from 'node:fs';
import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM, VirtualConsole } = require('jsdom');
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;
const bootstrapStub = 'data:text/javascript,export const Modal = { getOrCreateInstance: () => ({ show() {}, hide() {} }) };';
// The live video console (its own chunk, RealtimeKit behind it): only what the controller calls
const consoleStub = 'data:text/javascript,export class ConsoleVideo { start() {} close() {} received() {} arrange(shown) { return shown; } dropTile() {} afterGrid() {} updateTile() {} }';

registerHooks({
    resolve(specifier, context, nextResolve) {
        if (specifier === '@hotwired/stimulus') return { url: stimulusUrl, format: 'module', shortCircuit: true };
        if (specifier === 'bootstrap') return { url: bootstrapStub, format: 'module', shortCircuit: true };
        if (specifier === '../online/console_video.js') return { url: consoleStub, format: 'module', shortCircuit: true };

        return nextResolve(specifier, context);
    },
});

const pages = JSON.parse(readFileSync(0, 'utf8'));
const errors = [];
const results = {};
const { Application } = await import(stimulusUrl);
const settle = () => new Promise((resolve) => setTimeout(resolve, 5));

/**
 * One page in its own window: the controller connected, `answer(url, body)` deciding what the stopwatch's routes say
 */
async function open(html, { prepareState = null } = {}) {
    const { window } = new JSDOM(html, { url: 'https://msp.test/en/online-rounds/r/control', pretendToBeVisual: true, virtualConsole: new VirtualConsole() });

    // The page's own state changed before the controller reads it (the server's clock is the test clock, this one is not)
    if (prepareState !== null) {
        const script = window.document.querySelector('[data-online-control-target="initialState"]');
        script.textContent = JSON.stringify(prepareState(JSON.parse(script.textContent)));
    }

    for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'HTMLInputElement', 'Node', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent', 'FormData', 'getComputedStyle']) {
        globalThis[name] = name === 'window' ? window : window[name];
    }

    window.matchMedia = () => ({ matches: false, addEventListener() {}, removeEventListener() {} });
    window.confirm = () => true;
    window.HTMLElement.prototype.scrollIntoView = () => {};
    globalThis.EventSource = window.EventSource = class { addEventListener() {} removeEventListener() {} close() {} };
    window.addEventListener('error', (event) => errors.push(String(event.error ?? event.message)));

    const page = { window, posts: [], answer: () => ({ status: 500, body: {} }) };
    const room = window.document.querySelector('[data-controller~="online-control"]');
    const urls = JSON.parse(room.dataset.onlineControlUrlsValue);
    const routes = new Map([[urls.schedule, 'schedule'], [urls.cancel, 'cancel'], [urls.stop, 'stop']]);

    globalThis.fetch = window.fetch = async (url, options = {}) => {
        const route = routes.get(String(url));

        if (route === undefined) {
            return new Promise(() => {});
        }

        const body = Object.fromEntries(new URLSearchParams(String(options.body)));
        page.posts.push({ route, body });
        const { status, body: answer } = page.answer(route, body);

        return { ok: status < 300, status, type: 'basic', json: async () => answer };
    };

    const { default: OnlineControlController } = await import('../assets/controllers/online_control_controller.js');
    const application = new Application(window.document.documentElement);
    application.handleError = (error, message) => errors.push(`${message}: ${error?.stack ?? error}`);
    application.register('online-control', OnlineControlController);
    await application.start();
    await settle();

    page.room = room;
    page.controller = application.getControllerForElementAndIdentifier(room, 'online-control');
    page.state = JSON.parse(room.querySelector('[data-online-control-target="initialState"]').textContent);
    page.stop = () => application.stop();

    return page;
}

/**
 * The round's clock as the stopwatch's routes and its push say it - newer each time
 */
let asOf = 0;
function clock(page, status, startedAtMs = null, stoppedAtMs = null) {
    asOf = Math.max(asOf, page.state.asOfMs ?? 0) + 1000;

    // Both forms of the times, as RoundStopwatchState says them
    const atom = (ms) => (ms === null ? null : new Date(ms).toISOString());

    return { roundId: page.state.round.id, status, startedAt: atom(startedAtMs), stoppedAt: atom(stoppedAtMs), startedAtMs, stoppedAtMs, minutesLimit: page.state.round.minutesLimit ?? 30, asOfMs: asOf };
}

// ---------------------------------------------------------------- "Reveal … at GO" before, during and after a start

if (pages.reveal) {
    const page = await open(pages.reveal);
    const doc = page.window.document;
    const tick = doc.querySelector('#online-control-reveal');
    const shown = () => !doc.querySelector('[data-online-control-reveal]').hidden;
    const look = () => ({ shown: shown(), checked: tick.checked, disabled: tick.disabled, screen: page.room.dataset.screen });
    const startInTen = () => doc.querySelector('[data-action="online-control#startInTen"]').click();
    const cancel = () => doc.querySelector('[data-action="online-control#cancelStart"]').click();
    const startAt = () => doc.querySelector('form.online-control-start-at').dispatchEvent(new page.window.Event('submit', { bubbles: true, cancelable: true }));
    const steps = { loaded: look() };
    const lastPost = () => {
        const { route, body } = page.posts.at(-1) ?? {};

        return { route, reveal: body?.reveal ?? null, hashSent: body?.reveal_hash === tick.dataset.revealHash };
    };

    // Ticked, started: the reveal goes with the start; counting down the tick is away (and not usable)
    page.answer = (route) => (route === 'schedule' ? { status: 200, body: { stopwatch: clock(page, 'scheduled', Date.now() + 9000) } } : { status: 200, body: { stopwatch: clock(page, null) } });
    tick.checked = true;
    startInTen();
    await settle();
    steps.tickedStart = { ...look(), sent: lastPost() };

    // "Cancel the start": the tick is back exactly as before the first start
    cancel();
    await settle();
    steps.cancelled = { ...look(), sent: lastPost() };

    // A test run started without it, cancelled elsewhere (the Round Stopwatch, another tab): back by the push
    startInTen();
    await settle();
    steps.untickedStart = { ...look(), sent: lastPost() };
    page.controller.received(clock(page, null));
    await settle();
    steps.cancelledElsewhere = look();

    // "Start at" with the tick: the tick goes while the start is scheduled and comes back after its cancel
    page.answer = (route) => (route === 'schedule' ? { status: 200, body: { stopwatch: clock(page, 'scheduled', Date.now() + 3_600_000) } } : { status: 200, body: { stopwatch: clock(page, null) } });
    tick.checked = true;
    startAt();
    await settle();
    steps.scheduledAt = { ...look(), sent: lastPost() };
    cancel();
    await settle();
    steps.scheduleCancelled = look();

    // Ticked again and started: it goes through as the real start
    tick.checked = true;
    page.answer = () => ({ status: 200, body: { stopwatch: clock(page, 'scheduled', Date.now() + 9000) } });
    startInTen();
    await settle();
    steps.realStart = { ...look(), sent: lastPost() };
    page.controller.received(clock(page, null));
    await settle();

    // A list changed meanwhile: refused - the tick stays off until a reload, a cancelled start later included
    tick.checked = true;
    page.answer = () => ({ status: 409, body: { error: 'reveal_changed_meanwhile' } });
    startInTen();
    await settle();
    steps.refused = { ...look(), sent: lastPost() };
    page.answer = (route) => (route === 'schedule' ? { status: 200, body: { stopwatch: clock(page, 'scheduled', Date.now() + 9000) } } : { status: 200, body: { stopwatch: clock(page, null) } });
    startInTen();
    await settle();
    cancel();
    await settle();
    steps.refusedThenCancelled = look();

    page.stop();
    results.reveal = steps;
}

// ---------------------------------------------------------------- a page opened during a ticked start's countdown

// Its reveal hash is of the scheduled state, which no start after the cancel matches (SecretRevealPreview::
// stopwatchStartHash() folds in the stopwatch and the rows' reveal moments). Its own cancel answers the hash of the
// round after it; a cancel it only hears of keeps the tick off with "Reload the page" - the page never reloads itself.
if (pages.scheduled) {
    const inAnHour = (state) => {
        const startsAtMs = Date.now() + 3_600_000;
        const round = { ...state.round, startedAtMs: startsAtMs };

        if (typeof round.startedAt === 'string') {
            round.startedAt = new Date(startsAtMs).toISOString();
        }

        return { ...state, round };
    };
    const lookOf = (page) => {
        const doc = page.window.document;
        const tick = doc.querySelector('#online-control-reveal');

        const shown = !doc.querySelector('[data-online-control-reveal]').hidden;

        return {
            shown,
            checked: tick.checked,
            disabled: tick.disabled,
            // Seen: the hint and the tick's part around it
            reload: shown && !doc.querySelector('[data-online-control-reveal-reload]').hidden,
            screen: page.room.dataset.screen,
        };
    };
    const sentOf = (page) => {
        const { route, body } = page.posts.at(-1) ?? {};

        return { route, reveal: body?.reveal ?? null, hash: body?.reveal_hash ?? null };
    };
    const steps = {};

    // Its own "Cancel the start" - the server's real answer (asOfMs moved on: the server's clock is the test clock)
    {
        const page = await open(pages.scheduled, { prepareState: inAnHour });
        const doc = page.window.document;
        steps.loaded = { ...lookOf(page), hash: doc.querySelector('#online-control-reveal').dataset.revealHash };
        page.answer = (route) => {
            if (route === 'cancel') {
                const answer = structuredClone(pages.cancelAnswer);
                answer.stopwatch.asOfMs = clock(page, null).asOfMs;

                return { status: 200, body: answer };
            }

            return { status: 200, body: { stopwatch: clock(page, 'scheduled', Date.now() + 9000) } };
        };
        doc.querySelector('[data-action="online-control#cancelStart"]').click();
        await settle();
        steps.cancelled = lookOf(page);
        doc.querySelector('#online-control-reveal').checked = true;
        doc.querySelector('[data-action="online-control#startInTen"]').click();
        await settle();
        steps.tickedStart = { ...lookOf(page), sent: sentOf(page) };
        page.stop();
    }

    // A cancel it only hears of (the Round Stopwatch, another device): no hash comes with the push
    {
        const page = await open(pages.scheduled, { prepareState: inAnHour });
        const doc = page.window.document;
        page.answer = () => ({ status: 200, body: { stopwatch: clock(page, 'scheduled', Date.now() + 9000) } });
        page.controller.received(clock(page, null));
        await settle();
        steps.cancelledElsewhere = lookOf(page);
        doc.querySelector('[data-action="online-control#startInTen"]').click();
        await settle();
        steps.startAfterwards = { ...lookOf(page), sent: sentOf(page) };
        page.stop();
    }

    results.scheduled = steps;
}

// ---------------------------------------------------------------- after End: one solid button (live video's "Hold to talk")

const holdLook = (page) => {
    const hold = page.window.document.querySelector('[data-online-console="hold"]');

    return { solid: hold.classList.contains('btn-danger'), outline: hold.classList.contains('btn-outline-danger'), screen: page.room.dataset.screen };
};

if (pages.talk) {
    const page = await open(pages.talk);
    const steps = {};
    page.controller.received(clock(page, 'running', Date.now() - 60_000));
    await settle();
    steps.running = holdLook(page);
    page.controller.received(clock(page, 'stopped', Date.now() - 60_000, Date.now() - 1000));
    await settle();
    steps.ended = holdLook(page);
    page.stop();
    results.talk = steps;
}

if (pages.ended) {
    const page = await open(pages.ended);
    results.ended = holdLook(page);
    page.stop();
}

results.errors = errors;
process.stdout.write(JSON.stringify(results));
process.exit(0);
