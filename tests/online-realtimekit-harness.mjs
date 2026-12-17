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
    CAMERA_LAYERS,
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
import { joinRoom as joinAnyRoom, keyOptions } from '../assets/online/live_session.js';

const PARTICIPANT = '018d0050-0000-0000-0000-000000000201';
const OTHER_PARTICIPANT = '018d0050-0000-0000-0000-000000000202';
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
        this.clones = [];
        this.listeners = {};
    }

    stop() {
        this.stops += 1;
        this.readyState = 'ended';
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
        this.self = Object.assign(new Emitter(), {
            customParticipantId: ME,
            videoEnabled: false,
            audioEnabled: false,
            screenShareEnabled: false,
            given: [],
            enableVideo: async (track) => {
                this.calls.push(['enableVideo', track]);

                if (this.refuse.has('video') || this.self.videoEnabled) {
                    return;
                }

                this.self.videoEnabled = true;
                this.self.given.push(track);
            },
            disableVideo: async () => {
                this.calls.push(['disableVideo']);
                this.self.videoEnabled = false;
                // RealtimeKit stops what it was given (venue.md §2.1)
                this.self.given.filter((track) => track.kind === 'video').forEach((track) => track.stop());
            },
            enableAudio: async (track) => {
                this.calls.push(['enableAudio', track]);

                if (this.refuse.has('audio')) {
                    return;
                }

                this.self.audioEnabled = true;
                this.self.given.push(track);
            },
            disableAudio: async () => {
                this.calls.push(['disableAudio']);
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
    'identities: participants, hosts as moderators, hidden viewers'() {
        assert.deepEqual(parseIdentity(`p:${PARTICIPANT.toUpperCase()}`), { kind: 'participant', id: PARTICIPANT });
        assert.deepEqual(parseIdentity(HOST), { kind: 'moderator', id: '0a1b2c3d4e5f6a7b' });
        assert.deepEqual(parseIdentity('s:abc123'), { kind: 'spectator', id: 'abc123' });
        assert.deepEqual(parseIdentity(`m:${PARTICIPANT}`), { kind: 'unknown', id: null }, 'never a player id in RealtimeKit');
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
        assert.deepEqual(meeting.options.overrides.simulcastConfig.encodings.map((layer) => [layer.rid, layer.scaleResolutionDownBy]), [['q', 4], ['h', 1]]);
        assert.equal(CAMERA_LAYERS.length, 2);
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

    async 'a refused publish throws and keeps nothing'() {
        const { meeting, session } = await joined({}, (meeting) => meeting.refuse.add('video'));
        const camera = new FakeMediaStreamTrack('video');

        await assert.rejects(() => session.publish(camera), { name: 'PublishRefused' });
        assert.equal(meeting.calls.filter(([call]) => call === 'enableVideo')[0][1].stops, 1, 'its clone stopped');
        assert.equal(camera.stops, 0);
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
        assert.equal(list[0].name, 'Ann');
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

    async 'a layer hint: a hidden element of the asked size on the peer that films'() {
        const doc = fakeDocument();
        const { meeting, session } = await joined({ connectOptions: { autoSubscribe: false }, document: doc });
        let list = [];
        session.onParticipants((entries) => {
            list = entries;
        });
        const peer = meeting.add(new FakePeer('peer-1', OTHER).produce('video'));
        await settle();

        list[0].camera.setSubscribed(true);
        list[0].camera.setVideoDimensions({ width: 320, height: 180 });
        await settle();
        assert.equal(peer.registered.length, 1);
        assert.equal(peer.registered[0].style.width, '320px');
        assert.equal(peer.registered[0].style.height, '180px');
        assert.equal(doc.body.children.length, 1, 'one hidden box');
        assert.equal(doc.body.children[0]['aria-hidden'], 'true');

        list[0].camera.setVideoDimensions({ width: 1280, height: 720 });
        assert.equal(peer.registered[0].style.width, '1280px');
        assert.equal(peer.registered.length, 1, 'the same element, resized');

        await session.leave();
        assert.equal(peer.registered.length, 0);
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
            loadRealtimeKitAdapter: async () => ({ joinRoom: async (options) => {
                asked.push(options);

                return { provider: 'fake' };
            } }),
        });
        assert.equal(session.provider, 'fake');
        assert.deepEqual(asked, [{ token: 'x', voices: ['*'] }]);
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
