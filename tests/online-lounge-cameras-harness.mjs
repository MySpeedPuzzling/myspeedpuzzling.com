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
let drawn = 0.5;
Math.random = () => drawn;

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

const { ANSWER_AGE_MAX_MS, CHECK_MS, CHECK_SPREAD_MS, createLoungePanel } = await import('../assets/online/lounge_panel.js');
const { ParticipantVideo } = await import('../assets/online/compete_video_runtime.js');
const { joinRoom } = await import('../assets/online/live_session.js');
const rtk = await import('../assets/online/realtimekit_session.js');
const { CALM_MS, CONFIRM_TRIES } = await import('../assets/online/confirming_reads.js');
const { CONFIRM_AFTER_MS: PEOPLE_CONFIRM_AFTER_MS, NET_MS, PEOPLE_AGE_MAX_MS, PeopleDirectory } = await import('../assets/online/people.js');

const ME = { id: 'aaaa-1', video: 'p:aaaa' };
const EVE = { id: 'eeee-5', name: 'Eve', video: 'p:eeee' };
const HOST = { name: 'Hannah', video: 'h:hhhh' };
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

    // Measured on the service: a person's camera keeps its producer's id off and on and over a reconnect; the device tells the
    // server its new connection a moment after it joined (`reportMs`: never when null)
    come(id, video, { producer = `${video}-camera`, device = 'phone', reportMs = 300 } = {}) {
        const peer = { id, customParticipantId: video, producers: [{ kind: 'video', screenShare: false, pause: false, producerId: producer }] };
        this.peers.push(peer);
        this.cameAt = now;
        this.participants.joined.emit('participantJoined', peer);

        if (reportMs !== null) {
            setTimeout(() => this.report?.(device, id), reportMs);
        }

        return peer;
    }

    go(peer) {
        this.peers = this.peers.filter((known) => known !== peer);
        this.participants.joined.emit('participantLeft', peer);
    }
}

async function world({ lounge = true, stripOpen = !lounge, ownCamera = false, strip = true, wall = false, ahead = 0, ageMs = 0 } = {}) {
    timers.clear();
    const meeting = new Meeting();
    // What the server says now: whose lounge camera it shows ({video: since when}), who is on the strip
    const server = { shown: {}, wall: wall ? [EVE] : [], strip, reads: 0, peopleReads: 0, answers: true, ageMs, held: [],
        // Her devices' connections as they reported them, and the one her lounge camera was turned on from
        connections: {}, holder: 'phone', inLounge: false,
        // Whose microphone the lounge hears, whom `people` names to this viewer, whose camera stays off whatever is in the room
        voices: [], named: true, noCamera: false };
    meeting.report = (device, id) => { server.connections[device] = id; };
    const people = new PeopleDirectory({
        load: async () => {
            server.peopleReads++;

            return { ageMs: server.ageMs, people: [{ id: ME.id, name: 'Me', video: ME.video }, ...(server.named ? [{ ...EVE, ...(server.strip ? { strip: true } : {}), ...(server.inLounge ? { cameraConnection: server.connections[server.holder] ?? null } : {}), ...(server.noCamera ? { cameraConnection: null } : {}) }] : [])], hosts: [HOST], self: ME.id };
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
    video.apply({ hall: 'camera', strip: stripOpen });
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

                    const cameras = Object.keys(server.shown).map((id) => ({ kind: 'participant', id: EVE.id, round: 'r1', video: id, connection: server.connections[server.holder] ?? null }));
                    const read = { kind: 'ok', data: {
                        ageMs: server.ageMs,
                        lounge: { open: true, opensAtMs: 0, closesAtMs: 1, changesAtMs: null, chat: 'open', handsForced: false, maxVoices: 12, voices: [], hands: [], heard: ['h:*', ...server.voices], cameras, seen: ['h:*', ...Object.keys(server.shown)] },
                        me: { id: ME.id, refused: null, voice: false, hand: null, video: true, camera: ownCamera ? 'on' : 'off', cameraDevice: ownCamera ? 'mine' : null, cameraAsItWas: false },
                        wall: server.wall.map(({ id }) => ({ kind: 'participant', id, round: 'r1' })),
                    } };

                    // Answered now, on its way until the scenario lets it land
                    return server.answers === 'held' ? new Promise((resolve) => { server.held.push(() => resolve(read)); }) : read;
                },
                lounge: async () => ({ kind: 'ok', data: { messages: [], more: false, deleted: [], last: 0 } }),
            },
            t: (key) => key,
            tc: (key) => key,
            participantId: ME.id,
            device: () => ({ id: 'mine', look: 'both', sound: true }),
            people: () => people,
            clock: { serverNow: () => now + ahead, quality: () => ({ synced: true }) },
            streamLive: () => true,
            camerasStream: () => ({ live: true, silentAtMs: null, heardUntilMs: now }),
            video: () => video,
        });
        panel.update({}, { screen: 'finished' });
    }

    const eve = () => [...element.querySelectorAll('.compete-lounge__tile'), ...stripElement.children].filter((node) => node.textContent.includes('Eve')).length;
    const receives = (peer) => meeting.received.some((entry) => entry.startsWith(`${peer.id}:`));

    const hears = (peer) => meeting.received.some((entry) => entry === `${peer.id}:audio`);
    // Her picture is drawn
    const plays = (peer) => [...element.querySelectorAll('video'), ...stripElement.querySelectorAll('video')]
        .some((node) => node.srcObject?.getTracks().some(({ id }) => id === `track-${peer.id}`));
    await settle();

    return { meeting, server, people, video, panel, element, eve, receives, hears, plays, panelNow: () => now - (meeting.cameAt ?? now), tile: () => element.querySelector('.compete-lounge__tile-button') };
}

// Not received and not drawn for one moment, and no tile with her name once the page looked at the room (every second) -
// `goneMs`: her connection before is still listed, the tile of that one goes with the read her return asks for
async function neverShown(setup, peer, ms, label = '', goneMs = 1100) {
    const dark = () => assert.deepEqual([setup.receives(peer), setup.plays(peer)], [false, false], label);
    await settle();
    dark();
    await pass(goneMs, dark);
    await pass(ms - goneMs, () => {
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
                await neverShown(setup, back, 60_000, `own camera ${ownCamera}, old peer ${oldPeerStays}`, oldPeerStays ? 4600 : undefined);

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

            // Drawn without a spread: as soon as it may be read
            drawn = 0;

            while (setup.server.reads === reads) {
                assert.equal(setup.receives(back), false);
                await pass(100);
            }

            drawn = 0.5;

            assert.ok(setup.panelNow() >= ANSWER_AGE_MAX_MS, 'never read so soon that the answer may be from before her');

            // With the answer itself (and the panel's next look at the room), not with the adapter's look every 2 s
            await pass(1050);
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
                assert.equal(setup.before.videoTrack, undefined, 'off: not kept subscribed, or it is received the moment it is on');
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

    async 'the stage on the same page: its host is seen and stays whatever the lounge\'s rules hide - their reads hang, the host\'s page came back as another one'() {
        const setup = await shownAndGone();
        const box = w.document.createElement('div');
        const onStage = (peer) => [setup.receives(peer), [...box.querySelectorAll('video')].some((node) => node.srcObject?.getTracks().some(({ id }) => id === `track-${peer.id}`))];
        setup.video.stage({ cameras: [HOST.video], screen: null, live: true, container: box });
        const host = setup.meeting.come('host-1', HOST.video, { reportMs: null });
        await settle();
        assert.deepEqual(onStage(host), [true, true], 'at once: nobody vouches for a host');

        // A signal whose read hangs: every participant's camera goes - the host does not
        setup.server.answers = false;
        setup.panel.received({ type: 'online.venue', roundId: 'r1' });
        await pass(30_000, () => assert.deepEqual(onStage(host), [true, true]));
        assert.deepEqual([setup.eve(), setup.plays(setup.before)], [0, false], 'no test otherwise');

        setup.meeting.go(host);
        const back = setup.meeting.come('host-2', HOST.video, { reportMs: null });
        await settle();
        assert.deepEqual(onStage(back), [true, true]);
    },

    async 'a second tab of her device without a camera: the one that sends stays, not a moment without it'() {
        const setup = await shownAndGone();
        const tab = setup.meeting.come('eve-tab', EVE.video, { reportMs: null });
        tab.producers = [];
        await pass(60_000, () => assert.deepEqual([setup.eve(), setup.plays(setup.before)], [1, true]));
    },

    async 'the spotlight: hers goes with her camera, and the one that comes back is not received in its place'() {
        const setup = await shownAndGone();
        setup.tile().click();
        await pass(0);
        assert.ok(setup.element.querySelector('.is-spotlight'), 'no test otherwise');
        delete setup.server.shown[EVE.video];
        const back = setup.meeting.come('eve-2', EVE.video);
        await neverShown(setup, back, 40_000, '', 4600);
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

    async 'a camera just turned on is shown with the first answer built since it came - whatever this device\'s clock says'() {
        for (const ahead of [0, 3_600_000, -3_600_000]) {
            const setup = await world({ ahead });
            await pass(8000);
            setup.server.shown[EVE.video] = now;
            setup.panel.received({ type: 'online.venue' });
            await pass(3000);
            const before = setup.server.reads;
            // A device of hers that took over a moment after "Camera on" comes just as quickly: never by the answer held
            const peer = setup.meeting.come('eve-1', EVE.video);
            await pass(ANSWER_AGE_MAX_MS, () => assert.equal(setup.receives(peer), false));
            await pass(3500);
            assert.deepEqual([setup.eve(), setup.receives(peer), setup.server.reads], [1, true, before + 1], `${ahead}`);
        }
    },

    async 'the server\'s shared answer is as old as it says: one built before she came does not speak for her, read after it or not'() {
        for (const ageMs of [900, undefined]) {
            const setup = await shownAndGone();
            setup.meeting.go(setup.before);
            await pass(5000);
            delete setup.server.shown[EVE.video];
            const back = setup.meeting.come('eve-2', EVE.video);
            // Another page's signal has this one read at once: the old list, served from the cache
            setup.server.shown[EVE.video] = now;
            setup.server.ageMs = ageMs;
            await pass(100);
            const reads = setup.server.reads;
            drawn = 0;
            setup.panel.received({ type: 'online.venue' });
            // Before the read that confirms her (reads are 3 s apart)
            await pass(2500, () => assert.equal(setup.receives(back), false, `${ageMs}`));
            drawn = 0.5;
            assert.equal(setup.server.reads, reads + 1, 'no test otherwise');
            assert.equal(setup.eve(), 0);
            // Fresh from then on: shown
            setup.server.ageMs = 0;
            await pass(6000);
            assert.deepEqual([setup.eve(), setup.receives(back)], [1, true], `${ageMs}`);
        }
    },

    async 'an answer on its way while she came back: it lists her as she was, and does not show her'() {
        const setup = await shownAndGone();
        setup.meeting.go(setup.before);
        await pass(4000);
        setup.server.answers = 'held';
        setup.panel.received({ type: 'online.venue' });
        await pass(2500);
        assert.equal(setup.server.held.length, 1, 'no test otherwise');
        const back = setup.meeting.come('eve-2', EVE.video);
        await pass(500);
        delete setup.server.shown[EVE.video];
        setup.server.answers = true;
        setup.server.held[0]();
        await neverShown(setup, back, 60_000);
    },

    async 'the strip: `people` counts as of when its rows were read, not as of its own read'() {
        for (const ageMs of [2900, undefined]) {
            const setup = await world({ lounge: false });
            const first = setup.meeting.come('eve-1', EVE.video);
            await pass(8000);
            setup.meeting.go(first);
            await pass(8000);
            const back = setup.meeting.come('eve-2', EVE.video);
            setup.server.ageMs = ageMs;
            await pass(500);
            const reads = setup.server.peopleReads;
            // Somebody else's signal: read at once, from the cache of before she came
            drawn = 0;
            setup.people.changed();
            await pass(2000, () => assert.deepEqual([setup.receives(back), setup.eve()], [false, 0], `${ageMs}`));
            drawn = 0.5;
            assert.equal(setup.server.peopleReads, reads + 1, 'no test otherwise');
            setup.server.ageMs = 0;
            await pass(6000);
            assert.deepEqual([setup.eve(), setup.receives(back)], [1, true], `${ageMs}`);
        }
    },

    async 'the viewer\'s own connection lost and found, again and again: nobody else is held back for it'() {
        const setup = await world();
        setup.server.shown[EVE.video] = now;
        let peer = setup.meeting.come('eve-0', EVE.video);
        await pass(8000);

        for (let turn = 1; turn <= 5; turn++) {
            // Everybody in the room is met again
            setup.meeting.self.emit('roomLeft', { state: 'disconnected' });
            setup.meeting.peers = [];
            await pass(1500);
            setup.meeting.self.emit('roomJoined');
            peer = setup.meeting.come(`eve-${turn}`, EVE.video);
            await pass(6500);
            assert.deepEqual([setup.eve(), setup.receives(peer)], [1, true], `turn ${turn}`);
        }

        // Whoever goes and comes by themselves meanwhile is still held back
        for (let turn = 0; turn <= CONFIRM_TRIES; turn++) {
            await pass(5000);
            setup.meeting.go(peer);
            await pass(1500);
            peer = setup.meeting.come(`eve-own-${turn}`, EVE.video);
        }

        await pass(6500);
        assert.deepEqual([setup.eve(), setup.receives(peer)], [0, false]);
    },

    async 'solved a later round in advance: on the Puzzle wall and talking, her camera is neither received nor drawn - the voice is'() {
        // The answer names her for the voice and says that no connection of hers is a camera (OnlinePeople, AdvanceCamera):
        // RealtimeKit refuses nobody a camera, so this page must not ask for it
        const setup = await world({ wall: true });
        setup.server.noCamera = true;
        setup.server.voices = [EVE.video];
        setup.people.changed();
        setup.panel.received({ type: 'online.venue' });
        await pass(8000);
        const peer = setup.meeting.come('eve-1', EVE.video);
        peer.producers.push({ kind: 'audio', screenShare: false, pause: false, producerId: 'eve-voice' });
        await pass(3000);
        [...setup.element.querySelectorAll('button')].find((button) => button.textContent === 'lounge_tab_wall').click();
        await pass(40_000, () => assert.deepEqual([setup.plays(peer), setup.meeting.received.some((entry) => entry.startsWith('eve-1:video'))], [false, false]));
        assert.equal(setup.hears(peer), true);
    },

    async 'on the Puzzle wall, then solving a later round in advance: the camera being watched goes within seconds, however the answer says it'() {
        // Still named for an open voice (none of her connections is a camera), or not named any more
        for (const answer of ['noCamera', 'unnamed']) {
            const setup = await world({ wall: true });
            await pass(8000);
            const peer = setup.meeting.come('eve-1', EVE.video);
            [...setup.element.querySelectorAll('button')].find((button) => button.textContent === 'lounge_tab_wall').click();
            await pass(8000);
            assert.equal(setup.plays(peer), true, 'watched - no test otherwise');

            setup.server.noCamera = answer === 'noCamera';
            setup.server.voices = answer === 'noCamera' ? [EVE.video] : [];
            setup.server.named = answer === 'noCamera';
            setup.people.changed();
            setup.panel.received({ type: 'online.venue' });
            await pass(6000);
            setup.meeting.received.length = 0;
            await pass(40_000, () => assert.deepEqual(
                [setup.plays(peer), peer.videoTrack, setup.meeting.received.some((entry) => entry.startsWith('eve-1:video'))],
                [false, undefined, false],
                answer,
            ));
        }
    },

    async 'waiting for another round: a voice opened in the lounge is heard within seconds, whoever it is - also the second time'() {
        for (const camera of [true, false]) {
            // Nobody this viewer may meet: her camera in the hall has been looked up and given up on long ago
            const setup = await world({ strip: false, stripOpen: true });
            setup.server.named = false;
            setup.people.changed();
            const peer = setup.meeting.come('eve-1', EVE.video);
            peer.producers[0].pause = !camera;
            await pass(50_000);

            for (const time of ['first', 'second']) {
                // A host lets her speak: named from now on
                setup.server.named = true;
                setup.server.voices = [EVE.video];
                peer.producers.push({ kind: 'audio', screenShare: false, pause: false, producerId: `voice-${time}` });
                setup.meeting.received.length = 0;
                setup.panel.received({ type: 'online.venue' });
                const openedAt = now;

                while (!setup.hears(peer) && now - openedAt < 70_000) {
                    await pass(250);
                }

                assert.ok(now - openedAt <= 6000, `${time} time, camera ${camera}: heard after ${now - openedAt} ms`);
                await pass(10_000);

                // Over: not named any more
                setup.server.named = false;
                setup.server.voices = [];
                peer.producers.pop();
                setup.panel.received({ type: 'online.venue' });
                setup.people.changed();
                await pass(50_000);
            }
        }
    },

    async 'the Puzzle wall names no connection: two of one person with a camera, neither is shown - and the one left is'() {
        const setup = await world({ wall: true });
        const phone = setup.meeting.come('eve-1', EVE.video);
        await pass(8000);
        [...setup.element.querySelectorAll('button')].find((button) => button.textContent === 'lounge_tab_wall').click();
        await pass(1000);
        assert.deepEqual([setup.eve(), setup.receives(phone)], [1, true], 'no test otherwise');
        const laptop = setup.meeting.come('eve-laptop', EVE.video, { producer: 'other', device: 'laptop' });
        await neverShown(setup, laptop, 40_000);
        setup.meeting.go(laptop);
        await pass(6000);
        assert.deepEqual([setup.eve(), setup.plays(phone)], [1, true]);
    },

    async 'the open case: her phone holds the lounge camera, its video is down and it still beats, her old laptop only still sends - never shown'() {
        for (const [where, laptopFirst] of [['lounge', true], ['lounge', false], ['spotlight', true], ['strip', true], ['strip', false]]) {
            const label = `${where}, laptop first ${laptopFirst}`;
            const setup = await world({ lounge: where !== 'strip' });
            setup.server.inLounge = true;
            setup.server.shown[EVE.video] = now;
            const open = () => setup.meeting.come('eve-laptop', EVE.video, { producer: 'other', device: 'laptop', reportMs: null });
            let laptop = laptopFirst ? open() : null;
            const phone = setup.meeting.come('eve-phone', EVE.video);
            await pass(9000);
            assert.deepEqual([setup.eve(), setup.plays(phone)], [1, true], `${label}: no test otherwise`);

            if (where === 'spotlight') {
                setup.tile().click();
                await pass(1000);
                assert.ok(setup.element.querySelector('.is-spotlight'), 'no test otherwise');
            }

            laptop ??= open();
            // Both in the room: the phone's stays on screen, whichever joined last
            await pass(20_000, () => assert.deepEqual([setup.plays(phone), setup.receives(laptop)], [true, false], label));
            setup.meeting.go(phone);
            const reads = setup.server.reads + setup.server.peopleReads;
            await pass(0);
            await neverShown(setup, laptop, 120_000, label);
            assert.ok(setup.server.reads + setup.server.peopleReads - reads <= 8, `${label}: ${setup.server.reads + setup.server.peopleReads - reads}`);
            // The phone is back: by itself, although the laptop is still there
            const back = setup.meeting.come('eve-phone-2', EVE.video);
            await pass(7000);
            assert.deepEqual([setup.eve(), setup.plays(back), setup.receives(laptop)], [1, true, false], label);
        }
    },

    async 'a takeover, there and back: the device the lounge camera was turned on from, although the other one still sends'() {
        for (const lounge of [true, false]) {
            const setup = await world({ lounge });
            setup.server.inLounge = true;
            setup.server.shown[EVE.video] = now;
            const phone = setup.meeting.come('eve-phone', EVE.video);
            await pass(9000);
            const laptop = setup.meeting.come('eve-laptop', EVE.video, { producer: 'other', device: 'laptop' });
            await pass(9000);
            assert.deepEqual([setup.plays(phone), setup.receives(laptop)], [true, false], `${lounge}`);

            for (const [holder, shown, other] of [['laptop', laptop, phone], ['phone', phone, laptop], ['laptop', laptop, phone]]) {
                setup.server.holder = holder;
                // "Camera on" on that device: the signal reaches the lounge; the strip hears of it with its next read
                lounge ? setup.panel.received({ type: 'online.venue' }) : setup.people.changed();
                const reads = setup.server.reads + setup.server.peopleReads;

                while (setup.server.reads + setup.server.peopleReads === reads) {
                    await pass(100);
                }

                // The other device's picture goes with the answer, not with the next look at the room
                await settle();
                assert.equal(setup.plays(other), false, `${lounge} ${holder}: at once`);
                await pass(6000);
                assert.deepEqual([setup.eve(), setup.plays(shown), setup.plays(other)], [1, true, false], `${lounge} ${holder}`);
            }
        }
    },

    async 'a late report of the old device changes nothing: each device speaks for itself'() {
        const setup = await world();
        setup.server.shown[EVE.video] = now;
        const phone = setup.meeting.come('eve-phone', EVE.video);
        const laptop = setup.meeting.come('eve-laptop', EVE.video, { producer: 'other', device: 'laptop', reportMs: 20_000 });
        await pass(9000);
        assert.equal(setup.plays(phone), true, 'no test otherwise');
        await pass(60_000, () => assert.deepEqual([setup.plays(phone), setup.receives(laptop)], [true, false]));
        assert.equal(setup.server.connections.laptop, 'eve-laptop', 'no test otherwise');
    },

    async 'her own reconnect: another connection, shown again by itself within seconds - also while the old one is still listed'() {
        for (const lounge of [true, false]) {
            for (const oldPeerStays of [false, true]) {
                const label = `${lounge} ${oldPeerStays}`;
                const setup = await world({ lounge });
                setup.server.inLounge = true;
                setup.server.shown[EVE.video] = now;
                const before = setup.meeting.come('eve-1', EVE.video);
                await pass(9000);
                const reads = setup.server.reads + setup.server.peopleReads;

                if (!oldPeerStays) {
                    setup.meeting.go(before);
                    await pass(4000);
                }

                const back = setup.meeting.come('eve-2', EVE.video);
                await pass(lounge ? 4600 : 6500);
                assert.deepEqual([setup.eve(), setup.plays(back)], [1, true], label);
                assert.equal(setup.server.reads + setup.server.peopleReads, reads + 1, `${label}: one read`);

                if (oldPeerStays) {
                    assert.equal(setup.plays(before), false, label);
                    setup.meeting.go(before);
                }

                await pass(10_000, () => assert.deepEqual([setup.eve(), setup.plays(back)], [1, true], label));
            }
        }
    },

    async 'her page tells the server late: hidden until it did, then shown without a signal - read for three times at most'() {
        for (const lounge of [true, false]) {
            for (const reportMs of [4000, 15_000]) {
                const label = `${lounge} ${reportMs}`;
                const setup = await world({ lounge });
                setup.server.inLounge = true;
                setup.server.shown[EVE.video] = now;
                const came = now;
                const peer = setup.meeting.come('eve-1', EVE.video, { reportMs });
                await pass(reportMs, () => assert.deepEqual([setup.eve(), setup.receives(peer)], [0, false], label));
                await pass(6500);
                assert.deepEqual([setup.eve(), setup.plays(peer)], [1, true], `${label}: ${now - came}`);
            }

            // Never told (another device of hers): no reads without end
            const setup = await world({ lounge });
            setup.server.inLounge = true;
            setup.server.shown[EVE.video] = now;
            await pass(8000);
            const reads = setup.server.reads + setup.server.peopleReads;
            const peer = setup.meeting.come('eve-1', EVE.video, { reportMs: null });
            await neverShown(setup, peer, 25_000);
            assert.ok(setup.server.reads + setup.server.peopleReads <= reads + 4, `${lounge}: ${setup.server.reads + setup.server.peopleReads - reads}`);
            const later = setup.server.reads + setup.server.peopleReads;
            await neverShown(setup, peer, 120_000);
            assert.ok(setup.server.reads + setup.server.peopleReads <= later + (lounge ? 5 : 3), `${lounge}: ${setup.server.reads + setup.server.peopleReads - later}`);
        }
    },

    // Before the next one: the line is said once per page, and this file is one page
    async 'a camera whose producer comes a moment after its connection: nothing said of a missing id'() {
        const said = [];
        const warn = console.warn;
        console.warn = (...line) => said.push(line.join(' '));

        try {
            for (const [lounge, inTheRoomMs] of [[true, 0], [false, 0], [false, 60_000]]) {
                const setup = await world({ lounge });
                // The page joins (its first read of the lounge still to come), or it is the camera that has just come
                if (inTheRoomMs > 0) {
                    await pass(inTheRoomMs);
                }

                setup.server.shown[EVE.video] = now;
                const peer = setup.meeting.come('eve-1', EVE.video, { producer: null });
                await pass(4000);
                peer.producers[0].producerId = 'eve-1-camera';
                await pass(20_000);
                assert.equal(setup.receives(peer), true, `${lounge} ${inTheRoomMs}: shown once its id is there`);
            }
        } finally {
            console.warn = warn;
        }

        assert.deepEqual(said, []);
    },

    async 'a camera without a producer\'s id could change unseen: never shown by the lounge, and no reads for it'() {
        const said = [];
        const warn = console.warn;
        console.warn = (...line) => said.push(line.join(' '));

        try {
            for (const lounge of [true, false]) {
                const setup = await world({ lounge });
                setup.server.shown[EVE.video] = now;
                const peer = setup.meeting.come('eve-1', EVE.video, { producer: null });
                await pass(3000);
                const reads = setup.server.reads + setup.server.peopleReads;
                await neverShown(setup, peer, 20_000);
                assert.equal(setup.server.reads + setup.server.peopleReads, reads);
                // A browser's timer without a finite delay rings at once, again and again
                assert.equal(setup.people.confirmTimer, null, `${lounge}`);
            }
        } finally {
            console.warn = warn;
        }

        // Once for the page, whoever and however often it is, and nobody's id in it
        assert.equal(said.length, 1);
        assert.match(said[0], /no producer id/);
        assert.doesNotMatch(said[0], /eve-1|p:|[0-9a-f]{8}/);
    },

    async 'asked between two looks: a publication of hers is not wanted by what was there before'() {
        {
            const setup = await shownAndGone();
            const { publication } = setup.video.hall.loungeTiles.values().next().value;
            assert.equal(publication.isDesired, true, 'no test otherwise');
            const back = { ...setup.before, id: 'eve-2', producers: [{ ...setup.before.producers[0], producerId: 'eve-2-camera' }], videoTrack: undefined };
            // Another connection of hers in the list, its event still to come
            setup.meeting.peers = [back];
            assert.equal(publication.isDesired, false);
            assert.equal(setup.receives(back), false);
        }
    },

    async 'a camera that keeps going and coming: a few reads, then hidden until it stays - and back by itself'() {
        for (const lounge of [true, false]) {
            const setup = await world({ lounge });
            setup.server.shown[EVE.video] = now;
            let peer = setup.meeting.come('eve-0', EVE.video);
            await pass(8000);
            const count = () => (lounge ? setup.server.reads : setup.server.peopleReads);
            const before = count();

            for (let turn = 1; turn <= 20; turn++) {
                setup.meeting.go(peer);
                await pass(1500);
                peer = setup.meeting.come(`eve-${turn}`, EVE.video);
                await pass(4500);
            }

            // Two minutes of it: CONFIRM_TRIES reads a minute at most, and the reads of every half minute (`people`: every minute)
            assert.ok(count() - before <= 2 * CONFIRM_TRIES + (lounge ? 4 : 2), `${lounge}: ${count() - before}`);
            assert.deepEqual([setup.eve(), setup.receives(peer)], [0, false], `${lounge}`);
            // (sooner than `people` is read anyway)
            await pass(CALM_MS + 3000 - 4500);
            assert.deepEqual([setup.eve(), setup.receives(peer)], [1, true], `${lounge}`);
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
        // Not before an answer can be from after it: the rows behind one may be PEOPLE_AGE_MAX_MS old
        await pass(PEOPLE_AGE_MAX_MS, () => assert.deepEqual([setup.receives(back), setup.server.peopleReads], [false, reads]));
        await pass(PEOPLE_CONFIRM_AFTER_MS - PEOPLE_AGE_MAX_MS + 2000);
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
