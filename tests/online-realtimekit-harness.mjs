// Runs assets/online/realtimekit_session.js - the live video adapter over Cloudflare RealtimeKit - and the provider
// switch of assets/online/live_session.js against a fake @cloudflare/realtimekit (no browser, no RealtimeKit): the
// pure helpers (identities, voices, what a peer publishes, which of a person's peers carries a kind) and a session's
// life (MANUAL mode with the two camera layers, the page's tracks published as clones and never stopped, subscriptions
// that follow a person across new peer ids, voices nobody may hear neither shown nor played, layer hints, connection
// states, a refused publish, leaving). The behaviour of the real SDK behind the fake was measured against RealtimeKit
// on 2026-12-17 (docs/features/online-competitions/venue.md §2.1). Prints {scenario: "ok" | error} as JSON;
// tests/OnlineRealtimeKitScriptTest.php asserts every one is "ok".

import assert from 'node:assert/strict';
import {
    cameraLayers,
    CLIENT_INITIATED,
    joinRoom,
    parseIdentity,
    PARTICIPANT_REMOVED,
    LEAVE_AGAIN_MS,
    LEAVE_WAITS_FOR_TRACKS_MS,
    REJOIN_NEEDED,
    peersByIdentity,
    pickPeer,
    publishedBy,
    voiceAllowed,
} from '../assets/online/realtimekit_session.js';
import { addSender, keepRoom, simulcastLayer, simulcastOf, STATS_WAIT_MS } from '../assets/online/realtimekit_layers.js';
import { joinRoom as joinAnyRoom, keyOptions, SESSION_METHODS, SOURCE_MICROPHONE, SOURCE_SCREEN_SHARE, withPeople } from '../assets/online/live_session.js';
import { noAnswer, PeopleDirectory } from '../assets/online/people.js';
import { STALE_ANSWER_MS } from '../assets/online/paced_reader.js';
import { Camera } from '../assets/online/camera.js';
import { onTrackRelease, releaseTrackCopies } from '../assets/online/track_copies.js';
import { REFUSED, RoomLink } from '../assets/online/console_room.js';
import { HostPublisher } from '../assets/online/host_publisher.js';

// What our server gives a participant for the day: a random number, nothing else
const PARTICIPANT = '1111aaaa2222bbbb';
const OTHER_PARTICIPANT = '3333cccc4444dddd';
const ME = `p:${PARTICIPANT}`;
const OTHER = `p:${OTHER_PARTICIPANT}`;
const HOST = 'h:0a1b2c3d4e5f6a7b';

async function settle() {
    for (let i = 0; i < 20; i++) {
        await new Promise((resolve) => setImmediate(resolve));
    }
}

let trackIds = 0;

class FakeMediaStreamTrack {
    constructor(kind = 'video') {
        this.kind = kind;
        this.id = `track-${++trackIds}`;
        this.readyState = 'live';
        this.enabled = true;
        this.stops = 0;
        this.label = "Anna's AirPods";
        this.clones = [];
        this.listeners = {};
    }

    stop() {
        this.stops += 1;
        this.readyState = 'ended';
    }

    getSettings() {
        const facing = this.facing ?? this.cloneOf?.facing;

        return { ...(this.cloneOf?.sharesCapture ? this.cloneOf.size : this.size ?? { width: 1280, height: 720 }), deviceId: 'device-of-anna', groupId: 'group-of-anna', ...(facing ? { facingMode: facing } : {}) };
    }

    async applyConstraints(constraints) {
        (this.constrained ??= []).push(constraints);

        // A browser that shares the capture between a track and its clones: the page's track changes too
        if (this.cloneOf?.sharesCapture) {
            this.cloneOf.size = {
                width: constraints.width?.max ?? constraints.width?.ideal ?? this.cloneOf.size.width,
                height: constraints.height?.max ?? constraints.height?.ideal ?? this.cloneOf.size.height,
            };
        }
    }

    clone() {
        const clone = new FakeMediaStreamTrack(this.kind);
        clone.enabled = this.enabled;
        clone.cloneOf = this;
        this.clones.push(clone);

        return clone;
    }

    addEventListener(type, listener) {
        (this.listeners[type] ??= new Set()).add(listener);
    }

    removeEventListener(type, listener) {
        this.listeners[type]?.delete(listener);
    }

    end() {
        this.readyState = 'ended';
        [...(this.listeners.ended ?? [])].forEach((listener) => listener({ type: 'ended' }));
    }
}

globalThis.MediaStream = class FakeMediaStream {
    constructor(tracks) {
        this.tracks = tracks;
    }

    getTracks() {
        return this.tracks;
    }
};

class Emitter {
    constructor() {
        this.listeners = {};
    }

    on(event, listener) {
        (this.listeners[event] ??= new Set()).add(listener);
    }

    off(event, listener) {
        this.listeners[event]?.delete(listener);
    }

    emit(event, ...args) {
        [...(this.listeners[event] ?? [])].forEach((listener) => listener(...args));
    }

    count() {
        return Object.values(this.listeners).reduce((sum, set) => sum + set.size, 0);
    }
}

class FakePeer {
    constructor(id, customParticipantId, name = '') {
        this.id = id;
        this.customParticipantId = customParticipantId;
        this.name = name;
        this.producers = [];
        this.videoTrack = undefined;
        this.audioTrack = undefined;
        this.screenShareTracks = {};
        this.videoEnabled = false;
        this.audioEnabled = false;
        this.screenShareEnabled = false;
        this.registered = [];
    }

    produce(kind, { screenShare = false, pause = false } = {}) {
        this.producers = this.producers.filter((producer) => !(producer.kind === kind && producer.screenShare === screenShare));
        this.producers.push({ kind, screenShare, pause, producerId: `${this.id}-${kind}` });

        return this;
    }

    registerVideoElement(element) {
        this.registered.push(element);
    }

    deregisterVideoElement(element) {
        this.registered = this.registered.filter((registered) => registered !== element);
    }
}

class FakeMeeting {
    constructor(options) {
        this.options = options;
        this.peers = [];
        this.calls = [];
        this.joinedRoom = false;
        this.leaves = 0;
        this.refuse = new Set();
        // SDK calls that throw the next time(s): method → how often; `stayOn`: what they were turning on stays "on"
        this.throws = {};
        this.stayOn = false;
        this.slow = null;
        const maybeThrow = (method) => {
            if ((this.throws[method] ?? 0) > 0) {
                this.throws[method] -= 1;

                throw new Error(`${method} failed`);
            }
        };
        // As the real SDK (2.2.0, measured 2026-12-19): "on" is read from the given track - live and not silenced - and
        // turning off does nothing while it reads "off"; `told` = what the room hears of it
        this.told = [];
        this.held = { video: null, audio: null };
        const isOn = (kind) => this.held[kind] !== null && this.held[kind].readyState === 'live' && this.held[kind].enabled;
        this.self = Object.assign(new Emitter(), {
            id: 'me-1',
            customParticipantId: ME,
            screenShareEnabled: false,
            given: [],
            enableVideo: async (track) => {
                this.calls.push(['enableVideo', track]);

                // As the real SDK: ignored while the camera is on (venue.md §2.1)
                if (this.refuse.has('video') || this.self.videoEnabled) {
                    return;
                }

                this.stuckOn = this.stayOn;
                maybeThrow('enableVideo');

                this.held.video = track;
                this.self.given.push(track);
                isOn('video') && this.told.push('video on');
            },
            disableVideo: async () => {
                this.calls.push(['disableVideo']);
                maybeThrow('disableVideo');
                isOn('video') && this.told.push('video off');
                this.stuckOn = false;
                // RealtimeKit stops what it was given (venue.md §2.1)
                this.held.video?.stop();
                this.held.video = null;
            },
            enableAudio: async (track) => {
                this.calls.push(['enableAudio', track]);

                if (this.refuse.has('audio') || this.self.audioEnabled) {
                    return;
                }

                maybeThrow('enableAudio');
                await this.slow;

                this.held.audio = track;
                this.self.given.push(track);
                isOn('audio') && this.told.push('audio on');
            },
            disableAudio: async () => {
                this.calls.push(['disableAudio']);
                maybeThrow('disableAudio');

                if (isOn('audio')) {
                    this.told.push('audio off');
                    this.held.audio.stop();
                    this.held.audio = null;
                }
            },
            enableScreenShare: async () => {
                const stream = await this.displayMedia.getDisplayMedia({ video: true });
                this.calls.push(['enableScreenShare', stream.getTracks()[0]]);
                this.self.screenShareEnabled = true;
            },
            disableScreenShare: async () => {
                this.calls.push(['disableScreenShare']);
                this.self.screenShareEnabled = false;
            },
        });
        Object.defineProperties(this.self, {
            videoEnabled: { get: () => this.stuckOn === true || isOn('video') },
            audioEnabled: { get: () => isOn('audio') },
        });
        const meeting = this;
        this.participants = {
            joined: Object.assign(new Emitter(), {
                toArray: () => [...meeting.peers],
            }),
            subscribe: async (ids, kinds) => {
                this.calls.push(['subscribe', ids, kinds]);

                for (const peer of this.peers.filter((candidate) => ids.includes(candidate.id))) {
                    if (kinds.includes('video')) {
                        peer.videoTrack = new FakeMediaStreamTrack('video');
                        peer.videoEnabled = true;
                    }

                    if (kinds.includes('audio')) {
                        peer.audioTrack = new FakeMediaStreamTrack('audio');
                        peer.audioEnabled = true;
                    }

                    if (kinds.includes('screenshareVideo')) {
                        peer.screenShareTracks = { video: new FakeMediaStreamTrack('video') };
                        peer.screenShareEnabled = true;
                    }
                }
            },
            unsubscribe: async (ids, kinds) => {
                this.calls.push(['unsubscribe', ids, kinds]);
            },
        };
    }

    async join() {
        this.joinedRoom = true;
        this.self.emit('roomJoined', { reconnected: false });
    }

    async leave() {
        this.leaves += 1;
        this.self.emit('roomLeft', { state: 'left' });
    }

    add(peer) {
        this.peers.push(peer);
        this.participants.joined.emit('participantJoined', peer);

        return peer;
    }

    remove(peer) {
        this.peers = this.peers.filter((candidate) => candidate !== peer);
        this.participants.joined.emit('participantLeft', peer);
    }

    subscribed() {
        return this.calls.filter(([call]) => call === 'subscribe').map(([, ids, kinds]) => [ids.join(','), kinds.join(',')]);
    }

    unsubscribed() {
        return this.calls.filter(([call]) => call === 'unsubscribe').map(([, ids, kinds]) => [ids.join(','), kinds.join(',')]);
    }
}

// The SDK's controller of a room, as far as realtimekit_layers.js uses it
function fakeRoom(meeting) {
    const room = {
        participants: { joined: { get: (id) => meeting.peers.find((peer) => peer.id === id) } },
        videoPeerConsumerMap: new Map(),
        switched: [],
        closed: [],
        synced: 0,
        roomNodeClient: {
            switchConsumersToLayer: async (ids, layer) => {
                room.switched.push([ids, layer]);
            },
            closeConsumersById: async (ids) => {
                room.closed.push(...ids);
            },
        },
        scheduleSyncConsumers() {
            room.synced += 1;
        },
    };
    keepRoom(room);

    return room;
}

function fakeClient(setup = () => {}) {
    const client = {
        meetings: [],
        async init(options) {
            const meeting = new FakeMeeting(options);
            setup(meeting);
            client.meetings.push(meeting);

            return meeting;
        },
    };

    return client;
}

class FakeElement {
    constructor(tagName = 'video') {
        this.tagName = tagName.toUpperCase();
        this.style = {};
        this.muted = false;
        this.volume = 1;
        this.srcObject = null;
        this.plays = 0;
        this.children = [];
        this.failPlay = false;
    }

    play() {
        this.plays += 1;

        return this.failPlay ? Promise.reject(new Error('NotAllowedError')) : Promise.resolve();
    }

    setAttribute(name, value) {
        this[name] = value;
    }

    appendChild(child) {
        this.children.push(child);
    }

    remove() {
        this.removed = true;
    }
}

function fakeDocument() {
    const body = new FakeElement('body');

    return { body, createElement: (tag) => new FakeElement(tag) };
}

function fakeWindow() {
    const timers = [];
    const listeners = {};

    return {
        timers,
        listeners,
        setTimeout(fn, ms) {
            timers.push({ fn, ms, kind: 'timeout' });

            return timers.length;
        },
        clearTimeout(id) {
            if (timers[id - 1]) {
                timers[id - 1].cleared = true;
            }
        },
        setInterval(fn, ms) {
            timers.push({ fn, ms, kind: 'interval' });

            return timers.length;
        },
        clearInterval(id) {
            if (timers[id - 1]) {
                timers[id - 1].cleared = true;
            }
        },
        addEventListener(type, listener) {
            (listeners[type] ??= new Set()).add(listener);
        },
        removeEventListener(type, listener) {
            listeners[type]?.delete(listener);
        },
        fire(kind, ms) {
            timers.filter((timer) => timer.kind === kind && timer.ms === ms && !timer.cleared).forEach((timer) => {
                if (kind === 'timeout') {
                    timer.cleared = true;
                }

                timer.fn();
            });
        },
    };
}

class FakeAudioNode {
    constructor(context, stream = null) {
        this.context = context;
        this.stream = stream;
        this.gain = { value: 1 };
        this.to = null;
    }

    connect(node) {
        this.to = node;
    }

    disconnect() {
        this.to = null;
    }
}

class FakeAudioContext {
    constructor() {
        this.state = 'running';
        this.destination = new FakeAudioNode(this);
        this.sources = [];
    }

    createMediaStreamSource(stream) {
        const source = new FakeAudioNode(this, stream);
        this.sources.push(source);

        return source;
    }

    createGain() {
        return new FakeAudioNode(this);
    }

    /** What is heard now: [track, volume] of every source that reaches the loudspeaker */
    heard() {
        return this.sources
            .filter((source) => source.to?.to === this.destination && source.to.gain.value > 0)
            .map((source) => [source.stream.getTracks()[0], source.to.gain.value]);
    }
}

// The clones of a track that still hold the device
const liveClones = (track) => track.clones.filter((clone) => clone.readyState === 'live');

async function joined(options = {}, setup = () => {}) {
    const client = fakeClient(setup);
    const win = options.window ?? fakeWindow();
    const doc = options.document ?? fakeDocument();
    const session = await joinRoom({
        token: 'key',
        identity: ME,
        voices: ['h:*'],
        loadClient: async () => ({ default: client }),
        window: win,
        document: doc,
        ...options,
    });
    await settle();

    return { client, meeting: client.meetings[0], session, win, doc };
}

const scenarios = {
    async 'the session offers every method of the adapters\' contract (live_session.js SESSION_METHODS)'() {
        const { session } = await joined();
        const missing = SESSION_METHODS.filter((name) => typeof session[name] !== 'function');
        assert.deepEqual(missing, []);
        await session.leave();
    },

    async 'a key without voices lets the hosts be heard, nobody else'() {
        const { meeting, session } = await joined({ voices: undefined });
        let list = [];
        session.onParticipants((entries) => {
            list = entries;
        });
        meeting.add(new FakePeer('host-1', HOST, 'Host').produce('audio'));
        meeting.add(new FakePeer('peer-1', OTHER).produce('video').produce('audio'));
        await settle();

        assert.notEqual(list.find((entry) => entry.identity === HOST).microphone, null, 'a host is heard');
        assert.equal(list.find((entry) => entry.identity === OTHER).microphone, null, 'a participant is not, until the server lists them');
        await session.leave();
    },

    async 'who is muted among the hosts (microphoneState): a host\'s page only, also for a host it does not hear - never a puzzler\'s or a spectator\'s page'() {
        const ME_HOST = 'h:9999eeee8888ffff';
        const listOf = async (identity, voices) => {
            const room = await joined({ identity, voices });
            const box = { list: [] };
            room.session.onParticipants((entries) => {
                box.list = entries;
            });

            return { ...room, box };
        };

        // A host's page (the stage's preview): the other host's microphone as their page publishes it
        const own = await listOf(ME_HOST, ['h:*']);
        own.meeting.add(new FakePeer('host-1', HOST, 'Host').produce('audio'));
        own.meeting.add(new FakePeer('peer-1', OTHER).produce('audio'));
        await settle();
        assert.equal(own.box.list.find((entry) => entry.identity === HOST).microphoneState, 'open');
        assert.ok(!('microphoneState' in own.box.list.find((entry) => entry.identity === OTHER)), 'a host\'s only');
        const host = own.meeting.peers.find((peer) => peer.id === 'host-1');
        host.produce('audio', { pause: true });
        own.meeting.participants.joined.emit('audioUpdate', host);
        await settle();
        assert.equal(own.box.list.find((entry) => entry.identity === HOST).microphoneState, 'paused', 'muted: told again');
        await own.session.leave();

        // ... also when this page does not hear that host
        const deaf = await listOf(ME_HOST, [OTHER]);
        deaf.meeting.add(new FakePeer('host-2', HOST, 'Host').produce('audio', { pause: true }));
        await settle();
        assert.deepEqual([deaf.box.list[0].microphone, deaf.box.list[0].microphoneState], [null, 'paused']);
        await deaf.session.leave();

        // Canary: a puzzler's page and a spectator's (watch) page never get it, heard or not, muted or not
        for (const viewer of [ME, 's:5555aaaa6666bbbb']) {
            const page = await listOf(viewer, ['h:*']);
            page.meeting.add(new FakePeer('host-3', HOST, 'Host').produce('audio'));
            page.meeting.add(new FakePeer('host-4', 'h:7777abab7777abab', 'Host').produce('audio', { pause: true }));
            await settle();
            assert.equal(page.box.list.length, 2, viewer);
            assert.ok(page.box.list.every((entry) => !('microphoneState' in entry)), `${viewer}: no microphoneState`);
            assert.notEqual(page.box.list.find((entry) => entry.identity === HOST).microphone, null, `${viewer}: the host is still heard`);
            await page.session.leave();
        }
    },

    'identities: participants, hosts as moderators, hidden viewers'() {
        assert.deepEqual(parseIdentity(`p:${PARTICIPANT.toUpperCase()}`), { kind: 'participant', id: PARTICIPANT });
        assert.deepEqual(parseIdentity(HOST), { kind: 'moderator', id: '0a1b2c3d4e5f6a7b' });
        assert.deepEqual(parseIdentity('s:abc123'), { kind: 'spectator', id: 'abc123' });
        assert.deepEqual(parseIdentity(`m:${PARTICIPANT}`), { kind: 'unknown', id: null }, 'no identity of ours');
        assert.deepEqual(parseIdentity(`p:${PARTICIPANT}:screen`), { kind: 'unknown', id: null });
        assert.deepEqual(parseIdentity(null), { kind: 'unknown', id: null });
    },

    'voices: everybody, every host, exact identities'() {
        assert.equal(voiceAllowed(ME, ['*']), true);
        assert.equal(voiceAllowed(HOST, ['h:*']), true);
        assert.equal(voiceAllowed(ME, ['h:*']), false);
        assert.equal(voiceAllowed(ME, ['h:*', ME]), true);
        assert.equal(voiceAllowed(ME, []), false);
        assert.equal(voiceAllowed(ME, null), false);
    },

    'what a peer publishes and which peer of a person carries a kind'() {
        const old = new FakePeer('a', ME).produce('video');
        const fresh = new FakePeer('b', ME).produce('video');
        const paused = new FakePeer('c', ME).produce('audio', { pause: true });
        const screen = new FakePeer('d', HOST).produce('video', { screenShare: true }).produce('audio');

        assert.deepEqual(publishedBy(old), { video: 'open', audio: null, screen: null });
        assert.deepEqual(publishedBy(paused), { video: null, audio: 'paused', screen: null });
        assert.deepEqual(publishedBy(screen), { video: null, audio: 'open', screen: 'open' });
        assert.deepEqual(publishedBy({ videoEnabled: true }), { video: 'open', audio: null, screen: null }, 'seen through a subscription');
        assert.equal(pickPeer([old, fresh], 'video'), fresh, 'the latest of two (a reload)');
        assert.equal(pickPeer([old, paused], 'audio'), paused);
        assert.equal(pickPeer([new FakePeer('e', ME).produce('video', { pause: true }), old], 'video'), old, 'open before paused');
        assert.equal(pickPeer([old], 'audio'), null);
        assert.deepEqual([...peersByIdentity([old, screen, fresh]).entries()].map(([id, peers]) => [id, peers.map((peer) => peer.id)]), [[ME, ['a', 'b']], [HOST, ['d']]]);
    },

    async 'joins in MANUAL mode with no media of its own and two camera layers'() {
        const { meeting, session } = await joined();

        assert.deepEqual(meeting.options.defaults, { audio: false, video: false, viewMode: 'MANUAL' });
        assert.equal(meeting.options.authToken, 'key');
        // The SDK's logs carry the address of the page (the personal link): they stay off
        assert.equal(meeting.options.modules.devTools.logLevel, 'off');
        assert.equal(meeting.options.modules.tracing, false);
        assert.deepEqual(meeting.options.overrides.simulcastConfig.encodings.map((layer) => [layer.rid, layer.scaleResolutionDownBy]), [['q', 4], ['h', 1]]);
        assert.equal(meeting.joinedRoom, true);
        assert.equal(session.identity, ME);
        assert.equal(session.provider, 'realtimekit');
        assert.deepEqual(meeting.subscribed(), [], 'nothing asked for');
    },

    async 'the page camera goes out as a clone and is never stopped'() {
        const camera = new FakeMediaStreamTrack('video');
        const { meeting, session } = await joined({ publishTrack: camera });
        const clone = meeting.self.given[0];

        assert.notEqual(clone, camera);
        assert.equal(clone.cloneOf, camera);
        // The SDK never learns what the device is called (realtimekit_navigator.js); the page still does
        assert.deepEqual([clone.label, clone.getSettings()], ['camera', { width: 1280, height: 720 }]);
        assert.deepEqual([camera.label, camera.getSettings().deviceId], ["Anna's AirPods", 'device-of-anna']);

        await session.unpublish(camera);
        assert.equal(clone.stops >= 1, true, 'the clone is stopped');
        assert.equal(camera.stops, 0, 'the page camera is not');
        assert.equal(camera.readyState, 'live');

        await session.publish(camera);
        const second = meeting.self.given[1];
        camera.end();
        assert.equal(second.readyState, 'ended', 'the page stopping its camera stops the clone too');

        await session.leave();
        assert.equal(camera.stops, 0);
    },

    async 'limitCamera() (F2): the lounge-only camera\'s clone at most 640x360, the page\'s track untouched; null = its own size again; kept for the next clone'() {
        const camera = new FakeMediaStreamTrack('video');
        const { meeting, session } = await joined({ publishTrack: camera });
        const clone = meeting.self.given[0];
        assert.equal(clone.constrained, undefined, 'the round\'s camera goes out as it is');

        await session.limitCamera({ width: 640, height: 360 });
        assert.deepEqual(clone.constrained, [{ width: { max: 640 }, height: { max: 360 } }]);
        assert.equal(camera.constrained, undefined, 'never the page\'s own track - the evidence keeps its size');
        await session.limitCamera({ width: 640, height: 360 });
        assert.equal(clone.constrained.length, 1, 'the same limit: nothing asked again');

        // The camera opened again (a new clone): limited before the SDK has it
        await session.unpublish(camera);
        await session.publish(camera);
        const second = meeting.self.given.at(-1);
        assert.notEqual(second, clone);
        assert.deepEqual(second.constrained, [{ width: { max: 640 }, height: { max: 360 } }]);

        await session.limitCamera(null);
        assert.deepEqual(second.constrained.at(-1), { width: { ideal: 1280 }, height: { ideal: 720 } }, 'back to the page\'s size');
        await session.leave();

        // A phone held upright: the same limit turned - 640x360 as it is would leave about 202x360 of 720x1280
        const tall = new FakeMediaStreamTrack('video');
        tall.size = { width: 720, height: 1280 };
        const upright = await joined({ publishTrack: tall });
        await upright.session.limitCamera({ width: 640, height: 360 });
        assert.deepEqual(upright.meeting.self.given[0].constrained, [{ width: { max: 360 }, height: { max: 640 } }]);
        await upright.session.limitCamera(null);
        assert.deepEqual(upright.meeting.self.given[0].constrained.at(-1), { width: { ideal: 720 }, height: { ideal: 1280 } });
        await upright.session.leave();

        // A browser that shares the capture with the clone: the size taken before the limit is the one restored
        const shared = new FakeMediaStreamTrack('video');
        shared.sharesCapture = true;
        shared.size = { width: 1280, height: 720 };
        const other = await joined({ publishTrack: shared });
        await other.session.limitCamera({ width: 640, height: 360 });
        assert.deepEqual([shared.size.width, shared.size.height], [640, 360], 'the fake shares it - no test otherwise');
        await other.session.limitCamera(null);
        assert.deepEqual(other.meeting.self.given[0].constrained.at(-1), { width: { ideal: 1280 }, height: { ideal: 720 } }, 'the next round\'s camera at its own size again');
        await other.session.leave();
    },

    async 'a refused publish throws and keeps nothing'() {
        const { meeting, session } = await joined({}, (meeting) => meeting.refuse.add('video'));
        const camera = new FakeMediaStreamTrack('video');

        await assert.rejects(() => session.publish(camera), { name: 'PublishRefused' });
        assert.equal(meeting.calls.filter(([call]) => call === 'enableVideo')[0][1].stops, 1, 'its clone stopped');
        assert.equal(camera.stops, 0);
    },

    async 'a publish the SDK throws at leaves nothing behind: the next try films'() {
        const { meeting, session } = await joined();
        const camera = new FakeMediaStreamTrack('video');

        meeting.throws.enableVideo = 1;
        await assert.rejects(() => session.publish(camera), /enableVideo failed/);
        assert.equal(liveClones(camera).length, 0, 'the clone is stopped');
        assert.equal(camera.readyState, 'live', 'the page camera is not');

        await session.publish(camera);
        assert.equal(meeting.self.videoEnabled, true);
        assert.equal(liveClones(camera).length, 1);
        assert.equal(meeting.self.given.at(-1), liveClones(camera)[0]);
    },

    async 'a failure that leaves the SDK "on" is turned off before the next try'() {
        const { meeting, session } = await joined();
        const camera = new FakeMediaStreamTrack('video');

        meeting.throws = { enableVideo: 1, disableVideo: 1 };
        meeting.stayOn = true;
        await assert.rejects(() => session.publish(camera), /enableVideo failed/);
        assert.equal(meeting.self.videoEnabled, true, 'on, with a stopped clone');
        meeting.stayOn = false;

        await session.publish(camera);
        assert.deepEqual(meeting.calls.slice(-2).map(([call]) => call), ['disableVideo', 'enableVideo']);
        assert.equal(meeting.self.given.at(-1), liveClones(camera)[0], 'the SDK has the live clone, not the dead one');
    },

    async 'another camera: a throw or a refusal keeps nothing, the next try films with it'() {
        for (const fail of [(meeting) => (meeting.throws.enableVideo = 1), (meeting) => meeting.refuse.add('video')]) {
            const camera = new FakeMediaStreamTrack('video');
            const { meeting, session } = await joined({ publishTrack: camera });
            const lens = new FakeMediaStreamTrack('video');

            fail(meeting);
            await assert.rejects(() => session.replaceTrack(camera, lens));
            assert.equal(liveClones(camera).length + liveClones(lens).length, 0);
            meeting.refuse.clear();

            // As compete_video_runtime.js does: the same call again
            await session.replaceTrack(camera, lens);
            assert.equal(meeting.self.videoEnabled, true);
            assert.equal(meeting.self.given.at(-1), liveClones(lens)[0]);
        }

        // The SDK throwing while the old one goes: that clone is stopped anyway, the new one films at once
        const camera = new FakeMediaStreamTrack('video');
        const { meeting, session } = await joined({ publishTrack: camera });
        const lens = new FakeMediaStreamTrack('video');
        meeting.throws.disableVideo = 1;
        await session.replaceTrack(camera, lens);
        assert.equal(liveClones(camera).length, 0);
        assert.equal(meeting.self.given.at(-1), liveClones(lens)[0]);
    },

    async 'another camera or microphone from the bar (HostPublisher.useDevice): the same place in the room, muted stays muted, the SDK never learns the name'() {
        const { meeting, session } = await joined();
        const opened = [];
        const media = {
            getUserMedia: async (constraints) => {
                const tracks = [];

                if (constraints.video) {
                    tracks.push(new FakeMediaStreamTrack('video'));
                }

                if (constraints.audio) {
                    tracks.push(new FakeMediaStreamTrack('audio'));
                }

                opened.push([constraints, tracks]);

                return { getVideoTracks: () => tracks.filter((track) => track.kind === 'video'), getAudioTracks: () => tracks.filter((track) => track.kind === 'audio'), getTracks: () => tracks };
            },
        };
        const publisher = new HostPublisher({ media, session: () => session });
        await publisher.start({ muted: true });
        await settle();
        const camera = publisher.track('camera');
        const microphone = publisher.track('microphone');
        const cameraPublication = publisher.local.camera.publication;
        const micPublication = publisher.local.microphone.publication;
        assert.equal(meeting.self.audioEnabled, false, 'muted: no microphone at the SDK');
        const unpublishedBefore = meeting.calls.filter(([call]) => call === 'disableAudio').length;

        assert.deepEqual(await publisher.useDevice('camera', 'cam-2'), { ok: true });
        await settle();
        assert.deepEqual(opened.at(-1)[0].video.deviceId, { exact: 'cam-2' });
        assert.equal(publisher.local.camera.publication, cameraPublication, 'the same publication');
        assert.equal(camera.readyState, 'ended', 'the old camera stopped');
        assert.equal(liveClones(camera).length, 0);
        const given = meeting.self.given.at(-1);
        assert.equal(given.cloneOf, publisher.track('camera'), 'the SDK films the new camera - a clone of it');
        assert.equal(meeting.self.videoEnabled, true);
        assert.deepEqual([given.label, given.getSettings().deviceId], ['camera', undefined], 'no name, no device id');

        assert.deepEqual(await publisher.useDevice('microphone', 'mic-usb'), { ok: true });
        await settle();
        assert.equal(publisher.local.microphone.publication, micPublication);
        assert.equal(micPublication.isMuted, true, 'still muted');
        assert.equal(meeting.self.audioEnabled, false, 'never heard for a moment');
        assert.equal(microphone.readyState, 'ended');
        assert.equal(meeting.calls.filter(([call]) => call === 'enableAudio').length, 0);
        assert.equal(meeting.calls.filter(([call]) => call === 'disableAudio').length, unpublishedBefore);

        await publisher.setMuted(false);
        await settle();
        assert.equal(meeting.self.audioEnabled, true);
        assert.equal(meeting.self.given.at(-1).cloneOf, publisher.track('microphone'), 'heard: the new microphone');

        // Unplugged while heard: the track ends (the SDK's clone goes with it), the default takes the same place
        const unplugged = publisher.track('microphone');
        unplugged.end();
        await settle();
        assert.equal(publisher.local.microphone.publication, null);
        assert.equal(meeting.self.audioEnabled, false, 'nothing heard of an unplugged microphone');
        assert.deepEqual(await publisher.useDevice('microphone', 'default', { exact: false }), { ok: true });
        await settle();
        assert.equal(publisher.local.microphone.publication, micPublication, 'the same place in the room');
        assert.equal(meeting.self.audioEnabled, true, 'heard again');
        assert.equal(meeting.self.given.at(-1).cloneOf, publisher.track('microphone'));
        assert.equal(meeting.calls.filter(([call]) => call === 'disableAudio').length <= unpublishedBefore + 1, true);
        await session.leave();
    },

    async 'away while the SDK takes the new microphone (HostPublisher.useDevice): nothing of it heard, nothing of it left running'() {
        const { meeting, session } = await joined();
        const opened = [];
        const media = {
            getUserMedia: async (constraints) => {
                const tracks = [...(constraints.video ? [new FakeMediaStreamTrack('video')] : []), ...(constraints.audio ? [new FakeMediaStreamTrack('audio')] : [])];
                opened.push(tracks);

                return { getVideoTracks: () => tracks.filter((track) => track.kind === 'video'), getAudioTracks: () => tracks.filter((track) => track.kind === 'audio'), getTracks: () => tracks };
            },
        };
        const publisher = new HostPublisher({ media, session: () => session });
        await publisher.start({ camera: false });
        await settle();
        assert.equal(meeting.self.audioEnabled, true, 'heard');

        let answer;
        meeting.slow = new Promise((resolve) => {
            answer = resolve;
        });
        const switching = publisher.useDevice('microphone', 'mic-usb');
        await settle();
        const fresh = opened.at(-1)[0];
        // The old microphone's entry belongs to the new track now: pause()'s own unpublish finds nothing
        publisher.pause();
        answer();
        assert.deepEqual(await switching, { ok: false, error: null });
        await settle();
        assert.equal(fresh.readyState, 'ended', 'the new microphone stopped');
        assert.equal(liveClones(fresh).length, 0, 'no copy of it at the SDK');
        assert.equal(meeting.self.audioEnabled, false, 'nothing heard while away');
        await session.leave();
    },

    async 'an unmute that fails stays muted, the next one speaks'() {
        const { meeting, session } = await joined();
        const microphone = new FakeMediaStreamTrack('audio');
        const publication = await session.publish(microphone);
        await publication.mute();

        meeting.throws.enableAudio = 1;
        await assert.rejects(() => publication.unmute(), /enableAudio failed/);
        assert.equal(publication.isMuted, true);
        assert.equal(liveClones(microphone).length, 0);

        await publication.unmute();
        assert.equal(publication.isMuted, false);
        assert.equal(meeting.self.given.at(-1), liveClones(microphone)[0]);
    },

    async 'a mute the SDK throws at is silent anyway'() {
        const { meeting, session } = await joined();
        const microphone = new FakeMediaStreamTrack('audio');
        const publication = await session.publish(microphone);
        const clone = liveClones(microphone)[0];

        meeting.throws.disableAudio = 1;
        const muting = publication.mute();
        assert.equal(clone.readyState, 'ended', 'before the SDK was even asked');
        assert.equal(clone.enabled, false);
        await assert.rejects(() => muting, /disableAudio failed/);
        assert.equal(publication.isMuted, true);

        await publication.mute();
        assert.equal(meeting.self.audioEnabled, false, 'a second mute tells the SDK again');

        await publication.unmute();
        assert.equal(liveClones(microphone).length, 1);
    },

    async 'muted while a slow unmute is still under way: never live'() {
        const { meeting, session } = await joined();
        const microphone = new FakeMediaStreamTrack('audio');
        const publication = await session.publish(microphone);
        await publication.mute();

        let answer;
        meeting.slow = new Promise((resolve) => {
            answer = resolve;
        });
        const unmuting = publication.unmute();
        await settle();
        const muting = publication.mute();
        assert.equal(liveClones(microphone).length, 0, 'silent before the SDK answered');
        answer();
        await Promise.all([unmuting, muting]);
        assert.equal(publication.isMuted, true);
        assert.equal(meeting.self.audioEnabled, false);
        assert.equal(liveClones(microphone).length, 0);
    },

    async 'a phone\'s other lens from the bar (HostPublisher.useDevice): the SDK\'s clone lets go first, the new camera in the same place; both failing = no video at the SDK'() {
        const { meeting, session } = await joined();
        const opened = [];
        const holds = (track) => track.readyState === 'live' || liveClones(track).length > 0;
        let broken = false;
        const media = {
            getUserMedia: async (constraints) => {
                const tracks = [];

                if (constraints.video) {
                    // One lens at a time: busy while the old camera or a copy of it still runs
                    if (broken || opened.some(holds)) {
                        throw Object.assign(new Error('Could not start video source'), { name: 'NotReadableError' });
                    }

                    const track = new FakeMediaStreamTrack('video');
                    opened.push(track);
                    tracks.push(track);
                }

                if (constraints.audio) {
                    tracks.push(new FakeMediaStreamTrack('audio'));
                }

                return { getVideoTracks: () => tracks.filter((track) => track.kind === 'video'), getAudioTracks: () => tracks.filter((track) => track.kind === 'audio'), getTracks: () => tracks };
            },
        };
        const publisher = new HostPublisher({ media, session: () => session, phone: () => true });
        await publisher.start();
        await settle();
        const first = publisher.track('camera');
        const publication = publisher.local.camera.publication;
        assert.equal(meeting.self.videoEnabled, true);

        assert.deepEqual(await publisher.useDevice('camera', 'facing:environment'), { ok: true }, 'the old lens let go - copies too');
        await settle();
        assert.equal(holds(first), false);
        assert.equal(publisher.local.camera.publication, publication, 'the same place in the room');
        assert.equal(meeting.self.given.at(-1).cloneOf, publisher.track('camera'), 'the SDK films the other lens');
        assert.equal(meeting.self.videoEnabled, true);
        assert.equal(opened.filter(holds).length, 1, 'never two cameras');

        broken = true;
        const second = publisher.track('camera');
        assert.deepEqual(await publisher.useDevice('camera', 'facing:user'), { ok: false, error: 'camera_lost' });
        await settle();
        assert.equal(holds(second), false);
        assert.equal(meeting.self.videoEnabled, false, 'no video at the SDK');
        assert.equal(publisher.sending('camera'), false);
        await session.leave();
    },

    async 'another lens on a phone that holds one camera: the clone lets go before the new one is opened'() {
        const { meeting, session } = await joined();
        const opened = [];
        const holds = (track) => track.readyState === 'live' || liveClones(track).length > 0;
        const camera = new Camera({
            mediaDevices: {
                getUserMedia: async () => {
                    if (opened.some(holds)) {
                        throw Object.assign(new Error('Could not start video source'), { name: 'NotReadableError' });
                    }

                    const track = new FakeMediaStreamTrack('video');
                    opened.push(track);

                    return { getTracks: () => [track], getVideoTracks: () => [track] };
                },
            },
        });

        assert.equal(await camera.open(), 'live');
        const first = camera.track;
        await session.publish(first);
        assert.equal(await camera.switchFacing(), 'live', 'not "busy"');
        assert.equal(meeting.self.videoEnabled, false, 'the SDK was told');

        await session.replaceTrack(first, camera.track);
        assert.equal(meeting.self.given.at(-1), liveClones(camera.track)[0]);

        // Turned off: the light goes out with the clone
        const second = camera.track;
        camera.stop();
        assert.equal(holds(second), false);
        await settle();
        await session.unpublish(second);

        // The SDK not answering never keeps the camera waiting
        let timer;
        const stuck = new FakeMediaStreamTrack('video');
        onTrackRelease(stuck, () => new Promise(() => {}));
        const waiting = releaseTrackCopies(stuck, { setTimer: (task) => (timer = task), clearTimer: () => {} });
        timer();
        await waiting;
        assert.equal(releaseTrackCopies(stuck), null, 'once');
        onTrackRelease(stuck, () => {
            throw new Error('broken');
        });
        await releaseTrackCopies(stuck);
        onTrackRelease(stuck, () => {})();
        assert.equal(releaseTrackCopies(stuck), null, 'taken back');
        assert.equal(releaseTrackCopies(null), null);
    },

    async 'Switch camera on an iPhone while live video sends: the front camera and its copy go first, the SDK then gets a copy of the back camera - also when "ideal" is answered with the camera it had'() {
        const { meeting, session } = await joined();
        const opened = [];
        const holds = (track) => track.readyState === 'live' || liveClones(track).length > 0;
        let last = null;
        const camera = new Camera({
            userAgent: 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_7 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/27.2 Mobile/15E148 Safari/604.1',
            mediaDevices: {
                enumerateDevices: async () => [],
                getUserMedia: async ({ video }) => {
                    if (opened.some(holds)) {
                        throw Object.assign(new Error('Could not start video source'), { name: 'NotReadableError' });
                    }

                    const track = new FakeMediaStreamTrack('video');
                    track.facing = video.facingMode?.exact ?? last ?? video.facingMode?.ideal;
                    last = track.facing;
                    opened.push(track);

                    return { getTracks: () => [track], getVideoTracks: () => [track] };
                },
            },
        });

        assert.equal(await camera.open(), 'live');
        const front = camera.track;
        await session.publish(front);
        assert.equal(liveClones(front).length, 1, 'live video sends a copy');

        assert.equal(await camera.switchFacing(), 'live', 'not "busy": the copy let the front camera go');
        assert.equal(camera.track.getSettings().facingMode, 'environment');
        assert.equal(opened.filter(holds).length, 1, 'one camera held');

        // What the runtime does with the page's new track (compete_video_runtime.js syncRoom → replaceTrack)
        await session.replaceTrack(front, camera.track);
        const sent = meeting.self.given.at(-1);
        assert.equal(sent.cloneOf, camera.track, 'the hosts get the back camera');
        assert.equal(sent.getSettings().facingMode, 'environment');
        assert.equal(meeting.self.videoEnabled, true);
        await session.unpublish(camera.track);
        camera.stop();
    },

    async 'another camera: off and on with a clone of the new track'() {
        const camera = new FakeMediaStreamTrack('video');
        const { meeting, session } = await joined({ publishTrack: camera });
        const lens = new FakeMediaStreamTrack('video');

        await session.replaceTrack(camera, lens);

        assert.deepEqual(meeting.calls.map(([call]) => call), ['enableVideo', 'disableVideo', 'enableVideo']);
        assert.equal(meeting.self.given[1].cloneOf, lens);
        assert.equal(camera.stops + lens.stops, 0);
        await session.unpublish(lens);
        assert.equal(meeting.self.videoEnabled, false);
    },

    async 'the microphone mutes and unmutes with fresh clones, the screen with our own picture'() {
        const win = { ...fakeWindow(), navigator: { mediaDevices: {} } };
        const { meeting, session } = await joined({ window: win }, (fake) => {
            fake.displayMedia = win.navigator.mediaDevices;
        });
        const microphone = new FakeMediaStreamTrack('audio');
        microphone.enabled = false;

        const publication = await session.publish(microphone, { source: SOURCE_MICROPHONE });
        await publication.mute();
        assert.equal(publication.isMuted, true);
        assert.equal(meeting.self.audioEnabled, false);
        await publication.unmute();
        assert.equal(publication.isMuted, false);
        assert.equal(microphone.enabled, true, 'enabled again');
        assert.equal(meeting.self.given.at(-1).cloneOf, microphone);
        assert.equal(meeting.self.given.at(-1).enabled, true);
        assert.equal(microphone.stops, 0);

        const screen = new FakeMediaStreamTrack('video');
        await session.publish(screen, { source: SOURCE_SCREEN_SHARE });
        const shared = meeting.calls.find(([call]) => call === 'enableScreenShare')[1];
        assert.equal(shared.cloneOf, screen, 'getDisplayMedia answered with a clone of our track');
        assert.equal('getDisplayMedia' in win.navigator.mediaDevices, false, 'and put back');
    },

    async 'MANUAL: only what the page asks for, following the person'() {
        const { meeting, session } = await joined({ connectOptions: { autoSubscribe: false } });
        let list = [];
        session.onParticipants((entries) => {
            list = entries;
        });

        const first = meeting.add(new FakePeer('peer-1', OTHER, 'Ann').produce('video'));
        await settle();
        assert.equal(list.length, 1);
        assert.equal(list[0].kind, 'participant');
        assert.equal(list[0].id, OTHER_PARTICIPANT);
        assert.equal(list[0].name, '', 'RealtimeKit calls everybody the same');
        assert.notEqual(list[0].camera, null, 'known to film before any subscription');
        assert.equal(list[0].camera.isDesired, false);
        assert.deepEqual(meeting.subscribed(), []);

        list[0].camera.setSubscribed(true);
        await settle();
        assert.deepEqual(meeting.subscribed(), [['peer-1', 'video']]);
        assert.equal(list[0].camera.track.mediaStreamTrack, first.videoTrack);
        assert.equal(list[0].camera.track, list[0].camera.track, 'the same track object while the track is the same');

        // A reload: a new peer id beside the old one for a while, then the old one goes
        const second = meeting.add(new FakePeer('peer-2', OTHER, 'Ann').produce('video'));
        await settle();
        assert.deepEqual(meeting.subscribed(), [['peer-1', 'video'], ['peer-2', 'video']]);
        assert.deepEqual(meeting.unsubscribed(), [['peer-1', 'video,screenshareVideo']], 'both video kinds or nothing happens');
        assert.equal(list.length, 1, 'still one person');
        meeting.remove(first);
        await settle();
        assert.equal(list[0].camera.track.mediaStreamTrack, second.videoTrack);

        list[0].camera.setSubscribed(false);
        await settle();
        assert.deepEqual(meeting.unsubscribed().at(-1), ['peer-2', 'video,screenshareVideo']);
    },

    async 'auto-subscribing pages get cameras and only the voices that may be heard'() {
        const { meeting, session } = await joined({ voices: ['h:*'] });
        let list = [];
        session.onParticipants((entries) => {
            list = entries;
        });

        meeting.add(new FakePeer('host-1', HOST, 'Host').produce('audio').produce('video', { screenShare: true }));
        meeting.add(new FakePeer('peer-1', OTHER).produce('video').produce('audio'));
        await settle();

        const host = list.find((entry) => entry.identity === HOST);
        const other = list.find((entry) => entry.identity === OTHER);
        assert.equal(host.kind, 'moderator');
        assert.notEqual(host.microphone, null);
        assert.notEqual(host.screen, null);
        assert.equal(other.microphone, null, 'a voice nobody let in is not shown');
        assert.deepEqual(meeting.subscribed().sort(), [['host-1', 'audio'], ['host-1', 'screenshareVideo,screenshareAudio'], ['peer-1', 'video']].sort());

        // A host lets them speak, then stops it: silent on the page at once
        session.setVoices(['h:*', OTHER]);
        await settle();
        const voice = list.find((entry) => entry.identity === OTHER).microphone;
        assert.notEqual(voice, null);
        const element = new FakeElement('audio');
        session.attach(voice, element);
        assert.equal(element.muted, false);
        assert.equal(element.srcObject.getTracks()[0], meeting.peers[1].audioTrack);
        voice.track.setVolume(0.4);
        assert.equal(element.volume, 0.4);

        session.setVoices(['h:*']);
        assert.equal(element.muted, true, 'muted before RealtimeKit stops sending');
        await settle();
        assert.equal(list.find((entry) => entry.identity === OTHER).microphone, null);
        assert.deepEqual(meeting.unsubscribed().at(-1), ['peer-1', 'audio,screenshareAudio']);
    },

    async 'setCameras() (F2): a camera the lounge does not list is not shown nor received; null = everybody again'() {
        const { meeting, session } = await joined({ voices: ['h:*'] });
        let list = [];
        session.onParticipants((entries) => {
            list = entries;
        });
        meeting.add(new FakePeer('host-1', HOST, 'Host').produce('video'));
        meeting.add(new FakePeer('peer-1', OTHER).produce('video'));
        await settle();
        const cameraOf = (identity) => list.find((entry) => entry.identity === identity)?.camera ?? null;
        assert.notEqual(cameraOf(OTHER), null, 'not filtered before setCameras() (the console, the studio, the watch page)');

        session.setCameras(['h:*']);
        await settle();
        assert.equal(cameraOf(OTHER), null, 'not shown');
        assert.notEqual(cameraOf(HOST), null, 'the hosts\' cameras stay');
        assert.deepEqual(meeting.unsubscribed().filter(([peer]) => peer === 'peer-1').at(-1)?.[0], 'peer-1', 'and its subscription dropped');

        session.setCameras(['h:*', OTHER]);
        await settle();
        assert.notEqual(cameraOf(OTHER), null, 'listed: shown again');
        session.setCameras(['h:*']);
        await settle();
        session.setCameras(null);
        await settle();
        assert.notEqual(cameraOf(OTHER), null, 'null: nobody filtered');
        await session.leave();
    },

    async 'setCameras() (F2): a camera the lounge lists is shown before `people` knows the person (`listed`), and goes with the list'() {
        // Nobody known yet (`people` gives a lounge-only person no video id)
        const { meeting, session } = await joined({ voices: ['h:*'], isKnown: () => false });
        let list = [];
        session.onParticipants((entries) => {
            list = entries;
        });
        meeting.add(new FakePeer('peer-1', OTHER).produce('video').produce('audio'));
        meeting.add(new FakePeer('peer-2', 'p:9999eeee9999eeee').produce('video'));
        await settle();
        const entryOf = (identity) => list.find((entry) => entry.identity === identity) ?? null;
        assert.equal(entryOf(OTHER)?.camera ?? null, null, 'unknown and nothing listed: hidden - no test otherwise');

        session.setCameras(['h:*', OTHER]);
        await settle();
        assert.notEqual(entryOf(OTHER).camera, null, 'the lounge lists it: shown at once');
        assert.equal(entryOf(OTHER).listed, true);
        assert.equal(entryOf(OTHER).microphone, null, 'never its voice by that');
        entryOf(OTHER).camera.setSubscribed(true);
        await settle();
        assert.ok(meeting.subscribed().some(([peer]) => peer === 'peer-1'), 'received');
        assert.equal(entryOf('p:9999eeee9999eeee')?.camera ?? null, null, 'not listed: still hidden');

        session.setCameras(['h:*']);
        await settle();
        assert.equal(entryOf(OTHER)?.camera ?? null, null, 'off the list: gone');
        assert.deepEqual(meeting.unsubscribed().filter(([peer]) => peer === 'peer-1').at(-1)?.[0], 'peer-1', 'and its subscription dropped');
        await session.leave();
    },

    async 'voices play in the page\'s AudioContext: lowered, silenced and moved to a new peer there'() {
        const audioContext = new FakeAudioContext();
        const { meeting, session } = await joined({ voices: ['h:*', OTHER], roomOptions: { webAudioMix: { audioContext } } });
        let list = [];
        session.onParticipants((entries) => {
            list = entries;
        });
        const host = meeting.add(new FakePeer('host-1', HOST, 'Host').produce('audio'));
        const other = meeting.add(new FakePeer('peer-1', OTHER).produce('audio'));
        await settle();

        const voiceOf = (identity) => list.find((entry) => entry.identity === identity).microphone;
        const element = new FakeElement('audio');
        const detach = session.attach(voiceOf(HOST), element);
        session.attach(voiceOf(OTHER), new FakeElement('audio'));
        assert.deepEqual(audioContext.heard(), [[host.audioTrack, 1], [other.audioTrack, 1]]);
        assert.equal(element.muted, true, 'not heard twice');
        assert.equal(element.srcObject.getTracks()[0], host.audioTrack, 'still attached');

        voiceOf(HOST).track.setVolume(0.2);
        assert.deepEqual(audioContext.heard()[0], [host.audioTrack, 0.2], 'lowered where iOS obeys');

        session.setVoices(['h:*']);
        assert.deepEqual(audioContext.heard(), [[host.audioTrack, 0.2]], 'a voice taken away is silent at once');

        // The host reloads: the new peer's track, at the volume asked for
        const again = meeting.add(new FakePeer('host-2', HOST, 'Host').produce('audio'));
        meeting.remove(host);
        await settle();
        assert.deepEqual(audioContext.heard(), [[again.audioTrack, 0.2]]);

        detach();
        assert.deepEqual(audioContext.heard(), []);
        session.attach(voiceOf(HOST), element);
        assert.equal(audioContext.heard().length, 1);
        await session.leave();
        assert.deepEqual(audioContext.heard(), []);
    },

    async 'without a context a voice turned to 0 is muted in its element (iOS ignores the volume)'() {
        const { meeting, session } = await joined({ voices: ['*'] });
        let list = [];
        session.onParticipants((entries) => {
            list = entries;
        });
        meeting.add(new FakePeer('host-1', HOST).produce('audio'));
        await settle();
        const element = new FakeElement('audio');
        session.attach(list[0].microphone, element);
        list[0].microphone.track.setVolume(0);
        assert.equal(element.muted, true);
        await settle();
        assert.equal(element.muted, true, 'and stays so');
        list[0].microphone.track.setVolume(1);
        assert.equal(element.muted, false);
    },

    async 'people nobody told the page about get no camera and no voice; a host keeps the voice - until peopleChanged()'() {
        const known = new Set();
        const { meeting, session } = await joined({ voices: ['*'], isKnown: (identity) => known.has(identity) });
        let list = [];
        session.onParticipants((entries) => {
            list = entries;
        });
        const other = meeting.add(new FakePeer('peer-1', OTHER, 'Guest').produce('video').produce('audio'));
        meeting.add(new FakePeer('host-1', HOST, 'Guest').produce('video').produce('audio'));
        await settle();

        const seen = () => list.map((entry) => [entry.identity, entry.name, entry.camera !== null, entry.microphone !== null]);
        assert.deepEqual(seen(), [[HOST, '', false, true], [OTHER, '', false, false]], 'listed, so that the page can ask who they are');
        assert.deepEqual(meeting.subscribed(), [['host-1', 'audio']]);

        known.add(OTHER).add(HOST);
        session.peopleChanged();
        await settle();
        assert.deepEqual(seen(), [[HOST, '', true, true], [OTHER, '', true, true]]);
        assert.equal(meeting.subscribed().length, 4);

        // Blocked while their voice plays: silent at once
        const element = new FakeElement('audio');
        session.attach(list[1].microphone, element);
        assert.equal(element.srcObject.getTracks()[0], other.audioTrack);
        assert.equal(element.muted, false);
        known.delete(OTHER);
        session.peopleChanged();
        assert.equal(element.muted, true);
        await settle();
        assert.deepEqual(seen()[1], [OTHER, '', false, false]);
    },

    async 'live_session: names, countries and ids come from our server - who is not in its answer is not in the list'() {
        const client = fakeClient();
        let answer = { people: [{ id: 'participant-a', name: 'Ann', country: 'gb', avatar: '/a.jpg', video: OTHER }], hosts: [] };
        let wake = null;
        const people = new PeopleDirectory({
            load: async () => answer,
            random: () => 0,
            now: () => 0,
            // `wake` = the next read, never the timer that says the answer is too old for the strip
            timers: { set: (task, ms) => (ms === 0 ? setImmediate(task) : (ms === STALE_ANSWER_MS ? null : (wake = task))), clear: () => {} },
        });
        const session = await joinAnyRoom({
            provider: 'realtimekit',
            token: 'key',
            identity: ME,
            voices: ['*'],
            people,
            loadClient: async () => ({ default: client }),
            window: fakeWindow(),
            document: fakeDocument(),
        });
        const meeting = client.meetings[0];
        assert.equal(session.ownConnection(), meeting.self.id, 'the pages get it through here, for their heartbeat');
        const lists = [];
        session.onParticipants((list) => lists.push(list.map(({ identity, kind, id, name, country, camera }) => [identity, kind, id, name, country, camera !== null])));
        const STRANGER = 'p:9999eeee9999eeee';
        meeting.add(new FakePeer('peer-1', OTHER, 'Guest').produce('video'));
        meeting.add(new FakePeer('peer-2', STRANGER, 'Guest').produce('video').produce('audio'));
        meeting.add(new FakePeer('host-1', HOST, 'Guest').produce('video').produce('audio'));
        await settle();

        assert.deepEqual(lists.at(-1), [
            [HOST, 'moderator', '0a1b2c3d4e5f6a7b', '', undefined, false],
            [OTHER, 'participant', 'participant-a', 'Ann', 'gb', true],
        ]);
        assert.ok(lists.every((list) => !list.some(([identity]) => identity === STRANGER)), 'never, not for a moment');
        assert.deepEqual(meeting.subscribed(), [['host-1', 'audio'], ['peer-1', 'video']]);

        // The next answer knows the host, not Ann any more (blocked): no new key, no new room
        answer = { people: [], hosts: [{ video: HOST, name: 'Paul' }] };
        people.changed();
        wake();
        await settle();
        assert.deepEqual(lists.at(-1), [[HOST, 'moderator', '0a1b2c3d4e5f6a7b', 'Paul', undefined, true]]);
        assert.equal(client.meetings.length, 1);

        // A private host
        answer = { people: [], hosts: [{ video: HOST, name: null }] };
        people.changed();
        wake();
        await settle();
        assert.equal(lists.at(-1)[0][3], '');
        assert.equal(lists.at(-1)[0][5], true);

        // Nothing is read after leaving
        await session.leave();
        assert.equal(people.listeners.size, 0);
    },

    async 'live_session: people failing at 500 or 429 - a host page keeps every camera and voice, unnamed; a participant page its last names'() {
        for (const failure of [noAnswer(null), noAnswer(30_000)]) {
            for (const host of [true, false]) {
                const client = fakeClient();
                let answer = failure;
                let wake = null;
                const people = new PeopleDirectory({
                    load: async () => answer,
                    random: () => 0,
                    now: () => 0,
                    // `wake` = the next read, never the timer that says the answer is too old for the strip
            timers: { set: (task, ms) => (ms === 0 ? setImmediate(task) : (ms === STALE_ANSWER_MS ? null : (wake = task))), clear: () => {} },
                });
                const session = await joinAnyRoom({
                    provider: 'realtimekit',
                    token: 'key',
                    identity: ME,
                    voices: ['*'],
                    people,
                    showUnnamed: host,
                    loadClient: async () => ({ default: client }),
                    window: fakeWindow(),
                    document: fakeDocument(),
                });
                const meeting = client.meetings[0];
                const lists = [];
                session.onParticipants((list) => lists.push(list.map(({ identity, id, name, nameLoading, camera }) => [identity, id, name, nameLoading === true, camera !== null])));
                meeting.add(new FakePeer('peer-1', OTHER, 'Guest').produce('video').produce('audio'));
                await settle();

                if (host) {
                    assert.deepEqual(lists.at(-1), [[OTHER, null, null, true, true]], 'the camera, its name to come');
                    assert.deepEqual(meeting.subscribed().sort(), [['peer-1', 'audio'], ['peer-1', 'video']]);
                } else {
                    assert.deepEqual(lists.at(-1) ?? [], [], 'nobody the page cannot name');
                    assert.deepEqual(meeting.subscribed(), []);
                }

                assert.equal(people.state(), 'loading');

                // The names come
                answer = { people: [{ id: 'participant-a', name: 'Ann', country: 'gb', avatar: null, video: OTHER }], hosts: [], self: 'me-1' };
                wake();
                await settle();
                assert.deepEqual(lists.at(-1), [[OTHER, 'participant-a', 'Ann', false, true]]);
                assert.equal(people.state(), 'ready');

                // ... and go again: the last ones stay
                answer = failure;
                people.changed();
                wake();
                await settle();
                assert.equal(people.state(), 'failing');
                assert.deepEqual(lists.at(-1), [[OTHER, 'participant-a', 'Ann', false, true]]);
                await session.leave();
            }
        }
    },

    'live_session: somebody unknown on a host page, own devices marked'() {
        const unknown = { person: () => null, host: () => null, self: null };
        const camera = { kind: 'participant', identity: 'p:018D0050-0000-0000-0000-000000000202', camera: {}, microphone: null, screen: null };
        assert.deepEqual(withPeople([camera], unknown, () => {}, { showUnnamed: true }).map(({ id, name, nameLoading }) => [id, name, nameLoading]), [[null, null, true]]);
        assert.deepEqual(withPeople([camera], unknown, () => {}), []);

        const known = { person: () => ({ id: 'ME-1', name: 'Me' }), host: () => null, self: 'me-1' };
        assert.equal(withPeople([camera], known)[0].own, true);
        assert.equal(withPeople([camera], { ...known, self: 'other' })[0].own, undefined);

        // The strip's mark comes from the answer (OnlinePeople::stripPeopleOf()), never by default
        assert.equal(withPeople([camera], { ...known, self: 'other' })[0].strip, undefined);
        assert.equal(withPeople([camera], { ...known, person: () => ({ id: 'X-1', name: 'X', strip: true }), self: 'other' })[0].strip, true);

        // ... and who may be seen while others puzzle only from a list that knows how old its answer is (people.js)
        const agreed = { ...known, person: () => ({ id: 'X-1', name: 'X', whilePuzzling: true }), self: 'other' };
        assert.deepEqual([undefined, () => false, () => true].map((isShownWhilePuzzling) => withPeople([camera], { ...agreed, isShownWhilePuzzling })[0].whilePuzzling), [undefined, undefined, true]);

        // A camera on the lounge's list (`listed`): shown without a person - no id, no name, nobody asked for - never on the strip
        const missed = [];
        const listed = withPeople([{ ...camera, identity: 'p:7731', listed: true }], unknown, (entry) => missed.push(entry));
        assert.deepEqual(listed.map(({ identity, id, name, strip }) => [identity, id, name, strip]), [['p:7731', null, '', undefined]]);
        assert.deepEqual(missed, []);
    },

    async 'live_session: who the page would show or hear is looked up at once, everybody else later, a strip that opens looks again'() {
        const client = fakeClient();
        const missed = [];
        const people = {
            person: (identity) => (identity === OTHER ? { id: 'a', name: 'Ann' } : null),
            host: () => null,
            onChange: () => () => {},
            missed: (identity, { soon }) => missed.push([identity, soon]),
        };
        let strip = false;
        const session = await joinAnyRoom({
            provider: 'realtimekit',
            token: 'key',
            identity: ME,
            voices: ['h:*', 'p:eeee0000eeee0000'],
            people,
            showsCameras: () => strip,
            loadClient: async () => ({ default: client }),
            window: fakeWindow(),
            document: fakeDocument(),
        });
        const meeting = client.meetings[0];
        session.onParticipants(() => {});
        const asked = async () => {
            await settle();

            return Object.fromEntries(missed.splice(0));
        };
        const [IDLE, FILMING, HEARD] = ['p:cccc0000cccc0000', 'p:dddd0000dddd0000', 'p:eeee0000eeee0000'];
        meeting.add(new FakePeer('peer-1', OTHER, 'Guest').produce('video'));
        meeting.add(new FakePeer('peer-2', IDLE, 'Guest'));
        meeting.add(new FakePeer('peer-3', FILMING, 'Guest').produce('video').produce('audio'));
        assert.deepEqual(await asked(), { [IDLE]: false, [FILMING]: false });
        meeting.add(new FakePeer('peer-4', HEARD, 'Guest').produce('audio'));
        assert.equal((await asked())[HEARD], true);

        strip = true;
        session.lookAgain();
        assert.deepEqual(await asked(), { [IDLE]: false, [FILMING]: true, [HEARD]: true });
    },

    async 'another device of the page\'s own person: its camera listed, its voice never'() {
        const { meeting, session } = await joined({ voices: ['*'] });
        let list = [];
        session.onParticipants((entries) => {
            list = entries;
        });
        meeting.add(new FakePeer('own-laptop', ME).produce('video').produce('audio'));
        await settle();

        assert.equal(list.length, 1);
        assert.notEqual(list[0].camera, null);
        assert.equal(list[0].microphone, null);
        assert.deepEqual(meeting.subscribed(), [['own-laptop', 'video']]);
    },

    async 'hidden viewers are never subscribed to; the room counts who it sees'() {
        const { meeting, session } = await joined();
        meeting.add(new FakePeer('viewer-1', 's:abc'));
        meeting.add(new FakePeer('peer-1', OTHER).produce('video'));
        await settle();

        assert.deepEqual(meeting.subscribed(), [['peer-1', 'video']]);
        assert.equal(session.room.numParticipants, 3);
        assert.equal(session.room.localParticipant.identity, ME);
    },

    async 'layers: a small tile asks for the small layer and keeps it, the spotlight for the large one - with the first request, and at once when the size changes; no size said: as the SDK asks'() {
        const { meeting, session } = await joined({ connectOptions: { autoSubscribe: false } });
        let list = [];
        session.onParticipants((entries) => {
            list = entries;
        });
        const room = fakeRoom(meeting);
        meeting.add(new FakePeer('layer-1', OTHER).produce('video'));
        await settle();
        const small = { preferredRid: 'q', priorityOrdering: 'none', ridNotAvailable: 'asciibetical' };
        const large = { preferredRid: 'h', priorityOrdering: 'asciibetical', ridNotAvailable: 'asciibetical' };
        const asTheSdkAsks = { preferredRid: 'f', priorityOrdering: 'asciibetical', ridNotAvailable: 'asciibetical' };
        const camera = { producingPeerId: 'layer-1', kind: 'video', screenShare: false };

        list[0].camera.setSubscribed(true);
        list[0].camera.setVideoDimensions({ width: 320, height: 180 });
        await settle();
        // The SDK makes the subscription
        assert.deepEqual(simulcastOf(camera), small, '`none`: the server never climbs back by itself');
        assert.deepEqual(simulcastOf({ ...camera, screenShare: true }), asTheSdkAsks, 'a shared screen is no camera');
        assert.deepEqual(simulcastOf({ ...camera, kind: 'audio' }), asTheSdkAsks);
        assert.deepEqual(simulcastOf({ ...camera, producingPeerId: 'nobody-said' }), asTheSdkAsks, 'the studio, watching');
        room.videoPeerConsumerMap.set('layer-1', 'consumer-1');

        // The same size again (every drawing of the page): nothing sent
        list[0].camera.setVideoDimensions({ width: 320, height: 180 });
        assert.deepEqual(room.switched, []);
        list[0].camera.setVideoDimensions({ width: 1280, height: 720 });
        assert.deepEqual(room.switched, [[['consumer-1'], 1]], 'the spotlight, at once');
        assert.deepEqual(simulcastLayer(1), large);
        list[0].camera.setVideoDimensions({ width: 320, height: 180 });
        assert.deepEqual(room.switched.at(-1), [['consumer-1'], 0]);
        assert.deepEqual(simulcastLayer(0), small);

        // The person's page came back as another peer: asked for small with its first request
        meeting.remove(meeting.peers[0]);
        meeting.add(new FakePeer('layer-2', OTHER).produce('video'));
        await settle();
        assert.deepEqual(simulcastOf({ ...camera, producingPeerId: 'layer-2' }), small);

        // Subscribed before a size was said (everybody at once): switched as soon as it is and the subscription is there
        meeting.add(new FakePeer('layer-3', 'p:018d0050-0000-0000-0000-000000000333').produce('video'));
        await settle();
        const third = list.find((entry) => entry.identity.endsWith('333'));
        assert.deepEqual(simulcastOf({ ...camera, producingPeerId: 'layer-3' }), asTheSdkAsks);
        third.camera.setSubscribed(true);
        third.camera.setVideoDimensions({ width: 320, height: 180 });
        const before = room.switched.length;
        await settle();
        assert.equal(room.switched.length, before, 'the subscription is still being made');
        room.videoPeerConsumerMap.set('layer-3', 'consumer-3');
        meeting.participants.joined.emit('videoUpdate', meeting.peers.at(-1));
        assert.deepEqual(room.switched.at(-1), [['consumer-3'], 0], 'caught up with the next look at the room');

        await session.leave();
        assert.deepEqual(simulcastOf({ ...camera, producingPeerId: 'layer-2' }), asTheSdkAsks, 'nothing kept of a room left');
    },

    async 'layers: "keep" asks for the large layer and the server never steps down by itself; without it the request is what it was, and a small tile stays small'() {
        const { meeting, session } = await joined({ connectOptions: { autoSubscribe: false } });
        let list = [];
        session.onParticipants((entries) => {
            list = entries;
        });
        const room = fakeRoom(meeting);
        meeting.add(new FakePeer('keep-1', OTHER).produce('video'));
        await settle();
        const kept = { preferredRid: 'h', priorityOrdering: 'none', ridNotAvailable: 'asciibetical' };
        const camera = { producingPeerId: 'keep-1', kind: 'video', screenShare: false };
        const lastAsked = () => simulcastLayer(room.switched.at(-1)[1]);

        list[0].camera.setSubscribed(true);
        list[0].camera.setVideoDimensions({ width: 1280, height: 720, keep: true });
        await settle();
        assert.deepEqual(simulcastOf(camera), kept, 'with the first request');
        room.videoPeerConsumerMap.set('keep-1', 'consumer-1');
        list[0].camera.setVideoDimensions({ width: 1280, height: 720, keep: true });
        assert.deepEqual(room.switched, [], 'the same again: nothing sent');

        list[0].camera.setVideoDimensions({ width: 1280, height: 720 });
        assert.deepEqual(lastAsked(), { preferredRid: 'h', priorityOrdering: 'asciibetical', ridNotAvailable: 'asciibetical' });
        list[0].camera.setVideoDimensions({ width: 1280, height: 720, keep: true });
        assert.deepEqual(lastAsked(), kept, 'the same size, but kept: asked for at once');
        list[0].camera.setVideoDimensions({ width: 320, height: 180, keep: true });
        assert.deepEqual(lastAsked(), { preferredRid: 'q', priorityOrdering: 'none', ridNotAvailable: 'asciibetical' });
        assert.equal(room.switched.length, 3);
        await session.leave();
    },

    async 'resubscribe(): the subscription is closed for good and made anew - off and on gives the same one back for 10-15 s'() {
        const { meeting, session } = await joined({ connectOptions: { autoSubscribe: false } });
        let list = [];
        session.onParticipants((entries) => {
            list = entries;
        });
        const room = fakeRoom(meeting);
        meeting.add(new FakePeer('again-1', OTHER).produce('video'));
        await settle();
        assert.equal(await list[0].camera.resubscribe(), false, 'nobody wants it: nothing');
        list[0].camera.setSubscribed(true);
        await settle();
        assert.equal(await list[0].camera.resubscribe(), true);
        assert.deepEqual([room.closed, room.synced], [[], 1], 'none was made (the request failed): only asked for again');
        room.videoPeerConsumerMap.set('again-1', 'consumer-1');
        await list[0].camera.resubscribe();
        assert.deepEqual([room.closed, room.synced], [['consumer-1'], 2]);
        await session.leave();
    },

    async 'let go at once: the camera is closed after it is no longer asked for, and without the word nothing is closed'() {
        const { meeting, session } = await joined({ connectOptions: { autoSubscribe: false } });
        let list = [];
        session.onParticipants((entries) => {
            list = entries;
        });
        const room = fakeRoom(meeting);
        meeting.add(new FakePeer('now-1', HOST).produce('video').produce('audio'));
        await settle();
        const { camera } = list[0];
        camera.setSubscribed(true);
        await settle();
        room.videoPeerConsumerMap.set('now-1', 'consumer-1');
        camera.setSubscribed(false);
        await settle();
        assert.deepEqual([meeting.unsubscribed().length, room.closed], [1, []], 'as every page today');
        camera.setSubscribed(true);
        await settle();
        room.roomNodeClient.closeConsumersById = async (ids) => {
            assert.ok([2, 4].includes(meeting.unsubscribed().length), 'else the SDK would make it anew');
            room.closed.push(...ids);
        };
        camera.setSubscribed(false, { atOnce: true });
        await settle();
        assert.deepEqual(room.closed, ['consumer-1']);
        camera.setSubscribed(true);
        await settle();
        camera.setSubscribed(false);
        await settle();
        assert.deepEqual(room.closed, ['consumer-1'], 'the word holds once');

        // A page lets the picture go and asks for the voice of the same person in one breath
        camera.setSubscribed(true);
        await settle();
        camera.setSubscribed(false, { atOnce: true });
        list[0].microphone.setSubscribed(true);
        await settle();
        assert.deepEqual(room.closed, ['consumer-1', 'consumer-1']);
        await session.leave();
    },

    async 'received(): every voice and four pictures at most are asked for their counts; one that was closed meanwhile is left out'() {
        const { meeting, session } = await joined({ connectOptions: { autoSubscribe: false } });
        assert.equal(await session.received(), null, 'nobody here');
        const room = fakeRoom(meeting);
        meeting.add(new FakePeer('counted-1', HOST).produce('video').produce('audio'));
        await settle();
        room.roomNodeClient.getConsumers = undefined;
        assert.equal(await session.received(), null, 'not in a room yet');
        room.roomNodeClient.getConsumers = () => new Map();
        assert.deepEqual(await session.received(), [], 'nothing received: not the same as not read');
        const asked = [];
        const consumer = (id, kind, more = {}) => [id, {
            kind,
            closed: false,
            getStats: async () => {
                asked.push(id);

                return new Map([[id, { id, type: 'inbound-rtp', kind, packetsLost: 1, packetsReceived: 9 }], [`codec-${id}`, { id: `codec-${id}`, type: 'codec' }]]);
            },
            ...more,
        }];
        room.roomNodeClient.getConsumers = () => new Map([
            ...[1, 2, 3, 4, 5, 6].map((n) => consumer(`p${n}`, 'video')),
            consumer('v1', 'audio', { peerId: 'counted-1' }),
            consumer('v2', 'audio', { getStats: () => { throw new Error('closed'); } }),
            consumer('v3', 'audio', { closed: true }),
        ]);
        const received = await session.received();
        assert.deepEqual(asked, ['v1', 'p1', 'p2', 'p3', 'p4']);
        assert.deepEqual(received.map(({ from }) => from), [HOST, null, null, null, null], 'whose it is, as the room names the device it comes from');
        assert.deepEqual(received.map(({ id, kind }) => [id, kind]), [['v1', 'voice'], ['p1', 'received'], ['p2', 'received'], ['p3', 'received'], ['p4', 'received']]);
        await session.leave();
    },

    async 'a camera\'s received(): the counts of that one picture - nothing where it is not wanted, not received or closed'() {
        const { meeting, session } = await joined({ connectOptions: { autoSubscribe: false } });
        let list = [];
        session.onParticipants((entries) => {
            list = entries;
        });
        const room = fakeRoom(meeting);
        meeting.add(new FakePeer('one-1', OTHER).produce('video'));
        await settle();
        const picture = (id, more = {}) => [id, { kind: 'video', closed: false, getStats: async () => new Map([[id, { id, type: 'inbound-rtp', kind: 'video', packetsLost: 1, packetsReceived: 9 }]]), ...more }];
        const consumers = new Map([picture('consumer-0'), picture('consumer-1')]);
        room.roomNodeClient.getConsumers = () => consumers;
        const { camera } = list[0];
        assert.equal(await camera.received(), null, 'not wanted');
        camera.setSubscribed(true);
        await settle();
        assert.equal(await camera.received(), null, 'none made yet');
        room.videoPeerConsumerMap.set('one-1', 'consumer-1');
        assert.deepEqual(await camera.received(), [{ id: 'consumer-1', kind: 'received', from: null, counters: { packetsLost: 1, packetsReceived: 9 } }]);
        consumers.get('consumer-1').closed = true;
        assert.equal(await camera.received(), null);
        await session.leave();
    },

    async 'a stream that never answers what it counted: left out after five seconds - the looks every second go on'() {
        const { meeting, session } = await joined({ connectOptions: { autoSubscribe: false } });
        let list = [];
        session.onParticipants((entries) => {
            list = entries;
        });
        const room = fakeRoom(meeting);
        meeting.add(new FakePeer('mute-1', OTHER).produce('video'));
        await settle();
        list[0].camera.setSubscribed(true);
        await settle();
        room.videoPeerConsumerMap.set('mute-1', 'dead');
        const voice = new Map([['v1', { id: 'v1', type: 'inbound-rtp', kind: 'audio', packetsLost: 1, packetsReceived: 9 }]]);
        const consumers = new Map([
            ['dead', { kind: 'video', closed: false, getStats: () => new Promise(() => {}) }],
            ['v1', { kind: 'audio', closed: false, getStats: async () => voice }],
        ]);
        room.roomNodeClient.getConsumers = () => consumers;
        const waits = [];
        const was = globalThis.setTimeout;
        globalThis.setTimeout = (task, ms, ...rest) => (ms === STATS_WAIT_MS ? waits.push(task) : was(task, ms, ...rest));
        let answers = null;

        try {
            answers = Promise.all([list[0].camera.received(), session.received()]);
            await settle();
            waits.forEach((task) => task());
        } finally {
            globalThis.setTimeout = was;
        }

        const [picture, all] = await answers;
        assert.equal(picture, null);
        assert.deepEqual(all.map(({ id }) => id), ['v1']);
        await session.leave();
    },

    async 'resubscribe() between two looks at the room: another connection of the person is not received on the word for the one before'() {
        let at = 1;
        const { meeting, session } = await joined({ connectOptions: { autoSubscribe: false }, now: () => at, vouches: ({ sinceMs }) => sinceMs === 1 });
        let list = [];
        session.onParticipants((entries) => {
            list = entries;
        });
        const room = fakeRoom(meeting);
        const first = new FakePeer('look-1', OTHER).produce('video');
        first.producers.forEach((producer) => { producer.producerId = 'look-1-camera'; });
        meeting.add(first);
        await settle();
        const { camera } = list[0];
        camera.setSubscribed(true);
        await settle();
        assert.equal(await camera.resubscribe(), true, 'no test otherwise');
        const synced = room.synced;
        at = 2;
        const second = new FakePeer('look-2', OTHER).produce('video');
        second.producers.forEach((producer) => { producer.producerId = 'look-2-camera'; });
        // In the room, its event still to come
        meeting.peers.splice(0, 1, second);
        assert.equal(await camera.resubscribe(), false);
        assert.equal(room.synced, synced);
        await session.leave();
    },

    async 'the bitrate: the lounge\'s camera at most 450 kbit/s with a 180 px small layer, a participant\'s in the round 900 kbit/s, a host\'s and the studio\'s more - on the sender there is and on every later one'() {
        const said = ([q, h]) => [q.rid, q.scaleResolutionDownBy, q.maxBitrate, h.rid, h.scaleResolutionDownBy, h.maxBitrate];
        assert.deepEqual(said(cameraLayers({ width: 1280, height: 720 }, null, true)), ['q', 4, 150_000, 'h', 1, 900_000], 'a puzzle camera');
        assert.deepEqual(said(cameraLayers({ width: 1920, height: 1080 }, null, true)), ['q', 6, 150_000, 'h', 1, 900_000]);
        // The studio may be broadcast: neither cap is for it, nor for the hosts
        assert.deepEqual(said(cameraLayers({ width: 1920, height: 1080 })), ['q', 6, 150_000, 'h', 1, 2_500_000]);
        assert.deepEqual(said(cameraLayers({ width: 1280, height: 720 })), ['q', 4, 150_000, 'h', 1, 1_500_000]);
        assert.deepEqual(said(cameraLayers({ width: 720, height: 1280 })), ['q', 4, 150_000, 'h', 1, 1_500_000], 'a phone held upright');
        assert.deepEqual(said(cameraLayers({ width: 640, height: 480 })), ['q', 480 / 180, 150_000, 'h', 1, 900_000]);
        assert.deepEqual(said(cameraLayers({ width: 640, height: 360 }, { width: 640, height: 360 })), ['q', 2, 150_000, 'h', 1, 450_000], '320x180 for the tiles, never 160x90');
        assert.deepEqual(said(cameraLayers({ width: 360, height: 640 }, { width: 640, height: 360 })), ['q', 2, 150_000, 'h', 1, 450_000], 'a phone held upright');
        assert.deepEqual(said(cameraLayers({ width: 1280, height: 720 }, { width: 640, height: 360 })), ['q', 4, 150_000, 'h', 2, 450_000], 'the browser did not make it smaller: the encoder does');
        assert.deepEqual(said(cameraLayers({ width: 160, height: 120 }, { width: 640, height: 360 })), ['q', 1, 150_000, 'h', 1, 450_000], 'never larger than the camera');

        const camera = new FakeMediaStreamTrack('video');
        const senders = [];
        const connection = {
            addTransceiver(track, init) {
                const sender = { track, parameters: { transactionId: 't', encodings: init.sendEncodings }, getParameters: () => structuredClone(sender.parameters), setParameters: async (next) => { sender.parameters = next; } };
                senders.push(sender);

                return { sender };
            },
        };
        const { meeting, session } = await joined({ publishTrack: camera, puzzleCamera: true }, (fake) => {
            // The SDK makes a sender for the first camera and puts every later one into it
            const enable = fake.self.enableVideo;
            fake.self.enableVideo = async (track) => {
                await enable(track);

                if (senders.length === 0) {
                    addSender(connection, track, { direction: 'sendonly', sendEncodings: fake.options.overrides.simulcastConfig.encodings });
                } else {
                    senders[0].track = track;
                }
            };
        });
        const clone = meeting.self.given[0];
        assert.deepEqual(said(senders[0].parameters.encodings), ['q', 4, 150_000, 'h', 1, 900_000]);

        clone.size = { width: 640, height: 360 };
        await session.limitCamera({ width: 640, height: 360 });
        assert.deepEqual(said(senders[0].parameters.encodings), ['q', 2, 150_000, 'h', 1, 450_000], 'the running sender, not only the picture\'s size');
        assert.equal(senders[0].parameters.transactionId, 't', 'the parameters it gave, changed');

        // The connection made again by the SDK: the same camera, a new sender
        addSender(connection, clone, { direction: 'sendonly', sendEncodings: meeting.options.overrides.simulcastConfig.encodings });
        assert.deepEqual(said(senders[1].parameters.encodings), ['q', 2, 150_000, 'h', 1, 450_000]);
        // A track that is not ours to size (the microphone, a shared screen): as the SDK says
        addSender(connection, new FakeMediaStreamTrack('video'), { sendEncodings: [{ rid: 'f' }] });
        assert.deepEqual(senders[2].parameters.encodings, [{ rid: 'f' }]);

        clone.size = { width: 1280, height: 720 };
        await session.limitCamera(null);
        assert.deepEqual(said(senders[0].parameters.encodings), ['q', 4, 150_000, 'h', 1, 900_000], 'the next round\'s camera');

        // Another camera into the same sender while the lounge's limit holds
        await session.limitCamera({ width: 640, height: 360 });
        await session.unpublish(camera);
        senders[0].parameters.encodings = meeting.options.overrides.simulcastConfig.encodings;
        await session.publish(new FakeMediaStreamTrack('video'));
        assert.equal(senders[0].parameters.encodings.find(({ rid }) => rid === 'h').maxBitrate, 450_000);
        await session.leave();

        // A host, a guest on air: their 1080p camera from its first sender on
        const large = new FakeMediaStreamTrack('video');
        large.size = { width: 1920, height: 1080 };
        large.sharesCapture = true;
        const host = await joined({ publishTrack: large }, (fake) => {
            const enable = fake.self.enableVideo;
            fake.self.enableVideo = async (track) => {
                await enable(track);
                addSender(connection, track, { sendEncodings: fake.options.overrides.simulcastConfig.encodings });
            };
        });
        assert.equal(host.meeting.options.overrides.simulcastConfig.encodings[1].maxBitrate, 1_500_000);
        assert.deepEqual(said(senders.at(-1).parameters.encodings), ['q', 6, 150_000, 'h', 1, 2_500_000]);
        await host.session.leave();
    },

    async 'connection: reconnecting, given up after a while, removed, left'() {
        const win = fakeWindow();
        const { meeting, session } = await joined({ window: win, reconnectGiveUpMs: 20000 });
        const states = [];
        session.onConnectionState((state) => states.push(state));

        meeting.self.emit('roomLeft', { state: 'disconnected' });
        meeting.self.emit('roomJoined', { reconnected: true });
        assert.deepEqual(states.splice(0), [{ state: 'reconnecting', reason: null }, { state: 'connected', reason: null }]);
        win.fire('timeout', 20000);
        assert.deepEqual(states.splice(0), [], 'back in time: never given up');

        meeting.self.emit('roomLeft', { state: 'disconnected' });
        win.fire('timeout', 20000);
        assert.deepEqual(states.splice(0), [{ state: 'reconnecting', reason: null }, { state: 'disconnected', reason: null }]);

        meeting.self.emit('roomLeft', { state: 'kicked' });
        assert.deepEqual(states.splice(0), [{ state: 'disconnected', reason: PARTICIPANT_REMOVED }]);

        await session.leave();
        await session.leave();
        assert.deepEqual(states.splice(0), [{ state: 'disconnected', reason: CLIENT_INITIATED }]);
        assert.equal(meeting.leaves, 1);
        assert.equal(meeting.self.count(), 0, 'every listener of the SDK taken off');
        assert.equal(win.timers.filter((timer) => timer.kind === 'interval').every((timer) => timer.cleared), true);
    },

    async 'this page\'s own connection: the id it joined with, never one it only tried, none while it is away or about to join anew'() {
        const { meeting, session } = await joined({}, (made) => { made.self.id = 'first'; });
        assert.equal(session.ownConnection(), 'first');
        const away = (id) => {
            meeting.self.emit('roomLeft', { state: 'disconnected' });
            assert.equal(session.ownConnection(), null);

            // Measured: a try of the SDK that fails had an id too
            for (const tried of ['tried-1', 'tried-2', id]) {
                meeting.self.id = tried;
                assert.equal(session.ownConnection(), null);
            }

            meeting.self.emit('roomJoined', { reconnected: true });
        };

        away('second');
        assert.equal(session.ownConnection(), 'second', 'it never published: it stays');

        // It did: nobody sees what it sends under the next id, and the page is about to join anew - that id is never said
        await session.publish(new FakeMediaStreamTrack('video'));
        const reasons = [];
        session.onConnectionState(({ reason }) => reasons.push([reason, session.ownConnection()]));
        away('third');
        assert.deepEqual([reasons.at(-1), session.ownConnection()], [[REJOIN_NEEDED, null], null]);
    },

    async 'the rules for a participant\'s camera are not a host\'s: nobody vouches for one, no connection is named - seen and received'() {
        const { meeting, session } = await joined({ vouches: () => false, connectionOf: () => null });
        let seen = [];
        session.onParticipants((list) => { seen = list.filter(({ camera }) => camera !== null).map(({ identity }) => identity); });
        meeting.add(new FakePeer('host-1', HOST, 'Host').produce('video'));
        meeting.add(new FakePeer('peer-1', OTHER, 'Guest').produce('video'));
        await settle();
        assert.deepEqual(seen, [HOST]);
        assert.deepEqual(meeting.subscribed(), [['host-1', 'video']]);
    },

    async 'connection: back under another peer id after publishing = the page joins again; the others never see it otherwise'() {
        const run = async (publish, id) => {
            const { meeting, session } = await joined();
            await publish(session);
            const states = [];
            session.onConnectionState((state) => states.push(state));
            meeting.self.emit('roomLeft', { state: 'disconnected' });
            meeting.self.id = id;
            meeting.self.emit('roomJoined', { reconnected: true });

            return states.map(({ state, reason }) => (reason === null ? state : `${state}:${reason}`));
        };
        const microphone = async (session) => session.publish(new FakeMediaStreamTrack('audio'));
        const muted = async (session) => (await microphone(session)).mute();

        assert.deepEqual(await run(microphone, 'me-2'), ['reconnecting', `disconnected:${REJOIN_NEEDED}`]);
        assert.deepEqual(await run(muted, 'me-2'), ['reconnecting', `disconnected:${REJOIN_NEEDED}`], 'a muted microphone would stay unheard after its unmute');
        const unpublished = async (session) => {
            const track = new FakeMediaStreamTrack('audio');
            await session.publish(track);
            await session.unpublish(track);
        };
        assert.deepEqual(await run(unpublished, 'me-2'), ['reconnecting', `disconnected:${REJOIN_NEEDED}`], 'the SDK only pauses it: published again it would never be seen');
        assert.deepEqual(await run(microphone, 'me-1'), ['reconnecting', 'connected'], 'the same peer: nothing lost');
        assert.deepEqual(await run(microphone, undefined), ['reconnecting', 'connected'], 'no id said is no new one');

        // The id not said at the first roomJoined: the one the SDK had before
        const { meeting, session } = await joined({}, (sdk) => {
            const join = sdk.join.bind(sdk);
            sdk.join = () => {
                sdk.self.id = undefined;

                return join();
            };
        });
        await microphone(session);
        const reasons = [];
        session.onConnectionState(({ reason }) => reasons.push(reason));
        meeting.self.id = 'me-2';
        meeting.self.emit('roomJoined', { reconnected: true });
        assert.deepEqual(reasons, [REJOIN_NEEDED]);
        assert.deepEqual(await run(async () => {}, 'me-2'), ['reconnecting', 'connected'], 'a page that only watches stays');
    },

    async 'both hosts lose the connection: each joins anew at once and is seen and heard again, a muted one stays muted'() {
        const before = { window: globalThis.window, fetch: globalThis.fetch };
        const waits = [];
        globalThis.window = { setTimeout: (callback, ms) => waits.push(ms), clearTimeout() {} };
        globalThis.fetch = async () => new Response(JSON.stringify({ provider: 'realtimekit', token: 'key', url: null, identity: ME, voices: ['*'] }), { status: 200, headers: { 'Content-Type': 'application/json' } });

        try {
            const hosts = [];

            for (const name of ['a', 'b']) {
                const client = fakeClient((meeting) => {
                    meeting.self.id = `${name}-${client.meetings.length + 1}`;
                });
                const media = { getUserMedia: async () => ({ getVideoTracks: () => [new FakeMediaStreamTrack('video')], getAudioTracks: () => [new FakeMediaStreamTrack('audio')] }) };
                const host = { client, session: null };
                // As online_stage_controller.js joined() / lost()
                host.publisher = new HostPublisher({ media, session: () => host.session });
                host.link = new RoomLink({
                    tokenUrl: '/token',
                    room: 'hall',
                    csrfToken: 'token',
                    join: () => joinRoom({ token: 'key', identity: ME, voices: ['*'], loadClient: async () => ({ default: client }), window: fakeWindow(), document: fakeDocument() }),
                    onSession: (session) => {
                        host.session = session;
                        host.publisher.publish();
                    },
                    onLost: () => {
                        host.publisher.lost();
                        host.session = null;
                    },
                });
                await host.link.connect();
                await settle();
                await host.publisher.start();
                hosts.push(host);
            }

            await hosts[1].publisher.setMuted(true);
            const meetings = hosts.map((host) => host.client.meetings[0]);
            meetings.forEach((meeting) => meeting.self.emit('roomLeft', { state: 'disconnected' }));
            // The SDK is back by itself, under new ids, and says its camera is on - nobody in the room is told of it
            meetings.forEach((meeting, i) => {
                meeting.self.id = `back-${i}`;
                meeting.self.emit('roomJoined', { reconnected: true });
                assert.equal(meeting.self.videoEnabled, true);
            });

            for (let i = 0; i < 20; i++) {
                await settle();
            }

            assert.deepEqual(waits, [], 'joined at once, not after a wait');
            assert.deepEqual(hosts.map((host) => host.client.meetings.length), [2, 2]);
            assert.deepEqual(hosts.map((host) => host.client.meetings[1].told), [['video on', 'audio on'], ['video on']]);
            assert.deepEqual(meetings.map((meeting) => meeting.leaves), [1, 1], 'the old session left');
            hosts.forEach((host) => host.link.close());
        } finally {
            Object.assign(globalThis, before);
        }
    },

    async 'the room is told of every turning off: mute, unpublish, the page\'s track ending'() {
        const { meeting, session } = await joined();
        const microphone = new FakeMediaStreamTrack('audio');
        const publication = await session.publish(microphone);
        await publication.mute();
        await publication.unmute();
        await session.unpublish(microphone);
        assert.deepEqual(meeting.told.splice(0), ['audio on', 'audio off', 'audio on', 'audio off']);

        const camera = new FakeMediaStreamTrack('video');
        await session.publish(camera);
        camera.end();
        await settle();
        assert.deepEqual(meeting.told, ['video on', 'video off']);
    },

    async 'a microphone given silent is published muted: the first press never fails, nobody hears it before its unmute'() {
        const { meeting, session } = await joined();
        const microphone = new FakeMediaStreamTrack('audio');
        microphone.enabled = false;

        const publication = await session.publish(microphone, { source: SOURCE_MICROPHONE });
        assert.equal(publication.isMuted, true);
        await publication.mute();
        assert.deepEqual([meeting.calls, meeting.told], [[], []], 'the SDK is not asked');
        await publication.unmute();
        assert.deepEqual(meeting.told, ['audio on']);

        const refused = await joined({}, (fake) => fake.refuse.add('audio'));
        await assert.rejects(() => refused.session.publish(new FakeMediaStreamTrack('audio')), { name: 'PublishRefused' });
    },

    async 'blocked autoplay is reported and startAudio() plays again'() {
        const { meeting, session } = await joined({ voices: ['*'] });
        let list = [];
        session.onParticipants((entries) => {
            list = entries;
        });
        meeting.add(new FakePeer('host-1', HOST).produce('audio'));
        await settle();

        const changes = [];
        session.room.on('audioPlaybackChanged', (value) => changes.push(value));
        const element = new FakeElement('audio');
        element.failPlay = true;
        session.attach(list[0].microphone, element);
        await settle();
        assert.equal(session.room.canPlaybackAudio, false);

        element.failPlay = false;
        await session.room.startAudio();
        assert.equal(session.room.canPlaybackAudio, true);
        assert.deepEqual(changes, [false, true]);
        assert.equal(element.plays, 2);
    },

    async 'sound that really plays ends "blocked", and what was refused before plays too - a silent element proves nothing'() {
        const { meeting, session } = await joined({ voices: ['*'] });
        let list = [];
        session.onParticipants((entries) => {
            list = entries;
        });
        meeting.add(new FakePeer('host-1', HOST).produce('audio'));
        await settle();
        const changes = [];
        session.room.on('audioPlaybackChanged', (value) => changes.push(value));
        const refused = new FakeElement('audio');
        refused.failPlay = true;
        session.attach(list[0].microphone, refused);
        await settle();
        assert.equal(session.room.canPlaybackAudio, false);

        // At volume 0 the element is muted: a browser always lets it play
        list[0].microphone.track.setVolume(0);
        session.attach(list[0].microphone, new FakeElement('audio'));
        await settle();
        assert.equal(session.room.canPlaybackAudio, false);
        list[0].microphone.track.setVolume(1);

        // The host spoke, shared, tapped something else: the next voice plays
        refused.failPlay = false;
        session.attach(list[0].microphone, new FakeElement('audio'));
        await settle();
        assert.equal(session.room.canPlaybackAudio, true);
        assert.equal(refused.plays, 2, 'played again, not left silent without a button');
        assert.deepEqual(changes, [false, true]);

        // Still refused elsewhere: blocked again, and no endless turns
        const stubborn = new FakeElement('audio');
        stubborn.failPlay = true;
        session.attach(list[0].microphone, stubborn);
        await settle();
        session.attach(list[0].microphone, new FakeElement('audio'));
        await settle();
        assert.equal(session.room.canPlaybackAudio, false);
        assert.equal(stubborn.plays, 2);
    },

    async 'pagehide leaves'() {
        const win = fakeWindow();
        const { meeting, session } = await joined({ window: win });

        [...win.listeners.pagehide].forEach((listener) => listener());
        await settle();
        assert.equal(meeting.leaves, 1);
    },

    async 'leaving: our tracks off first, a refused goodbye once more, never silent - and the page going says it at once'() {
        const win = fakeWindow();
        // As the real SDK (2.2.0, measured 2026-12-19): one change of a source at a time, and leave() turns them off itself
        // first - refused = nothing was sent, the connection stays counted in the room
        const asTheSdk = (meeting) => {
            const busy = new Set();
            meeting.slowOff = null;
            meeting.goodbyes = 0;

            for (const method of ['disableAudio', 'disableVideo']) {
                const real = meeting.self[method];
                meeting.self[method] = async () => {
                    if (busy.has(method)) {
                        throw new Error(`ERR1100 Unsupported concurrent calls on method: meeting.self.${method}.`);
                    }

                    const held = method === 'disableAudio' ? meeting.self.audioEnabled : meeting.self.videoEnabled;

                    if (held) {
                        busy.add(method);
                        await meeting.slowOff;
                        busy.delete(method);
                    }

                    await real();
                };
            }

            meeting.leave = async () => {
                meeting.leaves += 1;
                await meeting.self.disableAudio();
                await meeting.self.disableVideo();
                meeting.goodbyes += 1;
            };
        };
        const onAir = async () => {
            const room = await joined({ window: win }, asTheSdk);
            await room.session.publish(new FakeMediaStreamTrack('audio'));
            await room.session.publish(new FakeMediaStreamTrack('video'));

            return room;
        };
        const timer = (ms) => win.timers.findLast((candidate) => candidate.ms === ms && candidate.kind === 'timeout');
        const said = [];
        const info = console.info;
        console.info = (...words) => said.push(words);

        try {
            // The microphone takes its time: the goodbye waits for it
            const first = await onAir();
            let off;
            first.meeting.slowOff = new Promise((resolve) => { off = resolve; });
            const leaving = first.session.leave();
            await settle();
            assert.equal(first.meeting.leaves, 0, 'not while the tracks are being turned off');
            off();
            await leaving;
            assert.deepEqual([first.meeting.leaves, first.meeting.goodbyes], [1, 1]);

            // It hangs: not waited for longer than that, and the refused goodbye once more when the SDK let its lock go
            const second = await onAir();
            let hang;
            second.meeting.slowOff = new Promise((resolve) => { hang = resolve; });
            const stuck = second.session.leave();
            await settle();
            timer(LEAVE_WAITS_FOR_TRACKS_MS).fn();
            await settle();
            assert.deepEqual([second.meeting.leaves, second.meeting.goodbyes], [1, 0]);
            hang();
            await settle();
            timer(LEAVE_AGAIN_MS).fn();
            await stuck;
            assert.deepEqual([second.meeting.leaves, second.meeting.goodbyes], [2, 1]);
            assert.deepEqual(said, []);

            // Refused twice: the page goes on, and it is said
            const third = await onAir();
            third.meeting.leave = async () => {
                third.meeting.leaves += 1;
                throw new Error('no');
            };
            const refused = third.session.leave();
            await settle();
            timer(LEAVE_AGAIN_MS).fn();
            await refused;
            assert.equal(third.meeting.leaves, 2);
            assert.equal(said.length, 1);
            assert.equal(said[0].at(-1).message, 'no');

            // The tab closes while on air: nothing to wait for - out within the event
            const closed = await onAir();
            closed.meeting.slowOff = new Promise(() => {});
            win.listeners.pagehide.forEach((listener) => listener());
            assert.equal(closed.meeting.leaves, 1);
            await settle();
            assert.equal(closed.meeting.goodbyes, 1);

            // … and while a leave still waits for the tracks
            const meanwhile = await onAir();
            meanwhile.meeting.slowOff = new Promise(() => {});
            meanwhile.session.leave();
            await settle();
            assert.equal(meanwhile.meeting.leaves, 0);
            win.listeners.pagehide.forEach((listener) => listener());
            assert.equal(meanwhile.meeting.leaves, 1);
        } finally {
            console.info = info;
        }
    },

    async 'a join that fails is told at once: its goodbye is neither waited for nor repeated'() {
        for (const leave of [() => new Promise(() => {}), async () => { throw new Error('not in the room'); }]) {
            const win = fakeWindow();
            const said = [];
            const info = console.info;
            console.info = (...words) => said.push(words);
            let sdk = null;
            let told = null;

            try {
                joined({ window: win }, (meeting) => {
                    sdk = meeting;
                    meeting.join = async () => { throw new Error('no room'); };
                    meeting.leave = () => {
                        meeting.leaves += 1;

                        return leave();
                    };
                }).catch((e) => { told = e; });
                await settle();
                assert.equal(told?.message, 'no room');
                assert.equal(sdk.leaves, 1);
                assert.deepEqual(said, []);
                assert.equal([...(win.listeners.pagehide ?? [])].length, 0);
            } finally {
                console.info = info;
            }
        }
    },

    async 'the hosts\' room link: the browser online again = the waiting try at once, nobody else\'s'() {
        const before = { window: globalThis.window, fetch: globalThis.fetch };
        const listeners = new Map();
        let asked = 0;
        globalThis.window = {
            setTimeout: () => 7,
            clearTimeout() {},
            addEventListener: (type, listener) => listeners.set(type, listener),
            removeEventListener: (type, listener) => listeners.get(type) === listener && listeners.delete(type),
        };
        let answer = () => Promise.reject(new TypeError('offline'));
        const urls = [];
        globalThis.fetch = async (url) => {
            asked += 1;
            urls.push(String(url));

            return answer();
        };

        try {
            const statuses = [];
            let join = async () => assert.fail('no key');
            const link = new RoomLink({ tokenUrl: '/token', room: 'hall', csrfToken: 't', join: (options) => join(options), onStatus: (status) => statuses.push(status) });
            await link.connect();
            assert.deepEqual([asked, statuses.at(-1)], [1, 'failed']);
            answer = async () => new Response('{"error":"video_unavailable"}', { status: 409, headers: { 'Content-Type': 'application/json' } });
            listeners.get('online')();
            await settle();
            await settle();
            assert.deepEqual([asked, statuses.at(-1)], [2, 'unavailable']);
            listeners.get('online')();
            await settle();
            assert.equal(asked, 2, 'refused for good: not asked again');
            // ... by itself: "Go live" tapped again asks
            link.retryNow();
            await settle();
            await settle();
            assert.deepEqual([asked, statuses.at(-1), REFUSED.includes(statuses.at(-1))], [3, 'unavailable', true]);

            // Switched on again, the day at its next round: the address of now. Tapped while it asks, joins or is in: one key,
            // one connection
            let joins = 0;
            let joined;
            join = () => {
                joins += 1;

                return new Promise((resolve) => { joined = resolve; });
            };
            answer = async () => new Response(JSON.stringify({ provider: 'realtimekit', token: 'k' }), { status: 200, headers: { 'Content-Type': 'application/json' } });
            link.tokenUrl = '/token/second-round';
            link.retryNow();
            link.retryNow();
            await settle();
            await settle();
            link.retryNow();
            joined({ leave: async () => {}, onConnectionState: () => () => {} });
            await settle();
            assert.equal(statuses.at(-1), 'connected');
            link.retryNow();
            await settle();
            assert.deepEqual([asked, joins, statuses.at(-1), urls.at(-1), urls[0]], [4, 1, 'connected', '/token/second-round', '/token']);
            link.close();
            assert.equal(listeners.size, 0);
        } finally {
            Object.assign(globalThis, before);
        }
    },

    async 'the hosts\' room link: a key of the release before (a deploy) is asked for again, never "cannot be reached"'() {
        const before = { window: globalThis.window, fetch: globalThis.fetch };
        let next = null;
        let asked = 0;
        globalThis.window = {
            setTimeout: (callback) => {
                next = callback;

                return 7;
            },
            clearTimeout() {},
            addEventListener() {},
            removeEventListener() {},
        };
        globalThis.fetch = async () => {
            asked += 1;
            const key = asked <= 3 ? { provider: 'livekit', url: 'wss://old', token: 'old' } : { provider: 'realtimekit', token: 'new' };

            return new Response(JSON.stringify(key), { status: 200, headers: { 'Content-Type': 'application/json' } });
        };

        try {
            const statuses = [];
            const joins = [];
            const link = new RoomLink({
                tokenUrl: '/token',
                room: 'hall',
                csrfToken: 't',
                join: async (options) => {
                    joins.push(options.token);

                    return { leave: async () => {}, onConnectionState: () => () => {} };
                },
                onStatus: (status) => statuses.push(status),
            });
            await link.connect();
            assert.deepEqual([asked, joins.length, statuses.at(-1)], [1, 0, 'failed']);

            for (let i = 0; i < 3; i++) {
                next();
                await settle();
                await settle();
            }

            assert.deepEqual(joins, ['new']);
            assert.equal(statuses.at(-1), 'connected');
            assert.equal(statuses.includes('unreachable'), false);
            link.close();
        } finally {
            Object.assign(globalThis, before);
        }
    },

    async 'live_session: the key answer picks the adapter'() {
        assert.equal(keyOptions(null), null);
        // A container of the release before (both answer for some minutes of a deploy): not joined, asked again
        assert.equal(keyOptions({ provider: 'livekit', url: 'wss://lk', token: 'x', identity: ME }), null);
        assert.equal(keyOptions({ token: 'x', url: 'wss://lk' }), null, 'no provider named');
        assert.equal(keyOptions({ provider: 'realtimekit', token: '' }), null);
        await assert.rejects(joinAnyRoom({ provider: 'livekit', token: 'x', people: { onChange: () => () => {} }, loadRealtimeKitAdapter: async () => assert.fail('not its key') }), /no adapter/);
        assert.deepEqual(keyOptions({ provider: 'realtimekit', token: 'x', identity: ME, voices: ['h:*', 3] }), { provider: 'realtimekit', token: 'x', identity: ME, voices: ['h:*'] });

        const asked = [];
        const session = await joinAnyRoom({
            provider: 'realtimekit',
            token: 'x',
            voices: ['*'],
            people: { onChange: () => () => {}, person: (identity) => (identity === OTHER ? {} : null), host: () => null },
            loadRealtimeKitAdapter: async () => ({ joinRoom: async (options) => {
                asked.push(options);

                return { provider: 'fake' };
            } }),
        });
        assert.equal(session.provider, 'fake');
        const { isKnown, ...rest } = asked[0];
        assert.deepEqual(rest, { token: 'x', voices: ['*'] });
        assert.deepEqual([isKnown(OTHER), isKnown(ME)], [true, false]);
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
