// "Watch the stage" without a browser (docs/features/online-competitions/venue-parts.md §3 "As built: S"):
// - assets/online/stage_public_room.js - who stands on the Stage publishes into the public stage meeting too: the key's
//   address on each page, the hall's publications mirrored (sent after the join, then every publish, mute, replace and
//   unpublish), the smaller camera, nobody subscribed, refusals and losses asked again after RECHECK_MS, a guest only
//   while standing, the hall's own methods given back, nothing ever thrown into the hall;
// - assets/controllers/online_stage_watch_controller.js under jsdom - what the page draws from the state: the host's
//   camera named, a host the viewer blocked (logo, no tile), a slide, the results, the clock, the curtains (full, lost,
//   closed by the state's 404).
// Prints {scenario: "ok" | error} as JSON; tests/OnlineStageWatchScriptTest.php asserts every one is "ok". No real
// waits: fake timers for the publisher, every request answered by a stub.

import assert from 'node:assert/strict';
import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');

const dom = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://example.test/en/online-competitions/x/stage/watch', pretendToBeVisual: true });
const { window } = dom;

for (const name of ['window', 'document', 'Node', 'Element', 'HTMLElement', 'Event', 'CustomEvent']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

// The scripts' warnings are kept (stdout is the answer), a scenario may look at them
const warnings = [];
console.warn = (...args) => { warnings.push(args.map(String).join(' ')); };
console.info = console.warn;

// No request leaves the harness unless a scenario answers it
let answer = () => Promise.reject(new Error('no requests here'));
globalThis.fetch = (url, init) => answer(String(url), init ?? {});

const { GUEST_CAMERA, guestRequest, HOST_CAMERA, hostRequest, joinPublicRoom, RECHECK_MS, standingOnStage } = await import('../assets/online/stage_public_room.js');
const { default: StageWatch } = await import('../assets/controllers/online_stage_watch_controller.js');

const COMPETITION = '018d0050-0000-0000-0000-000000000001';
const DAY = `hall:${COMPETITION}:2026-10-14`;
const KEY = { provider: 'realtimekit', token: 'stage-key', identity: 'h:a1b2c3d4e5f60718', room: `stage:${COMPETITION}:2026-10-14`, voices: ['*'] };

const settle = async () => {
    for (let i = 0; i < 6; i += 1) {
        await new Promise((resolve) => setImmediate(resolve));
    }
};

function response(status, data) {
    return { status, ok: status >= 200 && status < 300, json: async () => data, headers: { get: () => null } };
}

function fakeTimers() {
    let now = 0;
    let id = 0;
    const due = new Map();

    return {
        set: (task, ms) => { id += 1; due.set(id, { at: now + ms, task }); return id; },
        clear: (timer) => { due.delete(timer); },
        pending: () => [...due.values()].map((entry) => entry.at - now),
        async advance(ms) {
            now += ms;

            for (const [timer, entry] of [...due.entries()].sort((a, b) => a[1].at - b[1].at)) {
                if (entry.at <= now) {
                    due.delete(timer);
                    entry.task();
                    await settle();
                }
            }
        },
    };
}

function track(id) {
    return { id, readyState: 'live', enabled: true };
}

function publication() {
    return { isMuted: false, async mute() { this.isMuted = true; }, async unmute() { this.isMuted = false; } };
}

/** The page's hall session (live_session.js): its own publish / unpublish / replaceTrack on the prototype, as there */
function fakeHall() {
    const calls = [];
    const proto = {
        async publish(t, options) { calls.push(['publish', t.id, options?.source ?? null]); return publication(); },
        async unpublish(t) { calls.push(['unpublish', t.id]); },
        async replaceTrack(oldTrack, newTrack) { calls.push(['replace', oldTrack.id, newTrack.id]); return publication(); },
    };

    return { hall: Object.create(proto), proto, calls };
}

/** The public session join() makes: what it was asked, its publications, its connection state */
function fakeJoin() {
    const sessions = [];
    const join = async (options) => {
        const session = {
            options,
            calls: [],
            publications: new Map(),
            limited: null,
            left: false,
            stateListener: null,
            async publish(t, opts) { this.calls.push(['publish', t.id, opts?.source ?? null]); const p = publication(); this.publications.set(t.id, p); return p; },
            async unpublish(t) { this.calls.push(['unpublish', t.id]); },
            async replaceTrack(oldTrack, newTrack) { this.calls.push(['replace', oldTrack.id, newTrack.id]); const p = publication(); this.publications.set(newTrack.id, p); return p; },
            async limitCamera(size) { this.limited = size; },
            async leave() { this.left = true; },
            onConnectionState(listener) { this.stateListener = listener; return () => {}; },
        };
        sessions.push(session);

        return session;
    };

    return { join, sessions };
}

function hostDoc() {
    const doc = new JSDOM(`<!doctype html><div data-online-stage-urls-value='${JSON.stringify({ state: `/en/online-competitions/${COMPETITION}/stage/state?day=${DAY}` })}' data-online-stage-day-value="${DAY}" data-online-stage-csrf-token-value="csrf-1"></div>`).window.document;

    return doc;
}

function guestDoc() {
    return new JSDOM('<!doctype html><div data-compete-stage-url="/api/compete/TokenOfAGuest2/stage"></div>').window.document;
}

/** A request stub answering in turn; each call recorded */
function requests(...answers) {
    const asked = [];
    const request = async (url, init) => {
        asked.push({ url, init });
        const next = answers.length > 1 ? answers.shift() : answers[0];

        if (next instanceof Error) {
            throw next;
        }

        return next;
    };

    return { request, asked };
}

// ------------------------------------------------------------------ the page's drawing

const TEXTS = {
    connecting: 'Connecting to the stage…',
    reconnecting: 'Reconnecting…',
    empty_title: 'Nobody is on the stage yet',
    empty_text: 'The hosts come on soon.',
    full_title: 'The stage is full',
    full_text: 'Try again in a moment.',
    lost_title: 'Connection lost',
    lost_text: 'Trying again…',
    unreachable_title: 'Can\'t reach the video server',
    unreachable_text: 'Trying again…',
    closed_title: 'The stage is closed',
    closed_text: 'Spectators can\'t watch now.',
    clock_waiting: 'Not started yet',
    clock_starts: 'Starts in %time%',
    clock_running: 'Running · %time%',
    clock_ended: 'Ended',
    results_empty: 'No results yet',
    mute: 'Mute',
    unmute: 'Unmute',
    away: 'Away',
    slide: 'Slide',
};

const TARGETS = ['box', 'main', 'strip', 'sounds', 'curtain', 'curtainTitle', 'curtainText', 'retryButton', 'soundButton', 'muteButton', 'live', 'results', 'clockLabel', 'clockTime'];

function stageAnswer(overrides = {}) {
    return {
        id: 'stage-1', kind: 'stage', version: 3, label: null, scene: 'host', layout: 'call', chosen: 'host', live: true, fallback: false,
        slide: null, speaker: { kind: 'host', video: 'h:aaaa' }, cameras: [{ kind: 'host', video: 'h:aaaa' }], screen: null,
        quiet: [], spotlight: [], guests: [], logo: null, changedAtMs: 1000, changesAtMs: null,
        ...overrides,
    };
}

function stateAnswer({ stage = stageAnswer(), results = [], hosts = [{ video: 'h:aaaa', name: 'Hanna Host' }] } = {}) {
    return {
        stage,
        live: stage?.live ?? false,
        round: { name: 'Round one', clock: { roundId: 'r1', status: null, startedAt: null, stoppedAt: null, minutesLimit: 60, startedAtMs: null, stoppedAtMs: null, asOfMs: Date.now(), stateHash: 'x' } },
        results,
        people: { people: [], hosts },
        serverNowMs: Date.now(),
    };
}

/**
 * The page with its targets, connected with `state` / `token` answering its two requests; `token` 409 by default, so
 * no meeting is joined (a scenario that draws a meeting sets its fake session itself)
 */
async function watchPage({ state = response(200, stateAnswer()), token = response(409, { error: 'stage_full' }) } = {}) {
    const root = document.createElement('div');
    root.innerHTML = TARGETS.map((name) => `<div data-t="${name}"></div>`).join('') + '<aside class="stage-watch-side"></aside>';
    document.body.replaceChildren(root);
    const page = Object.create(StageWatch.prototype);
    const own = { element: { value: root } };

    for (const name of TARGETS) {
        const element = root.querySelector(`[data-t="${name}"]`);
        const capital = name[0].toUpperCase() + name.slice(1);
        own[`${name}Target`] = { value: element };
        own[`has${capital}Target`] = { value: true };
    }

    Object.defineProperties(page, own);
    Object.assign(page, {
        textsValue: TEXTS,
        obsValue: false,
        topicsValue: [],
        mercureUrlValue: '',
        urlsValue: { state: '/watch/state', token: '/watch/token', people: '/watch/people', time: '/-/time' },
    });
    const asked = [];
    answer = async (url, init) => {
        asked.push({ url, method: init.method ?? 'GET' });

        return url.endsWith('/state') ? state : token;
    };
    page.connect();
    await settle();

    return { page, root, asked };
}

function fakeSession() {
    const attached = [];

    return {
        attached,
        left: false,
        room: { canPlaybackAudio: true, on() {}, off() {} },
        attach(publicationOf, element) { attached.push({ publication: publicationOf, element }); return () => {}; },
        async leave() { this.left = true; },
    };
}

/** As join() does on a key: the refusal's retry dropped, the session in */
function joined(page, session, entries) {
    window.clearTimeout(page.retryTimer);
    page.retryTimer = null;
    page.session = session;
    page.joinState = 'connected';
    page.entries = entries;
    page.render();
}

const scenarios = {
    // ---------------------------------------------------------------- stage_public_room.js
    'the host page asks its own address, with its day and token': async () => {
        const host = hostRequest(hostDoc());
        assert.equal(host.url, `/online-stage/${COMPETITION}/public-key`);
        assert.equal(host.init.method, 'POST');
        assert.equal(host.init.headers['X-CSRF-Token'], 'csrf-1');
        assert.deepEqual(JSON.parse(host.init.body), { day: DAY });

        const guest = guestRequest(guestDoc());
        assert.equal(guest.url, '/api/compete/TokenOfAGuest2/stage/public-key');
        assert.equal(guest.init.method, 'POST');

        assert.equal(hostRequest(new JSDOM('<!doctype html><p></p>').window.document), null);
        assert.equal(guestRequest(new JSDOM('<!doctype html><p></p>').window.document), null);
        assert.equal(joinPublicRoom({ role: 'host', hall: fakeHall().hall, doc: new JSDOM('<!doctype html><p></p>').window.document }), null, 'nothing to ask - nothing joined');
        assert.equal(joinPublicRoom({ role: 'host', hall: null, doc: hostDoc() }), null);
    },

    'a host: what the hall publishes goes to the stage meeting too, smaller, subscribing to nobody': async () => {
        const { hall, calls } = fakeHall();
        const { join, sessions } = fakeJoin();
        const { request, asked } = requests(response(200, KEY));
        const timers = fakeTimers();
        const room = joinPublicRoom({ role: 'host', hall, doc: hostDoc(), request, join, timers });
        assert.notEqual(room, null);

        // The camera and microphone go to the hall while the key is asked
        const camera = track('camera');
        const microphone = track('microphone');
        const hallCamera = await hall.publish(camera, { source: 'camera' });
        await hall.publish(microphone);
        assert.equal(typeof hallCamera.mute, 'function', 'the hall gets its own publication back');
        await settle();

        assert.equal(asked.length, 1);
        assert.equal(sessions.length, 1);
        const session = sessions[0];
        assert.equal(session.options.token, 'stage-key');
        assert.equal(session.options.showsCameras(), false, 'the public session shows nobody');
        assert.equal(typeof session.options.people, 'object', 'a people directory - one that knows nobody');
        assert.deepEqual(session.limited, HOST_CAMERA);
        assert.deepEqual(session.calls, [['publish', 'camera', 'camera'], ['publish', 'microphone', null]], 'sent after the join, in order');
        assert.deepEqual(calls, [['publish', 'camera', 'camera'], ['publish', 'microphone', null]], 'the hall published once each');
        room.leave();
        assert.equal(session.left, true);
    },

    'a host: every later change in the hall is done in the stage meeting too': async () => {
        const { hall } = fakeHall();
        const { join, sessions } = fakeJoin();
        const { request } = requests(response(200, KEY));
        const room = joinPublicRoom({ role: 'host', hall, doc: hostDoc(), request, join, timers: fakeTimers() });
        await settle();
        const session = sessions[0];

        const camera = track('camera');
        const screen = track('screen');
        const hallCamera = await hall.publish(camera, { source: 'camera' });
        await hall.publish(screen, { source: 'screen_share' });
        await settle();
        await hallCamera.mute();
        await settle();
        assert.equal(session.publications.get('camera').isMuted, true, 'muted in the hall = muted there');
        await hallCamera.unmute();
        await settle();
        assert.equal(session.publications.get('camera').isMuted, false);

        const otherCamera = track('camera-2');
        await hall.replaceTrack(camera, otherCamera);
        await hall.unpublish(screen);
        await settle();
        assert.deepEqual(session.calls, [
            ['publish', 'camera', 'camera'],
            ['publish', 'screen', 'screen_share'],
            ['replace', 'camera', 'camera-2'],
            ['unpublish', 'screen'],
        ]);
        room.leave();
    },

    'spectators off: nothing joined, asked again after RECHECK_MS': async () => {
        const { hall } = fakeHall();
        const { join, sessions } = fakeJoin();
        const { request, asked } = requests(response(409, { error: 'spectators_off' }), response(200, KEY));
        const timers = fakeTimers();
        const room = joinPublicRoom({ role: 'host', hall, doc: hostDoc(), request, join, timers });
        await settle();
        assert.equal(asked.length, 1);
        assert.equal(sessions.length, 0);
        assert.deepEqual(timers.pending(), [RECHECK_MS]);

        await hall.publish(track('camera'), { source: 'camera' });
        await timers.advance(RECHECK_MS - 1);
        assert.equal(asked.length, 1, 'not before');
        await timers.advance(1);
        assert.equal(asked.length, 2);
        assert.equal(sessions.length, 1);
        assert.deepEqual(sessions[0].calls, [['publish', 'camera', 'camera']], 'what the hall had meanwhile goes now');
        room.leave();
    },

    'removed from the stage meeting (spectators turned off): left, asked again later': async () => {
        const { hall } = fakeHall();
        const { join, sessions } = fakeJoin();
        const { request, asked } = requests(response(200, KEY));
        const timers = fakeTimers();
        const room = joinPublicRoom({ role: 'host', hall, doc: hostDoc(), request, join, timers });
        await settle();
        sessions[0].stateListener({ state: 'disconnected', reason: 'PARTICIPANT_REMOVED' });
        await settle();
        assert.equal(sessions[0].left, true);
        assert.deepEqual(timers.pending(), [RECHECK_MS]);
        await timers.advance(RECHECK_MS);
        assert.equal(asked.length, 2);
        assert.equal(sessions.length, 2);
        room.leave();
        assert.deepEqual(timers.pending(), [], 'leaving stops asking');
    },

    'a guest publishes there only while standing on the stage': async () => {
        standingOnStage(false);
        const { hall } = fakeHall();
        const { join, sessions } = fakeJoin();
        const { request, asked } = requests(response(200, { ...KEY, identity: 'p:guest' }));
        const room = joinPublicRoom({ role: 'guest', hall, doc: guestDoc(), request, join, timers: fakeTimers() });
        await hall.publish(track('camera'), { source: 'camera' });
        await settle();
        assert.equal(asked.length, 0, 'nobody on the stage asks nothing');

        standingOnStage(true);
        await settle();
        assert.equal(asked.length, 1);
        assert.deepEqual(sessions[0].limited, GUEST_CAMERA);
        assert.deepEqual(sessions[0].calls, [['publish', 'camera', 'camera']]);

        standingOnStage(false);
        await settle();
        assert.equal(sessions[0].left, true, 'Thank you / Leave: out of the stage meeting');
        room.leave();
    },

    'a hidden page (pagehide) is out of the stage meeting at once; shown again while standing: back in': async () => {
        standingOnStage(false);
        const { hall } = fakeHall();
        const { join, sessions } = fakeJoin();
        const { request, asked } = requests(response(200, { ...KEY, identity: 'p:guest' }));
        const doc = guestDoc();
        const timers = fakeTimers();
        const room = joinPublicRoom({ role: 'guest', hall, doc, request, join, timers });
        standingOnStage(true);
        await settle();
        assert.equal(sessions.length, 1);

        doc.defaultView.dispatchEvent(new doc.defaultView.Event('pagehide'));
        await settle();
        assert.equal(sessions[0].left, true, 'a page nobody sees publishes to nobody');
        assert.deepEqual(timers.pending(), [], 'and asks for no key while hidden');
        await timers.advance(RECHECK_MS);
        assert.equal(asked.length, 1);

        doc.defaultView.dispatchEvent(new doc.defaultView.Event('pageshow'));
        await settle();
        assert.equal(asked.length, 2, 'shown again from the back/forward cache: asked again');
        assert.equal(sessions.length, 2);
        standingOnStage(false);
        await settle();
        room.leave();
        assert.equal(sessions[1].left, true);
    },

    'leaving gives the hall its own methods back; a failing stage never reaches the hall': async () => {
        const { hall, proto, calls } = fakeHall();
        const failing = async () => { throw new Error('the media server says no'); };
        const timers = fakeTimers();
        const room = joinPublicRoom({ role: 'host', hall, doc: hostDoc(), request: requests(response(200, KEY)).request, join: failing, timers });
        await settle();
        assert.deepEqual(timers.pending(), [RECHECK_MS], 'asked again later');
        assert.ok(warnings.some((line) => line.includes('the media server says no')), 'said in the console, never thrown');
        const publicationOfHall = await hall.publish(track('camera'), { source: 'camera' });
        assert.equal(typeof publicationOfHall.mute, 'function');
        assert.deepEqual(calls, [['publish', 'camera', 'camera']]);

        room.leave();
        assert.equal(Object.prototype.hasOwnProperty.call(hall, 'publish'), false, 'the wrapper is gone');
        assert.equal(hall.publish, proto.publish);

        // A request that throws: nothing joined, nothing thrown
        const second = joinPublicRoom({ role: 'host', hall, doc: hostDoc(), request: requests(new Error('offline')).request, join: fakeJoin().join, timers: fakeTimers() });
        await settle();
        assert.notEqual(second, null);
        second.leave();
    },

    // ---------------------------------------------------------------- the page
    'the page: the host\'s camera, named, a tile that is never rebuilt, their voice': async () => {
        const { page, root } = await watchPage();
        const session = fakeSession();
        const camera = { isMuted: false };
        const microphone = { track: { volume: null, setVolume(volume) { this.volume = volume; } } };
        joined(page, session, [{ identity: 'h:aaaa', camera, microphone, screen: null }]);

        assert.equal(root.querySelector('[data-t="box"]').dataset.layout, 'grid');
        const tiles = root.querySelectorAll('[data-t="strip"] .online-watch-tile');
        assert.equal(tiles.length, 1);
        assert.equal(tiles[0].querySelector('.online-watch-name').textContent, 'Hanna Host');
        assert.equal(root.querySelector('[data-t="curtain"]').hidden, true);
        assert.equal(root.querySelector('[data-t="live"]').hidden, false);
        assert.equal(root.querySelectorAll('[data-t="sounds"] audio').length, 1);
        assert.equal(microphone.track.volume, 1);
        const attachedBefore = session.attached.length;

        page.render();
        assert.equal(root.querySelector('[data-t="strip"] .online-watch-tile'), tiles[0], 'the same tile');
        assert.equal(session.attached.length, attachedBefore, 'nothing attached again');

        page.toggleMute();
        assert.equal(microphone.track.volume, 0, 'Mute silences the page');
        page.disconnect();
        assert.equal(session.left, true);
    },

    'the page: a host the viewer blocked keeps no picture, no tile, no name': async () => {
        const hidden = { kind: 'host', video: null, hidden: true };
        const { page, root } = await watchPage({ state: response(200, stateAnswer({ stage: stageAnswer({ speaker: hidden, cameras: [hidden] }), hosts: [] })) });
        joined(page, fakeSession(), [{ identity: 'h:aaaa', camera: { isMuted: false }, microphone: null, screen: null }]);

        assert.equal(root.querySelectorAll('.online-watch-tile').length, 0);
        assert.equal(root.dataset.curtain, 'empty', 'the logo and "nobody yet" - never a stranger\'s picture');
        assert.doesNotMatch(root.textContent, /Hanna/);
        page.disconnect();
    },

    'the page: a slide is the main picture, the host small beside it': async () => {
        const slide = { id: 'slide-1', url: 'https://images.test/slide-1.jpg', width: 1600, height: 900 };
        const { page, root } = await watchPage({ state: response(200, stateAnswer({ stage: stageAnswer({ scene: 'presentation', layout: 'presentation', slide }) })) });
        joined(page, fakeSession(), [{ identity: 'h:aaaa', camera: { isMuted: false }, microphone: null, screen: null }]);

        assert.equal(root.querySelector('[data-t="box"]').dataset.layout, 'presentation');
        const img = root.querySelector('[data-t="main"] img');
        assert.equal(img.getAttribute('src'), slide.url);
        assert.equal(img.alt, 'Slide');
        assert.equal(root.querySelectorAll('[data-t="strip"] .online-watch-tile').length, 1);
        page.render();
        assert.equal(root.querySelector('[data-t="main"] img'), img, 'the same picture - no flicker');
        page.disconnect();
    },

    'the page: the results by name and time, the round and its clock': async () => {
        const results = [{ place: 1, who: 'Olivia Online', seconds: 900 }, { place: 2, who: 'Arthur Anonymous', seconds: 1265 }];
        const { page, root } = await watchPage({ state: response(200, stateAnswer({ results })) });
        const text = root.querySelector('[data-t="results"]').textContent;
        assert.match(text, /Olivia Online/);
        assert.match(text, /15:00/);
        assert.match(text, /21:05/);
        assert.equal(root.querySelector('[data-t="clockTime"]').textContent, 'Round one');
        assert.equal(root.querySelector('[data-t="clockLabel"]').textContent, 'Not started yet');
        page.disconnect();

        const empty = await watchPage();
        assert.match(empty.root.querySelector('[data-t="results"]').textContent, /No results yet/);
        empty.page.disconnect();
    },

    'the page: a full stage says so; a lost meeting says so and offers Try again': async () => {
        const { page, root } = await watchPage();
        assert.equal(root.dataset.curtain, 'full');
        assert.equal(root.querySelector('[data-t="curtainTitle"]').textContent, 'The stage is full');
        assert.equal(root.querySelector('.stage-watch-side').hidden, false, 'a full stage keeps the clock and the results');
        page.disconnect();

        const lost = await watchPage();
        const session = fakeSession();
        joined(lost.page, session, [{ identity: 'h:aaaa', camera: { isMuted: false }, microphone: null, screen: null }]);
        lost.page.connectionChanged('disconnected');
        assert.equal(session.left, true);
        assert.equal(lost.root.dataset.curtain, 'lost');
        assert.equal(lost.root.querySelector('[data-t="retryButton"]').hidden, false);
        assert.equal(lost.root.querySelectorAll('.online-watch-tile').length, 0, 'no frozen picture stays');
        lost.page.disconnect();
    },

    'the page: the state\'s 404 (spectators turned off) closes it and asks for no key again': async () => {
        const { page, root, asked } = await watchPage({ state: response(404, { error: 'not_found' }) });
        assert.equal(root.dataset.curtain, 'closed');
        assert.equal(root.querySelector('[data-t="curtainTitle"]').textContent, 'The stage is closed');
        const before = asked.length;
        await page.join();
        await page.read();
        assert.equal(asked.length, before, 'closed for good');
        assert.equal(root.querySelector('.stage-watch-side').hidden, true, 'no clock ticking on, no results of a moment ago');
        page.disconnect();
    },
};

const results = {};

for (const [name, scenario] of Object.entries(scenarios)) {
    try {
        await scenario();
        results[name] = 'ok';
    } catch (error) {
        results[name] = String(error?.stack ?? error);
    }
}

process.stdout.write(JSON.stringify(results));
