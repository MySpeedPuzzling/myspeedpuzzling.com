// The compete page itself (assets/controllers/compete_controller.js with the real Stimulus in jsdom) with its live video on -
// the real stream reader, PeopleDirectory, video page and runtime; only the network, the video room and the clock are fakes.
// The strip of "other participants" (venue-parts.md §4 "As built: F2"): another round's clock has the people read again, and
// it fails closed when no newer answer comes. Prints {scenario: "ok" | error} as JSON - tests/OnlineCompetePageScriptTest.php
// asserts every one is "ok".

import assert from 'node:assert/strict';
import { createRequire, registerHooks } from 'node:module';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(require.resolve('@hotwired/stimulus').replace(/stimulus(\.umd)?\.js$/, 'stimulus.js')).href;
const adapterUrl = new URL('../assets/online/livekit_session.js', import.meta.url).href;
// The room's adapter: everything of the real one but the join
const adapter = `export * from '${adapterUrl}'; export const joinRoom = (options) => globalThis.joinFakeRoom(options);`;
registerHooks({
    resolve(specifier, context, next) {
        if (specifier === '@hotwired/stimulus') {
            return { url: stimulusUrl, format: 'module', shortCircuit: true };
        }

        if (specifier === './livekit_session.js' && context.parentURL?.endsWith('/live_session.js')) {
            return { url: `data:text/javascript,${encodeURIComponent(adapter)}`, format: 'module', shortCircuit: true };
        }

        return next(specifier, context);
    },
});

const w = new JSDOM('<!DOCTYPE html><html><body></body></html>', { url: 'https://msp.test/en/compete/token', pretendToBeVisual: true }).window;
w.HTMLMediaElement.prototype.play = () => Promise.resolve();
w.HTMLMediaElement.prototype.pause = () => {};

for (const key of ['Event', 'CustomEvent', 'Node', 'Element', 'HTMLElement', 'MutationObserver', 'localStorage', 'document', 'location']) {
    Object.defineProperty(globalThis, key, { value: w[key], configurable: true, writable: true });
}

globalThis.window = w;

// ---------- the clock, moved by hand: timers, frames, Date and performance
const START = Date.UTC(2026, 9, 14, 12, 0, 0);
let now = 0;
let nextTimer = 1;
const timers = new Map();
const setTimer = (task, ms = 0) => {
    timers.set(nextTimer, { task, at: now + Math.max(0, Number(ms) || 0) });

    return nextTimer++;
};
const clearTimer = (id) => timers.delete(id);
const setRepeating = (task, ms) => {
    const id = nextTimer++;
    const again = () => {
        timers.set(id, { task: () => { again(); task(); }, at: now + ms });
    };
    again();

    return id;
};
// The time the device was asleep: the wall clock went on, performance.now() did not
let slept = 0;
Date.now = () => START + now + slept;
Object.defineProperty(performance, 'now', { value: () => now, configurable: true });
Object.defineProperty(performance, 'timeOrigin', { value: START, configurable: true });
Math.random = () => 0.5;

for (const scope of [globalThis, w]) {
    scope.setTimeout = setTimer;
    scope.clearTimeout = clearTimer;
    scope.setInterval = setRepeating;
    scope.clearInterval = clearTimer;
    scope.requestAnimationFrame = (task) => setTimer(() => task(now), 100);
    scope.cancelAnimationFrame = clearTimer;
}

const settle = async (turns = 4) => {
    for (let i = 0; i < turns; i++) {
        await new Promise((resolve) => { setImmediate(resolve); });
    }
};
const pass = async (ms) => {
    const until = now + ms;

    for (;;) {
        const due = [...timers].filter(([, { at }]) => at <= until).sort(([a, x], [b, y]) => x.at - y.at || a - b)[0];

        if (due === undefined) {
            break;
        }

        timers.delete(due[0]);
        now = Math.max(now, due[1].at);
        due[1].task();
        await settle(2);
    }

    now = until;
    await settle();
};

const failures = [];
process.on('unhandledRejection', (error) => failures.push(String(error?.stack ?? error)));
// Node's own (a module without a type), never the page's
process.removeAllListeners('warning');
process.on('warning', () => {});
console.error = (...args) => failures.push(args.map((arg) => String(arg?.stack ?? arg)).join(' '));

// Webpack's list of the panel modules - the page here has none of their mount elements
globalThis.require = { context: () => Object.assign(() => ({}), { keys: () => [] }) };
const { Application } = await import('@hotwired/stimulus');
const { default: CompeteController } = await import('../assets/controllers/compete_controller.js');
// Loaded by the page by import() - here before, so no scenario waits for the disk
await import('../assets/online/compete_video_page.js');
const { STORAGE_SECOND_SCREEN } = await import('../assets/online/compete_video_basics.js');
const { CAMERAS_SILENCE_MS, CAMERAS_WITHOUT_STREAM_MS, CAMERAS_WITHOUT_STREAM_SPREAD_MS, CHANGE_READ_AFTER_MS, STALE_ANSWER_MS } = await import('../assets/online/paced_reader.js');
const { NET_MS, SPREAD_MS } = await import('../assets/online/people.js');

const ID = (n) => `0190a000-0000-7000-8000-${String(n).padStart(12, '0')}`;
const ROUND = ID(901);
const OTHER_ROUND = ID(902);
const ME = ID(1);
// Entered in the shown round and in the other one; the viewer's own pair; somebody solving the shown round
const ZOE = { id: ID(2), name: 'Zoe', country: 'cz', avatar: null, video: `p:${ID(2)}`, strip: true };
const MATE = { id: ID(3), name: 'Mate', country: 'cz', avatar: null, video: `p:${ID(3)}`, strip: true, stripStays: true };

const json = (data, status = 200) => new Response(JSON.stringify(data), { status, headers: { 'Content-Type': 'application/json' } });

let open = null;

/**
 * The page left: its controller disconnected, its timers gone
 */
async function leave() {
    w.document.body.innerHTML = '';
    await settle();
    open?.stop();
    open = null;
    timers.clear();
}

/**
 * The page open on a second screen (it watches, no camera of its own), waiting for its round
 */
async function openPage({ people = [ZOE, MATE], stripChangesAtMs = null, hubDown = false } = {}) {
    failures.length = 0;
    slept = 0;
    w.localStorage.clear();
    w.localStorage.setItem(STORAGE_SECOND_SCREEN + ME, '1');

    const state = () => ({
        serverNowMs: Date.now(),
        asOfMs: Date.now(),
        participant: { id: ME, name: 'Me', connectedPlayer: null },
        competition: { id: 'c', name: 'Cup' },
        round: {
            id: ROUND, name: 'Round 1', minutesLimit: 60, piecesTotal: 500, status: 'waiting', startedAtMs: null, stoppedAtMs: null, endsAtMs: null, stateHash: 'h',
            settings: { detection: 'off', video: true, seeEachOther: true, studio: false, unfinishedMeasure: 'left' },
        },
        entry: { confirmedMomentMs: null, candidates: 0, taps: 0, reportedPieces: null, review: 'pending' },
        mercure: { url: 'https://msp.test/hub', topics: [`/round-stopwatch/${ROUND}`, `/round-stopwatch/${OTHER_ROUND}`], public: true },
    });
    const page = { people: { people, hosts: [], self: ME, stripChangesAtMs }, trouble: null, reads: [], streams: [], hubDown, beats: [], slowBeat: null };
    // This page's place in the video hall - RealtimeKit's adapter tells of every (re)join
    let connection = { id: 'join-1', joinedAtMs: Date.now() };
    const told = new Set();
    page.rejoins = (id) => { connection = { id, joinedAtMs: Date.now() }; told.forEach((listener) => listener(connection)); };

    // The room: everybody's camera goes out all the time - who is shown is the page's decision alone
    const camera = (id) => ({ source: 'camera', isMuted: false, isDesired: false, setSubscribed(on) { this.isDesired = on; }, setVideoDimensions() {} });
    page.cameras = { Zoe: camera(), Mate: camera() };
    const room = [[ZOE, page.cameras.Zoe], [MATE, page.cameras.Mate]]
        .map(([person, publication]) => ({ identity: person.video, kind: 'participant', id: person.id, name: '', camera: publication, microphone: null, screen: null }));
    globalThis.joinFakeRoom = async () => {
        const off = () => () => {};

        return {
            onParticipants: (listener) => { listener(room); return () => {}; },
            onData: off, onConnectionState: off, attach: off,
            publish: async () => {}, unpublish: async () => {}, replaceTrack: async () => {}, leave: async () => {},
            setSubscribers() {}, setVoices() {}, setCameras() {},
            ownConnection: () => connection,
            onOwnConnection: (listener) => { told.add(listener); listener(connection); return () => told.delete(listener); },
        };
    };

    globalThis.fetch = async (url, { signal = null, body = null } = {}) => {
        const { pathname } = new URL(url, w.location.href);

        switch (pathname) {
            case '/hub': {
                if (page.hubDown) {
                    throw new TypeError('Failed to fetch');
                }

                const stream = {};
                page.streams.push(stream);

                return new Response(new ReadableStream({ start: (controller) => { stream.controller = controller; } }), { status: 200, headers: { 'Content-Type': 'text/event-stream' } });
            }
            case '/people':
                page.reads.push(now);

                if (page.trouble === 'hangs') {
                    // Until the page itself gives it up
                    return new Promise((resolve, reject) => {
                        signal?.addEventListener('abort', () => reject(new DOMException('Aborted', 'AbortError')));
                    });
                }

                return page.trouble === 'fails' ? json({ error: 'server' }, 500) : json({ serverNowMs: Date.now(), ...page.people });
            case '/video-token':
                return json({ provider: 'livekit', token: 'key', url: 'wss://video.test', identity: `p:${ME}:screen`, voices: ['h:*'] });
            case '/state':
                return json(state());
            case '/heartbeat':
                page.beats.push({ at: now, connection: JSON.parse(body).connection });
                await page.slowBeat;

                return json({ serverNowMs: Date.now() });
            default:
                return json({ serverNowMs: Date.now(), now: Date.now(), ok: true });
        }
    };

    const attribute = (value) => JSON.stringify(value).replaceAll('&', '&amp;').replaceAll("'", '&#39;');
    const urls = { time: '/time', state: '/state', heartbeat: '/heartbeat', events: '/events', media: '/media' };
    w.document.body.innerHTML = `<div data-controller="compete" data-compete-participant-id-value="${ME}" data-compete-urls-value='${attribute(urls)}'
        data-compete-connect-value='{"status":"anonymous"}' data-compete-texts-value='{}' data-compete-in-app-value="false"
        data-compete-video-value='${attribute({ urls: { token: '/video-token', people: '/people', studioAnswer: '/studio' } })}'>
        <script type="application/json" data-compete-target="initialState">${JSON.stringify(state())}</script>
        <p data-compete-target="notice" hidden></p>
        <div data-compete-target="cameraBox" hidden><video data-compete-target="video"></video></div>
        <button data-compete-target="readyButton"></button><input data-compete-target="piecesInput"><p data-compete-target="piecesError" hidden></p>
        <div data-compete-video="audio"></div><div data-compete-video="strip"></div><div data-compete-video="host"></div><div data-compete-video="studio"></div>
    </div>`;
    page.app = Application.start(w.document.body);
    open = page.app;
    page.app.handleError = (error) => failures.push(String(error?.stack ?? error));
    page.app.register('compete', CompeteController);
    await settle();
    await pass(10_000);

    // Who has a tile, and whose camera is received
    page.strip = () => [...w.document.querySelector('[data-compete-video="strip"]').children].map((tile) => tile.textContent.trim()).sort();
    page.received = () => Object.entries(page.cameras).filter(([, { isDesired }]) => isDesired).map(([name]) => name).sort();
    page.shows = (names, message) => assert.deepEqual([page.strip(), page.received()], [names, names], message);
    page.push = async (data) => {
        page.streams.at(-1).controller.enqueue(new TextEncoder().encode(`data: ${JSON.stringify(data)}\n\n`));
        await settle();
    };
    // "Start in 10 s" in the other round of the event
    page.otherRoundStarts = () => page.push({ roundId: OTHER_ROUND, status: 'scheduled', startedAtMs: Date.now() + 10_000, stoppedAtMs: null, minutesLimit: 60, asOfMs: Date.now(), stateHash: 'other' });
    // The hub's heartbeat, every 40 s - until it falls silent with the connection still open
    page.hubSilent = false;
    setRepeating(() => {
        if (!page.hubSilent) {
            try {
                page.streams.at(-1)?.controller.enqueue(new TextEncoder().encode(':\n'));
            } catch (e) {
                // That stream is closed
            }
        }
    }, 40_000);
    page.close = async () => {
        await leave();
        assert.deepEqual(failures, [], 'the page threw');
    };

    page.shows(['Mate', 'Zoe'], 'the strip shows both - no test otherwise');

    return page;
}

const scenarios = {
    async 'the heartbeat says which connection of the video hall is this device\'s: with every beat, at once after a rejoin, and once more when a beat was under way'() {
        const page = await openPage();
        assert.ok(page.beats.length > 0 && page.beats.at(-1).connection?.id === 'join-1', JSON.stringify(page.beats));

        // Quiet: no beat but the usual ones
        await pass(60_000);
        const gaps = page.beats.slice(1).map(({ at }, i) => at - page.beats[i].at).slice(-3);
        assert.ok(gaps.every((gap) => gap >= 2900), JSON.stringify(gaps));

        const before = page.beats.length;
        page.rejoins('join-2');
        await settle();
        assert.deepEqual(page.beats.slice(before).map(({ at, connection }) => [at, connection.id]), [[now, 'join-2']], 'at once, one beat');

        // The beat under way says the id before: another one follows its answer
        await pass(1000);
        let answered;
        page.slowBeat = new Promise((resolve) => { answered = resolve; });
        page.rejoins('join-3');
        page.rejoins('join-4');
        await settle();
        assert.equal(page.beats.length, before + 2);
        page.slowBeat = null;
        answered();
        await settle();
        assert.deepEqual(page.beats.slice(before + 1).map(({ connection }) => connection.id), ['join-3', 'join-4']);
        await page.close();
    },

    async 'another round\'s clock push has the people read again at once: who solves there leaves the strip, tile and subscription'() {
        const page = await openPage();
        const reads = page.reads.length;
        page.people = { ...page.people, people: [{ ...ZOE, strip: undefined }, MATE] };
        await page.otherRoundStarts();
        await pass(SPREAD_MS);
        assert.equal(page.reads.length, reads + 1, 'read for the push - not by the minute\'s net');
        page.shows(['Mate'], 'before GO');

        // Done there: the next answer marks her again
        page.people = { ...page.people, people: [ZOE, MATE] };
        await pass(NET_MS + SPREAD_MS);
        page.shows(['Mate', 'Zoe']);
        await page.close();
    },

    async 'the read after the push fails or hangs: before GO only the own team and who solves the shown round stay; a good answer brings the rest back'() {
        for (const trouble of ['fails', 'hangs']) {
            const page = await openPage();
            const reads = page.reads.length;
            page.trouble = trouble;
            await page.otherRoundStarts();
            await pass(STALE_ANSWER_MS - 100);
            assert.ok(page.reads.length > reads, `${trouble}: asked - no test otherwise`);
            page.shows(['Mate', 'Zoe'], `${trouble}: a short trouble blinks nothing`);
            await pass(1000);
            page.shows(['Mate'], `${trouble}: gone before GO`);

            page.trouble = null;
            await pass(40_000);
            page.shows(['Mate', 'Zoe'], `${trouble}: the good answer`);
            await page.close();
        }
    },

    async 'a round added while the page is open starts - its own topic is not followed: the event\'s `online.venue` signal of a moved clock has the people read again; one of a voice or a camera does not'() {
        const page = await openPage();
        const reads = page.reads.length;
        await page.push({ type: 'online.venue', roundId: ROUND });
        await pass(SPREAD_MS);
        assert.equal(page.reads.length, reads, 'a voice, a hand, a camera: 150 pages read nothing here');

        page.people = { ...page.people, people: [{ ...ZOE, strip: undefined }, MATE] };
        await page.push({ type: 'online.venue', roundId: ROUND, clock: true });
        await pass(SPREAD_MS);
        assert.equal(page.reads.length, reads + 1, 'read for the signal - not by the minute\'s net');
        page.shows(['Mate'], 'before GO');
        await page.close();
    },

    async 'without a live stream (the hub is down) "Start in 10 s" is found by the page itself: the solver is gone before GO - also when that read fails or hangs'() {
        const gap = CAMERAS_WITHOUT_STREAM_MS + CAMERAS_WITHOUT_STREAM_SPREAD_MS / 2;

        for (const trouble of [null, 'fails', 'hangs']) {
            const page = await openPage({ hubDown: true });
            const from = page.reads.at(-1);
            await pass(5 * gap - (now - from) + 1);
            assert.deepEqual(page.reads.slice(-3).map((at) => Math.round(at - from)), [3, 4, 5].map((n) => n * gap), 'read every 7-8 s');

            for (let i = 0; i < 20; i++) {
                await pass(1000);
                page.shows(['Mate', 'Zoe'], 'reads that answer blink nothing');
            }

            // Pressed a moment after a read
            while (page.reads.at(-1) !== now) {
                await pass(1);
            }

            await pass(1);
            page.trouble = trouble;
            page.people = { ...page.people, people: [{ ...ZOE, strip: undefined }, MATE] };
            await pass(9_500);
            page.shows(['Mate'], `${trouble ?? 'answers'}: gone before GO`);
            await page.close();
        }
    },

    async 'the stream drops: nothing blinks, the people are read by themselves from then on'() {
        const page = await openPage();
        await pass(100_000);
        page.hubDown = true;
        page.streams.at(-1).controller.close();
        const reads = page.reads.length;

        for (let i = 0; i < 40; i++) {
            await pass(500);
            page.shows(['Mate', 'Zoe'], `${(i + 1) / 2} s after the drop`);
        }

        assert.ok(page.reads.length >= reads + 2, `${page.reads.length - reads} reads`);
        await page.close();
    },

    async 'a quiet page with nothing to read again keeps its strip'() {
        const page = await openPage();

        for (let i = 0; i < 20; i++) {
            await pass(NET_MS / 4);
            page.shows(['Mate', 'Zoe'], `after ${(i + 1) * NET_MS / 4000} s`);
        }

        await page.close();
    },

    async 'a start the page was told of comes near (`stripChangesAtMs`): read then without any push - and closed when that read fails'() {
        const page = await openPage({ stripChangesAtMs: Date.now() + 30_000 });
        const reads = page.reads.length;
        page.trouble = 'fails';
        await pass(19_900);
        assert.equal(page.reads.length, reads, 'not before the moment');
        await pass(100 + CHANGE_READ_AFTER_MS + SPREAD_MS);
        assert.equal(page.reads.length, reads + 1);
        page.shows(['Mate', 'Zoe']);
        await pass(STALE_ANSWER_MS);
        page.shows(['Mate']);
        await page.close();
    },

    async 'the page shown again, online again, its stream open again after a drop: the people are read again - a push may have been missed'() {
        const page = await openPage();
        const readsAfter = async (act) => {
            await pass(10_000);
            const reads = page.reads.length;
            await act();
            await pass(3000);

            return page.reads.length - reads;
        };
        const visibility = (value) => {
            Object.defineProperty(w.document, 'visibilityState', { value, configurable: true });
            w.document.dispatchEvent(new w.Event('visibilitychange'));
        };
        assert.equal(await readsAfter(async () => visibility('hidden')), 0);
        assert.equal(await readsAfter(async () => visibility('visible')), 1, 'shown again');
        assert.equal(await readsAfter(async () => w.dispatchEvent(new w.Event('online'))), 1, 'online again');
        const streams = page.streams.length;
        assert.equal(await readsAfter(async () => page.streams.at(-1).controller.close()), 1, 'the stream open again');
        assert.equal(page.streams.length, streams + 1, 'no test otherwise');
        await page.close();
    },

    async 'back after more than a few seconds - hidden, offline, asleep, the stream gone: whoever may be solving is gone at once, until the first answer read since then'() {
        const hidden = (value) => {
            Object.defineProperty(w.document, 'visibilityState', { value: value ? 'hidden' : 'visible', configurable: true });
            w.document.dispatchEvent(new w.Event('visibilitychange'));
        };
        const ways = {
            hidden: { go: () => hidden(true), back: () => hidden(false) },
            offline: { go: () => w.dispatchEvent(new w.Event('offline')), back: () => w.dispatchEvent(new w.Event('online')) },
            asleep: {
                go: () => {},
                // Nothing ran meanwhile: only the wall clock went on
                back: () => { slept += 6000; },
                noticed: 1000,
            },
            stream: {
                go: (page) => { page.hubDown = true; page.streams.at(-1).controller.close(); },
                // Opened again after 1 s and 2 s (failed), then 5 s later
                back: (page) => { page.hubDown = false; },
                noticed: 2500,
            },
        };

        for (const [way, { go, back, noticed = 0 }] of Object.entries(ways)) {
            for (const trouble of ['fails', 'hangs', null]) {
                const page = await openPage();
                await go(page);
                await pass(way === 'asleep' ? 0 : 6000);
                // She solves the other round by now; nothing told this page
                page.people = { ...page.people, people: [{ ...ZOE, strip: undefined }, MATE] };
                page.trouble = trouble ?? 'hangs';
                await back(page);
                await settle();

                if (noticed > 0) {
                    await pass(noticed);
                }

                page.shows(['Mate'], `${way}, ${trouble ?? 'answers'}: at once`);
                await pass(5000);
                page.shows(['Mate'], `${way}, ${trouble ?? 'answers'}: no good answer, no trust`);
                page.people = { ...page.people, people: [ZOE, MATE] };
                page.trouble = null;
                await pass(40_000);
                page.shows(['Mate', 'Zoe'], `${way}, ${trouble ?? 'answers'}: the good answer brings her back`);
                await page.close();
            }
        }

        // A look at another app for a moment, the stream's own reopening every ten minutes: nothing blinks
        for (const way of ['hidden', 'stream']) {
            const page = await openPage();

            if (way === 'hidden') {
                hidden(true);
                await pass(3000);
                hidden(false);
            } else {
                page.streams.at(-1).controller.close();
            }

            for (let i = 0; i < 40; i++) {
                await pass(250);
                page.shows(['Mate', 'Zoe'], `${way} for a moment, ${(i + 1) / 4} s`);
            }

            await page.close();
        }
    },

    async 'the stream open but silent (the network half dead): for the strip it is gone after 50 s, not after 100 s'() {
        const page = await openPage();
        await pass(90_000);
        page.hubSilent = true;
        page.trouble = 'fails';
        const streams = page.streams.length;

        // The last heartbeat came at most 40 s ago
        await pass(CAMERAS_SILENCE_MS - 40_000 - 1000);
        page.shows(['Mate', 'Zoe']);
        await pass(41_000);
        page.shows(['Mate'], `${CAMERAS_SILENCE_MS / 1000} s after its last byte`);
        assert.equal(page.streams.length, streams, 'the stream itself is not given up yet');

        page.trouble = null;
        await pass(15_000);
        assert.equal(page.streams.length, streams);
        page.shows(['Mate', 'Zoe'], 'read by itself from then on');
        await page.close();
    },
};

const results = {};

for (const [name, scenario] of Object.entries(scenarios)) {
    try {
        await scenario();
        results[name] = 'ok';
    } catch (error) {
        results[name] = `${error?.stack ?? error}\n${failures.slice(0, 5).join('\n')}`;
        await leave();
    }
}

process.stdout.write(JSON.stringify(results), () => process.exit(0));
