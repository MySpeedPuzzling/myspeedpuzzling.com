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
    peersByIdentity,
    pickPeer,
    publishedBy,
    SOURCE_MICROPHONE,
    SOURCE_SCREEN_SHARE,
    voiceAllowed,
} from '../assets/online/realtimekit_session.js';
import { addSender, keepRoom, simulcastLayer, simulcastOf } from '../assets/online/realtimekit_layers.js';
import { joinRoom as joinAnyRoom, keyOptions, SESSION_METHODS, withPeople } from '../assets/online/live_session.js';
import { noAnswer, PeopleDirectory } from '../assets/online/people.js';
import { STALE_ANSWER_MS } from '../assets/online/paced_reader.js';
import { Camera } from '../assets/online/camera.js';
import { onTrackRelease, releaseTrackCopies } from '../assets/online/track_copies.js';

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
        return { ...(this.cloneOf?.sharesCapture ? this.cloneOf.size : this.size ?? { width: 1280, height: 720 }), deviceId: 'device-of-anna', groupId: 'group-of-anna' };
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
        this.self = Object.assign(new Emitter(), {
            customParticipantId: ME,
            videoEnabled: false,
            audioEnabled: false,
            screenShareEnabled: false,
            given: [],
            enableVideo: async (track) => {
                this.calls.push(['enableVideo', track]);

                // As the real SDK: ignored while the camera is on (venue.md §2.1)
                if (this.refuse.has('video') || this.self.videoEnabled) {
                    return;
                }

                this.self.videoEnabled = this.stayOn;
                maybeThrow('enableVideo');

                this.self.videoEnabled = true;
                this.self.given.push(track);
            },
            disableVideo: async () => {
                this.calls.push(['disableVideo']);
                maybeThrow('disableVideo');
                this.self.videoEnabled = false;
                // RealtimeKit stops what it was given (venue.md §2.1)
                this.self.given.filter((track) => track.kind === 'video').forEach((track) => track.stop());
            },
            enableAudio: async (track) => {
                this.calls.push(['enableAudio', track]);

                if (this.refuse.has('audio') || this.self.audioEnabled) {
                    return;
                }

                maybeThrow('enableAudio');
                await this.slow;

                this.self.audioEnabled = true;
                this.self.given.push(track);
            },
            disableAudio: async () => {
                this.calls.push(['disableAudio']);
                maybeThrow('disableAudio');
                this.self.audioEnabled = false;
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

    async 'the adapters start alike: a key without voices lets the hosts be heard, nobody else (livekit-harness the same)'() {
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

    'identities: participants, hosts as moderators, hidden viewers'() {
        assert.deepEqual(parseIdentity(`p:${PARTICIPANT.toUpperCase()}`), { kind: 'participant', id: PARTICIPANT });
        assert.deepEqual(parseIdentity(HOST), { kind: 'moderator', id: '0a1b2c3d4e5f6a7b' });
        assert.deepEqual(parseIdentity('s:abc123'), { kind: 'spectator', id: 'abc123' });
        assert.deepEqual(parseIdentity(`m:${PARTICIPANT}`), { kind: 'unknown', id: null }, 'LiveKit\'s hosts only');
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
        for (const fail of [(meeting) => (meeting.throws.enableVideo = 1), (meeting) => meeting.refuse.add('video'), (meeting) => (meeting.throws.disableVideo = 1)]) {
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
        assert.equal(microphone.enabled, true, 'enabled like LiveKit\'s unmute');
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

    'live_session: the participant id of a LiveKit identity for a host page, own devices marked'() {
        const unknown = { person: () => null, host: () => null, self: null };
        const camera = { kind: 'participant', identity: 'p:018D0050-0000-0000-0000-000000000202', camera: {}, microphone: null, screen: null };
        assert.deepEqual(withPeople([camera], unknown, () => {}, { showUnnamed: true }).map(({ id, name, nameLoading }) => [id, name, nameLoading]), [['018d0050-0000-0000-0000-000000000202', null, true]]);
        assert.deepEqual(withPeople([camera], unknown, () => {}), []);

        const known = { person: () => ({ id: 'ME-1', name: 'Me' }), host: () => null, self: 'me-1' };
        assert.equal(withPeople([camera], known)[0].own, true);
        assert.equal(withPeople([camera], { ...known, self: 'other' })[0].own, undefined);

        // The strip's mark comes from the answer (OnlinePeople::stripPeopleOf()), never by default
        assert.equal(withPeople([camera], { ...known, self: 'other' })[0].strip, undefined);
        assert.equal(withPeople([camera], { ...known, person: () => ({ id: 'X-1', name: 'X', strip: true }), self: 'other' })[0].strip, true);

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

    async 'this page\'s own connection: the id it joined with, never one it only tried - told at every join, none while it is away'() {
        let at = 5000;
        const { meeting, session } = await joined({ now: () => at }, (made) => { made.self.id = 'first'; });
        const told = [];
        const off = session.onOwnConnection((connection) => told.push(connection));
        assert.deepEqual(told.splice(0), [{ id: 'first', joinedAtMs: 5000 }], 'joined before anybody listened');

        meeting.self.emit('roomLeft', { state: 'disconnected' });
        assert.equal(session.ownConnection(), null);

        // Measured: a try of the SDK that fails had an id too
        for (const id of ['tried-1', 'tried-2', 'second']) {
            meeting.self.id = id;
            assert.equal(session.ownConnection(), null);
        }

        at = 9000;
        assert.deepEqual(told, []);
        meeting.self.emit('roomJoined', { reconnected: true });
        assert.deepEqual([told.splice(0), session.ownConnection()], [[{ id: 'second', joinedAtMs: 9000 }], { id: 'second', joinedAtMs: 9000 }]);

        off();
        meeting.self.emit('roomJoined', { reconnected: true });
        assert.deepEqual(told, []);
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

    async 'onData never fires, setSubscribers is a no-op, pagehide leaves'() {
        const win = fakeWindow();
        const { meeting, session } = await joined({ window: win });

        assert.equal(typeof session.onData('studio', () => assert.fail('no data messages')), 'function');
        session.setSubscribers('all');
        [...win.listeners.pagehide].forEach((listener) => listener());
        await settle();
        assert.equal(meeting.leaves, 1);
    },

    async 'live_session: the key answer picks the adapter'() {
        assert.equal(keyOptions(null), null);
        assert.equal(keyOptions({ token: 'x' }), null, 'LiveKit needs its url');
        assert.deepEqual(keyOptions({ provider: 'livekit', url: 'wss://lk', token: 'x', identity: ME }), { provider: 'livekit', token: 'x', url: 'wss://lk', identity: ME, voices: undefined });
        assert.deepEqual(keyOptions({ token: 'x', url: 'wss://lk' }).provider, 'livekit', 'no provider = LiveKit');
        assert.deepEqual(keyOptions({ provider: 'realtimekit', token: 'x', identity: ME, voices: ['h:*', 3] }), { provider: 'realtimekit', token: 'x', url: '', identity: ME, voices: ['h:*'] });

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
