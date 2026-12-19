// A camera that goes and comes back (docs/features/online-competitions/venue-parts.md §4 "As built: F2", walk 4 of #1053):
// the lounge panel, the page's video runtime, live_session.js, people.js and the RealtimeKit adapter together - only the
// server, the RealtimeKit SDK and the clock are fakes. Eve's lounge camera lapses while her page is closed, nothing tells the
// viewer, and she is back with the round's puzzle camera under the same video id: no tile and no subscription by the old
// list - in the lounge, the spotlight, the Puzzle wall and on the strip. Prints {scenario: "ok" | error} as JSON;
// tests/OnlineLoungeCamerasScriptTest.php asserts every one is "ok".

import assert from 'node:assert/strict';
import { createRequire } from 'node:module';

const { JSDOM } = createRequire(import.meta.url)('jsdom');
const w = new JSDOM('<!DOCTYPE html><html><body></body></html>', { url: 'https://msp.test/' }).window;
w.HTMLMediaElement.prototype.play = () => Promise.resolve();
globalThis.document = w.document;
globalThis.MediaStream = class {
    constructor(tracks) {
        this.tracks = tracks;
    }

    getTracks() {
        return this.tracks;
    }
};

// ---- the clock, moved by hand
let now = 1_000_000;
let nextTimer = 1;
const timers = new Map();
globalThis.setTimeout = (task, ms = 0) => {
    timers.set(nextTimer, { task, at: now + Math.max(0, ms) });

    return nextTimer++;
};
globalThis.clearTimeout = (id) => timers.delete(id);
globalThis.setInterval = (task, ms) => {
    const id = nextTimer++;
    const again = () => timers.set(id, { task: () => { again(); task(); }, at: now + ms });
    again();

    return id;
};
globalThis.clearInterval = globalThis.clearTimeout;
Date.now = () => now;
Math.random = () => 0.5;

const settle = async () => {
    for (let i = 0; i < 4; i++) {
        await new Promise((resolve) => { setImmediate(resolve); });
    }
};
// `each` is asked after every step: what must hold the whole time, not only at the end
const pass = async (ms, each = () => {}) => {
    const until = now + ms;

    for (;;) {
        const due = [...timers].filter(([, { at }]) => at <= until).sort(([a, x], [b, y]) => x.at - y.at || a - b)[0];

        if (due === undefined) {
            break;
        }

        timers.delete(due[0]);
        now = Math.max(now, due[1].at);
        due[1].task();
        await settle();
        each();
    }

    now = until;
    await settle();
    each();
};

const { CHECK_MS, CHECK_SPREAD_MS, createLoungePanel } = await import('../assets/online/lounge_panel.js');
const { ParticipantVideo } = await import('../assets/online/compete_video_runtime.js');
const { joinRoom } = await import('../assets/online/live_session.js');
const rtk = await import('../assets/online/realtimekit_session.js');
const { NET_MS, PeopleDirectory } = await import('../assets/online/people.js');

const ME = { id: 'aaaa-1', video: 'p:aaaa' };
const EVE = { id: 'eeee-5', name: 'Eve', video: 'p:eeee' };
const ROOM = { identity: ME.video, voices: ['h:*'], provider: 'realtimekit', token: 'x' };

class Emitter {
    listeners = {};

    on(event, listener) {
        (this.listeners[event] ??= []).push(listener);
    }

    off(event, listener) {
        this.listeners[event] = (this.listeners[event] ?? []).filter((known) => known !== listener);
    }

    emit(event, ...args) {
        (this.listeners[event] ?? []).forEach((listener) => listener(...args));
    }
}

// The SDK's meeting as far as a viewer uses it: peers come and go, a subscription gives a track
class Meeting {
    peers = [];
    received = [];
    self = Object.assign(new Emitter(), { customParticipantId: ME.video, videoEnabled: false, audioEnabled: false, screenShareEnabled: false });
    participants = {
        joined: Object.assign(new Emitter(), { toArray: () => [...this.peers] }),
        subscribe: async (ids, kinds) => {
            this.received.push(...ids.map((id) => `${id}:${kinds}`));
            this.peers.filter(({ id }) => ids.includes(id)).forEach((peer) => { peer.videoTrack = { id: `track-${peer.id}`, readyState: 'live' }; });
        },
        unsubscribe: async (ids) => {
            this.peers.filter(({ id }) => ids.includes(id)).forEach((peer) => { peer.videoTrack = undefined; });
        },
    };

    async join() {
        this.self.emit('roomJoined');
    }

    async leave() {}

    come(id, video, { producer = `${id}-camera` } = {}) {
        const peer = { id, customParticipantId: video, producers: [{ kind: 'video', screenShare: false, pause: false, producerId: producer }] };
        this.peers.push(peer);
        this.participants.joined.emit('participantJoined', peer);

        return peer;
    }

    go(peer) {
        this.peers = this.peers.filter((known) => known !== peer);
        this.participants.joined.emit('participantLeft', peer);
    }
}

async function world({ lounge = true, ownCamera = false, strip = true, wall = false, synced = true } = {}) {
    timers.clear();
    const meeting = new Meeting();
    // What the server says now: whose lounge camera it shows ({video: since when}), who is on the strip
    const server = { shown: {}, wall: wall ? [EVE] : [], strip, reads: 0, peopleReads: 0, answers: true };
    const people = new PeopleDirectory({
        load: async () => {
            server.peopleReads++;

            return { people: [{ id: ME.id, name: 'Me', video: ME.video }, { ...EVE, ...(server.strip ? { strip: true } : {}) }], hosts: [], self: ME.id };
        },
    });
    const stripElement = w.document.createElement('div');
    const video = new ParticipantVideo({
        requestToken: async () => ({ kind: 'ok', data: ROOM }),
        people,
        join: (options) => joinRoom({
            ...options,
            loadRealtimeKitAdapter: async () => ({
                joinRoom: (given) => rtk.joinRoom({ ...given, loadClient: async () => ({ init: async () => meeting }), window: null }),
            }),
        }),
        containers: { strip: stripElement },
        createElement: (tag) => w.document.createElement(tag),
    });
    video.apply({ hall: 'camera', strip: !lounge });
    const panel = createLoungePanel({ storage: w.localStorage, wide: () => true });
    const element = w.document.createElement('div');

    if (lounge) {
        panel.mount(element, {
            api: {
                venue: async () => {
                    server.reads++;

                    if (!server.answers) {
                        return new Promise(() => {});
                    }

                    const cameras = Object.entries(server.shown).map(([id, since]) => ({ kind: 'participant', id: EVE.id, round: 'r1', video: id, since }));

                    return { kind: 'ok', data: {
                        lounge: { open: true, opensAtMs: 0, closesAtMs: 1, changesAtMs: null, chat: 'open', handsForced: false, maxVoices: 12, voices: [], hands: [], heard: ['h:*'], cameras, seen: ['h:*', ...Object.keys(server.shown)] },
                        me: { id: ME.id, refused: null, voice: false, hand: null, video: true, camera: ownCamera ? 'on' : 'off', cameraDevice: ownCamera ? 'mine' : null, cameraViewers: null, cameraAsItWas: false },
                        wall: server.wall.map(({ id }) => ({ kind: 'participant', id, round: 'r1' })),
                    } };
                },
                lounge: async () => ({ kind: 'ok', data: { messages: [], more: false, deleted: [], last: 0 } }),
            },
            t: (key) => key,
            tc: (key) => key,
            participantId: ME.id,
            device: () => ({ id: 'mine', look: 'both', sound: true }),
            people: () => people,
            clock: { serverNow: () => now, quality: () => ({ synced }) },
            streamLive: () => true,
            camerasStream: () => ({ live: true, silentAtMs: null, heardUntilMs: now }),
            video: () => video,
        });
        panel.update({}, { screen: 'finished' });
    }

    const eve = () => [...element.querySelectorAll('.compete-lounge__tile'), ...stripElement.children].filter((node) => node.textContent.includes('Eve')).length;
    const receives = (peer) => meeting.received.some((entry) => entry.startsWith(`${peer.id}:`));

    // Her picture is drawn
    const plays = (peer) => [...element.querySelectorAll('video'), ...stripElement.querySelectorAll('video')]
        .some((node) => node.srcObject?.getTracks().some(({ id }) => id === `track-${peer.id}`));
    await settle();

    return { meeting, server, people, video, panel, element, eve, receives, plays, tile: () => element.querySelector('.compete-lounge__tile-button') };
}

// Not received and not drawn for one moment, and no tile with her name once the page looked at the room (every second)
async function neverShown(setup, peer, ms, label = '') {
    const dark = () => assert.deepEqual([setup.receives(peer), setup.plays(peer)], [false, false], label);
    await settle();
    dark();
    await pass(1100, dark);
    await pass(ms - 1100, () => {
        dark();
        assert.equal(setup.eve(), 0, label);
    });
}

// Her lounge camera on and shown, then her page closes - the peer goes at once or stays listed for a while
async function shownAndGone(options = {}) {
    const setup = await world(options);
    setup.server.shown[EVE.video] = now;
    setup.before = setup.meeting.come('eve-1', EVE.video);
    await pass(8000);
    assert.equal(setup.eve(), 1, 'shown - no test otherwise');
    assert.equal(setup.receives(setup.before), true);
    // Longer ago than a camera may take to come after its "Camera on" (TURNED_ON_MS)
    await pass(5000);

    return setup;
}

const scenarios = {
    async 'lapsed, then back with the puzzle camera: never shown by the old list - the viewer\'s own camera off or on, nothing signalled'() {
        for (const ownCamera of [false, true]) {
            for (const oldPeerStays of [false, true]) {
                const setup = await shownAndGone({ ownCamera });

                if (!oldPeerStays) {
                    setup.meeting.go(setup.before);
                }

                // The list this page holds is from now; the server lapses her without a word
                await pass(20_000);
                delete setup.server.shown[EVE.video];
                const reads = setup.server.reads;
                const back = setup.meeting.come('eve-2', EVE.video);
                await neverShown(setup, back, 60_000, `own camera ${ownCamera}, old peer ${oldPeerStays}`);

                if (!ownCamera) {
                    assert.equal(setup.server.reads, reads + 1, 'asked once, at her return');
                }
            }
        }
    },

    async 'back within the lapse time with the lounge camera: shown again by itself within seconds, for one read'() {
        for (const [ownCamera, awayMs] of [[false, 10_000], [true, 11_000]]) {
            const setup = await shownAndGone({ ownCamera });
            setup.meeting.go(setup.before);
            await pass(awayMs);
            const reads = setup.server.reads;
            const back = setup.meeting.come('eve-2', EVE.video);
            await pass(0);
            assert.deepEqual([setup.eve(), setup.receives(back)], [0, false], 'not by the old list');

            while (setup.server.reads === reads) {
                await pass(100);
            }

            // With the answer itself (and the panel's next look at the room), not with the adapter's look every 2 s
            await pass(950);
            assert.deepEqual([setup.eve(), setup.receives(back)], [1, true]);
            assert.equal(setup.server.reads, reads + 1);
        }
    },

    async 'the same connection: the camera off and on again, or another publication of it, is a new camera too'() {
        for (const change of ['paused', 'another']) {
            const setup = await shownAndGone();
            delete setup.server.shown[EVE.video];
            setup.server.answers = false;
            const camera = setup.before.producers[0];

            if (change === 'paused') {
                camera.pause = true;
                await pass(3000);
                camera.pause = false;
            } else {
                camera.producerId = 'eve-1-other';
            }

            setup.meeting.received.length = 0;
            // Its producers change without an event: the adapter looks every 2 s
            await pass(3000);
            await pass(20_000, () => assert.deepEqual([setup.eve(), setup.receives(setup.before)], [0, false], change));
        }
    },

    async 'the read after her return hangs: nobody is shown, however long'() {
        const setup = await shownAndGone();
        setup.meeting.go(setup.before);
        await pass(5000);
        setup.server.answers = false;
        const back = setup.meeting.come('eve-2', EVE.video);
        await neverShown(setup, back, 60_000);
    },

    async 'the spotlight: hers goes with her camera, and the one that comes back is not received in its place'() {
        const setup = await shownAndGone();
        setup.tile().click();
        await pass(0);
        assert.ok(setup.element.querySelector('.is-spotlight'), 'no test otherwise');
        delete setup.server.shown[EVE.video];
        const back = setup.meeting.come('eve-2', EVE.video);
        await neverShown(setup, back, 40_000);
        assert.equal(setup.element.querySelector('.is-spotlight'), null);
    },

    async 'the Puzzle wall: a camera that came back waits for a read too'() {
        const setup = await world({ wall: true });
        const before = setup.meeting.come('eve-1', EVE.video);
        await pass(8000);
        [...setup.element.querySelectorAll('button')].find((button) => button.textContent === 'lounge_tab_wall').click();
        await pass(1000);
        assert.deepEqual([setup.eve(), setup.receives(before)], [1, true], 'no test otherwise');
        setup.meeting.go(before);
        await pass(5000);
        setup.server.wall = [];
        const back = setup.meeting.come('eve-2', EVE.video);
        await neverShown(setup, back, 40_000);
    },

    async 'a camera just turned on comes a moment after the read that lists it: shown at once, the hall is not read twice - a late one is'() {
        // Not synced with the server's time yet: `since` says nothing to this page, one more read
        for (const [laterMs, reads, synced] of [[4000, 0, true], [15_000, 1, true], [4000, 1, false]]) {
            const setup = await world({ synced });
            await pass(8000);
            setup.server.shown[EVE.video] = now;
            setup.panel.received({ type: 'online.venue' });
            await pass(3000);
            const before = setup.server.reads;
            await pass(laterMs - 3000);
            const peer = setup.meeting.come('eve-1', EVE.video);
            await pass(1000);
            assert.equal(setup.receives(peer), reads === 0, `${laterMs}`);
            await pass(4000);
            assert.equal(setup.receives(peer), true);
            assert.equal(setup.server.reads, before + reads);
        }
    },

    async 'cameras shown, the own one off: read again every half minute although nothing is signalled - none shown: never'() {
        const setup = await shownAndGone();
        const [before, from] = [setup.server.reads, now];
        delete setup.server.shown[EVE.video];
        await pass(CHECK_MS + CHECK_SPREAD_MS);
        assert.equal(setup.server.reads, before + 1, `${now - from}`);
        assert.equal(setup.eve(), 0);
        await pass(5 * CHECK_MS);
        assert.equal(setup.server.reads, before + 1);
    },

    async 'the strip: a camera that came back waits for a read of people since - one read; who comes the first time waits for none'() {
        const setup = await world({ lounge: false });
        await pass(5000);
        const reads = setup.server.peopleReads;
        const first = setup.meeting.come('eve-1', EVE.video);
        await pass(3000);
        assert.deepEqual([setup.eve(), setup.receives(first), setup.server.peopleReads], [1, true, reads]);
        setup.meeting.go(first);
        await pass(5000);
        const back = setup.meeting.come('eve-2', EVE.video);
        await pass(0);
        assert.deepEqual([setup.eve(), setup.receives(back)], [0, false]);
        await pass(2500);
        assert.deepEqual([setup.eve(), setup.receives(back), setup.server.peopleReads], [1, true, reads + 1], 'the same answer, read since');

        // She solves another round now: the answer read since has her off the strip
        setup.meeting.go(back);
        await pass(5000);
        setup.server.strip = false;
        const solving = setup.meeting.come('eve-3', EVE.video);
        await neverShown(setup, solving, NET_MS);
    },
};

const results = {};

for (const [name, run] of Object.entries(scenarios)) {
    try {
        await run();
        results[name] = 'ok';
    } catch (error) {
        results[name] = String(error?.stack ?? error);
    }
}

process.stdout.write(JSON.stringify(results));
