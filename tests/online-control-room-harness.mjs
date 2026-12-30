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

    const page = { window, posts: [], answer: () => ({ status: 500, body: {} }), holdRest: false, rests: [] };
    // The second a button rests in the place just pressed (REST_MS) - over at once, or when the harness says so
    const later = window.setTimeout.bind(window);
    window.setTimeout = (task, ms, ...more) => {
        if (ms !== 1000) {
            return later(task, ms, ...more);
        }

        if (page.holdRest) {
            page.rests.push(task);
        } else {
            queueMicrotask(task);
        }

        return 0;
    };
    page.rested = () => page.rests.splice(0).forEach((task) => task());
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
 * A finger that taps twice: "Start in 10 s" and "Cancel the start" take each other's place, so the second tap lands on the
 * other one. What each tap sent, whether the new button rests, and that it works after its rest - also when the start came
 * from another host's page
 */
async function doubleTaps(page) {
    const doc = page.window.document;
    const start = doc.querySelector('[data-action="online-control#startInTen"]');
    const cancel = doc.querySelector('[data-action="online-control#cancelStart"]');
    const sent = [];
    const twice = async (first, second) => {
        const before = page.posts.length;
        first.click();
        await settle();
        const rests = second.disabled && second.closest('[hidden]') === null;
        second.click();
        await settle();
        sent.push([page.posts.slice(before).map(({ route }) => route), rests]);
        page.rested();
        sent.at(-1).push(second.disabled);
    };
    page.holdRest = true;
    page.answer = (route) => ({ status: 200, body: { stopwatch: route === 'schedule' ? clock(page, 'scheduled', Date.now() + 9000) : clock(page, null) } });
    await twice(start, cancel);
    await twice(cancel, start);
    page.controller.received(clock(page, 'scheduled', Date.now() + 9000));
    sent.push(cancel.disabled);
    page.rested();
    page.holdRest = false;
    cancel.click();
    await settle();

    return sent;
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
    const mainButton = doc.querySelector('[data-action="online-control#startInTen"]');
    const scheduleButton = doc.querySelector('form.online-control-start-at button[type="submit"]');
    const testButton = doc.querySelector('[data-action="online-control#testStart"]');
    // The buttons say "(test run)" while the start would reveal nothing
    const testRun = (button) => {
        const mark = button.querySelector('[data-online-control-test-run]');

        return mark !== null && !mark.hidden;
    };
    // The help line under the tick: the real start's words while ticked, the test run's while not - never both
    const helpSays = () => {
        const shownHelp = [...doc.querySelectorAll('[data-online-control-reveal-help]')].filter((help) => !help.hidden);

        return shownHelp.length === 1 ? shownHelp[0].dataset.onlineControlRevealHelp : shownHelp.map((help) => help.dataset.onlineControlRevealHelp).join('+');
    };
    const look = () => ({ shown: shown(), checked: tick.checked, disabled: tick.disabled, mainSaysTestRun: testRun(mainButton), scheduleSaysTestRun: testRun(scheduleButton), helpSays: helpSays(), screen: page.room.dataset.screen });
    const startInTen = () => mainButton.click();
    const testStart = () => testButton.click();
    const cancel = () => doc.querySelector('[data-action="online-control#cancelStart"]').click();
    const startAt = () => doc.querySelector('form.online-control-start-at').dispatchEvent(new page.window.Event('submit', { bubbles: true, cancelable: true }));
    // Every question the page asks, and the answer the harness gives
    const asked = [];
    let answerYes = true;
    page.window.confirm = (text) => {
        asked.push(text);

        return answerYes;
    };
    const label = doc.querySelector('label[for="online-control-reveal"]').textContent.trim();
    const question = () => {
        const text = asked.at(-1) ?? '';

        return { saysWhatTheTickSays: text.includes(label), isTestRun: text === testButton.dataset.confirm };
    };
    const steps = { loaded: look(), testButton: { label: testButton.textContent.trim(), solid: testButton.classList.contains('btn-primary') } };
    const lastPost = () => {
        const { route, body } = page.posts.at(-1) ?? {};

        return { route, reveal: body?.reveal ?? null, hashSent: body?.reveal_hash === tick.dataset.revealHash, countdown: body?.countdown ?? null };
    };
    const scheduleIn = (ms) => (route) => (route === 'schedule' ? { status: 200, body: { stopwatch: clock(page, 'scheduled', Date.now() + ms) } } : { status: 200, body: { stopwatch: clock(page, null) } });

    // Ticked on load, the solid button started: the reveal goes with it, the question names the puzzle; counting
    // down the tick is away (and not usable)
    page.answer = scheduleIn(9000);
    startInTen();
    await settle();
    steps.mainStart = { ...look(), sent: lastPost(), asked: question() };

    // "Cancel the start": the tick is back, ticked
    cancel();
    await settle();
    steps.cancelled = { ...look(), sent: lastPost() };

    // "Test start": asks its own question, sends no reveal whatever the tick says; cancelled elsewhere (the Round
    // Stopwatch, another tab) it is back ticked by the push
    testStart();
    await settle();
    steps.testStart = { ...look(), sent: lastPost(), asked: question() };
    page.controller.received(clock(page, null));
    await settle();
    steps.cancelledElsewhere = look();

    // "Test start" answered No: nothing goes
    const postsBefore = page.posts.length;
    answerYes = false;
    testStart();
    await settle();
    steps.testDeclined = { ...look(), posted: page.posts.length - postsBefore };
    answerYes = true;

    // Unticked by hand: both buttons say "(test run)" and the start sends no reveal - and asks nothing
    tick.click();
    await settle();
    steps.unticked = look();
    const askedBefore = asked.length;
    startInTen();
    await settle();
    steps.untickedStart = { ...look(), sent: lastPost(), asked: asked.length - askedBefore };
    cancel();
    await settle();
    steps.untickedCancelled = look();

    // "Start at" with the tick: the tick goes while the start is scheduled and comes back ticked after its cancel
    page.answer = scheduleIn(3_600_000);
    startAt();
    await settle();
    steps.scheduledAt = { ...look(), sent: lastPost() };
    cancel();
    await settle();
    steps.scheduleCancelled = look();

    // A ticked start lost on the way (offline): the tick stays as it was, the retry sends the same reveal and list
    page.answer = () => {
        throw new TypeError('Failed to fetch');
    };
    startInTen();
    await settle();
    steps.offline = { ...look(), sent: lastPost() };
    page.answer = scheduleIn(9000);
    startInTen();
    await settle();
    steps.offlineRetry = { ...look(), sent: lastPost() };
    cancel();
    await settle();

    // A start the server refuses for another reason (offline, a moment in the past): the tick stays as it was - the
    // retry is the real start again, never a test run by accident
    page.answer = () => ({ status: 422, body: { error: 'start_in_the_past' } });
    startAt();
    await settle();
    steps.failedStart = look();

    // A test run that ran, then Reset (on the Round Stopwatch): waiting again - ticked again, its hash holds (a reset
    // brings the stopwatch back to the state the page was drawn in; a list that changed meanwhile is refused)
    page.controller.received(clock(page, 'running', Date.now() - 60_000));
    await settle();
    page.controller.received(clock(page, null));
    await settle();
    steps.resetAfterRun = look();

    // A list changed meanwhile: refused - the tick stays off until a reload, a cancelled start later included
    page.answer = () => ({ status: 409, body: { error: 'reveal_changed_meanwhile' } });
    startInTen();
    await settle();
    steps.refused = { ...look(), sent: lastPost() };
    page.answer = scheduleIn(9000);
    startInTen();
    await settle();
    cancel();
    await settle();
    steps.refusedThenCancelled = look();

    steps.doubleTaps = await doubleTaps(page);
    page.stop();
    results.reveal = steps;
}

// ---------------------------------------------------------------- a ticked start that revealed, then Reset

// The puzzle is out once the clock passed start + the round's reveal delay: back in `waiting` (a Reset on the Round
// Stopwatch) nothing is left to reveal - no tick, no "Test start", no "(test run)", as a reload draws it; the next start
// sends no reveal. Stopped within a delay the reveal is taken back: ticked again. A start another page made is known
// only by the server's `reveal_not_allowed`: then the same.
if (pages.reveal) {
    const lookOf = (page) => {
        const doc = page.window.document;
        const tick = doc.querySelector('#online-control-reveal');
        const mark = doc.querySelector('[data-action="online-control#startInTen"] [data-online-control-test-run]');

        return {
            shown: !doc.querySelector('[data-online-control-reveal]').hidden,
            testStart: !doc.querySelector('[data-online-control-test-start]').hidden,
            checked: tick.checked,
            disabled: tick.disabled,
            mainSaysTestRun: !mark.hidden,
            screen: page.room.dataset.screen,
        };
    };
    const sentOf = (page) => {
        const { route, body } = page.posts.at(-1) ?? {};

        return { route, reveal: body?.reveal ?? null };
    };
    const openCounting = async (html) => {
        const page = await open(html);
        page.asked = [];
        page.window.confirm = (text) => {
            page.asked.push(text);

            return true;
        };
        page.answer = () => ({ status: 200, body: { stopwatch: clock(page, 'scheduled', Date.now() + 9000) } });

        return page;
    };
    const press = async (page) => {
        page.window.document.querySelector('[data-action="online-control#startInTen"]').click();
        await settle();
    };
    const push = async (page, ...clockArgs) => {
        page.controller.received(clock(page, ...clockArgs));
        await settle();
    };
    const steps = {};

    // Ticked start, GO, a minute running, End, Reset
    {
        const page = await openCounting(pages.reveal);
        await press(page);
        steps.tickedStart = { ...lookOf(page), sent: sentOf(page) };
        await push(page, 'running', Date.now() - 60_000);
        steps.running = lookOf(page);
        await push(page, 'stopped', Date.now() - 60_000, Date.now() - 1000);
        steps.ended = lookOf(page);
        await push(page, null);
        steps.reset = lookOf(page);
        const asked = page.asked.length;
        await press(page);
        steps.nextStart = { ...lookOf(page), sent: sentOf(page), asked: page.asked.length - asked };
        page.stop();
    }

    // The round reveals 5 minutes after the start: ended after one minute, the reveal was taken back - ticked again
    {
        const page = await openCounting(pages.reveal.replace('data-reveal-delay-minutes="0"', 'data-reveal-delay-minutes="5"'));
        await press(page);
        await push(page, 'running', Date.now() - 60_000);
        await push(page, 'stopped', Date.now() - 60_000, Date.now() - 1000);
        await push(page, null);
        steps.resetWithinDelay = lookOf(page);
        await press(page);
        steps.resetWithinDelayStart = { ...lookOf(page), sent: sentOf(page) };
        page.stop();
    }

    // Another page's ticked start revealed it (this page only heard the clock): its ticked start is refused as nothing
    // waits any more - the tick and "Test start" go, the next press starts without a reveal
    {
        const page = await openCounting(pages.reveal);
        await push(page, 'running', Date.now() - 60_000);
        await push(page, null);
        steps.elsewhereReset = lookOf(page);
        page.answer = () => ({ status: 409, body: { error: 'reveal_not_allowed' } });
        await press(page);
        steps.elsewhereRefused = { ...lookOf(page), sent: sentOf(page) };
        page.answer = () => ({ status: 200, body: { stopwatch: clock(page, 'scheduled', Date.now() + 9000) } });
        const asked = page.asked.length;
        await press(page);
        steps.elsewhereNextStart = { sent: sentOf(page), asked: page.asked.length - asked };
        page.stop();
    }

    results.revealedRun = steps;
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

// ---------------------------------------------------------------- the Round Stopwatch of the same round: its own box

// Only its reveal controller (assets/controllers/round_stopwatch_reveal_controller.js): ticked on connect when the page
// was drawn before the start, the start forms carry the reveal, "Test start" never does
if (pages.stopwatch) {
    const { window } = new JSDOM(pages.stopwatch, { url: 'https://msp.test/en/manage-round-stopwatch/r', pretendToBeVisual: true, virtualConsole: new VirtualConsole() });

    for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'HTMLFormElement', 'HTMLInputElement', 'Node', 'Event', 'CustomEvent']) {
        globalThis[name] = name === 'window' ? window : window[name];
    }

    window.confirm = () => true;
    const doc = window.document;
    const box = doc.querySelector('#round-stopwatch-reveal');
    // Before the (lazy) controller connects: never shown ticked - the start would carry no reveal
    const beforeConnect = box.checked;
    // As a restored form would have it: the controller decides
    box.checked = false;
    const { default: RevealController } = await import('../assets/controllers/round_stopwatch_reveal_controller.js');
    const application = new Application(doc.documentElement);
    application.handleError = (error, message) => errors.push(`${message}: ${error?.stack ?? error}`);
    application.register('round-stopwatch-reveal', RevealController);
    await application.start();
    await settle();

    // A submit as the browser sends it - kept from leaving the page; what the form carries then
    const submit = (form) => {
        form.addEventListener('submit', (event) => event.preventDefault(), { once: true });
        form.dispatchEvent(new window.Event('submit', { bubbles: true, cancelable: true }));

        return Object.fromEntries(new window.FormData(form));
    };
    const startInTen = doc.querySelector('form[data-stopwatch-reveal-start] input[name="countdown"]').form;
    const testStart = doc.querySelector('form[data-stopwatch-test-start]');
    const sentOf = (fields) => ({ countdown: fields.countdown ?? null, reveal: fields.reveal ?? null, hash: typeof fields.reveal_hash === 'string' });
    const steps = { beforeConnect: { checked: beforeConnect }, loaded: { checked: box.checked, suffix: startInTen.querySelector('[data-stopwatch-reveal-suffix]') !== null, button: [...startInTen.querySelector('button').children].map((part) => part.textContent.trim()) } };
    steps.startInTen = sentOf(submit(startInTen));
    steps.testStart = sentOf(submit(testStart));
    box.click();
    steps.unticked = { checked: box.checked, suffix: startInTen.querySelector('[data-stopwatch-reveal-suffix]') !== null, sent: sentOf(submit(startInTen)) };
    application.stop();
    results.stopwatch = steps;
}

// ---------------------------------------------------------------- the puzzle card reads on the stream's first open too

if (pages.withVideo) {
    const page = await open(pages.withVideo);
    const events = page.controller.events;
    let signals = 0;
    const signal = page.controller.puzzle?.signal;

    if (page.controller.puzzle) {
        page.controller.puzzle.signal = () => {
            signals++;
            signal.call(page.controller.puzzle);
        };
    }

    const stream = events.stream ?? events.successor;
    const before = signals;

    // A reveal pushed between the render and this moment is lost - the first open reads again, as the watch page does
    if (stream) {
        events.opened(stream);
    }

    await settle();
    results.firstOpen = { card: page.controller.puzzle !== null && page.controller.puzzle !== undefined, stream: Boolean(stream), before, afterFirstOpen: signals };
    page.stop();
}

// ---------------------------------------------------------------- the extra time after the limit (extra-time.md)

// The page was drawn by the server at the test clock: its moments move to this machine's now, as they were then
const movedToNow = (state) => {
    const shift = Date.now() - state.serverNowMs;
    const moved = (ms) => (Number.isFinite(ms) ? ms + shift : ms);
    const round = { ...state.round };

    for (const key of ['startedAtMs', 'stoppedAtMs', 'endsAtMs', 'extraEndsAtMs']) {
        round[key] = moved(round[key]);
    }

    return { ...state, round, serverNowMs: Date.now(), asOfMs: moved(state.asOfMs) };
};

if (pages.extra) {
    const page = await open(pages.extra, { prepareState: movedToNow });
    const doc = page.window.document;
    const shownWhen = () => [...doc.querySelectorAll('[data-online-control-when]')].filter((element) => !element.hidden).map((element) => element.dataset.onlineControlWhen);
    const look = () => ({
        screen: page.room.dataset.screen,
        status: doc.querySelector('[data-online-control-target="statusBadge"]').textContent,
        line: doc.querySelector('[data-online-control-target="clockLine"]').textContent.replace(/\d+:\d\d(:\d\d)?/g, '#'),
        shown: shownWhen(),
        endButton: !doc.querySelector('[data-action="online-control#askToEnd"]').closest('[data-online-control-when]').hidden,
        summary: [...doc.querySelectorAll('.online-control-summary-item')].map((item) => item.className.replace('online-control-summary-item online-control-summary-item--', '')),
    });
    const steps = { during: look() };
    // The time left as m:ss, never 00:01:48
    steps.during.leftShort = /extra time: \d{1,2}:\d\d left$/.test(doc.querySelector('[data-online-control-target="clockLine"]').textContent);
    const start = page.controller.state.round.startedAtMs;

    doc.querySelector('[data-action="online-control#askToEnd"]').click();
    steps.dialog = {
        title: doc.querySelector('#online-control-end-title').textContent,
        confirm: doc.querySelector('[data-action="online-control#endNow"] [data-extra-text]').textContent,
    };
    page.answer = () => ({ status: 200, body: { stopwatch: { ...clock(page, 'stopped', start, Date.now()), minutesLimit: page.state.round.minutesLimit } } });
    doc.querySelector('[data-action="online-control#endNow"]').click();
    await settle();
    page.controller.renderClock();
    steps.ended = { ...look(), sent: page.posts.map((post) => post.route) };
    page.stop();
    results.extra = steps;
}

// ---------------------------------------------------------------- the clock and the start on the hosts' Stage page

// The same controller on online_stage/_clock.html.twig - no list, no "End now", no "Start at": every phase drawn, the card
// taken away while the round runs (another round's card in its frame)
if (pages.stage) {
    const page = await open(pages.stage);
    const doc = page.window.document;
    const tick = doc.querySelector('#online-control-reveal');
    const look = () => ({
        screen: page.room.dataset.screen,
        buttons: [...page.room.querySelectorAll('[data-action^="online-control#"]')].filter((button) => button.matches('button') && !button.closest('[hidden]')).map((button) => button.dataset.action.replace('online-control#', '')),
        ticked: tick.checked,
        errors: errors.length,
    });
    const press = async (action) => {
        doc.querySelector(`[data-action="online-control#${action}"]`).click();
        await settle();
        const { route, body } = page.posts.at(-1) ?? {};

        return { ...look(), sent: [route, body?.countdown ?? null, body?.reveal ?? null, body?.reveal_hash === undefined ? null : body.reveal_hash === tick.dataset.revealHash] };
    };
    const push = async (...clockArgs) => {
        page.controller.received(clock(page, ...clockArgs));
        await settle();
        page.controller.renderGrid();

        return look();
    };
    page.answer = (route) => ({ status: 200, body: { stopwatch: route === 'schedule' ? clock(page, 'scheduled', Date.now() + 9000) : clock(page, null) } });
    const steps = { loaded: look() };
    page.controller.renderGrid();
    steps.reach = doc.querySelector('[data-online-control-target="startReach"]').hidden;
    steps.started = await press('startInTen');
    page.controller.renderGrid();
    steps.cancelled = await press('cancelStart');
    steps.testStarted = await press('testStart');
    steps.testCancelled = await press('cancelStart');
    steps.running = await push('running', Date.now() - 60_000);
    // The extra time after the limit, then its end
    page.controller.state = { ...page.controller.state, round: { ...page.controller.state.round, startedAtMs: Date.now() - 31 * 60_000, endsAtMs: Date.now() - 60_000, minutesLimit: 30, extraEndsAtMs: Date.now() + 120_000 } };
    page.controller.renderClock();
    page.controller.renderGrid();
    steps.extra = look();
    steps.ended = await push('stopped', Date.now() - 60_000, Date.now() - 1000);
    steps.reset = (await push(null)).screen;
    // A start that is refused is said in the card, one that goes through takes the words away
    const problem = () => { const box = doc.querySelector('[data-online-control-target="notice"]'); return box.hidden ? null : box.querySelector('.notice.is-problem p').textContent !== ''; };
    page.answer = () => ({ status: 422, body: { error: 'start_in_the_past' } });
    await press('startInTen');
    steps.refused = problem();
    page.answer = () => ({ status: 200, body: { stopwatch: clock(page, 'scheduled', Date.now() + 9000) } });
    await press('startInTen');
    steps.accepted = problem();
    page.answer = () => ({ status: 200, body: { stopwatch: clock(page, null) } });
    doc.querySelector('[data-action="online-control#cancelStart"]').click();
    await settle();
    steps.doubleTaps = await doubleTaps(page);
    // The numbers alone, as the page's own answer has them (event_round_clock)
    page.controller.received(clock(page, 'scheduled', Date.now() + 9000));
    page.controller.state = { ...page.controller.state, startReach: { have: 12, present: 14 } };
    page.controller.renderGrid();
    steps.phones = doc.querySelector('[data-online-control-target="startReach"]').textContent;
    page.room.remove();
    await settle();
    steps.errorsAfterRemoval = errors.length;
    page.stop();
    results.stage = steps;
}

// What the card says about the round's secret puzzle from the tap to eleven seconds after GO, on a clock of the harness's own.
// Its place is as high as "Reveal … at GO" was until ten seconds after GO, then it goes, once
if (pages.stage) {
    const page = await open(pages.stage);
    const doc = page.window.document;
    // 15:00 in the round's zone, on the test clock's day: the page names the day of a start that is not today
    const go = Date.parse('2026-10-14T13:00:00Z');
    let now = go;
    page.controller.clock.serverNow = () => now;
    const place = doc.querySelector('[data-online-control-target="secretPlace"]');
    Object.defineProperty(place, 'offsetHeight', { configurable: true, get: () => 151 });
    const target = (name) => doc.querySelector(`[data-online-control-target="${name}"]`);
    const at = (seconds) => {
        now = go + seconds * 1000;
        page.controller.renderClock();

        return [
            target('clock').textContent,
            target('statusBadge').textContent,
            target('testMark').hidden ? '' : target('testMark').textContent,
            place.hidden ? null : place.style.minHeight,
            target('secretLine').hidden ? '' : target('secretLine').textContent,
        ];
    };
    const press = async (action, seconds) => {
        now = go + seconds * 1000;
        doc.querySelector(`[data-action="online-control#${action}"]`).click();
        await settle();
    };
    page.answer = (route) => ({ status: 200, body: { stopwatch: route === 'schedule' ? clock(page, 'scheduled', go) : clock(page, null) } });
    const steps = { waiting: at(-20) };
    // Stored in whole seconds: the first moment is up to eleven seconds before GO
    await press('startInTen', -10.9);
    steps.real = [-10.9, -9.5, 0, 9.9, 10].map(at);
    page.controller.received(clock(page, null));
    await settle();
    // The puzzle came out at that start on this page - as after a reload of a round still waiting
    page.controller.revealGone = false;
    page.controller.giveRevealTickBack();
    steps.back = at(-20);
    await press('testStart', -10.4);
    steps.test = [-10.4, 9.9, 10].map(at);
    // Started at a time from the control room: the server's answer alone says what it does
    page.controller.received(clock(page, null));
    await settle();
    page.controller.ownStart = null;
    at(-1000);
    page.controller.state = { ...page.controller.state, round: { ...page.controller.state.round, startedAtMs: go, stopwatchStatus: 'scheduled' }, secretAtStart: { count: 2, startedAtMs: go, revealAtMs: go + 300_000 } };
    steps.planned = [-900, 5].map(at);
    // A quarter of an hour before, from midnight in the round's zone on, and one second earlier
    steps.plannedLines = [-900, -54_000, -54_001].map((seconds) => (at(seconds), target('clockLine').textContent));
    // Another start than the one the answer was about: nothing is said until it is known
    page.controller.state = { ...page.controller.state, secretAtStart: { count: 2, startedAtMs: go - 1000, revealAtMs: go } };
    steps.unknown = at(-900);
    // The words and the list change while the page is open, without rows of puzzles
    steps.reads = page.controller.secretPuzzles !== null && doc.querySelector('[data-secret-puzzle]') === null;
    page.stop();
    results.stageSecret = steps;
}

// The Stage behind another tab: a start pushed meanwhile stands right in the very task the tab is seen again (a hidden tab
// is drawn rarely); a page the push does not reach goes on reading, any other hidden page reads nothing
if (pages.stage) {
    const steps = {};

    for (const [name, html, pushed] of [['pushed', pages.stage, true], ['unpushed', pages.stage, false], ['controlRoom', pages.reveal, false]]) {
        const page = await open(html);
        const { controller, window } = page;
        const doc = window.document;
        const start = (Math.floor(Date.now() / 1000) - 60) * 1000;
        let now = start - 5000;
        let shown = 'visible';
        let reads = 0;
        const waits = [];
        controller.clock.serverNow = () => now;
        controller.events.isLive = () => pushed;
        controller.poll = async () => { reads += 1; return 'ok'; };
        window.clearInterval(controller.renderTimer);
        window.setTimeout = (task, ms) => { waits.push([task, ms]); return waits.length; };
        Object.defineProperty(doc, 'visibilityState', { configurable: true, get: () => shown });
        const turn = (state) => {
            shown = state;
            doc.dispatchEvent(new window.Event('visibilitychange'));
        };
        const clockNow = () => doc.querySelector('[data-online-control-target="clock"]').textContent;
        turn('hidden');
        controller.scheduleNextPoll(2500);
        waits.at(-1)[0]();
        const hiddenReads = reads;
        controller.received(clock(page, 'running', start));
        now = start + 95_000;
        const before = clockNow();
        turn('visible');
        steps[name] = [hiddenReads, before === clockNow(), clockNow()];
        page.stop();
    }

    results.stageHidden = steps;
}

results.errors = errors;
// ---------------------------------------------------------------- the secret puzzles above the start

// "Reveal now": asked once, posted with the row's own address and token, the answer drawn into the page - the tick as the host
// left it, its words of the list now. A read older than what is shown draws nothing, a read during the question waits for
// its answer; with nothing left for GO the tick and "Test start" go
if (pages.secrets) {
    const page = await open(pages.secrets.page);
    const doc = page.window.document;
    const { first, both, before } = pages.secrets;
    const tick = doc.querySelector('#online-control-reveal');
    const look = () => ({
        rows: [...doc.querySelectorAll('[data-secret-puzzle] .mng-row-title')].map((title) => title.textContent.trim()),
        buttons: doc.querySelectorAll('[data-secret-puzzle] button').length,
        tick: doc.querySelector('[data-online-control-reveal]').hidden ? null : { label: doc.querySelector('label[for="online-control-reveal"]').textContent.trim(), checked: tick.checked },
        testStart: !doc.querySelector('[data-online-control-test-start]').hidden,
    });
    const button = () => doc.querySelector('[data-secret-puzzle] button');
    const sent = [];
    const pending = globalThis.fetch;
    let answer = null;
    globalThis.fetch = async (url, options = {}) => {
        if (options.method !== 'POST') {
            return pending(url, options);
        }

        sent.push({ url: String(url), token: new URLSearchParams(String(options.body)).get('_token') });

        return { ok: answer.status < 300, status: answer.status, type: 'basic', json: async () => answer.body };
    };
    const asked = [];
    let onQuestion = () => false;
    page.window.confirm = (text) => {
        asked.push(text);

        return onQuestion();
    };
    const steps = { loaded: look() };
    const expected = { url: button().dataset.revealUrl, token: button().dataset.revealToken };

    // Answered No: nothing goes
    button().click();
    await settle();
    steps.declined = { ...look(), sent: sent.length };

    // Refused: said on the page, the rows stay
    answer = { status: 403, body: { error: 'invalid_csrf' } };
    onQuestion = () => true;
    button().click();
    await settle();
    steps.refused = { ...look(), notice: !doc.querySelector('[data-online-control-target="notice"]').hidden };

    // The tick taken off by hand stays off; the keyboard stays on the row whose button went
    tick.click();
    answer = { status: 200, body: first };
    button().focus();
    button().click();
    await settle();
    steps.revealed = {
        ...look(),
        sentRight: sent.at(-1).url === expected.url && sent.at(-1).token === expected.token,
        asked: [...new Set(asked)].length,
        notice: !doc.querySelector('[data-online-control-target="notice"]').hidden,
        focus: doc.activeElement === doc.querySelector('[data-secret-puzzle]'),
        hash: tick.dataset.revealHash !== '' && first.atStart.includes(tick.dataset.revealHash),
    };

    // A read sent before the reveal, answered after it
    page.controller.secretPuzzles.take({ ...before, serverNowMs: first.serverNowMs - 1 });
    steps.olderRead = look();

    // The same rows again leave the page alone (a new token every time)
    const row = doc.querySelector('[data-secret-puzzle]');
    page.controller.secretPuzzles.take({ ...first, puzzles: first.puzzles.replace(/data-reveal-token="[^"]*"/, 'data-reveal-token="another"') });
    steps.sameRows = row === doc.querySelector('[data-secret-puzzle]');

    // Revealed elsewhere while the host reads a question: drawn after its answer
    onQuestion = () => {
        page.controller.secretPuzzles.take(both);
        steps.duringQuestion = look();

        return false;
    };
    button().click();
    await settle();
    steps.afterQuestion = look();

    // The push and the clock both have the rows read again
    let signals = 0;
    page.controller.secretPuzzles.signal = () => { signals += 1; };
    page.controller.received({ type: 'online.puzzle' });
    page.controller.received(clock(page, 'scheduled', Date.now() + 9000));
    steps.signals = signals;

    // Hidden for GO once more (the organiser changed it on the puzzles' page): the tick is back, ticked
    page.controller.received(clock(page, null));
    page.controller.secretPuzzles.take(before);
    steps.waitsAgain = look();
    page.stop();
    results.secrets = steps;
}

process.stdout.write(JSON.stringify(results));
process.exit(0);
