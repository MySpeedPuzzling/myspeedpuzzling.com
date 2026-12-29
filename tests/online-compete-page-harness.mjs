// The compete page itself (assets/controllers/compete_controller.js with the real Stimulus in jsdom) with its live video on -
// the real stream reader, PeopleDirectory, video page and runtime; only the network, the video room and the clock are fakes.
// The strip of "other participants" (venue-parts.md §4 "As built: F2"): another round's clock has the people read again, and
// it fails closed when no newer answer comes. Prints {scenario: "ok" | error} as JSON - tests/OnlineCompetePageScriptTest.php
// asserts every one is "ok".

import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createRequire, registerHooks } from 'node:module';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(require.resolve('@hotwired/stimulus').replace(/stimulus(\.umd)?\.js$/, 'stimulus.js')).href;
const adapterUrl = new URL('../assets/online/realtimekit_session.js', import.meta.url).href;
// The room's adapter: everything of the real one but the join
const adapter = `export * from '${adapterUrl}'; export const joinRoom = (options) => globalThis.joinFakeRoom(options);`;
registerHooks({
    resolve(specifier, context, next) {
        if (specifier === '@hotwired/stimulus') {
            return { url: stimulusUrl, format: 'module', shortCircuit: true };
        }

        if (specifier === './realtimekit_session.js' && context.parentURL?.endsWith('/live_session.js')) {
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
const { emptyProgress, loadConsent, runKeyOf, saveConsent, saveDeviceMode, saveIntroSeen, saveProgress } = await import('../assets/online/compete_flow.js');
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
async function openPage({ people = [ZOE, MATE], stripChangesAtMs = null, hubDown = false, phone = null } = {}) {
    failures.length = 0;
    slept = 0;
    w.localStorage.clear();

    if (phone === null || phone.secondScreen) {
        w.localStorage.setItem(STORAGE_SECOND_SCREEN + ME, '1');
    }

    // Through the welcome, never "I'm ready" (ready-step.md)
    if (phone?.welcomed) {
        saveConsent(w.localStorage, ME);
        saveIntroSeen(w.localStorage, ME, Date.now());
    }

    if (phone?.ready) {
        saveConsent(w.localStorage, ME);
        const first = phone.state();
        saveProgress(w.localStorage, ME, first.round.id, { ...emptyProgress(), ready: true, takenOver: phone.wasTakenOver === true, teamConsent: first.team?.id ?? false }, runKeyOf(first));
    } else if (phone?.teamConsent) {
        // The phone holder agreed to the photos for the table, not ready yet
        const first = phone.state();
        saveProgress(w.localStorage, ME, first.round.id, { ...emptyProgress(), teamConsent: first.team.id }, runKeyOf(first));
    }

    if (phone?.controls) {
        w.localStorage.setItem('msp-online-device', 'phone-a-a');
        saveDeviceMode(w.localStorage, ME, 'controls');
        phone.pairs = [['phone-b', 'phone-a-a']];
    }

    const state = phone !== null ? phone.state : () => ({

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
    const page = { people: { people, hosts: [], self: ME, stripChangesAtMs }, trouble: null, published: 0, reads: [], states: [], events: [], sent: [], sentAt: [], streams: [], hubDown, beats: [], slowBeat: null };
    // This page's camera goes out into the video hall under another id (compete_video_runtime.js - this page has none itself)
    page.goesOut = (id) => {
        const { video } = page.app.getControllerForElementAndIdentifier(w.document.body.firstElementChild, 'compete').videoPage;
        video.ownConnection = () => ({ id, sinceMs: Date.now() });
        video.onOwnConnection();
    };

    // The room: everybody's camera goes out all the time - who is shown is the page's decision alone
    const camera = (id) => ({ source: 'camera', isMuted: false, isDesired: false, setSubscribed(on) { this.isDesired = on; }, setVideoDimensions() {} });
    page.cameras = { Zoe: camera(), Mate: camera() };
    const room = [[ZOE, page.cameras.Zoe], [MATE, page.cameras.Mate]]
        .map(([person, publication]) => ({ identity: person.video, kind: 'participant', id: person.id, name: '', camera: publication, microphone: null, screen: null }));
    globalThis.joinFakeRoom = async () => {
        const off = () => () => {};

        return {
            onParticipants: (listener) => { listener(room); return () => {}; },
            onConnectionState: off, attach: off,
            publish: async () => { page.published += 1; }, unpublish: async () => {}, replaceTrack: async () => {}, leave: async () => {},
            setVoices() {}, setCameras() {},
            ownConnection: () => 'watching',
        };
    };

    globalThis.fetch = async (url, { signal = null, body = null, keepalive = false } = {}) => {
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
                return json({ provider: 'realtimekit', token: 'key', identity: `p:${ME}`, voices: ['h:*'] });
            case '/state':
                page.states.push(now);

                return phone?.stateFails ? json({ error: 'server' }, 500) : json(state());
            case '/events': {
                const sent = JSON.parse(body).events;
                page.events.push(...sent.map(({ type }) => type));
                page.sent.push(...sent);
                page.sentAt.push(...sent.map(({ type }) => ({ type, at: now, seq: page.beats.length })));

                return json({ acks: sent.map(({ id }) => id), refused: [] });
            }
            case '/heartbeat':
                page.beats.push({ at: now, connection: JSON.parse(body).connection, visible: JSON.parse(body).visible, keepalive: keepalive === true, keys: Object.keys(JSON.parse(body)) });
                await page.slowBeat;
                await phone?.slowBeat;

                if (phone?.beatFails) {
                    return json({ error: 'server' }, 503);
                }

                return json({ serverNowMs: Date.now(), ...phone?.beat() });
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
        <button data-compete-show="wakeTap" data-action="compete#wakeUp" hidden></button>
        <button data-compete-show="hostsTap" data-action="compete#wakeUp" hidden></button>
        <p data-compete-show="hostsVoice" hidden><span data-compete-field="hostsLine"></span><button data-action="compete#silenceHosts"></button></p>
        <button data-compete-show="cameraAlert" data-action="compete#restartCamera" hidden><span data-compete-show="cameraAlertOff">The camera is off</span><span data-compete-show="cameraAlertBack" hidden>Tap to turn your camera back on</span></button>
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

    page.element = w.document.body.firstElementChild;
    page.controller = page.app.getControllerForElementAndIdentifier(page.element, 'compete');
    page.screen = () => page.element.dataset.screen;

    if (phone === null) {
        page.shows(['Mate', 'Zoe'], 'the strip shows both - no test otherwise');
    }

    return page;
}

/**
 * A camera for the page (jsdom has none): getUserMedia answers a live track - `opened()` counts the asks
 */
function fakeCamera() {
    let opened = 0;
    let last = null;
    const track = () => ({
        kind: 'video', readyState: 'live', muted: false, enabled: true, listeners: {},
        getSettings: () => ({ width: 1280, height: 720, frameRate: 30, facingMode: 'environment' }),
        getCapabilities: () => ({}), getConstraints: () => ({}),
        addEventListener(type, listener) { (this.listeners[type] ??= []).push(listener); },
        removeEventListener(type, listener) { this.listeners[type] = (this.listeners[type] ?? []).filter((one) => one !== listener); },
        stop() { this.readyState = 'ended'; },
        clone() { return track(); },
        // What iOS does to a hidden page's camera
        fire(type) { this.muted = type === 'mute' ? true : type === 'unmute' ? false : this.muted; (this.listeners[type] ?? []).forEach((listener) => listener()); },
    });
    const mediaDevices = {
        async getUserMedia() {
            opened++;
            const video = track();
            last = video;

            return { getVideoTracks: () => [video], getTracks: () => [video], getAudioTracks: () => [] };
        },
        enumerateDevices: async () => [],
        addEventListener() {}, removeEventListener() {},
    };
    Object.defineProperty(globalThis.navigator, 'mediaDevices', { value: mediaDevices, configurable: true });

    return { opened: () => opened, track: () => last, remove: () => delete globalThis.navigator.mediaDevices };
}

const PAIR = { id: ID(77), name: 'The Edge Pieces', members: [{ name: 'Me' }, { name: 'Mate' }], everyoneHasLink: true };

/**
 * A phone of one member of a pair (or of one person) while the round runs - `taps` is what the other phone recorded
 */
function aPhone({ ready = false, secondScreen = false, team = PAIR, video = false, welcomed = false, camera = 'required', asksReady = true, waiting = false } = {}) {
    // `waiting`: no start yet (the lobby) - else running for ten minutes
    const startedAtMs = waiting ? null : Date.now() - 10 * 60_000;
    const phone = { ready, secondScreen, welcomed, taps: [], review: 'pending', endedAtMs: null, takenOverBy: null, startedAtMs };
    phone.tap = () => ({ eventId: ID(500 + phone.taps.length), deviceId: 'phone-b', momentMs: Date.now(), receivedAtMs: Date.now(), undone: false, continued: false, takenBackAtMs: null });
    phone.state = () => ({
        serverNowMs: Date.now(), asOfMs: Date.now(),
        participant: { id: ME, name: 'Me', connectedPlayer: null },
        competition: { id: 'c', name: 'Cup' },
        round: {
            id: ROUND, name: 'Pairs', minutesLimit: 60, piecesTotal: 500, status: phone.endedAtMs !== null ? 'ended' : phone.startedAtMs === null ? 'waiting' : 'running',
            startedAtMs: phone.startedAtMs, stoppedAtMs: phone.endedAtMs, endsAtMs: phone.startedAtMs === null ? null : phone.startedAtMs + 3_600_000, stateHash: `h${phone.endedAtMs}${phone.startedAtMs}`,
            settings: { detection: 'off', video, camera, unfinishedMeasure: 'left', ...(asksReady ? {} : { asksReady: false }) },
        },
        entry: { confirmedMomentMs: null, candidates: 0, taps: phone.taps.length, reportedPieces: null, review: phone.review, runTaps: phone.taps, devices: [], pairs: phone.pairs ?? [] },
        team,
        mercure: { url: 'https://msp.test/hub', topics: [`/round-stopwatch/${ROUND}`], public: true },
    });
    phone.beat = () => ({ roundId: ROUND, stateHash: `h${phone.endedAtMs}${phone.startedAtMs}`, takenOverBy: phone.takenOverBy });

    return phone;
}

/**
 * A phone that stays with the result of a round that ended; the next one is `next` - its time to get ready comes 20 s after
 * the page opened
 */
function aStayingPhone() {
    const endedAtMs = Date.now() - 600_000;
    const staysUntilMs = Date.now() + 20_000;
    const phone = { ready: true, next: { status: 'waiting', startedAtMs: null }, calledAtMs: null, stateFails: false };
    const goes = () => Date.now() >= staysUntilMs || phone.calledAtMs !== null;
    const round = (id, name, clock) => ({ id, name, minutesLimit: 60, piecesTotal: 500, stoppedAtMs: null, endsAtMs: null, settings: { detection: 'off', video: false, camera: 'none' }, ...clock });
    phone.state = () => ({
        serverNowMs: Date.now(), asOfMs: Date.now(),
        participant: { id: ME, name: 'Me', connectedPlayer: null },
        competition: { id: 'c', name: 'Cup' },
        entry: { confirmedMomentMs: null, candidates: 0, taps: 1, reportedPieces: null, review: 'pending', runTaps: [], devices: [], pairs: [] },
        team: null,
        mercure: { url: 'https://msp.test/hub', topics: [`/round-stopwatch/${ROUND}`, `/round-stopwatch/${OTHER_ROUND}`], public: true },
        ...(goes()
            ? { earlierRounds: true, ...(phone.calledAtMs === null ? {} : { calledAtMs: phone.calledAtMs }), round: round(OTHER_ROUND, 'Final', { ...phone.next, stateHash: JSON.stringify(phone.next) }) }
            : { nextRound: { id: OTHER_ROUND, name: 'Final', startsAtMs: staysUntilMs + 1_200_000, staysUntilMs }, round: round(ROUND, 'Heat', { status: 'ended', startedAtMs: endedAtMs - 1_200_000, stoppedAtMs: endedAtMs, stateHash: 'over' }) }),
    });
    phone.beat = () => (goes()
        ? { roundId: OTHER_ROUND, stateHash: JSON.stringify(phone.next), takenOverBy: null, calledAtMs: phone.calledAtMs }
        : { roundId: ROUND, stateHash: 'over', takenOverBy: null });

    return phone;
}

/**
 * ... with a window open on it when the time comes: the page waits
 */
async function openHeldPage() {
    const phone = aStayingPhone();
    const page = await openPage({ phone });
    page.element.append(w.document.createElement('dialog'));
    page.element.lastElementChild.setAttribute('open', '');
    page.at = () => page.controller.state.round.id;
    await pass(40_000);
    assert.equal(page.at(), ROUND, 'it waits - no test otherwise');
    assert.equal(page.screen(), 'after');

    return { page, phone };
}

/**
 * A phone's two cameras, one at a time (an iPhone): `refuse` = the back camera does not open (busy, gone)
 */
function twoCameras({ refuse = false, cameras = 2 } = {}) {
    const media = { calls: [], live: [], held: null };
    const track = (facingMode) => {
        const listeners = {};
        const made = {
            kind: 'video', readyState: 'live', muted: false, facingMode,
            getSettings: () => ({ facingMode, width: 1280, height: 720 }),
            addEventListener: (type, listener) => { listeners[type] = listener; },
            removeEventListener: (type) => { delete listeners[type]; },
            // The worst a browser does: a stopped track still says `ended` to whoever listens
            stop() { made.readyState = 'ended'; media.live = media.live.filter((one) => one !== made); listeners.ended?.(); },
        };

        return made;
    };
    // hold(): the next camera opens only on release() - the 1-3 s a phone takes
    media.hold = () => {
        let release = () => {};
        media.held = new Promise((resolve) => { release = resolve; });

        return () => { media.held = null; release(); };
    };
    media.devices = {
        async getUserMedia(constraints) {
            media.calls.push(constraints);

            if (media.held !== null) {
                await media.held;
            }

            const wanted = constraints.video?.facingMode?.ideal ?? constraints.video?.facingMode?.exact ?? 'user';

            if (media.live.length > 0 || (refuse && wanted === 'environment')) {
                throw Object.assign(new Error('Could not start video source'), { name: 'NotReadableError' });
            }

            const made = track(wanted);
            media.live.push(made);

            return { getVideoTracks: () => [made], getTracks: () => [made] };
        },
        enumerateDevices: async () => Array.from({ length: cameras }, (_, n) => ({ kind: 'videoinput', deviceId: `camera-${n}`, label: '' })),
    };

    return media;
}

const IPHONE_AGENT = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_7 like Mac OS X) AppleWebKit/605.1.15 Version/27.2 Mobile/15E148 Safari/604.1';

/**
 * The compete page's own camera parts (compete_controller.js) on a round's screen - the rest of the page is not there.
 * `page.ring`: a frame the ring holds (the ±5 s for the bursts); `page.media`: the photos queued; `page.recorded`: events.
 */
async function filmingPage({ screen = 'running', refuse = false, userAgent = IPHONE_AGENT, cameras = 2 } = {}) {
    const { Camera } = await import('../assets/online/camera.js');
    const media = twoCameras({ refuse, cameras });
    const page = { cancelled: 0, renders: 0, media, holds: [], queued: [], recorded: [], ring: null, stills: 0 };
    const controller = Object.assign(Object.create(CompeteController.prototype), {
        screen,
        practice: null,
        closed: false,
        cameraSwitching: false,
        cameraSwitched: null,
        cameraWantedNow: true,
        cameraLostRecorded: false,
        cameraOpening: false,
        state: { round: { id: ROUND } },
        progress: { ready: true },
        view: { screen: 'running' },
        clock: { stamp: () => ({ clientMs: Date.now() }), serverNow: () => Date.now() },
        frameBuffer: {
            cancelAll: () => { page.cancelled += 1; },
            frameNear: (momentMs, withinMs) => (page.ring !== null && Math.abs(page.ring.captureMs - momentMs) <= withinMs ? page.ring : null),
            size: () => 0,
            burst: () => new Promise(() => {}),
        },
        // The camera's picture: there while a camera is live and shown
        grabber: {
            hasFrames: () => controller.camera.status === 'live' && controller.videoTarget.srcObject !== null,
            still: async () => {
                page.stills += 1;

                return { blob: `still of ${controller.camera.track.facingMode}`, captureMs: Date.now() };
            },
            isRunning: () => false,
        },
        mayRecord: () => true,
        record: (type) => { page.recorded.push(type); return 'id'; },
        enqueueMedia: async (item) => { page.queued.push(item); },
        withCamera: () => true,
        cameraIsWanted: () => true,
        requestRender() {
            page.renders += 1;
            // What live video is handed on each frame (compete_video_page.js → runtime `holdCamera`)
            page.holds.push([controller.cameraSwitching, controller.camera.track !== null, controller.showsSwitchInRound(controller.screen)]);
        },
    });
    // Stimulus' own getters, here plain values
    Object.defineProperty(controller, 'element', { value: { dataset: {} } });
    Object.defineProperty(controller, 'videoTarget', { value: { srcObject: null, play: () => Promise.resolve() } });
    controller.camera = new Camera({
        mediaDevices: media.devices,
        storage: w.localStorage,
        userAgent,
        onChange: () => controller.cameraChanged(),
        onTrackEvent: (event) => controller.cameraTrackEvent(event),
    });
    await controller.camera.open({ facing: 'user' });
    await settle();
    page.controller = controller;
    page.cancelled = 0;
    page.holds = [];

    return page;
}

/**
 * The Finished button of a template (its real data-action), put on the page: `press` / `cancel` / `click` are what a
 * browser sends for a tap (pointerdown, then click after the lift), a scroll begun on it (pointerdown, pointercancel,
 * no click) and a keyboard (a click alone, detail 0)
 */
function finishedButton(page, template) {
    const action = readFileSync(new URL(`../templates/compete/${template}`, import.meta.url), 'utf8').match(/class="compete-finish" data-action="([^"]+)"/)[1];
    // Stimulus asks whether an event is a key's or a mouse's
    globalThis.KeyboardEvent ??= w.KeyboardEvent;
    globalThis.MouseEvent ??= w.MouseEvent;
    const button = w.document.createElement('button');
    button.dataset.action = action;
    page.element.append(button);
    const fire = (type, init = {}) => {
        const event = new w.MouseEvent(type, { bubbles: true, cancelable: true, ...init });
        // On performance.now()'s clock, as a browser stamps it
        Object.defineProperty(event, 'timeStamp', { value: performance.now() });
        button.dispatchEvent(event);
    };

    return {
        action,
        press: () => fire('pointerdown', { button: 0 }),
        cancel: () => fire('pointercancel'),
        click: (detail = 1) => fire('click', { detail }),
    };
}

const scenarios = {
    async 'a finger starts the sound where it is lifted: a tap anywhere brings the held back voice back, a scroll does not'() {
        const page = await openPage();
        // The browser lets a finger start sound at pointerup only (the HTML standard's activation triggering input events)
        let activated = false;
        const context = { state: 'suspended', resume() { this.state = activated ? 'running' : this.state; return Promise.resolve(); } };
        page.controller.voiceContext = context;
        const fire = (type) => {
            activated = type === 'pointerup';
            page.element.dispatchEvent(new w.MouseEvent(type, { bubbles: true, cancelable: true }));
            activated = false;
        };
        fire('pointerdown');
        fire('pointercancel');
        assert.equal(context.state, 'suspended');
        fire('pointerdown');
        fire('pointerup');
        assert.equal(context.state, 'running');
        await page.close();
    },

    async 'loaded again in the middle of a run while a host talks: one tap on "Tap here" brings the beeps, the host and the screen lock - nothing asks a second time'() {
        const camera = fakeCamera();
        const contexts = [];
        const Before = globalThis.AudioContext;
        // A browser before the first tap of the page: every context stands still
        let activated = false;
        const node = () => ({ connect: (to) => to ?? node(), disconnect() {}, start() {}, stop() {}, gain: { value: 1, setValueAtTime() {}, linearRampToValueAtTime() {}, exponentialRampToValueAtTime() {}, cancelScheduledValues() {} }, frequency: { value: 0, setValueAtTime() {} } });
        globalThis.AudioContext = w.AudioContext = class {
            state = 'suspended';
            currentTime = 0;
            sampleRate = 48000;
            destination = {};
            constructor() { contexts.push(this); }
            resume() { this.state = activated ? 'running' : this.state; return Promise.resolve(); }
            close() { this.state = 'closed'; return Promise.resolve(); }
            createBuffer() { return {}; }
            createBufferSource = node;
            createGain = node;
            createOscillator = node;
            createAnalyser = node;
            createDynamicsCompressor = node;
            createMediaStreamSource = node;
            createMediaElementSource = node;
        };
        const locks = [];
        Object.defineProperty(globalThis.navigator, 'wakeLock', { configurable: true, value: { request: async () => { locks.push(activated); if (!activated) { throw new DOMException('no', 'NotAllowedError'); } return { released: false, addEventListener() {}, removeEventListener() {}, release: async () => {} }; } } });

        try {
            const page = await openPage({ phone: aPhone({ ready: true, team: null, video: true }) });
            assert.equal(page.screen(), 'running');
            // Ida talks: her voice as the video hall hands it out
            const { videoPage } = page.controller;
            const snapshot = videoPage.video.snapshot.bind(videoPage.video);
            videoPage.video.snapshot = () => ({ ...snapshot(), hall: 'connected', talking: ['Ida'], speaking: ['Ida'] });
            await pass(3000);
            const shown = (part) => !page.element.querySelector(`[data-compete-show="${part}"]`).hidden;
            assert.deepEqual([shown('wakeTap'), shown('hostsTap'), shown('hostsVoice')], [true, false, false], 'one request at a time');

            globalThis.KeyboardEvent ??= w.KeyboardEvent;
            globalThis.MouseEvent ??= w.MouseEvent;
            const banner = page.element.querySelector('[data-compete-show="wakeTap"]');
            const states = [];
            activated = true;
            banner.dispatchEvent(new w.MouseEvent('pointerdown', { bubbles: true, cancelable: true }));
            banner.dispatchEvent(new w.MouseEvent('pointerup', { bubbles: true, cancelable: true }));
            banner.click();
            activated = false;

            for (let i = 0; i < 40; i++) {
                await pass(100);
                states.push(shown('hostsTap'));
            }

            assert.ok(!states.includes(true), 'the row never asks after the banner did');
            assert.deepEqual([shown('wakeTap'), shown('hostsVoice')], [false, true]);
            assert.ok(contexts.length >= 2, 'the beeps\' context and the voices\'');
            assert.deepEqual([...new Set(contexts.map((context) => context.state))], ['running']);
            assert.equal(locks.at(-1), true, 'the screen stays on');
            await page.close();
        } finally {
            globalThis.AudioContext = w.AudioContext = Before;
            delete globalThis.navigator.wakeLock;
            camera.remove();
        }
    },

    async 'Finished counts a completed tap, at its touch: a touch alone or a scroll begun on it records nothing; a keyboard counts now; the practice too'() {
        const phone = aPhone({ team: null, welcomed: true });
        const page = await openPage({ phone });
        await pass(10_000);
        assert.equal(page.screen(), 'running');
        const finished = finishedButton(page, '_screens_round.html.twig');
        assert.match(finished.action, /pointercancel->/, 'a scroll lets the touch go');
        await settle();
        const finishes = () => page.controller.progress.finishes.map(({ momentMs }) => momentMs);
        const taps = () => page.sent.filter(({ type }) => type === 'finish.button').length;
        const at = (perf) => Math.round(page.controller.clock.toServerMs(perf));

        // The touch alone - an accidental one, or a finger resting on the button
        finished.press();
        await pass(3000);
        // A scroll that starts on the button: the browser cancels the pointer, no click comes
        finished.press();
        await pass(120);
        finished.cancel();
        await pass(3000);
        assert.equal(page.screen(), 'running', 'still solving');
        assert.deepEqual(finishes(), []);

        // A tap: the click after the lift is the finish, at the moment of the touch
        const touchedAt = performance.now();
        finished.press();
        await pass(180);
        finished.click();
        // The second tap of a double tap is no second finish
        finished.press();
        finished.click();
        assert.equal(page.screen(), 'finished');
        assert.deepEqual(finishes(), [at(touchedAt)], 'the touch\'s moment, not the lift');
        await pass(5000);
        assert.equal(taps(), 1, 'one finish sent');

        // Undone - then a keyboard (Enter / Space: a click without a pointer) finishes at once
        page.controller.undoFinish();
        assert.equal(page.screen(), 'running');
        await pass(500);
        const keyAt = performance.now();
        finished.click(0);
        assert.equal(page.screen(), 'finished');
        assert.equal(finishes().at(-1), at(keyAt));
        await page.close();

        // The practice round: the same button, the same rule
        const lobby = aPhone({ team: null, welcomed: true, waiting: true });
        const practising = await openPage({ phone: lobby });
        await pass(10_000);
        practising.controller.startPractice();
        await pass(12_000);
        const done = finishedButton(practising, '_screen_practice.html.twig');
        await settle();
        assert.notEqual(practising.controller.practice, null, 'a practice runs - no test otherwise');
        done.press();
        await pass(3000);
        done.press();
        await pass(100);
        done.cancel();
        await pass(1000);
        assert.equal(practising.controller.practice.finishMs, null, 'a touch or a scroll is no Done');
        const practiceTouch = performance.now();
        done.press();
        await pass(150);
        done.click();
        assert.equal(practising.controller.practice.finishMs, practising.controller.clock.toServerMs(practiceTouch));
        await practising.close();
    },

    async 'ready by itself (ready-step.md): never tapped at GO, the running screen; without the step, the lobby; never the place of the phone that competes'() {
        const readies = (page) => page.sent.filter(({ type }) => type === 'device.ready').map(({ data }) => ({ auto: data.auto === true, takeover: data.takeover, cameraOk: data.camera?.ok }));

        // With the step, a camera round that runs, the camera not on (no camera here): ready by itself within a few
        // seconds - the running screen with its camera bar, Finished there; the ready says it came without a camera
        {
            const phone = aPhone({ team: null, welcomed: true });
            const page = await openPage({ phone });
            await pass(10_000);
            assert.equal(page.controller.progress.ready, true);
            assert.equal(page.screen(), 'running');
            assert.deepEqual(readies(page), [{ auto: true, takeover: false, cameraOk: false }]);
            await page.close();
        }

        // With the step, before the start: the Get ready screen asks, nothing by itself
        {
            const phone = aPhone({ team: null, welcomed: true, waiting: true, camera: 'none' });
            const page = await openPage({ phone });
            await pass(30_000);
            assert.equal(page.screen(), 'checklist');
            assert.deepEqual(readies(page), []);
            await page.close();
        }

        // Without the step: from the welcome straight to the lobby, ready by itself there - no "Are you ready?"
        {
            const phone = aPhone({ team: null, welcomed: true, waiting: true, camera: 'none', asksReady: false });
            const page = await openPage({ phone });
            await pass(10_000);
            assert.equal(page.screen(), 'waiting');
            assert.equal(page.controller.progress.ready, true);
            assert.deepEqual(readies(page), [{ auto: true, takeover: false, cameraOk: false }]);
            await page.close();
        }

        // No heartbeat answers around GO (the page never learns who holds the entry): it goes on like a clock that is not
        // synced - ready by itself after the 4 s, the running screen with Finished; never held back from starting. The
        // server keeps such a ready from an entry another device holds (OnlineAutoReadyRule)
        for (const asksReady of [true, false]) {
            const phone = Object.assign(aPhone({ team: null, welcomed: true, camera: 'none', asksReady }), { beatFails: true });
            const page = await openPage({ phone });
            await pass(5_000);
            assert.equal(page.controller.holderKnown === true, false, 'no heartbeat answered');
            assert.ok(page.beats.length > 0, 'it did ask');
            assert.equal(page.controller.progress.ready, true, `asks ready: ${asksReady}`);
            assert.equal(page.screen(), 'running', `asks ready: ${asksReady}`);
            assert.deepEqual(readies(page), [{ auto: true, takeover: false, cameraOk: false }], `asks ready: ${asksReady}`);
            await page.close();
        }

        // ... and a pair's other phone holds the entry: this one says so and sends nothing - "Use this device instead"
        // is the person's choice, and takes it
        for (const asksReady of [true, false]) {
            const phone = Object.assign(aPhone({ welcomed: true, waiting: !asksReady, camera: 'none', asksReady }), { takenOverBy: 'phone-b' });
            const page = await openPage({ phone });
            await pass(30_000);
            assert.equal(page.screen(), asksReady ? 'checklist' : 'taken_over', `asks ready: ${asksReady}`);
            assert.deepEqual(readies(page), [], `asks ready: ${asksReady}`);

            if (!asksReady) {
                page.controller.claimHere();
                await pass(5_000);
                assert.deepEqual(readies(page), [{ auto: false, takeover: true, cameraOk: false }]);
                assert.equal(page.controller.progress.ready, true);
            }

            await page.close();
        }

        // A pair's phone in a camera round without the step: it films in the lobby on its way to its ready, so the ready
        // says the camera is on (never `no_camera` for every pair) - and it beats once its ready was stored, so a phone
        // that lost the race hears it within a second. The other phone, which knows its partner competes, films nothing.
        {
            const camera = fakeCamera();

            try {
                const phone = Object.assign(aPhone({ welcomed: true, waiting: true, asksReady: false }), { teamConsent: true });
                const page = await openPage({ phone });
                await pass(10_000);
                assert.equal(page.screen(), 'waiting');
                assert.ok(camera.opened() > 0, 'the camera opens before the ready');
                assert.deepEqual(readies(page), [{ auto: true, takeover: false, cameraOk: true }]);
                // `seq`: how many beats had come when the ready came - the next one asked after it was stored
                const stored = page.sentAt.find(({ type }) => type === 'device.ready');
                const next = page.beats[stored.seq];
                assert.ok(next !== undefined && next.at - stored.at < 1_000, 'a heartbeat right after the stored ready');
                await page.close();

                const opened = camera.opened();
                const follower = Object.assign(aPhone({ welcomed: true, waiting: true, asksReady: false }), { teamConsent: true, takenOverBy: 'phone-b' });
                const other = await openPage({ phone: follower });
                await pass(10_000);
                assert.deepEqual(readies(other), [], 'it follows');
                assert.equal(camera.opened(), opened, 'the follower films nothing');

                // "Use this device instead": the camera first, then the ready that takes the entry says it is on
                other.controller.claimHere();
                await pass(5_000);
                assert.deepEqual(readies(other), [{ auto: false, takeover: true, cameraOk: true }]);
                await other.close();

                // With the step, a pair's phone that never tapped and comes to a round that runs: on the Get ready screen
                // until its ready by itself, so it films on its way to it too
                const late = await openPage({ phone: Object.assign(aPhone({ welcomed: true }), { teamConsent: true }) });
                await pass(10_000);
                assert.deepEqual(readies(late), [{ auto: true, takeover: false, cameraOk: true }]);
                assert.equal(late.screen(), 'running');

                // A ready page tells its roles again (here the sound) while its camera is out for a moment: the camera
                // first, so the ready says it films (a ready without it does not film - `no_camera`)
                late.controller.camera.stop();
                late.controller.soundHere();
                await pass(5_000);
                assert.deepEqual(readies(late).at(-1), { auto: false, takeover: false, cameraOk: true });

                // ... but while "Switch camera" in the round turns to the other camera, nothing opens a camera over it:
                // the ready waits for the switch and tells once, with the camera on (as switchCameraInRound()'s finally)
                const before = readies(late).length;
                let switched = () => {};
                late.controller.cameraSwitched = new Promise((resolve) => { switched = resolve; });
                late.controller.cameraSwitching = true;
                late.controller.camera.stop();
                const openedBefore = camera.opened();
                // Asked twice meanwhile (the sound, then a mode change): still one telling after the switch
                late.controller.soundHere();
                late.controller.announceReady();
                await pass(3_000);
                assert.equal(readies(late).length, before, 'no ready while the camera switches');
                assert.equal(camera.opened(), openedBefore, 'no camera opened over the switch');
                await late.controller.camera.open({ facing: 'user' });
                late.controller.cameraSwitching = false;
                late.controller.cameraSwitched = null;
                switched();
                await pass(3_000);
                assert.equal(readies(late).length, before + 1, 'one ready after the switch');
                assert.deepEqual(readies(late).at(-1), { auto: false, takeover: false, cameraOk: true });
                await late.close();
            } finally {
                camera.remove();
            }
        }
    },

    async 'the phone switches apps while it films: the away beat at once, iOS\'s muted camera taken again 2 s after the return - after a long while only by the calm banner\'s tap'() {
        const camera = fakeCamera();
        const visibility = (value) => {
            Object.defineProperty(w.document, 'visibilityState', { value, configurable: true });
            w.document.dispatchEvent(new w.Event('visibilitychange'));
        };
        const banner = () => {
            const alert = w.document.querySelector('[data-compete-show="cameraAlert"]');

            return alert.hidden ? null : (alert.querySelector('[data-compete-show="cameraAlertBack"]').hidden ? 'off' : 'back');
        };

        try {
            const page = await openPage({ phone: aPhone({ ready: true, team: null }) });
            assert.equal(page.screen(), 'running');
            assert.equal(page.controller.camera.status, 'live', 'no test otherwise');
            const opened = camera.opened();

            // Hidden: one beat in that very task - before any timer - kept alive, saying hidden, a beat's very keys
            const beats = page.beats.length;
            visibility('hidden');
            await settle();
            assert.equal(page.beats.length, beats + 1, 'the away beat at once');
            assert.deepEqual([page.beats.at(-1).visible, page.beats.at(-1).keepalive], [false, true]);
            assert.deepEqual(page.beats.at(-1).keys, page.beats.at(-2).keys, 'nothing but the pinned keys');
            w.dispatchEvent(new w.Event('pagehide'));
            await settle();
            assert.equal(page.beats.length, beats + 1, 'pagehide after it: once per hiding');
            camera.track().fire('mute');
            await pass(20_000);

            // Back after 20 s, the camera still muted: no red banner for the moment iOS takes, then taken again
            visibility('visible');
            await pass(1_000);
            assert.equal(banner(), null, 'nothing for the moment iOS takes');
            assert.equal(camera.opened(), opened);
            await pass(1_100);
            assert.equal(camera.opened(), opened + 1, 'still muted after 2 s: taken again');
            assert.equal(page.controller.camera.status, 'live');
            assert.equal(banner(), null);

            // A long while away: never asked by itself (iOS would prompt with nobody tapping) - the calm banner asks
            visibility('hidden');
            camera.track().fire('mute');
            await pass(70_000);
            visibility('visible');
            await pass(1_000);
            assert.equal(banner(), null);
            await pass(5_000);
            assert.equal(camera.opened(), opened + 1, 'not asked by itself');
            assert.equal(banner(), 'back', '"Tap to turn your camera back on"');
            // The banner's tap (data-action="compete#restartCamera")
            page.controller.restartCamera();
            await pass(1_000);
            assert.equal(camera.opened(), opened + 2, 'the tap asks');
            assert.equal(banner(), null);

            // It comes back by itself: nothing asked, no banner
            visibility('hidden');
            camera.track().fire('mute');
            await pass(70_000);
            visibility('visible');
            camera.track().fire('unmute');
            await pass(5_000);
            assert.equal(camera.opened(), opened + 2);
            assert.equal(banner(), null);

            // Android lets the camera go while hidden: back after a short while, no red flash before the 600 ms reopen
            visibility('hidden');
            const released = camera.track();
            released.readyState = 'ended';
            released.fire('ended');
            await pass(8_000);
            visibility('visible');
            await pass(300);
            assert.equal(page.controller.camera.status, 'ended', 'not tried again yet');
            assert.equal(banner(), null, 'nothing red before the reopen');
            await pass(1_000);
            assert.equal(camera.opened(), opened + 3, 'reopened by itself');
            assert.equal(page.controller.camera.status, 'live');
            assert.equal(banner(), null);
            await page.close();
        } finally {
            camera.remove();
        }
    },

    async 'the welcome\'s "I understand - continue" without a box records the photo notice exactly as the box + Continue did: the stored flag and one `consent.given`'() {
        const record = async (withBox) => {
            const page = await openPage({ phone: aPhone({ team: null }) });
            assert.equal(page.screen(), 'welcome', 'no test otherwise');
            assert.equal(loadConsent(w.localStorage, ME), false);
            const form = w.document.createElement('form');
            form.setAttribute('data-action', 'submit->compete#giveConsent');
            // As the server sends it: disabled until the controller is there (an early tap would reload the page)
            form.innerHTML = `${withBox ? '<input type="checkbox" data-compete-target="consentBox">' : ''}<button type="submit" data-compete-target="consentButton" disabled>I understand - continue</button>`;
            page.element.append(form);
            await settle();
            assert.equal(form.querySelector('button').disabled, withBox, withBox ? 'the box still decides' : 'the controller is there: the button takes the tap');
            // What the form's submit calls (data-action="submit->compete#giveConsent")
            const submit = () => page.controller.giveConsent({ preventDefault() {} });

            if (withBox) {
                // The old page: an unticked box still holds it back
                submit();
                await pass(5_000);
                assert.equal(loadConsent(w.localStorage, ME), false, 'the box unticked: nothing');
                form.querySelector('input').checked = true;
            }

            submit();
            await pass(5_000);
            const stored = loadConsent(w.localStorage, ME);
            const given = page.events.filter((type) => type === 'consent.given').length;
            await page.close();

            return { stored, given };
        };

        const before = await record(true);
        const now = await record(false);
        assert.deepEqual(before, { stored: true, given: 1 }, 'the box + Continue (as before)');
        assert.deepEqual(now, before, 'the button alone: the same');
    },

    async 'Switch camera during the round: the frames kept stay, live video holds its publication until the other camera comes; a camera that does not open gives back the one it had'() {
        w.localStorage.clear();
        const page = await filmingPage();
        const { controller } = page;
        assert.equal(controller.mayPutSwitchInRound('running'), true, 'the button shows on the running screen');
        assert.equal(controller.mayPutSwitchInRound('waiting'), true, 'and on the waiting screen');

        await controller.switchCameraInRound();
        assert.equal(controller.camera.status, 'live');
        assert.equal(controller.camera.settings().facingMode, 'environment');
        assert.equal(page.media.live.length, 1);
        assert.equal(page.cancelled, 0, 'the frames kept so far stay (a burst, a paired camera device\'s 60 s)');
        assert.equal(controller.cameraSwitching, false);
        assert.ok(page.holds.some(([holding, track]) => holding && !track), 'while the other camera opens, live video is told to hold');
        assert.ok(page.holds.every(([, , shown]) => shown), 'the button stays (disabled while it switches): nothing blinks');
        assert.deepEqual(page.holds.at(-1), [false, true, true]);

        // A second tap while it switches does nothing
        const first = controller.switchCameraInRound();
        await controller.switchCameraInRound();
        await first;
        assert.equal(controller.camera.settings().facingMode, 'user');
        assert.equal(page.media.live.length, 1);

        // Out of the round (Get ready has its own switch; the after screen, a practice, no camera wanted): no button
        for (const [key, value] of [['screen', 'checklist'], ['screen', 'after'], ['practice', {}], ['cameraWantedNow', false]]) {
            const before = controller[key];
            controller[key] = value;
            assert.equal(controller.mayPutSwitchInRound(controller.screen), false, `${key} ${JSON.stringify(value)}`);
            controller[key] = before;
        }

        // The back camera does not open: the front one again, its choice kept
        w.localStorage.clear();
        const refused = await filmingPage({ refuse: true });
        await refused.controller.switchCameraInRound();
        assert.equal(refused.controller.camera.status, 'live', 'a camera, never none where there was one');
        assert.equal(refused.controller.camera.settings().facingMode, 'user');
        assert.equal(refused.controller.camera.facing, 'user');
        assert.equal(w.localStorage.getItem('msp-compete-facing'), 'user');
        assert.equal(refused.media.live.length, 1);
        assert.equal(refused.cancelled, 0);
        assert.equal(refused.controller.cameraSwitching, false);

        // The switch on Get ready is as before: a new camera starts a new ring
        refused.controller.screen = 'checklist';
        refused.controller.switchCamera();
        assert.ok(refused.cancelled > 0);
    },

    async 'Done while the other camera opens: Finished still works and its photo comes from the ring - the frame of the tap'() {
        w.localStorage.clear();
        const page = await filmingPage();
        const { controller } = page;
        const release = page.media.hold();
        const switching = controller.switchCameraInRound();
        await settle();
        assert.equal(controller.camera.status, 'opening', 'no test otherwise');
        assert.equal(controller.grabber.hasFrames(), false, 'no picture while it opens - no test otherwise');

        const tapMs = Date.now();
        page.ring = { blob: 'ring frame before the switch', captureMs: tapMs - 1500 };
        controller.captureFinishEvidence('tap-1', tapMs);
        await settle();
        assert.deepEqual(page.queued.map(({ kind, blob, takenMs, eventId }) => ({ kind, blob, takenMs, eventId })), [
            { kind: 'button', blob: 'ring frame before the switch', takenMs: tapMs - 1500, eventId: 'tap-1' },
        ], 'the button photo is there, with the frame\'s own time');

        release();
        await switching;
        assert.equal(controller.camera.status, 'live');
        assert.equal(page.media.live.length, 1);
    },

    async 'a switch running into the countdown and GO: no second camera, the GO photo is the new camera\'s first picture, nothing recorded as the camera lost'() {
        w.localStorage.clear();
        const page = await filmingPage({ screen: 'waiting' });
        const { controller } = page;
        const release = page.media.hold();
        const switching = controller.switchCameraInRound();
        await settle();

        // The countdown, then GO: the page wants its camera on every screen change (applyCameraWanted() → ensureCamera())
        controller.screen = 'countdown';
        await controller.ensureCamera();
        controller.screen = 'running';
        await controller.ensureCamera();
        assert.equal(page.media.calls.length, 2, 'the switch\'s camera only - nothing opened beside it');
        assert.ok(controller.showsSwitchInRound('running'), 'the button stays (disabled) across the screens');

        // GO's photo, asked for while the other camera opens (the ring has nothing of GO yet)
        const goMs = Date.now();
        const go = controller.takeStill('start', { momentMs: goMs });
        await settle();
        assert.deepEqual(page.queued, [], 'not yet: no picture');

        release();
        await switching;
        await go;
        assert.deepEqual(page.queued.map(({ kind, blob }) => ({ kind, blob })), [{ kind: 'start', blob: 'still of environment' }]);
        assert.equal(controller.camera.status, 'live');
        assert.equal(page.media.live.length, 1);
        assert.deepEqual(page.recorded.filter((type) => type === 'camera.lost'), [], 'a switch is never the camera lost');
        assert.equal(controller.cameraSwitching, false);
    },

    async 'Switch camera only where there is another camera: a laptop\'s one webcam has none, two webcams do, a phone always'() {
        const laptop = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36';
        const shows = async (options) => {
            w.localStorage.clear();
            const page = await filmingPage(options);

            return [page.controller.showsSwitchInRound('running'), page.controller.mayPutSwitchInRound('running')];
        };

        assert.deepEqual(await shows({ userAgent: laptop, cameras: 1 }), [false, false], 'one webcam: a tap would only restart it and drop the mirror');
        assert.deepEqual(await shows({ userAgent: laptop, cameras: 2 }), [true, true]);
        assert.deepEqual(await shows({ userAgent: IPHONE_AGENT, cameras: 0 }), [true, true], 'an iPhone (it lists its cameras only once allowed)');

        // A laptop with one webcam taps nothing even when called
        w.localStorage.clear();
        const one = await filmingPage({ userAgent: laptop, cameras: 1 });
        await one.controller.switchCameraInRound();
        assert.equal(one.controller.camera.facing, 'user', 'still the front one, mirrored');
        assert.equal(one.media.calls.length, 1);
    },

    async 'the phone of a partner that another phone of the pair replaced: solving there, the result at once, its undo and the end - and nothing of it is this phone\'s to do'() {
        for (const way of ['replaced', 'a second screen']) {
            const phone = aPhone({ ready: true, secondScreen: way === 'a second screen', video: true });
            // The video hall: never as the one who films - no camera and no voice of this phone goes out
            const quiet = (page, when) => assert.deepEqual([page.controller.videoPage?.hall.room ?? null, page.published], [way === 'replaced' ? null : 'screen', 0], `${way}, ${when}`);
            phone.takenOverBy = 'phone-b';
            const page = await openPage({ phone });
            const solving = way === 'replaced' ? 'taken_over' : 'second_screen';
            assert.equal(page.screen(), solving, way);
            page.events.length = 0;
            const signal = async () => {
                await page.push({ type: 'online.entry' });
                await pass(1500);
            };

            phone.taps = [phone.tap()];
            await signal();
            assert.equal(page.screen(), 'finished', way);
            assert.equal(page.element.querySelector('[data-compete-target="cameraBox"]').hidden, true, `${way}: no camera`);
            assert.equal(page.controller.resultFacts.undoLeftMs, 0, 'the undo is not offered');
            quiet(page, 'at the result');
            page.controller.undoFinish();
            page.controller.keepPuzzling();
            await pass(5000);
            assert.equal(page.screen(), 'finished');

            phone.taps = [{ ...phone.taps[0], undone: true, takenBackAtMs: Date.now() }];
            await signal();
            assert.equal(page.screen(), solving, `${way}: their tap was a mistake`);
            phone.taps = [...phone.taps, phone.tap()];
            await signal();
            phone.endedAtMs = Date.now();
            await page.push({ roundId: ROUND, status: 'ended', startedAtMs: phone.state().round.startedAtMs, stoppedAtMs: phone.endedAtMs, minutesLimit: 60, asOfMs: Date.now() });
            await pass(3000);
            assert.equal(page.screen(), 'after', way);
            quiet(page, 'after the end');
            assert.deepEqual(page.events.filter((type) => type.startsWith('finish') || type === 'device.ready' || type === 'start.seen'), [], `${way}: nothing recorded by it`);
            await page.close();
        }
    },

    async 'a replaced phone of a pair loaded again: no camera and no Finished before the first answer either - back only when nobody else holds the link; one person\'s phone runs at once'() {
        for (const [team, holder, before, after] of [[PAIR, 'phone-b', 'taken_over', 'taken_over'], [PAIR, null, 'taken_over', 'running'], [null, null, 'running', 'running'], [null, 'phone-b', 'running', 'taken_over']]) {
            const phone = Object.assign(aPhone({ ready: true, team }), { wasTakenOver: true, takenOverBy: holder });
            let answer;
            phone.slowBeat = new Promise((resolve) => { answer = resolve; });
            const page = await openPage({ phone });
            const what = `${team === null ? 'one person' : 'a pair'}, held by ${holder}`;
            const camera = () => page.element.querySelector('[data-compete-target="cameraBox"]').hidden === false;
            assert.equal(page.screen(), before, `${what}: before the first answer`);
            assert.equal(camera(), before === 'running', what);
            answer();
            await pass(20_000);
            assert.equal(page.screen(), after, `${what}: answered`);
            assert.equal(camera(), after === 'running', what);
            await page.close();
        }

        // Connected by code since (it came back from /pair): the Done button at once, also while nothing answers
        {
            const phone = Object.assign(aPhone({ ready: true }), { wasTakenOver: true, takenOverBy: 'phone-b', controls: true, slowBeat: new Promise(() => {}) });
            const page = await openPage({ phone });
            assert.equal(page.controller.isControls(), true);
            assert.equal(page.screen(), 'running');
            await pass(60_000);
            assert.equal(page.screen(), 'running', 'and stays');
            await page.close();
        }

        // Replaced while open: the page after a reload knows
        const phone = aPhone({ ready: true });
        phone.takenOverBy = 'phone-b';
        const page = await openPage({ phone });
        const { loadProgress } = await import('../assets/online/compete_flow.js');
        assert.equal(loadProgress(w.localStorage, ME, ROUND, runKeyOf(phone.state())).takenOver, true);
        page.controller.claimHere();
        await pass(1000);
        assert.equal(loadProgress(w.localStorage, ME, ROUND, runKeyOf(phone.state())).takenOver, false, '"Use this device instead"');
        await page.close();
    },

    async 'a partner who only has the start page open reads the pair\'s result without a reload; one person\'s other phone asks nothing'() {
        const phone = aPhone();
        const page = await openPage({ phone });
        assert.equal(page.screen(), 'welcome');
        const quiet = page.states.length;
        await pass(60_000);
        assert.equal(page.states.length, quiet, 'a page with a live stream reads nothing by itself');

        phone.taps = [phone.tap()];
        await page.push({ type: 'online.entry' });
        await pass(1500);
        assert.equal(page.screen(), 'finished');
        assert.equal(page.element.querySelector('[data-compete-target="cameraBox"]').hidden, true, 'never asked for the photos: no camera');
        await page.close();

        // The hub is down: now and then, only in a pair/team
        for (const team of [PAIR, null]) {
            const alone = aPhone({ team });
            const deaf = await openPage({ phone: alone, hubDown: true });
            const before = deaf.states.length;
            alone.taps = [alone.tap()];
            await pass(36_000);
            assert.equal(deaf.screen(), team === null ? 'welcome' : 'finished');
            assert.equal(deaf.states.length - before, team === null ? 0 : 1);
            await deaf.close();
        }
    },

    async 'a page that waits with a window open: the next round\'s state is read now and then, not with every beat - and the page goes on once the window is closed'() {
        const { page } = await openHeldPage();
        const reads = page.states.length;
        const beats = page.beats.length;
        await pass(60_000);
        assert.ok(page.beats.length - beats >= 15, 'it beats every 3 s all the same');
        assert.ok(page.states.length - reads >= 3 && page.states.length - reads <= 5, `${page.states.length - reads} reads a minute`);
        assert.equal(page.at(), ROUND);

        page.element.querySelector('dialog').remove();
        await pass(2000);
        assert.equal(page.at(), OTHER_ROUND);
        await page.close();
    },

    async 'a page that waits with a window open and missed the push: the hosts\' call, a countdown and a round that runs take it along with the next beat - also when the first read fails'() {
        const happens = {
            called: (phone) => { phone.calledAtMs = Date.now() + 1000; },
            countdown: (phone) => { phone.next = { status: 'scheduled', startedAtMs: Date.now() + 10_000 }; },
            running: (phone) => { phone.next = { status: 'running', startedAtMs: Date.now() - 1000 }; },
        };

        for (const [what, act] of Object.entries(happens)) {
            for (const fails of [false, true]) {
                const { page, phone } = await openHeldPage();
                // Right after a read: the next one by itself is 15 s away
                const reads = page.states.length;

                while (page.states.length === reads) {
                    await pass(250);
                }

                act(phone);
                phone.stateFails = fails;
                await pass(3500);

                if (fails) {
                    assert.equal(page.at(), ROUND);
                    phone.stateFails = false;
                    await pass(3500);
                }

                assert.equal(page.at(), OTHER_ROUND, `${what}${fails ? ', the first read failed' : ''}`);
                assert.equal(page.controller.calledOn, null, 'a later round waits for its person again');
                await page.close();
            }
        }
    },

    async 'the heartbeat says as what this page\'s camera is in the video hall: nothing while it sends none, at once when it goes out, and once more when a beat was under way'() {
        const page = await openPage();
        assert.ok(page.beats.length > 0 && page.beats.every(({ connection }) => connection === null), 'in the hall, without a camera');

        // Quiet: no beat but the usual ones
        await pass(60_000);
        const gaps = page.beats.slice(1).map(({ at }, i) => at - page.beats[i].at).slice(-3);
        assert.ok(gaps.every((gap) => gap >= 2900), JSON.stringify(gaps));

        const before = page.beats.length;
        page.goesOut('join-2');
        await settle();
        assert.deepEqual(page.beats.slice(before).map(({ at, connection }) => [at, connection.id]), [[now, 'join-2']], 'at once, one beat');

        // The beat under way says the id before: another one follows its answer
        await pass(1000);
        let answered;
        page.slowBeat = new Promise((resolve) => { answered = resolve; });
        page.goesOut('join-3');
        page.goesOut('join-4');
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
