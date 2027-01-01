// Runs the participant page's live video (contract phase-1b.md stream VP) without a browser or a media server:
// assets/online/compete_video.js - when the phone joins the hall and publishes, the strip of the
// others, the host's voice around the beeps, the studio invitation from the first hint to "Thank you", the second
// screen - assets/online/compete_video_runtime.js against a fake live_session.js joinRoom(): the page's very
// camera track published and never stopped, the hall left on a takeover, retries, the voice and the strip received,
// the studio round trip - and assets/online/compete_video_page.js between the controller and both. Prints {scenario: "ok" | error} as JSON; tests/OnlineCompeteVideoScriptTest.php asserts every
// one is "ok".

import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import {
    AFTER_ROUND_CAMERA_MS,
    afterRoundCamera,
    CLIENT_INITIATED,
    formatSecondsLeft,
    hallPeople,
    hallPlan,
    INVITE_ANSWER_MS,
    INVITE_CLEAR_GRACE_MS,
    jittered,
    loadSecondScreen,
    LOUNGE_NEW_TILES_PER_STEP,
    LOUNGE_TILE_STEP_MS,
    loadStripHidden,
    OUTCOME_SHOWN_MS,
    PARTICIPANT_REMOVED,
    RETRY_MS,
    retryDelayMs,
    saveSecondScreen,
    saveStripHidden,
    secondScreenOffered,
    SPOTLIGHT_LAYER,
    STRIP_LAYER,
    STRIP_MAX,
    stripPlan,
    studioHoldsPhone,
    studioReducer,
    studioView,
    studioWanted,
    hallOn,
    onlyListens,
    talkingCameraAllowed,
    talkingHall,
    videoHoldsCamera,
    videoOn,
    videoStatus,
    VOICE_DUCKED,
    voiceVolume,
} from '../assets/online/compete_video.js';
import { audioSession, BACK_BY_ITSELF_MS } from '../assets/online/puzzler_away.js';
import {
    AUDIO_RESUME_GRACE_MS, AUDIO_STOPPED_MS,
    framesOf,
    LEAVE_WAIT_MS,
    LINE_CHECK_MS,
    LOUNGE_CAMERA_SIZE,
    LARGE_NO_PICTURE_MS,
    NO_PICTURE_GROWTH,
    NO_PICTURE_MS,
    NO_PICTURE_TRIES,
    ParticipantVideo,
    PICTURE_CHECK_MS,
    PICTURE_LASTS_MS,
    RoomLink,
} from '../assets/online/compete_video_runtime.js';
import { CLEAN_SECONDS, HEAVY_SECONDS, STEP_AFTER_MS } from '../assets/online/voices_first.js';
import { LARGE_AFTER_MS, RARELY_EVERY_MS, SUBSCRIPTIONS_A_MINUTE } from '../assets/online/standing_picture.js';
import { UNREACHABLE_AFTER } from '../assets/online/video_reach.js';
import { REJOIN_NEEDED } from '../assets/online/realtimekit_session.js';
import { CompeteVideoPage, TALKING_RELEASE_MS } from '../assets/online/compete_video_page.js';
import { LOST_KEPT_MS, QUIET_AFTER_MS, TAP_AFTER_MS } from '../assets/online/hosts_voice.js';
import { OPENED_GRACE_MS, openFailure, TalkingCamera } from '../assets/online/talking_camera.js';
import { LEFT_RETRY_MS, LeftStudios } from '../assets/online/studio_left.js';
import { memoryStorage, SCREENS, screenFor } from '../assets/online/compete_flow.js';
import { createCompeteApi, STUDIO_INVITE_PLACEHOLDER } from '../assets/online/compete_api.js';
import { deriveView } from '../assets/online/round_state.js';

const ROUND = '018d0050-0000-0000-0000-000000000101';
const PARTICIPANT = '018d0050-0000-0000-0000-000000000202';
const OTHER = '018d0050-0000-0000-0000-000000000203';
const HOST = '018d0000-0000-0000-0000-000000000003';
const INVITE = '018d0060-0000-0000-0000-000000000001';
const OTHER_INVITE = '018d0060-0000-0000-0000-000000000002';
const START = 1_792_000_000_000;
const MINUTE = 60_000;

function state({ video = true, seeEachOther = false, studio = true, entry = {}, startedAtMs = null, stoppedAtMs = null } = {}) {
    return {
        asOfMs: START - 100_000,
        round: {
            id: ROUND,
            minutesLimit: 30,
            startedAtMs,
            stoppedAtMs,
            settings: { detection: 'off', video, seeEachOther, studio, unfinishedMeasure: 'left' },
        },
        entry: entry === null ? null : { taps: 0, candidates: 0, ...entry },
    };
}

// A simple-timer round: no puzzle camera, a hall for talking cameras (OnlineParticipantSettings `hall`)
function simpleTimerState(options = {}) {
    const s = state({ video: false, ...options });
    s.round.settings.hall = true;
    s.round.settings.camera = 'none';
    s.round.settings.autoConfirm = false;

    return s;
}

// A camera round without Live video: the camera is for the photos, the hosts can be heard all the same - the server says
// `hall` and no `camera` (= required), as for every round of before
function listeningState(options = {}) {
    const s = state({ video: false, ...options });
    s.round.settings.hall = true;

    return s;
}

function plan(overrides = {}) {
    const s = overrides.state ?? state();
    const serverNowMs = overrides.serverNowMs ?? START - MINUTE;

    return hallPlan({
        available: true,
        state: s,
        screen: 'waiting',
        view: deriveView(s, serverNowMs),
        serverNowMs,
        ready: true,
        cameraLive: true,
        ...overrides,
    });
}

async function settle() {
    for (let i = 0; i < 20; i++) {
        await new Promise((resolve) => setImmediate(resolve));
    }
}

// ---- fakes: the page's tracks, elements, timers and video sessions

class FakeTrack {
    constructor(kind = 'video') {
        this.kind = kind;
        this.readyState = 'live';
        this.enabled = true;
        this.stops = 0;
    }

    stop() {
        this.stops += 1;
        this.readyState = 'ended';
    }
}

class FakeElement {
    constructor(tagName) {
        this.tagName = tagName.toUpperCase();
        this.children = [];
        this.parent = null;
        this.className = '';
        this.textContent = '';
        this.attributes = {};
        this.style = {};
        const classes = new Set();
        this.classList = {
            toggle: (name, on) => (on ? classes.add(name) : classes.delete(name)),
            contains: (name) => classes.has(name),
        };
    }

    append(...elements) {
        for (const element of elements) {
            element.parent = this;
            this.children.push(element);
        }
    }

    remove() {
        if (this.parent) {
            this.parent.children = this.parent.children.filter((child) => child !== this);
            this.parent = null;
        }
    }

    setAttribute(name, value) {
        this.attributes[name] = value;
    }
}

function fakeTimers() {
    let now = 0;
    let next = 1;
    const tasks = new Map();

    return {
        now: () => now,
        set: (task, ms) => {
            const id = next++;
            tasks.set(id, { at: now + ms, task });

            return id;
        },
        clear: (id) => tasks.delete(id),
        pending: () => [...tasks.values()].map((entry) => entry.at - now).sort((a, b) => a - b),
        async advance(ms) {
            const until = now + ms;

            for (;;) {
                const due = [...tasks.entries()].filter(([, entry]) => entry.at <= until).sort((a, b) => a[1].at - b[1].at)[0];

                if (!due) {
                    break;
                }

                tasks.delete(due[0]);
                now = due[1].at;
                due[1].task();
                await settle();
            }

            now = until;
        },
    };
}

function remotePublication(sid, { muted = false } = {}) {
    const publication = {
        trackSid: sid,
        isDesired: false,
        isMuted: muted,
        dimensions: null,
        track: { volume: null, setVolume(volume) { this.volume = volume; } },
        setSubscribed(value, options) {
            this.isDesired = value;
            this.atOnce = options?.atOnce === true;
        },
        setVideoDimensions(dimensions) {
            this.dimensions = dimensions;
        },
    };

    return publication;
}

function moderator({ microphone = remotePublication('mic-host', { muted: true }), camera = null } = {}) {
    // The control room's: push-to-talk, always heard (host_voices.js - the table is tests/online-host-voices-harness.mjs)
    return { identity: 'h:0a1b2c3d4e5f6071call', name: 'Hannah Host', kind: 'moderator', id: HOST, camera, microphone, screen: null };
}

// A participant the people answer marks for the strip (`strip`: their round with "Participants see each other", their team)
function participantCamera(id, name, { strip = true } = {}) {
    return { identity: `p:${id}`, name, kind: 'participant', id, camera: remotePublication(`cam-${id}`), microphone: null, screen: null, ...(strip ? { strip: true } : {}) };
}

/**
 * A fake live_session.js joinRoom(): every call records its options and returns a session that records what the
 * runtime asks of it; `sessions` lists them in order.
 */
function fakeRooms({ failFirst = 0 } = {}) {
    const sessions = [];
    let failures = failFirst;

    const join = async (options) => {
        if (failures > 0) {
            failures -= 1;

            throw new Error('could not establish signal connection');
        }

        const listeners = { participants: [], state: [] };
        const roomListeners = new Map();
        const room = {
            canPlaybackAudio: true,
            startAudioCalls: 0,
            localParticipant: { identity: `p:${PARTICIPANT}`, connectionQuality: 'excellent' },
            on(event, fn) {
                roomListeners.set(event, [...(roomListeners.get(event) ?? []), fn]);
            },
            off(event, fn) {
                roomListeners.set(event, (roomListeners.get(event) ?? []).filter((listener) => listener !== fn));
            },
            emit(event, ...args) {
                (roomListeners.get(event) ?? []).forEach((fn) => fn(...args));
            },
            startAudio() {
                this.startAudioCalls += 1;
                this.canPlaybackAudio = true;

                return Promise.resolve();
            },
        };
        const session = {
            options,
            room,
            calls: [],
            audible: [],
            // RealtimeKit: the id the others see this page under - another one in every session
            ownConnection: () => `hall-${sessions.indexOf(session) + 1}`,
            slowPublish: null,
            left: false,
            list: [],
            setCameras(list) {
                this.calls.push(['setCameras', list]);
            },
            limitCamera(size) {
                this.calls.push(['limitCamera', size]);
            },
            lookAgain() {
                this.calls.push(['lookAgain']);
            },
            onParticipants(fn) {
                listeners.participants.push(fn);
                fn(this.list);

                return () => {
                    listeners.participants = listeners.participants.filter((listener) => listener !== fn);
                };
            },
            onConnectionState(fn) {
                listeners.state.push(fn);

                return () => {
                    listeners.state = listeners.state.filter((listener) => listener !== fn);
                };
            },
            attach(publication, element) {
                this.calls.push(['attach', publication.trackSid, element.tagName]);

                return () => this.calls.push(['detach', publication.trackSid]);
            },
            async publish(track, { source }) {
                this.calls.push(['publish', track, source]);
                // As the adapter: a silent microphone is published muted; `audible` = what the room hears, moment by moment
                const silent = source === 'microphone' && track.enabled === false;
                const heard = (isOn) => source === 'microphone' && this.audible.push(isOn);
                heard(!silent);
                await this.slowPublish;

                return {
                    track,
                    source,
                    isMuted: silent,
                    async mute() {
                        this.isMuted = true;
                        heard(false);
                    },
                    async unmute() {
                        this.isMuted = false;
                        heard(true);
                    },
                };
            },
            async unpublish(track) {
                this.calls.push(['unpublish', track]);
            },
            async replaceTrack(oldTrack, newTrack) {
                this.calls.push(['replaceTrack', oldTrack, newTrack]);
            },
            async leave() {
                this.left = true;
                this.calls.push(['leave']);
            },
            // the room changes
            setList(list) {
                this.list = list;
                listeners.participants.forEach((fn) => fn(list));
            },
            disconnect(reason) {
                // The state first, the reason right after
                listeners.state.forEach((fn) => fn({ state: 'disconnected', reason: null }));
                listeners.state.forEach((fn) => fn({ state: 'disconnected', reason }));
            },
            published() {
                return this.calls.filter(([name]) => name === 'publish').map(([, track, source]) => ({ track, source }));
            },
        };
        sessions.push(session);

        return session;
    };

    return { join, sessions };
}

function tokenServer(answers = {}) {
    const requests = [];
    const requestToken = async (room, role, tableId = null) => {
        requests.push(tableId === null ? { room, role } : { room, role, tableId });
        const answer = answers[room];

        if (typeof answer === 'function') {
            return answer({ room, role }, requests);
        }

        return answer ?? { kind: 'ok', data: { provider: 'realtimekit', token: `${room}-${role}-${requests.length}`, room } };
    };

    return { requestToken, requests };
}

// In the hall, and the line: `line(seconds, voice, pictures)` loses so much of 100 packets a second of each
async function thinLine(video, rooms, timers, plan = { ...HALL_CAMERA, camera: new FakeTrack(), publish: false }) {
    video.apply(plan);
    await settle();
    const session = rooms.sessions.at(-1);
    const counts = { voice: [0, 0], received: [0, 0] };
    let reads = 0;
    session.received = async () => {
        reads++;

        return Object.entries(counts).map(([kind, [packetsLost, packetsReceived]]) => ({ id: kind, kind, counters: { packetsLost, packetsReceived } }));
    };

    return {
        session,
        reads: () => reads,
        line: async (seconds, voice, pictures) => {
            for (let second = 0; second < seconds; second++) {
                [['voice', voice], ['received', pictures]].forEach(([kind, lost]) => {
                    counts[kind][0] += lost;
                    counts[kind][1] += 100 - lost;
                });
                await timers.advance(LINE_CHECK_MS);
                await settle();
            }
        },
    };
}

/** One other person's camera, large in the lounge; seconds(n, pictures): n seconds with so many new pictures each */
async function largeTile({ tells = true, ...options } = {}) {
    const { video, rooms, timers } = runtime(options);
    const { session, line } = await thinLine(video, rooms, timers);
    const person = participantCamera(OTHER, 'P');
    const again = Object.assign([], { now: timers.now });
    person.camera.resubscribe = async () => { again.push(timers.now()); };
    let drawn = () => {};
    const element = Object.assign(new FakeElement('video'), { frames: 0, getVideoPlaybackQuality() { return { totalVideoFrames: this.frames }; } });

    if (tells) {
        element.requestVideoFrameCallback = (fn) => { drawn = fn; return 1; };
    }

    const sync = async () => { session.setList([moderator(), person]); await settle(); };
    const tile = async (high) => {
        video.lounge({ cameras: ['h:*', `p:${OTHER}`], tiles: [{ key: 'one', identity: `p:${OTHER}`, element, high }] });
        await settle();
    };
    const pictures = (count) => {
        element.frames += count;
        Array.from({ length: count }).forEach(() => drawn());
    };
    await sync();
    await tile(true);

    return {
        video, person, again, tile, sync,
        seconds: async (count, each) => {
            for (let second = 0; second < count; second++) {
                pictures(each);
                await timers.advance(PICTURE_CHECK_MS);
                await settle();
            }
        },
        line: async (count, voice, lost, each) => {
            for (let second = 0; second < count; second++) {
                pictures(each);
                await line(1, voice, lost);
            }
        },
    };
}

function runtime({ isVisible = () => true, isPhone = () => true, answers = {}, failFirst = 0, microphone = null, audioContext = null, createVoiceActivity = undefined, voicesFirst = false, nextDraw = (fn) => fn(), random = () => 0.5 } = {}) {
    const rooms = fakeRooms({ failFirst });
    const server = tokenServer(answers);
    const timers = fakeTimers();
    const events = { studio: [], changes: 0, own: [] };
    const containers = { audio: new FakeElement('div'), strip: new FakeElement('div'), host: new FakeElement('div'), studio: new FakeElement('div') };
    const microphones = [];
    const video = new ParticipantVideo({
        requestToken: server.requestToken,
        join: rooms.join,
        audioContext,
        getMicrophone: async () => {
            if (microphone instanceof Error) {
                throw microphone;
            }

            // A promise: the person answers the browser's question later
            await microphone;
            const track = new FakeTrack('audio');
            microphones.push(track);

            return { getAudioTracks: () => [track] };
        },
        containers,
        createElement: (tag) => new FakeElement(tag),
        timers,
        now: timers.now,
        random,
        isVisible,
        isPhone,
        nextDraw,
        onChange: () => {
            events.changes += 1;
        },
        onStudio: (event) => events.studio.push(event),
        onOwnConnection: () => events.own.push(video.ownConnection()),
        serverNow: () => START + timers.now() + 0.4,
        voicesFirst,
        ...(createVoiceActivity === undefined ? {} : { createVoiceActivity }),
    });

    return { video, rooms, server, timers, events, containers, microphones };
}

const HALL_CAMERA = { hall: 'camera', publish: true, strip: false, hostVideo: false, studio: false, voiceVolume: 1 };

// A second screen with one host's camera, in a browser that tells every picture; seconds(count, each) draws so many
async function hostOnASecondScreen(videoExtras = {}) {
    const page = runtime({ random: () => 0 });
    const { video, rooms, timers } = page;
    let drawn = () => {};
    const create = video.createElement;
    video.createElement = (tag) => (tag === 'video'
        ? Object.assign(create(tag), { requestVideoFrameCallback: (fn) => { drawn = fn; return 1; }, cancelVideoFrameCallback: () => {}, ...videoExtras })
        : create(tag));
    video.apply({ ...HALL_CAMERA, hall: 'screen', camera: null, publish: false, hostVideo: true });
    await settle();
    const host = moderator({ camera: remotePublication('cam-host') });
    let asked = 0;
    host.camera.resubscribe = async () => { asked++; };
    const sync = async () => { rooms.sessions[0].setList([host]); await settle(); };
    await sync();

    return {
        page,
        host,
        sync,
        again: () => asked,
        seconds: async (count, each) => {
            for (let second = 0; second < count; second++) {
                Array.from({ length: each }).forEach(() => drawn());
                await timers.advance(PICTURE_CHECK_MS);
                await settle();
            }
        },
    };
}

const scenarios = {
    'retries wait longer each time, spread, up to half a minute'() {
        assert.equal(retryDelayMs(1, () => 0.5), RETRY_MS[0]);
        assert.equal(retryDelayMs(2, () => 0.5), RETRY_MS[1]);
        assert.equal(retryDelayMs(99, () => 0.5), RETRY_MS[RETRY_MS.length - 1]);
        assert.equal(retryDelayMs(0, () => 0.5), RETRY_MS[0]);
        assert.equal(jittered(1000, () => 0), 800);
        assert.equal(jittered(1000, () => 0.999999), 1200);
        assert.equal(jittered(1000, () => Number.NaN), 1000);
    },

    'video follows the round switch'() {
        assert.equal(videoOn(state()), true);
        assert.equal(videoOn(state({ video: false })), false);
        assert.equal(videoOn(null), false);
    },

    'nobody joins without video parts, the round video, an entry, in a preview or with a dead link'() {
        assert.deepEqual(plan(), { room: 'camera', publish: true });
        assert.equal(plan({ available: false }).room, null);
        assert.equal(plan({ state: state({ video: false }) }).room, null);
        assert.equal(plan({ state: state({ entry: null }) }).room, null);
        assert.equal(plan({ preview: true }).room, null);
        assert.equal(plan({ linkDead: true }).room, null);
    },

    'the camera device publishes once ready, on the round screens - a takeover or the studio leaves the hall'() {
        assert.equal(plan({ ready: false }).room, null, 'not before "I\'m ready"');
        assert.equal(plan({ screen: 'checklist' }).room, null);
        assert.equal(plan({ screen: 'welcome' }).room, null);
        assert.equal(plan({ takenOver: true }).room, null, 'a takeover leaves the hall');
        assert.equal(plan({ screen: 'taken_over' }).room, null);
        assert.equal(plan({ inStudio: true }).room, null, 'one encoder: the studio takes the phone');

        for (const screen of ['waiting', 'countdown', 'running', 'finished', 'timeup']) {
            assert.deepEqual(plan({ screen }), { room: 'camera', publish: true }, screen);
        }

        assert.deepEqual(plan({ cameraLive: false }), { room: 'camera', publish: false }, 'in the hall, nothing to publish');
    },

    'after the round the camera stays in the hall for a while, then only the voice'() {
        const ended = state({ startedAtMs: START, stoppedAtMs: START + 10 * MINUTE });
        const endAt = START + 10 * MINUTE;

        assert.equal(plan({ state: ended, screen: 'after', serverNowMs: endAt + MINUTE }).publish, true);
        assert.equal(plan({ state: ended, screen: 'after', serverNowMs: endAt + AFTER_ROUND_CAMERA_MS - 1 }).publish, true);
        assert.deepEqual(plan({ state: ended, screen: 'after', serverNowMs: endAt + AFTER_ROUND_CAMERA_MS }), { room: 'camera', publish: false });
        assert.equal(afterRoundCamera(deriveView(state(), START), START), false, 'no end, no window');
    },

    'live video holds the camera on air and on the after screen while the hall still gets it'() {
        const ended = state({ startedAtMs: START, stoppedAtMs: START + 10 * MINUTE });
        const view = deriveView(ended, START + 11 * MINUTE);
        const hall = { room: 'camera' };

        assert.equal(videoHoldsCamera({ hall, screen: 'after', view, serverNowMs: START + 11 * MINUTE }), true);
        assert.equal(videoHoldsCamera({ hall, screen: 'after', view, serverNowMs: START + 10 * MINUTE + AFTER_ROUND_CAMERA_MS }), false);
        assert.equal(videoHoldsCamera({ hall: { room: null }, screen: 'after', view, serverNowMs: START + 11 * MINUTE }), false);
        assert.equal(videoHoldsCamera({ hall: { room: null }, inStudio: true, screen: 'after', view, serverNowMs: START + 99 * MINUTE }), true, 'on air');
        assert.equal(videoHoldsCamera({ hall, screen: 'running', view: deriveView(state({ startedAtMs: START }), START + MINUTE), serverNowMs: START + MINUTE }), false, 'the round screens hold it anyway');
    },

    'a second screen joins as a screen and never publishes'() {
        assert.deepEqual(plan({ secondScreen: true, ready: false, screen: 'second_screen' }), { room: 'screen', publish: false });
        assert.equal(plan({ secondScreen: true, state: state({ video: false }) }).room, null);
        assert.equal(plan({ secondScreen: true, preview: true }).room, null);
    },

    'the others are shown while waiting and after the finish - never during the solve'() {
        const see = state({ seeEachOther: true });
        const hall = { room: 'camera' };
        const view = deriveView(see, START - MINUTE);
        const shown = (screen, extra = {}) => stripPlan({ state: see, hall, screen, view, ...extra });

        assert.deepEqual(shown('waiting'), { shown: true, tiles: true });
        assert.deepEqual(shown('finished'), { shown: true, tiles: true });
        assert.deepEqual(shown('after'), { shown: true, tiles: true });

        for (const screen of ['countdown', 'running', 'timeup', 'checklist']) {
            assert.deepEqual(shown(screen), { shown: false, tiles: false }, screen);
        }

        assert.deepEqual(shown('waiting', { practice: true }), { shown: false, tiles: false }, 'a practice is a solve');
        assert.deepEqual(shown('waiting', { inStudio: true }), { shown: false, tiles: false });
        assert.deepEqual(shown('waiting', { hidden: true }), { shown: true, tiles: false }, '"Hide": the header stays to show them again');
        assert.deepEqual(stripPlan({ state: state(), hall, screen: 'waiting', view }), { shown: false, tiles: false }, 'not allowed by the round');
        assert.deepEqual(stripPlan({ state: see, hall: { room: null }, screen: 'waiting', view }), { shown: false, tiles: false });

        // Stored as on while Live video is off (a round changed later): nobody's puzzle is on the air, so no strip
        for (const stored of [state({ video: false, seeEachOther: true }), listeningState({ seeEachOther: true })]) {
            for (const room of ['camera', 'screen']) {
                for (const screen of ['waiting', 'finished', 'after']) {
                    assert.deepEqual(stripPlan({ state: stored, hall: { room }, screen, view }), { shown: false, tiles: false }, `${room} ${screen}`);
                }
            }
        }

        // A second screen: by the round's clock and the finish taps
        const running = state({ seeEachOther: true, startedAtMs: START });
        const runningView = deriveView(running, START + MINUTE);
        assert.equal(stripPlan({ state: running, hall: { room: 'screen' }, screen: 'second_screen', view: runningView }).shown, false, 'still puzzling');
        const finished = state({ seeEachOther: true, startedAtMs: START, entry: { taps: 1 } });
        assert.equal(stripPlan({ state: finished, hall: { room: 'screen' }, screen: 'second_screen', view: runningView }).shown, true, 'finished');
        assert.equal(stripPlan({ state: see, hall: { room: 'screen' }, screen: 'second_screen', view }).shown, true, 'waiting');
    },

    'the host\'s voice gives way to the countdown beeps and the alarm'() {
        const running = deriveView(state({ startedAtMs: START }), START - 20_000);
        assert.equal(voiceVolume(running, START - 20_000), 1);
        assert.equal(voiceVolume(running, START - 3600), 1);
        assert.equal(voiceVolume(running, START - 3500), VOICE_DUCKED, 'before the first beep');
        assert.equal(voiceVolume(running, START), VOICE_DUCKED, 'GO');
        assert.equal(voiceVolume(running, START + 899), VOICE_DUCKED);
        assert.equal(voiceVolume(running, START + 900), 1);

        const limit = state({ startedAtMs: START });
        const endsAt = START + 30 * MINUTE;
        assert.equal(voiceVolume(deriveView(limit, endsAt + 100), endsAt + 100), VOICE_DUCKED, 'the alarm');
        assert.equal(voiceVolume(deriveView(limit, endsAt + 2500), endsAt + 2500), 1);
        const stopped = state({ startedAtMs: START, stoppedAtMs: START + MINUTE });
        assert.equal(voiceVolume(deriveView(stopped, START + MINUTE + 100), START + MINUTE + 100), 1, 'a stop has no alarm');
        assert.equal(voiceVolume(null, Number.NaN), 1);
    },

    'the quiet status line'() {
        assert.equal(videoStatus({ link: 'off' }), '');
        assert.equal(videoStatus({ link: 'connecting' }), 'connecting');
        assert.equal(videoStatus({ link: 'connected', quality: 'excellent' }), 'live');
        assert.equal(videoStatus({ link: 'connected', quality: 'poor' }), 'weak');
        assert.equal(videoStatus({ link: 'connected', quality: 'lost' }), 'weak');
        assert.equal(videoStatus({ link: 'reconnecting' }), 'retrying');
        assert.equal(videoStatus({ link: 'retrying' }), 'retrying');
        assert.equal(videoStatus({ link: 'unreachable' }), 'unreachable');
        assert.equal(videoStatus({ link: 'refused' }), 'off');
    },

    'an invitation learned from the heartbeat or the state is one invitation'() {
        const handled = new Set();
        let studio = studioReducer(null, { type: 'learned', inviteId: INVITE.toUpperCase(), source: 'heartbeat', atMs: 1000 }, handled);
        assert.deepEqual(studio, { inviteId: INVITE, phase: 'invited', learnedAtMs: 1000, expiresAtMs: 1000 + INVITE_ANSWER_MS, outcome: null, error: null });

        // The same invitation again from the heartbeat and the state: nothing changes (the window keeps its start)
        assert.equal(studioReducer(studio, { type: 'learned', inviteId: INVITE, source: 'heartbeat', atMs: 5000 }, handled), studio);
        assert.equal(studioReducer(studio, { type: 'learned', inviteId: INVITE, status: 'invited', source: 'state', atMs: 6000 }, handled), studio);

        // Only from the heartbeat (the data message was missed): the same invitation
        const fromBeat = studioReducer(null, { type: 'learned', inviteId: INVITE, source: 'heartbeat', atMs: 2000 }, new Set());
        assert.equal(fromBeat.phase, 'invited');

        // The window: 2 minutes from when the page heard of it
        assert.equal(studioReducer(studio, { type: 'tick', atMs: 1000 + INVITE_ANSWER_MS - 1 }, handled), studio);
        studio = studioReducer(studio, { type: 'tick', atMs: 1000 + INVITE_ANSWER_MS }, handled);
        assert.equal(studio.phase, 'over');
        assert.equal(studio.outcome, 'expired');
        assert.ok(handled.has(INVITE));
        assert.equal(studioReducer(studio, { type: 'tick', atMs: studio.overAtMs + OUTCOME_SHOWN_MS }, handled), null, 'forgotten after a while');

        // Never offered again, whatever a late hint says
        assert.equal(studioReducer(null, { type: 'learned', inviteId: INVITE, source: 'heartbeat', atMs: 999_999 }, handled), null);
        // A newer invitation is offered
        assert.equal(studioReducer(null, { type: 'learned', inviteId: OTHER_INVITE, source: 'heartbeat', atMs: 999_999 }, handled).inviteId, OTHER_INVITE);
        // Garbage
        assert.equal(studioReducer(null, { type: 'learned', inviteId: '', atMs: 1 }, new Set()), null);
        assert.equal(studioReducer(null, { type: 'nonsense', atMs: 1 }, new Set()), null);
    },

    'Join → answered → joining → on air → "Thank you" → back, never offered again'() {
        const handled = new Set();
        let studio = studioReducer(null, { type: 'learned', inviteId: INVITE, source: 'heartbeat', atMs: 0 }, handled);
        studio = studioReducer(studio, { type: 'join', atMs: 100 }, handled);
        assert.equal(studio.phase, 'answering');
        assert.equal(studioHoldsPhone(studio), false, 'the hall is left only once the answer is in');
        studio = studioReducer(studio, { type: 'answered', status: 'joined', atMs: 200 }, handled);
        assert.equal(studio.phase, 'joining');
        assert.equal(studioHoldsPhone(studio), true);
        assert.equal(studioWanted(studio), true);
        studio = studioReducer(studio, { type: 'connected', atMs: 400 }, handled);
        assert.equal(studio.phase, 'on_air');

        // A dropped connection is no end: the runtime tries again
        assert.equal(studioReducer(studio, { type: 'left', reason: 0, atMs: 500 }, handled), studio);
        assert.equal(studioReducer(studio, { type: 'left', reason: CLIENT_INITIATED, atMs: 500 }, handled), studio);

        // "Thank you": removed by the server
        studio = studioReducer(studio, { type: 'left', reason: PARTICIPANT_REMOVED, atMs: 60_000 }, handled);
        assert.equal(studio.phase, 'over');
        assert.equal(studio.outcome, 'thanks');
        assert.equal(studioHoldsPhone(studio), false, 'back to the hall');
        assert.ok(handled.has(INVITE));

        // The state saying ended while on air ends it too
        let viaState = studioReducer(null, { type: 'learned', inviteId: OTHER_INVITE, source: 'heartbeat', atMs: 0 }, new Set());
        viaState = { ...viaState, phase: 'on_air' };
        assert.equal(studioReducer(viaState, { type: 'learned', inviteId: OTHER_INVITE, status: 'ended', source: 'state', atMs: 1 }, new Set()).outcome, 'thanks');
    },

    '"Not now", and answers the server refuses'() {
        const handled = new Set();
        const fresh = () => studioReducer(null, { type: 'learned', inviteId: INVITE, source: 'heartbeat', atMs: 0 }, handled);

        let studio = studioReducer(fresh(), { type: 'decline', atMs: 1 }, handled);
        assert.equal(studio.phase, 'declining');
        assert.equal(studioReducer(studio, { type: 'answered', status: 'declined', atMs: 2 }, handled), null);
        assert.ok(handled.has(INVITE));

        const outcome = (code) => {
            handled.clear();
            const answering = studioReducer(fresh(), { type: 'join', atMs: 1 }, handled);

            return studioReducer(answering, { type: 'refused', code, atMs: 2 }, handled);
        };

        assert.equal(outcome('invite_expired').outcome, 'expired');
        assert.equal(outcome('invite_not_open').outcome, 'withdrawn');
        assert.equal(outcome('invite_not_found').outcome, 'withdrawn');
        assert.equal(outcome('video_unavailable').outcome, 'unavailable');
        assert.deepEqual([outcome('offline').phase, outcome('offline').error], ['invited', 'offline'], 'no connection: Join again');
        assert.deepEqual([outcome('failed').phase, outcome('failed').error], ['invited', 'failed']);

        // "Not now" refused (it had expired meanwhile): simply gone
        handled.clear();
        const declining = studioReducer(fresh(), { type: 'decline', atMs: 1 }, handled);
        assert.equal(studioReducer(declining, { type: 'refused', code: 'invite_expired', atMs: 2 }, handled), null);

        // The answer said something else than joined
        handled.clear();
        const answering = studioReducer(fresh(), { type: 'join', atMs: 1 }, handled);
        assert.equal(studioReducer(answering, { type: 'answered', status: 'expired', atMs: 2 }, handled).outcome, 'expired');
    },

    'a heartbeat without an open invitation withdraws it - unless it was sent before the page heard of it'() {
        const handled = new Set();
        const studio = studioReducer(null, { type: 'learned', inviteId: INVITE, source: 'heartbeat', atMs: 10_000 }, handled);

        assert.equal(studioReducer(studio, { type: 'cleared', sentAtMs: 9_000, atMs: 10_500 }, handled), studio, 'sent before the invitation');
        assert.equal(studioReducer(studio, { type: 'cleared', sentAtMs: 10_000 + INVITE_CLEAR_GRACE_MS - 1, atMs: 12_500 }, handled), studio);
        assert.equal(studioReducer(studio, { type: 'cleared', sentAtMs: 10_000 + INVITE_CLEAR_GRACE_MS, atMs: 12_500 }, handled).outcome, 'withdrawn');

        // Answered: a heartbeat without an open invitation is normal then
        const joining = { ...studio, phase: 'joining' };
        assert.equal(studioReducer(joining, { type: 'cleared', sentAtMs: 99_999, atMs: 99_999 }, handled), joining);

        // The state saying it ended before the answer
        assert.equal(studioReducer(studio, { type: 'learned', inviteId: INVITE, status: 'ended', source: 'state', atMs: 11_000 }, new Set()).outcome, 'withdrawn');
        assert.equal(studioReducer(studio, { type: 'learned', inviteId: INVITE, status: 'expired', source: 'state', atMs: 11_000 }, new Set()).outcome, 'expired');
    },

    'a reload on air waits for "Go back to the studio" - or hears that the studio moved on'() {
        const handled = new Set();
        const away = studioReducer(null, { type: 'learned', inviteId: INVITE, status: 'joined', source: 'state', atMs: 0 }, handled);
        assert.equal(away.phase, 'away');
        assert.equal(studioHoldsPhone(away), false);
        assert.equal(studioWanted(away), false, 'nothing goes out');
        assert.equal(studioReducer(away, { type: 'learned', inviteId: INVITE, status: 'joined', source: 'state', atMs: 9 }, handled), away);
        assert.equal(studioReducer(away, { type: 'cleared', sentAtMs: 99_999, atMs: 99_999 }, handled), away, 'no open invitation is normal then');

        // The webhook or a host ended it
        let studio = studioReducer(away, { type: 'return', atMs: 1 }, handled);
        assert.equal(studio.phase, 'joining');
        studio = studioReducer(studio, { type: 'refused_studio', code: 'studio_not_joined', atMs: 1 }, handled);
        assert.equal(studio.outcome, 'moved_on');
        assert.equal(studioReducer(away, { type: 'learned', inviteId: INVITE, status: 'ended', source: 'state', atMs: 2 }, new Set()).outcome, 'moved_on');
        assert.equal(studioReducer(away, { type: 'leave', atMs: 2 }, new Set()).outcome, 'left');
        assert.equal(studioReducer(away, { type: 'learned', inviteId: OTHER_INVITE, source: 'heartbeat', atMs: 3 }, new Set()).phase, 'invited', 'a newer one is offered');

        // A joined invitation the heartbeat mentions is no reason to join (only the state's word is)
        assert.equal(studioReducer(null, { type: 'learned', inviteId: OTHER_INVITE, status: 'joined', source: 'heartbeat', atMs: 0 }, new Set()), null);
        // Ended / expired / declined before the page heard of it: nothing to offer
        const seen = new Set();
        assert.equal(studioReducer(null, { type: 'learned', inviteId: OTHER_INVITE, status: 'ended', source: 'state', atMs: 0 }, seen), null);
        assert.ok(seen.has(OTHER_INVITE));
        // Video switched off on air
        assert.equal(studioReducer({ ...studio, phase: 'on_air', outcome: null }, { type: 'refused_studio', code: 'video_unavailable', atMs: 2 }, new Set()).outcome, 'unavailable');
    },

    'gone for too long: whichever way the page hears of it, it says so - once'() {
        const onAir = (phase = 'on_air') => ({ ...studioReducer(null, { type: 'learned', inviteId: INVITE, source: 'heartbeat', atMs: 0 }, new Set()), phase });
        const ended = { type: 'learned', inviteId: INVITE, status: 'ended', connectionLostAtMs: 1_000, source: 'state', atMs: 90_000 };

        // The state, its own key refused, taken out by the server
        assert.equal(studioReducer(onAir(), ended, new Set()).outcome, 'lost');
        assert.equal(studioReducer(onAir('joining'), ended, new Set()).outcome, 'lost');
        assert.equal(studioReducer(onAir('away'), ended, new Set()).outcome, 'lost');
        assert.equal(studioReducer(onAir(), { type: 'refused_studio', code: 'studio_connection_lost', atMs: 90_000 }, new Set()).outcome, 'lost');
        assert.equal(studioReducer(onAir(), { type: 'left', reason: PARTICIPANT_REMOVED, wasGone: true, atMs: 90_000 }, new Set()).outcome, 'lost');

        // Another way ended meanwhile: no second word about it
        const handled = new Set();
        const over = studioReducer(onAir(), ended, handled);
        assert.equal(studioReducer(over, { type: 'left', reason: PARTICIPANT_REMOVED, wasGone: true, atMs: 90_001 }, handled), over);
        assert.equal(studioReducer(null, ended, handled), null);

        // Opened again after it: said too - not when this device said so, nor long after, nor for any other end
        const back = studioReducer(null, ended, new Set());
        assert.deepEqual([back.phase, back.outcome], ['over', 'lost']);
        assert.equal(studioHoldsPhone(back), false);
        assert.equal(studioReducer(null, { ...ended, told: true }, new Set()), null);
        assert.equal(studioReducer(null, { ...ended, atMs: 1_000 + 31 * 60_000 }, new Set()), null);
        assert.equal(studioReducer(null, { ...ended, connectionLostAtMs: undefined }, new Set()), null);

        // Invited again: offered as ever
        assert.equal(studioReducer(back, { type: 'learned', inviteId: OTHER_INVITE, source: 'heartbeat', atMs: 90_002 }, new Set()).phase, 'invited');
    },

    '"Leave the studio", and the end when the phone can not be in it any more'() {
        const handled = new Set();
        let studio = { ...studioReducer(null, { type: 'learned', inviteId: INVITE, source: 'heartbeat', atMs: 0 }, handled), phase: 'on_air' };
        studio = studioReducer(studio, { type: 'leave', atMs: 1 }, handled);
        assert.equal(studio.phase, 'leaving');
        assert.equal(studioHoldsPhone(studio), true, 'not in the hall before the studio is left');
        assert.equal(studioWanted(studio), false);
        studio = studioReducer(studio, { type: 'left', reason: CLIENT_INITIATED, atMs: 2 }, handled);
        assert.equal(studio.outcome, 'left');

        const onAir = { ...studioReducer(null, { type: 'learned', inviteId: OTHER_INVITE, source: 'heartbeat', atMs: 0 }, new Set()), phase: 'on_air' };
        assert.equal(studioReducer(onAir, { type: 'stop', outcome: 'unavailable', atMs: 5 }, new Set()).outcome, 'unavailable');
        assert.equal(studioReducer(null, { type: 'stop', atMs: 5 }, new Set()), null);

        // Another invitation while on air: the one in hand goes on
        assert.equal(studioReducer(onAir, { type: 'learned', inviteId: INVITE.replace('1', '9'), source: 'heartbeat', atMs: 6 }, new Set()), onAir);
    },

    'what the page shows of the invitation'() {
        const studio = studioReducer(null, { type: 'learned', inviteId: INVITE, source: 'heartbeat', atMs: 0 }, new Set());
        const shown = (screen, cameraDevice = true, at = 15_000, s = studio) => studioView(s, { cameraDevice, screen, serverNowMs: at });

        assert.deepEqual(shown('finished'), { prompt: true, back: false, secondsLeft: 105, busy: false, panel: null, outcome: null, elsewhere: false, error: null });
        assert.equal(shown('after').prompt, true);
        assert.equal(shown('waiting').prompt, true);
        assert.equal(shown('timeup').prompt, true);
        assert.equal(shown('running').prompt, false, 'never during the solve - it waits for the finish');
        assert.equal(shown('countdown').prompt, false);
        assert.deepEqual(shown('second_screen', false), { prompt: false, back: false, secondsLeft: 0, busy: false, panel: null, outcome: null, elsewhere: true, error: null });
        assert.equal(shown('finished', true, 15_000, { ...studio, phase: 'answering' }).busy, true);
        assert.equal(shown('finished', true, 15_000, { ...studio, phase: 'joining' }).panel, 'joining');
        assert.equal(shown('finished', true, 15_000, { ...studio, phase: 'on_air' }).panel, 'on_air');
        assert.equal(shown('finished', true, 15_000, { ...studio, phase: 'over', outcome: 'thanks' }).outcome, 'thanks');
        assert.equal(shown('finished', true, INVITE_ANSWER_MS + 5000).secondsLeft, 0);
        const away = { ...studio, phase: 'away' };
        assert.deepEqual(['finished', 'waiting', 'after', 'running'].map((screen) => shown(screen, true, 15_000, away).back), [true, true, true, false]);
        assert.equal(shown('finished', false, 15_000, away).back, false, 'the camera device only');
        assert.equal(studioView(null, { cameraDevice: true, screen: 'finished', serverNowMs: 0 }).prompt, false);
        assert.equal(formatSecondsLeft(105), '1:45');
        assert.equal(formatSecondsLeft(9), '0:09');
        assert.equal(formatSecondsLeft(-3), '0:00');
    },

    'a second screen is offered only to a device that is not the camera device, while the video is on'() {
        const offered = (overrides) => secondScreenOffered({ available: true, state: state(), screen: 'checklist', otherDeviceActive: true, ...overrides });

        assert.equal(offered({}), true);
        assert.equal(offered({ otherDeviceActive: false }), false, 'nobody else holds the link');
        assert.equal(offered({ screen: 'taken_over', otherDeviceActive: false }), true);
        assert.equal(offered({ screen: 'waiting' }), false, 'the camera device itself');
        assert.equal(offered({ state: state({ video: false }) }), false);
        assert.equal(offered({ available: false }), false);
        assert.equal(offered({ preview: true }), false);
        assert.equal(offered({ state: state({ entry: null }) }), false);

        // The screen: whatever the progress, the round's clock to its end - after the not-entered and dead-link checks
        assert.ok(SCREENS.includes('second_screen'));
        const s = state({ startedAtMs: START });
        const view = deriveView(s, START + MINUTE);
        const progress = { ready: true, finishes: [], pieces: null };
        assert.equal(screenFor({ state: s, view, consent: false, progress, secondScreen: true }), 'second_screen');
        assert.equal(screenFor({ state: s, view, consent: true, progress, takenOver: true, secondScreen: true }), 'second_screen');
        assert.equal(screenFor({ state: state({ entry: null }), view, consent: true, progress, secondScreen: true }), 'not_entered');
        assert.equal(screenFor({ state: s, view, consent: true, progress, linkDead: true, secondScreen: true }), 'dead_link');
        assert.equal(screenFor({ state: s, view, consent: true, progress }), 'running', 'unchanged without it');
    },

    'the device remembers the second screen and the hidden strip'() {
        const storage = memoryStorage();
        assert.equal(loadSecondScreen(storage, PARTICIPANT), false);
        saveSecondScreen(storage, PARTICIPANT, true);
        assert.equal(loadSecondScreen(storage, PARTICIPANT), true);
        assert.equal(loadSecondScreen(storage, OTHER), false, 'per participant');
        saveSecondScreen(storage, PARTICIPANT, false);
        assert.equal(loadSecondScreen(storage, PARTICIPANT), false);

        assert.equal(loadStripHidden(storage), false);
        saveStripHidden(storage, true);
        assert.equal(loadStripHidden(storage), true);
        saveStripHidden(storage, false);
        assert.equal(loadStripHidden(storage), false);

        const broken = { getItem() { throw new Error('blocked'); }, setItem() { throw new Error('blocked'); }, removeItem() { throw new Error('blocked'); } };
        assert.equal(loadSecondScreen(broken, PARTICIPANT), false);
        assert.equal(saveSecondScreen(broken, PARTICIPANT, true), false);
        assert.equal(loadStripHidden(null), false);
    },

    'the hall\'s people: the moderators and their open microphones, the others\' cameras, never a second screen'() {
        const people = hallPeople([
            participantCamera(OTHER, 'Zoe'),
            { identity: `p:${PARTICIPANT}:screen`, name: 'Me', kind: 'screen', id: PARTICIPANT, camera: null, microphone: null },
            participantCamera('018d0050-0000-0000-0000-000000000204', 'Anna'),
            { identity: 'p:018d0050-0000-0000-0000-000000000205', name: 'No camera', kind: 'participant', camera: null, microphone: null },
            moderator({ microphone: remotePublication('mic', { muted: false }) }),
            { identity: 's:abc', kind: 'spectator', camera: null, microphone: null },
        ]);

        assert.deepEqual(people.cameras.map((entry) => entry.name), ['Anna', 'Zoe']);
        assert.equal(people.moderators.length, 1);
        assert.deepEqual(hallPeople(null), { moderators: [], cameras: [], allCameras: [], voices: [], unvouched: [] });
        // The strip keeps its 24, the lounge's tiles (F2) pick from every camera
        const crowd = hallPeople(Array.from({ length: STRIP_MAX + 6 }, (_, i) => participantCamera(`018d0050-0000-0000-0000-0000000005${String(i).padStart(2, '0')}`, `N${String(i).padStart(2, '0')}`)));
        assert.equal(crowd.cameras.length, STRIP_MAX);
        assert.equal(crowd.allCameras.length, STRIP_MAX + 6);
        // A second screen: the player's own camera is not one of the others
        assert.deepEqual(hallPeople([{ ...participantCamera(PARTICIPANT, 'Me'), own: true }, participantCamera(OTHER, 'Zoe')]).cameras.map((entry) => entry.name), ['Zoe']);
        // Met only by a voice or a lounge camera - maybe solving another round: never on the strip, the lounge may pick it
        // (its own answer decides, read by read); a camera only the lounge's list names (no id yet) neither
        const met = hallPeople([
            participantCamera(OTHER, 'Zoe'),
            participantCamera('018d0050-0000-0000-0000-000000000204', 'Eve of another round', { strip: false }),
            { identity: '7731', name: '', kind: 'participant', id: null, listed: true, camera: remotePublication('cam-7731'), microphone: null, screen: null },
        ]);
        assert.deepEqual(met.cameras.map((entry) => entry.name), ['Zoe']);
        assert.deepEqual(met.allCameras.map((entry) => entry.identity).sort(), ['7731', `p:${OTHER}`, 'p:018d0050-0000-0000-0000-000000000204'].sort());
    },

    'the strip: somebody who solved ahead (no video id in the answer, so nobody the page knows) is drawn exactly as somebody whose camera is off'() {
        const off = { identity: `p:${PARTICIPANT}`, name: 'Bob', kind: 'participant', id: PARTICIPANT, strip: true, camera: null, microphone: null };
        const ahead = { identity: '7731', name: '', kind: 'participant', id: null, listed: false, camera: remotePublication('cam-7731'), microphone: null, screen: null };
        const talking = { ...off, camera: null, microphone: remotePublication('mic', { muted: false }) };
        const strip = (entry) => hallPeople([participantCamera(OTHER, 'Zoe'), ...(entry === null ? [] : [entry])]).cameras.map(({ name }) => name);
        assert.deepEqual(strip(off), ['Zoe']);
        assert.deepEqual(strip(ahead), strip(off));
        assert.deepEqual(strip(null), strip(off));
        assert.deepEqual(strip(talking), strip(off), 'heard in the lounge: a voice, no picture');
    },

    async 'no names yet or the read fails with none known: "Names are loading", never "0 other participants"'() {
        const { video } = runtime();
        let state = 'loading';
        video.people = { state: () => state };
        assert.equal(video.snapshot().namesLoading, true);
        state = 'failing';
        assert.equal(video.snapshot().namesLoading, true);
        state = 'ready';
        assert.equal(video.snapshot().namesLoading, false);
        video.people = null;
        assert.equal(video.snapshot().namesLoading, false);
    },

    'the API asks for video tokens and answers invitations at their URLs'() {
        const requests = [];
        const api = createCompeteApi({
            urls: { state: '/s', videoToken: '/api/compete/T/video-token', studioAnswer: `/api/compete/T/studio-invites/${STUDIO_INVITE_PLACEHOLDER}` },
            fetch: async (url, init) => {
                requests.push({ url, init });

                return { ok: true, status: 200, headers: { get: () => 'application/json' }, json: async () => ({ serverNowMs: 1, provider: 'realtimekit', token: 't' }) };
            },
        });

        return (async () => {
            await api.videoToken({ deviceId: 'D', room: 'hall', role: 'camera' });
            await api.studioAnswer({ inviteId: INVITE, answer: 'join' });
            assert.equal(requests[0].url, '/api/compete/T/video-token');
            assert.deepEqual(JSON.parse(requests[0].init.body), { deviceId: 'D', room: 'hall', role: 'camera' });
            assert.equal(requests[0].init.credentials, 'omit');
            assert.equal(requests[1].url, `/api/compete/T/studio-invites/${INVITE}`);
            assert.deepEqual(JSON.parse(requests[1].init.body), { answer: 'join' });

            // No video parts / a broken id: nothing is sent
            const without = createCompeteApi({ urls: { state: '/s' }, fetch: async () => { throw new Error('must not be called'); } });
            assert.deepEqual(await without.videoToken({ deviceId: 'D', room: 'hall', role: 'camera' }), { kind: 'offline' });
            assert.deepEqual(await api.studioAnswer({ inviteId: '../x', answer: 'join' }), { kind: 'offline' });
            assert.equal(requests.length, 2);
        })();
    },

    // ---- the runtime against fake rooms

    async 'the camera device joins the hall and publishes the page\'s very camera track - never stopping it'() {
        const { video, rooms, server, events } = runtime();
        const camera = new FakeTrack('video');

        video.apply({ ...HALL_CAMERA, camera });
        await settle();

        assert.deepEqual(server.requests, [{ room: 'hall', role: 'camera' }]);
        const [session] = rooms.sessions;
        assert.equal(session.options.puzzleCamera, true, 'one of up to 150: the smaller bitrate');
        assert.deepEqual(session.options.connectOptions, { autoSubscribe: false }, 'nothing received by itself');
        assert.equal(session.options.provider, 'realtimekit');
        assert.deepEqual(session.published(), [{ track: camera, source: 'camera' }]);
        assert.equal(camera.stops, 0);
        assert.equal(video.snapshot().hall, 'connected');
        assert.equal(video.snapshot().publishing, true);
        assert.ok(events.changes > 0);

        // The same plan again: nothing happens
        const calls = session.calls.length;
        video.apply({ ...HALL_CAMERA, camera });
        await settle();
        assert.equal(session.calls.length, calls);
        assert.equal(rooms.sessions.length, 1);
    },

    async 'Switch camera during the round: the publication waits for the other camera and gets its track - never unpublished, never published anew'() {
        const { video, rooms } = runtime();
        const front = new FakeTrack('video');
        const back = new FakeTrack('video');

        video.apply({ ...HALL_CAMERA, camera: front });
        await settle();
        const [session] = rooms.sessions;
        const calls = session.calls.length;

        // The page's camera is opening (camera.js has no track while it does)
        video.apply({ ...HALL_CAMERA, camera: null, publish: false, holdCamera: true });
        await settle();
        assert.deepEqual(session.calls.slice(calls), [], 'the hosts\' tile stays');
        assert.equal(video.snapshot().publishing, true);

        video.apply({ ...HALL_CAMERA, camera: back, holdCamera: true });
        await settle();
        assert.deepEqual(session.calls.slice(calls), [['replaceTrack', front, back]]);
        video.apply({ ...HALL_CAMERA, camera: back, holdCamera: false });
        await settle();
        assert.deepEqual(session.calls.slice(calls), [['replaceTrack', front, back]]);

        // No camera came at all: once the switch is over, the publication goes
        video.apply({ ...HALL_CAMERA, camera: null, publish: false, holdCamera: true });
        await settle();
        video.apply({ ...HALL_CAMERA, camera: null, publish: false, holdCamera: false });
        await settle();
        assert.deepEqual(session.calls.at(-1), ['unpublish', back]);
        assert.equal(rooms.sessions.length, 1);
        assert.equal(front.stops + back.stops, 0);
    },

    async 'another lens is the same publication with the new track; a camera off is unpublished'() {
        const { video, rooms } = runtime();
        const front = new FakeTrack('video');
        const back = new FakeTrack('video');

        video.apply({ ...HALL_CAMERA, camera: front });
        await settle();
        video.apply({ ...HALL_CAMERA, camera: back });
        await settle();
        const [session] = rooms.sessions;
        assert.deepEqual(session.calls.find(([name]) => name === 'replaceTrack'), ['replaceTrack', front, back]);

        video.apply({ ...HALL_CAMERA, camera: back, publish: false });
        await settle();
        assert.deepEqual(session.calls.at(-1), ['unpublish', back]);
        assert.equal(session.left, false, 'still in the hall: the host\'s voice');
        assert.equal(front.stops + back.stops, 0);

        // An ended track is not published
        const ended = new FakeTrack('video');
        ended.readyState = 'ended';
        video.apply({ ...HALL_CAMERA, camera: ended });
        await settle();
        assert.equal(session.published().length, 1);
    },

    async 'the camera moves to the other device of a pairing: this one watches and publishes nothing - until it films again'() {
        const { video, rooms, server } = runtime();
        const camera = new FakeTrack('video');
        const plan = (secondScreen) => {
            const hall = hallPlan({
                available: true,
                state: state({ startedAtMs: START }),
                screen: 'running',
                view: deriveView(state({ startedAtMs: START }), START + MINUTE),
                serverNowMs: START + MINUTE,
                ready: true,
                cameraLive: true,
                secondScreen,
            });
            video.apply({ ...HALL_CAMERA, hall: hall.room, publish: hall.publish, camera });
        };

        plan(false);
        await settle();
        plan(true);
        await settle();
        plan(false);
        await settle();

        assert.deepEqual(server.requests.map(({ role }) => role), ['camera', 'screen', 'camera'], 'one key each, never two rooms at once');
        assert.deepEqual(rooms.sessions.map((session) => session.published().length), [1, 0, 1]);
        assert.deepEqual(rooms.sessions.map((session) => session.left), [true, true, false]);
    },

    async 'a takeover leaves the hall - the camera stays live'() {
        const { video, rooms } = runtime();
        const camera = new FakeTrack();
        video.apply({ ...HALL_CAMERA, camera });
        await settle();
        video.apply({ ...HALL_CAMERA, camera, hall: null, publish: false });
        await settle();
        const [session] = rooms.sessions;
        assert.equal(session.left, true);
        assert.equal(camera.stops, 0);
        assert.equal(camera.readyState, 'live');
        assert.equal(video.snapshot().hall, 'off');
    },

    async 'a refusal is not tried again - except a claim still on its way'() {
        const refusing = runtime({ answers: { hall: { kind: 'client', status: 409, data: { error: 'video_unavailable' } } } });
        refusing.video.apply({ ...HALL_CAMERA, camera: new FakeTrack() });
        await settle();
        await refusing.timers.advance(120_000);
        assert.equal(refusing.server.requests.length, 1);
        assert.equal(refusing.video.snapshot().hall, 'refused');
        assert.equal(refusing.rooms.sessions.length, 0);

        // "I'm ready" a moment ago: the server may not know this device yet
        let asked = 0;
        const claim = runtime({ answers: { hall: () => (++asked < 3 ? { kind: 'client', status: 409, data: { error: 'not_active_device' } } : { kind: 'ok', data: { provider: 'realtimekit', token: 't' } }) } });
        claim.video.apply({ ...HALL_CAMERA, camera: new FakeTrack() });
        await settle();
        assert.equal(claim.video.snapshot().hall, 'retrying');
        await claim.timers.advance(RETRY_MS[0] * 1.2);
        await claim.timers.advance(RETRY_MS[1] * 1.2);
        assert.equal(asked, 3);
        assert.equal(claim.video.snapshot().hall, 'connected');
    },

    async 'the video server not reachable or dropped: tried again with growing waits'() {
        const { video, rooms, timers } = runtime({ failFirst: 2 });
        const camera = new FakeTrack();
        video.apply({ ...HALL_CAMERA, camera });
        await settle();
        assert.equal(video.snapshot().hall, 'retrying');
        assert.deepEqual(timers.pending(), [RETRY_MS[0]]);
        await timers.advance(RETRY_MS[0]);
        assert.deepEqual(timers.pending(), [RETRY_MS[1]], 'the second wait is longer');
        await timers.advance(RETRY_MS[1]);
        assert.equal(video.snapshot().hall, 'connected');
        assert.equal(rooms.sessions.length, 1);

        // A drop right after two failures: the waits go on growing (a connection that held a minute starts them over)
        rooms.sessions[0].disconnect(0);
        await settle();
        assert.equal(video.snapshot().hall, 'retrying');
        assert.equal(video.snapshot().publishing, false);
        assert.deepEqual(timers.pending(), [RETRY_MS[2]]);
        await timers.advance(RETRY_MS[2]);
        assert.equal(rooms.sessions.length, 2);
        assert.deepEqual(rooms.sessions[1].published(), [{ track: camera, source: 'camera' }], 'the same track again');

        assert.equal(camera.stops, 0);
    },

    async 'the host\'s voice is received and played, lowered around the beeps, "speaking" while open'() {
        const { video, rooms, containers } = runtime();
        video.apply({ ...HALL_CAMERA, camera: new FakeTrack() });
        await settle();
        const [session] = rooms.sessions;
        const microphone = remotePublication('mic-host', { muted: true });
        session.setList([moderator({ microphone })]);
        await settle();

        assert.equal(microphone.isDesired, true, 'subscribed');
        assert.deepEqual(session.calls.filter(([name]) => name === 'attach'), [['attach', 'mic-host', 'AUDIO']]);
        assert.equal(containers.audio.children.length, 1);
        assert.deepEqual(video.snapshot().speaking, [], 'push-to-talk not held');

        microphone.isMuted = false;
        session.setList([moderator({ microphone })]);
        assert.deepEqual(video.snapshot().speaking, ['Hannah Host']);
        assert.equal(session.calls.filter(([name]) => name === 'attach').length, 1, 'attached once');

        video.apply({ ...HALL_CAMERA, camera: video.plan.camera, voiceVolume: VOICE_DUCKED });
        await settle();
        assert.equal(microphone.track.volume, VOICE_DUCKED);
        video.apply({ ...HALL_CAMERA, camera: video.plan.camera, voiceVolume: 1 });
        await settle();
        assert.equal(microphone.track.volume, 1);

        // The host leaves: the sound goes
        session.setList([]);
        assert.equal(containers.audio.children.length, 0);
        assert.deepEqual(session.calls.at(-1), ['detach', 'mic-host']);
    },

    async 'the others\' cameras at the 180p layer while the strip shows them - none otherwise'() {
        const { video, rooms, containers } = runtime();
        const camera = new FakeTrack();
        video.apply({ ...HALL_CAMERA, camera });
        await settle();
        const [session] = rooms.sessions;
        const zoe = participantCamera(OTHER, 'Zoe');
        session.setList([zoe, moderator()]);
        assert.equal(zoe.camera.isDesired, false, 'not while the strip is hidden');
        // Whom the page would show is looked up at once, everybody else later (live_session.js)
        const { showsCameras } = session.options;
        const looked = () => session.calls.filter(([name]) => name === 'lookAgain').length;
        assert.deepEqual([showsCameras(), looked()], [false, 0]);

        video.apply({ ...HALL_CAMERA, camera, strip: true });
        await settle();
        assert.deepEqual([showsCameras(), looked()], [true, 1]);
        session.setList(Array.from({ length: STRIP_MAX }, (_, i) => participantCamera(`many-${i}`, `No ${i}`)));
        assert.equal(showsCameras(), false, 'the strip is full');
        session.setList([zoe, moderator()]);
        assert.equal(zoe.camera.isDesired, true);
        assert.deepEqual(zoe.camera.dimensions, STRIP_LAYER);
        assert.equal(containers.strip.children.length, 1);
        assert.equal(containers.strip.children[0].children[1].textContent, 'Zoe');
        assert.equal(video.snapshot().strip, 1);
        assert.equal(video.snapshot().cameras, 1);

        video.apply({ ...HALL_CAMERA, camera, strip: false });
        await settle();
        assert.equal(zoe.camera.isDesired, false);
        assert.equal(containers.strip.children.length, 0);
        assert.equal(video.snapshot().cameras, 1, 'still counted for the header');
    },

    async 'a second screen joins as a screen, publishes nothing, gets the host\'s camera'() {
        const { video, rooms, server, containers } = runtime();
        video.apply({ hall: 'screen', publish: false, camera: null, strip: false, hostVideo: true, studio: false, voiceVolume: 1 });
        await settle();
        assert.deepEqual(server.requests, [{ room: 'hall', role: 'screen' }]);
        const [session] = rooms.sessions;
        const hostCamera = remotePublication('cam-host');
        session.setList([moderator({ camera: hostCamera })]);
        assert.equal(hostCamera.isDesired, true);
        assert.equal(containers.host.children.length, 1);
        assert.equal(video.snapshot().hostTiles, 1);
        assert.deepEqual(session.published(), []);
    },

    async 'the stage: the hosts\' camera and screen in the stage\'s own box, Off air silences them at once, a box left takes its tiles along'() {
        const { video, rooms, containers } = runtime();
        video.apply({ ...HALL_CAMERA, camera: new FakeTrack() });
        await settle();
        const [session] = rooms.sessions;
        // RealtimeKit: a host is `h:{random}` in the day's hall (venue-parts.md §3)
        const identity = 'h:stagehost0001';
        const camera = remotePublication('cam-stage');
        const screen = remotePublication('screen-stage');
        const microphone = remotePublication('mic-stage', { muted: false });
        const host = { ...moderator({ microphone, camera }), identity, screen };
        const box = new FakeElement('div');
        session.setList([host]);
        assert.equal(camera.isDesired, false, 'no stage: the host\'s camera is not received on a camera phone');

        video.stage({ cameras: [identity], screen: identity, live: true, container: box });
        await settle();
        assert.equal(camera.isDesired, true);
        assert.equal(screen.isDesired, true);
        assert.equal(microphone.isDesired, true);
        assert.deepEqual(box.children.map((tile) => tile.attributes['data-tile']).sort(), [`${identity}:stage-camera`, `${identity}:stage-screen`]);
        assert.equal(containers.host.children.length, 0, 'only in the stage\'s box');

        // Off air: nobody hears the stage's host, no picture
        video.stage({ cameras: [], screen: null, live: false, container: box });
        await settle();
        assert.equal(microphone.isDesired, false, 'silent at once');
        assert.equal(camera.isDesired, false);
        assert.equal(screen.isDesired, false);
        assert.equal(box.children.length, 0);

        // On air again, then the panel goes: its tiles go with it
        video.stage({ cameras: [identity], screen: null, live: true, container: box });
        await settle();
        assert.equal(microphone.isDesired, true);
        assert.equal(box.children.length, 1);
        video.stage({});
        await settle();
        assert.equal(box.children.length, 0);
        assert.equal(camera.isDesired, false);
    },

    async 'people on the stage: a guest\'s camera only while the stage lists it, never on a page without a stage (solving)'() {
        const { video, rooms } = runtime();
        video.apply({ ...HALL_CAMERA, camera: new FakeTrack() });
        await settle();
        const [session] = rooms.sessions;
        const identity = 'h:stagehost0001';
        const host = { ...moderator({ camera: remotePublication('cam-stage') }), identity };
        // Not on this page's strip (a camera phone, "see each other" off): the stage alone may show them
        const guest = participantCamera(OTHER, 'Zoe', { strip: false });
        const box = new FakeElement('div');
        session.setList([host, guest]);
        await settle();
        assert.equal(guest.camera.isDesired, false, 'nobody on the stage: not received');

        video.stage({ cameras: [identity, guest.identity], screen: null, live: true, container: box });
        await settle();
        assert.equal(guest.camera.isDesired, true);
        assert.deepEqual(guest.camera.dimensions, SPOTLIGHT_LAYER);
        assert.deepEqual(box.children.map((tile) => tile.attributes['data-tile']).sort(), [`${identity}:stage-camera`, `${guest.identity}:stage-camera`].sort());

        // The server drops the guest (they start solving, Thank you, a block): let go, not only hidden
        video.stage({ cameras: [identity], screen: null, live: true, container: box });
        await settle();
        assert.equal(guest.camera.isDesired, false);
        assert.deepEqual(box.children.map((tile) => tile.attributes['data-tile']), [`${identity}:stage-camera`]);

        // This page solves: the stage panel hands no stage at all - nothing of the guest, whatever the room holds
        video.stage({ cameras: [identity, guest.identity], screen: null, live: true, container: box });
        await settle();
        video.stage({});
        await settle();
        assert.equal(guest.camera.isDesired, false);
        assert.equal(box.children.length, 0);
    },

    async 'the stage: two hosts\' tiles stand in the stage\'s order whenever made, the one who speaks has the ring - by their call too, never muted or off air'() {
        const followed = [];
        let speaking = new Set();
        let tell = null;
        const { video, rooms } = runtime({
            createVoiceActivity: (onSpeaking) => {
                tell = onSpeaking;

                return { follow: (list) => followed.push(list.map(({ key, track }) => [key, track.id])), speaking: () => speaking, stop: () => followed.push('stopped') };
            },
        });
        video.apply({ ...HALL_CAMERA, camera: new FakeTrack() });
        await settle();
        const [session] = rooms.sessions;
        const voice = (sid, muted = false) => {
            const publication = remotePublication(sid, { muted });
            publication.track.mediaStreamTrack = { id: sid };

            return publication;
        };
        const anna = { ...moderator({ microphone: voice('mic-anna'), camera: remotePublication('cam-anna') }), identity: 'h:aaaa0001', name: 'Anna' };
        const ben = { ...moderator({ microphone: voice('mic-ben', true), camera: remotePublication('cam-ben') }), identity: 'h:bbbb0002', name: 'Ben' };
        // Ben also talks from the control room: his call is heard, marked on his stage tile
        const benCall = { ...moderator({ microphone: voice('mic-ben-call') }), identity: 'h:bbbb0002call', name: 'Ben' };
        const box = new FakeElement('div');
        // Ben's tile is made first, Anna's later: the layout's order wins all the same
        session.setList([ben]);
        video.stage({ cameras: ['h:aaaa0001', 'h:bbbb0002'], screen: null, live: true, container: box });
        await settle();
        session.setList([anna, ben, benCall]);
        await settle();
        const tileOf = (identity) => box.children.find((tile) => tile.attributes['data-tile'] === `${identity}:stage-camera`);
        assert.deepEqual([tileOf('h:aaaa0001').style.order, tileOf('h:bbbb0002').style.order], ['0', '1']);
        assert.deepEqual(followed.at(-1), [['h:aaaa0001', 'mic-anna'], ['h:bbbb0002', 'mic-ben-call']], 'Ben\'s muted stage microphone is nobody; his call is his tile');

        speaking = new Set(['h:bbbb0002']);
        tell(speaking);
        assert.deepEqual([tileOf('h:aaaa0001').classList.contains('is-speaking'), tileOf('h:bbbb0002').classList.contains('is-speaking')], [false, true]);
        speaking = new Set(['h:aaaa0001']);
        tell(speaking);
        assert.deepEqual([tileOf('h:aaaa0001').classList.contains('is-speaking'), tileOf('h:bbbb0002').classList.contains('is-speaking')], [true, false]);

        // Off air: the stage's voices are not played - only the call is measured, and it has no tile now
        video.stage({ cameras: [], screen: null, live: false, container: box });
        await settle();
        assert.deepEqual(followed.at(-1), [['h:bbbb0002', 'mic-ben-call']], 'the words "Ben is talking" go on');
        await video.close();
        assert.equal(followed.at(-1), 'stopped');
    },

    async 'whose voice is loud: a guest of the stage by their id, the lounge\'s only for whoever asked - never in the words about the hosts'() {
        const followed = [];
        let loud = new Set();
        let tell = null;
        const { video, rooms } = runtime({
            createVoiceActivity: (onSpeaking) => {
                tell = onSpeaking;

                return { follow: (list) => followed.push(list.map(({ key }) => key)), speaking: () => loud, stop: () => {} };
            },
        });
        video.apply({ ...HALL_CAMERA, camera: new FakeTrack() });
        await settle();
        const person = (id) => {
            const microphone = remotePublication(`mic-${id}`);
            microphone.track.mediaStreamTrack = { id };

            return { ...participantCamera(id, id, { strip: false }), camera: null, microphone };
        };
        rooms.sessions[0].setList([person('nora'), person('ola')]);
        video.stage({ cameras: [], screen: null, live: true, container: new FakeElement('div'), voices: ['p:nora'] });
        video.lounge({ voices: ['p:ola'], hear: true, speak: false });
        await settle();
        assert.deepEqual(followed.at(-1), ['p:nora'], 'nobody asked for the lounge: not measured');

        const told = [];
        const off = video.onVoices(({ stage, lounge }) => told.push([[...stage], lounge.map(({ id }) => id)]), { lounge: true });
        assert.deepEqual(told, [[[], []]], 'told at once');
        assert.equal(followed.at(-1).length, 2);
        loud = new Set(followed.at(-1));
        tell(loud);
        assert.deepEqual(told.at(-1), [['p:nora'], ['ola']]);
        assert.deepEqual(video.snapshot().talking, ['nora'], 'the lounge is not the stage');
        tell(loud);
        assert.equal(told.length, 2, 'only a change is told');
        off();
        assert.deepEqual(followed.at(-1), ['p:nora']);
        await video.close();
    },

    async 'the stage and the lounge on one page: a host both show stays on the stage - large - when their tile in the lounge goes or is small'() {
        const { video, rooms } = runtime();
        video.apply({ ...HALL_CAMERA, camera: new FakeTrack() });
        await settle();
        const [session] = rooms.sessions;
        const identity = 'h:stagehost0001';
        const camera = remotePublication('cam-stage');
        const host = { ...moderator({ camera }), identity };
        const box = new FakeElement('div');
        const tile = { key: 'host:1', identity, element: new FakeElement('video'), high: false };
        session.setList([host]);

        // First the lounge's Speaker view, a small tile - then the host goes on the stage
        video.lounge({ cameras: ['h:*'], tiles: [tile] });
        assert.deepEqual([camera.isDesired, camera.dimensions], [true, STRIP_LAYER]);
        video.lounge({});
        video.stage({ cameras: [identity], screen: null, live: true, container: box });
        assert.deepEqual([camera.dimensions, box.children.length], [SPOTLIGHT_LAYER, 1], 'the small tile is gone, its size is not kept');
        video.lounge({ cameras: ['h:*'], tiles: [tile] });
        session.setList([{ ...host }]);
        assert.deepEqual(camera.dimensions, SPOTLIGHT_LAYER, 'the small tile does not make it small again');

        // Another view of the lounge, the lounge gone: no tile of theirs there
        for (const lounge of [{ cameras: ['h:*'], tiles: [] }, {}]) {
            video.lounge({ cameras: ['h:*'], tiles: [tile] });
            video.lounge(lounge);
            assert.deepEqual([camera.isDesired, box.children.length, camera.dimensions], [true, 1, SPOTLIGHT_LAYER]);
        }

        // Off the stage: received for nobody
        video.stage({});
        assert.equal(camera.isDesired, false);
    },

    async 'the stage\'s Live scene: exactly the puzzle cameras it shows, small layer, in its own box, a few at a time - none without the stage, none left behind'() {
        const { video, rooms, timers } = runtime();
        video.apply({ ...HALL_CAMERA, camera: new FakeTrack(), publish: false });
        await settle();
        const [session] = rooms.sessions;
        const ids = Array.from({ length: 6 }, (_, i) => `018d0060-0000-0000-0000-0000000004${String(i).padStart(2, '0')}`);
        const people = ids.map((id, i) => participantCamera(id, `P${i}`, { strip: false }));
        session.setList([moderator(), ...people]);
        await settle();
        const received = () => people.map((person) => person.camera.isDesired);
        const box = new FakeElement('div');
        const puzzleBox = new FakeElement('div');

        // Somebody solving: no stage panel, so no box - whatever a call says, no puzzle camera is received
        video.stage({ cameras: [], screen: null, live: true, container: null, puzzles: ids.map((id) => `p:${id}`), puzzleContainer: puzzleBox });
        await settle();
        assert.ok(received().every((value) => value === false), 'no stage box: nothing received');
        assert.equal(puzzleBox.children.length, 0);

        // A finisher's Live scene: four of the six, the first LOUNGE_NEW_TILES_PER_STEP at once, the rest a step later
        video.stage({ cameras: [], screen: null, live: true, container: box, puzzles: ids.slice(0, 5).map((id) => `p:${id}`), puzzleContainer: puzzleBox });
        await settle();
        assert.equal(received().filter(Boolean).length, LOUNGE_NEW_TILES_PER_STEP, 'never all at once');
        await timers.advance(LOUNGE_TILE_STEP_MS);
        await settle();
        assert.deepEqual(received(), [true, true, true, true, true, false], 'exactly the ones shown');
        assert.ok(people.slice(0, 5).every((person) => person.camera.dimensions === STRIP_LAYER), 'the small layer (180p)');
        assert.deepEqual(puzzleBox.children.map((tile) => tile.attributes['data-tile']), ids.slice(0, 5).map((id) => `p:${id}:stage-puzzle`));
        assert.equal(box.children.length, 0, 'not in the hosts\' box');

        // Somebody finished: they leave the grid and are let go at once
        video.stage({ cameras: [], screen: null, live: true, container: box, puzzles: ids.slice(1, 5).map((id) => `p:${id}`), puzzleContainer: puzzleBox });
        await settle();
        assert.deepEqual(received(), [false, true, true, true, true, false]);
        assert.equal(puzzleBox.children.length, 4);

        // Another scene: no puzzle box - every puzzle camera let go
        video.stage({ cameras: [], screen: null, live: true, container: box });
        await settle();
        assert.ok(received().every((value) => value === false), 'another scene: none received');
        assert.equal(puzzleBox.children.length, 0);

        // Back in Live, then the panel goes (the page moves to a running round): nothing left
        video.stage({ cameras: [], screen: null, live: true, container: box, puzzles: [`p:${ids[0]}`], puzzleContainer: puzzleBox });
        await settle();
        assert.equal(people[0].camera.isDesired, true);
        video.stage({ live: true });
        await settle();
        assert.ok(received().every((value) => value === false), 'the stage gone: none received');
        assert.equal(puzzleBox.children.length, 0);
    },

    async 'as what this page\'s camera is in the hall: only while it sends one, since when by the server\'s clock - told once each time it goes out, never from the studio'() {
        const { video, rooms, events, timers } = runtime();
        const camera = new FakeTrack();

        // In the hall without a camera (busy, refused): another tab of this device may send one - nothing is said
        video.apply({ ...HALL_CAMERA, camera: null });
        await settle();
        assert.equal(rooms.sessions.length, 1);
        assert.deepEqual([video.ownConnection(), events.own], [null, []]);

        // Not before it goes out, then at once
        let out;
        rooms.sessions[0].slowPublish = new Promise((resolve) => { out = resolve; });
        await timers.advance(1000);
        video.apply({ ...HALL_CAMERA, camera });
        await settle();
        assert.equal(video.ownConnection(), null);
        out();
        await settle();
        const first = { id: 'hall-1', sinceMs: START + 1000 };
        assert.deepEqual([video.ownConnection(), events.own.splice(0)], [first, [first]]);

        // Another lens is the same camera
        const lens = new FakeTrack();
        await timers.advance(1000);
        video.apply({ ...HALL_CAMERA, camera: lens });
        await settle();
        assert.deepEqual([video.ownConnection(), events.own], [first, []]);

        // Off and on
        video.apply({ ...HALL_CAMERA, camera: null });
        await settle();
        assert.equal(video.ownConnection(), null);
        video.apply({ ...HALL_CAMERA, camera: lens });
        await settle();
        assert.deepEqual(events.own.splice(0), [{ id: 'hall-1', sinceMs: START + 2000 }]);

        // Joined anew after a lost connection: the new id, said once
        rooms.sessions[0].disconnect(REJOIN_NEEDED);
        await settle();
        assert.equal(video.ownConnection(), null);
        await timers.advance(RETRY_MS[0]);
        await settle();
        const again = { id: 'hall-2', sinceMs: START + 2000 + RETRY_MS[0] };
        assert.deepEqual([video.ownConnection(), events.own.splice(0)], [again, [again]]);

        // On air: the studio is another room, nobody in the hall would find that id
        video.apply({ ...HALL_CAMERA, camera: lens, hall: null, publish: false, studio: true });
        await settle();
        assert.deepEqual(rooms.sessions[2].published()[0], { track: lens, source: 'camera' });
        assert.deepEqual([rooms.sessions[2].options.vouches, rooms.sessions[2].options.connectionOf], [undefined, undefined], 'nor do the lounge\'s rules hide anybody there');
        await timers.advance(60_000);
        assert.deepEqual([video.ownConnection(), events.own], [null, []]);
        video.apply({ ...HALL_CAMERA, camera: lens });
        await settle();
        assert.deepEqual(events.own.map(({ id }) => id), ['hall-4']);
    },

    async 'Switch camera on air in the studio: the broadcast keeps the guest\'s publication and gets the new track - no blink'() {
        const { video, rooms } = runtime();
        const front = new FakeTrack('video');
        const back = new FakeTrack('video');
        video.apply({ ...HALL_CAMERA, camera: front, hall: null, publish: false, studio: true });
        await settle();
        const studio = rooms.sessions.at(-1);
        assert.deepEqual(studio.published()[0], { track: front, source: 'camera' }, 'on air - no test otherwise');
        const calls = studio.calls.length;

        // The other camera opening (camera.js has no track meanwhile)
        video.apply({ ...HALL_CAMERA, camera: null, hall: null, publish: false, studio: true, holdCamera: true });
        await settle();
        assert.deepEqual(studio.calls.slice(calls).filter(([name]) => ['unpublish', 'publish', 'replaceTrack'].includes(name)), [], 'the broadcast keeps the tile');

        video.apply({ ...HALL_CAMERA, camera: back, hall: null, publish: false, studio: true, holdCamera: false });
        await settle();
        assert.deepEqual(studio.calls.slice(calls).filter(([name]) => ['unpublish', 'publish', 'replaceTrack'].includes(name)), [['replaceTrack', front, back]]);
        assert.equal(rooms.sessions.length, 1, 'the same studio session');
    },

    async 'the studio: the hall left first, the token right before, the same camera and a microphone, "Thank you", back'() {
        const { video, rooms, server, events, microphones, timers } = runtime();
        const camera = new FakeTrack();
        video.apply({ ...HALL_CAMERA, camera });
        await settle();
        const hall = rooms.sessions[0];

        // Joined: the plan takes the phone out of the hall and into the studio
        video.apply({ ...HALL_CAMERA, camera, hall: null, publish: false, studio: true });
        await settle();
        assert.equal(hall.left, true, 'the hall first');
        assert.deepEqual(server.requests.at(-1), { room: 'studio', role: 'camera' });
        const studio = rooms.sessions[1];
        assert.ok(!studio.options.puzzleCamera, 'may be broadcast: a host\'s bitrate');
        assert.deepEqual(studio.published(), [{ track: camera, source: 'camera' }, { track: microphones[0], source: 'microphone' }]);
        assert.equal(microphones.length, 1, 'asked once, at that moment');
        assert.deepEqual(events.studio, [{ type: 'connected' }]);
        assert.equal(video.snapshot().studio, 'connected');
        assert.equal(video.snapshot().micOn, true);

        studio.setList([moderator({ camera: remotePublication('cam-host'), microphone: remotePublication('mic-host') }), participantCamera(OTHER, 'Zoe')]);
        assert.deepEqual(video.snapshot().studioNames, [{ name: 'Hannah Host', host: true }, { name: 'Zoe', host: false }], 'the host first');

        // Mute
        assert.equal(video.toggleMicrophone(), true);
        assert.equal(video.snapshot().micMuted, true);
        video.toggleMicrophone();

        // "Thank you": the server removes the guest
        studio.disconnect(PARTICIPANT_REMOVED);
        await settle();
        assert.deepEqual(events.studio.at(-1), { type: 'left', reason: PARTICIPANT_REMOVED });
        await timers.advance(60_000);
        assert.equal(rooms.sessions.length, 2, 'never back into the studio by itself');

        // The page goes back to the hall
        video.apply({ ...HALL_CAMERA, camera });
        await settle();
        assert.equal(microphones[0].readyState, 'ended', 'the microphone goes with the studio');
        assert.deepEqual(server.requests.at(-1), { room: 'hall', role: 'camera' });
        assert.deepEqual(rooms.sessions[2].published(), [{ track: camera, source: 'camera' }]);
        assert.equal(camera.stops, 0, 'the camera never stopped');
        assert.equal(camera.readyState, 'live');
    },

    async 'a muted studio guest whose connection is joined anew is never audible, not for a moment - and is heard after the unmute'() {
        const { video, rooms, microphones, timers } = runtime();
        const camera = new FakeTrack();
        video.apply({ ...HALL_CAMERA, camera, hall: null, publish: false, studio: true });
        await settle();
        assert.deepEqual(rooms.sessions[0].audible, [true]);
        video.toggleMicrophone();
        assert.deepEqual(rooms.sessions[0].audible, [true, false]);
        assert.equal(microphones[0].enabled, false, 'the page\'s own track too');

        rooms.sessions[0].disconnect(REJOIN_NEEDED);
        await settle();
        await timers.advance(60_000);
        await settle();
        assert.equal(rooms.sessions.length, 2);
        const back = rooms.sessions[1];
        assert.deepEqual(back.published().map(({ source }) => source), ['camera', 'microphone']);
        assert.equal(microphones.length, 1, 'the same microphone, not asked again');
        assert.deepEqual(back.audible, [false]);
        assert.equal(video.snapshot().micMuted, true);

        assert.equal(video.toggleMicrophone(), false);
        assert.deepEqual(back.audible, [false, true]);
        assert.equal(microphones[0].enabled, true);

        // Unmuted while it is being published again: heard once it is
        video.toggleMicrophone();
        back.disconnect(REJOIN_NEEDED);
        let done;
        const slow = new Promise((resolve) => { done = resolve; });
        const push = rooms.sessions.push;
        rooms.sessions.push = (session) => {
            session.slowPublish = slow;

            return push.call(rooms.sessions, session);
        };
        await settle();
        await timers.advance(60_000);
        await settle();
        const third = rooms.sessions[2];
        assert.deepEqual(third.audible, [false]);
        video.toggleMicrophone();
        done();
        await settle();
        assert.deepEqual(third.audible, [false, true]);

        // Muted before the person allowed the microphone
        let allow;
        const asked = new Promise((resolve) => { allow = resolve; });
        const early = runtime({ microphone: asked });
        early.video.apply({ ...HALL_CAMERA, camera, hall: null, publish: false, studio: true });
        await settle();
        early.video.toggleMicrophone();
        allow();
        await settle();
        assert.deepEqual(early.rooms.sessions[0].audible, [false]);
    },

    async 'the studio moved on: no token - and the phone back in the hall after leaving'() {
        const { video, rooms, events } = runtime({ answers: { studio: { kind: 'client', status: 409, data: { error: 'studio_not_joined' } } } });
        const camera = new FakeTrack();
        video.apply({ ...HALL_CAMERA, camera, hall: null, publish: false, studio: true });
        await settle();
        assert.deepEqual(events.studio, [{ type: 'refused_studio', code: 'studio_not_joined' }]);
        assert.equal(rooms.sessions.length, 0);

        // "Leave the studio" from on air: the studio is left before the hall is joined
        const second = runtime();
        second.video.apply({ ...HALL_CAMERA, camera, hall: null, publish: false, studio: true });
        await settle();
        const studio = second.rooms.sessions[0];
        second.video.apply({ ...HALL_CAMERA, camera });
        await settle();
        assert.equal(studio.left, true);
        assert.deepEqual(second.events.studio.at(-1), { type: 'left', reason: CLIENT_INITIATED });
        assert.equal(second.rooms.sessions.length, 2);
        assert.equal(camera.stops, 0);
    },

    async 'a microphone refused: on air with the camera only'() {
        const denied = new Error('denied');
        denied.name = 'NotAllowedError';
        const { video, rooms } = runtime({ microphone: denied });
        const camera = new FakeTrack();
        video.apply({ ...HALL_CAMERA, camera, hall: null, publish: false, studio: true });
        await settle();
        assert.deepEqual(rooms.sessions[0].published(), [{ track: camera, source: 'camera' }]);
        assert.equal(video.snapshot().micError, 'NotAllowedError');
        assert.equal(video.snapshot().micOn, false);
    },

    async 'sound held back by the browser is let go by a tap'() {
        const context = { state: 'suspended', resumes: 0, resume() { this.resumes += 1; this.state = 'running'; return Promise.resolve(); } };
        const { video, rooms } = runtime({ audioContext: context });
        video.apply({ ...HALL_CAMERA, camera: new FakeTrack() });
        await settle();
        const [session] = rooms.sessions;
        assert.deepEqual(session.options.roomOptions, { webAudioMix: { audioContext: context } }, 'the voice through the page\'s own context');
        assert.equal(video.audioBlocked(), false, 'nothing to play yet');
        session.setList([moderator()]);
        assert.equal(video.audioBlocked(), true);
        session.room.canPlaybackAudio = false;
        video.unlockAudio();
        assert.equal(context.resumes, 1);
        assert.equal(session.room.startAudioCalls, 1);
        assert.equal(video.audioBlocked(), false);
    },

    async 'sound held back before anybody speaks: the tap is asked for in the hall, not right after a tap and not outside it'() {
        const context = { state: 'suspended', resume() { this.state = 'running'; return Promise.resolve(); } };
        const { video, timers } = runtime({ audioContext: context });
        assert.equal(video.audioBlocked(), false);
        await timers.advance(AUDIO_STOPPED_MS);
        assert.equal(video.audioBlocked(), false, 'not in the hall');
        video.apply({ ...HALL_CAMERA, camera: new FakeTrack() });
        await settle();
        assert.equal(video.audioBlocked(), true);
        video.unlockAudio();
        assert.equal(video.audioBlocked(), false);
        // Interrupted later (a call): a moment to come back by itself first
        context.state = 'interrupted';
        assert.equal(video.audioBlocked(), false);
        await timers.advance(AUDIO_STOPPED_MS);
        assert.equal(video.audioBlocked(), true);
        context.state = 'closed';
        assert.equal(video.audioBlocked(), false, 'no tap brings a closed one back');
    },

    async 'closing leaves every room; a link closed while joining leaves the late session'() {
        const { video, rooms } = runtime();
        const camera = new FakeTrack();
        video.apply({ ...HALL_CAMERA, camera });
        await settle();
        await video.close();
        assert.equal(rooms.sessions[0].left, true);
        assert.equal(camera.stops, 0);
        video.apply({ ...HALL_CAMERA, camera });
        await settle();
        assert.equal(rooms.sessions.length, 1, 'closed for good');

        // RoomLink: a session that arrives after close() is left at once
        let release;
        const pending = new Promise((resolve) => {
            release = resolve;
        });
        const late = { left: false, leave: async () => { late.left = true; }, onConnectionState: () => () => {} };
        const link = new RoomLink({
            requestToken: async () => ({ kind: 'ok', data: { provider: 'realtimekit', token: 't' } }),
            join: () => pending.then(() => late),
            onSession: () => assert.fail('no session after close'),
            timers: fakeTimers(),
        }).start();
        await settle();
        const closing = link.close();
        release();
        await closing;
        await settle();
        assert.equal(late.left, true);
        assert.equal(link.status, 'closed');
        assert.ok(LEAVE_WAIT_MS > 0);
    },

    async 'the browser online again: the hall\'s waiting try at once, a refused or joined one left alone'() {
        const { video, rooms, server, timers } = runtime({ failFirst: 3 });
        video.networkIsBack();
        video.apply({ ...HALL_CAMERA, camera: new FakeTrack() });
        await settle();
        assert.deepEqual([server.requests.length, rooms.sessions.length], [1, 0]);
        video.networkIsBack();
        await settle();
        video.networkIsBack();
        await settle();
        assert.equal(server.requests.length, 3, 'no wait');
        video.networkIsBack();
        await settle();
        assert.equal(rooms.sessions.length, 1);
        video.networkIsBack();
        await settle();
        assert.equal(server.requests.length, 4);

        const refused = runtime({ answers: { hall: { kind: 'forbidden', status: 403, data: { error: 'video_banned' } } } });
        refused.video.apply({ ...HALL_CAMERA, camera: new FakeTrack() });
        await settle();
        refused.video.networkIsBack();
        await settle();
        assert.equal(refused.server.requests.length, 1, 'a ban is not asked again');

        // Failed first, banned at its own next try: that wait is over too
        const answers = [{ kind: 'offline' }, { kind: 'forbidden', status: 403, data: { error: 'video_banned' } }];
        const clock = fakeTimers();
        let asks = 0;
        const link = new RoomLink({
            requestToken: async () => answers[Math.min(asks++, answers.length - 1)],
            join: async () => assert.fail('no key'),
            onSession: () => {},
            timers: clock,
            random: () => 0.5,
        }).start();
        await settle();
        await clock.advance(RETRY_MS[0]);
        await settle();
        assert.deepEqual([asks, link.status], [2, 'refused']);
        link.networkIsBack();
        await settle();
        assert.equal(asks, 2);

        // The page tells the runtime with everything else that wakes up
        const source = readFileSync(new URL('../assets/controllers/compete_controller.js', import.meta.url), 'utf8');
        const from = source.indexOf('    cameOnline() {');
        assert.match(source.slice(from, source.indexOf('\n    }\n', from)), /this\.videoPage\?\.networkIsBack\(\);/);
    },

    async 'F3: a lounge table is a room of its own - the same role moves there with the table\'s key, back to the hall after; a refused table key is never asked again, and the round\'s camera always wins'() {
        let refuseTable = false;
        const { video, rooms, server, timers } = runtime({
            answers: {
                table: () => (refuseTable ? { kind: 'client', data: { error: 'not_at_table' } } : { kind: 'ok', data: { provider: 'realtimekit', token: 'table-key' } }),
            },
        });
        const refused = [];
        // Between two rounds: in the hall, the round's camera not going out
        video.apply({ ...HALL_CAMERA, publish: false, camera: new FakeTrack() });
        await settle();
        assert.deepEqual(server.requests, [{ room: 'hall', role: 'camera' }]);

        // Sat down at Table t-1: the hall is left, the table's room joined with the same role
        video.lounge({ voices: ['h:*'], hear: true, table: 't-1', onTableRefused: (table, code) => refused.push([table, code]) });
        await settle();
        assert.deepEqual(server.requests.at(-1), { room: 'table', role: 'camera', tableId: 't-1' });
        assert.equal(rooms.sessions.length, 2);
        assert.equal(rooms.sessions[0].left, true, 'the hall\'s session left');
        assert.equal(video.loungeStatus().roundCamera, false);

        // The page's plan again (every state change): the same table, no new key
        video.apply({ ...HALL_CAMERA, publish: false });
        await settle();
        assert.equal(server.requests.length, 2, 'no flapping between the hall and the table');

        // "Get ready": the round's camera goes out - in the hall, never into a table room, while it lasts
        video.apply({ ...HALL_CAMERA, publish: true });
        await settle();
        assert.deepEqual(server.requests.at(-1), { room: 'hall', role: 'camera' });
        assert.equal(video.loungeStatus().roundCamera, true, 'the panel is told: the table is a chat meanwhile');
        video.lounge({ voices: ['h:*'], hear: true, table: 't-1' });
        await settle();
        assert.equal(server.requests.filter((request) => request.room === 'table').length, 1, 'no table key while the round\'s camera goes out');
        video.apply({ ...HALL_CAMERA, publish: false });
        await settle();
        assert.deepEqual(server.requests.at(-1), { room: 'table', role: 'camera', tableId: 't-1' }, 'back at the table after');

        // Up from the table: the hall again
        video.lounge({ voices: ['h:*'], hear: true });
        await settle();
        assert.deepEqual(server.requests.at(-1), { room: 'hall', role: 'camera' });

        // The seat is gone by the time the key is asked: refused, told once, never asked again
        refuseTable = true;
        video.lounge({ voices: ['h:*'], hear: true, table: 't-2', onTableRefused: (table, code) => refused.push([table, code]) });
        await settle();
        await timers.advance(60_000);
        await settle();
        assert.deepEqual(refused, [['t-2', 'not_at_table']]);
        assert.equal(server.requests.filter((request) => request.tableId === 't-2').length, 1, 'no retry of a table key');
    },

    // §12 walk: a guest brought up with the Lounge closed stood on the stage without picture or voice - the stage now
    // holds them itself, by its own read (stage_panel.js `standing`), never by an answer from before the join
    async 'a guest standing on the stage: camera and microphone go out by the stage\'s read after the join, the Lounge closed; its voices are told to the session'() {
        const { video, rooms, timers } = runtime();
        const camera = new FakeTrack();
        video.apply({ ...HALL_CAMERA, camera, publish: false });
        await settle();
        const [session] = rooms.sessions;
        const told = [];
        session.setVoices = (list) => told.push([...list]);
        // Out now = its last publish not unpublished since (the session's calls, in order)
        const out = (source) => {
            const tracks = session.calls.filter(([name, , kind]) => name === 'publish' && kind === source).map(([, track]) => track);

            return tracks.some((track) => session.calls.filter(([name, one]) => (name === 'publish' || name === 'unpublish') && one === track).at(-1)?.[0] === 'publish');
        };
        const box = new FakeElement('div');
        const voices = ['h:stagehost0001', 'p:me'];
        // The Lounge is closed: it lists nobody's voice, shows nobody's camera
        video.lounge({ voices: ['h:*'], hear: true, speak: false, cameras: ['h:*'], showCamera: false, cameraAsOfMs: timers.now() });
        await settle();

        video.stage({ cameras: ['h:stagehost0001'], screen: null, live: true, container: box, voices, standing: true, standingAsOfMs: timers.now() - 1 });
        await settle();
        assert.deepEqual([out('camera'), out('microphone')], [false, false], 'a read from before the join publishes nothing');

        await timers.advance(1_000);
        video.stage({ cameras: ['h:stagehost0001'], screen: null, live: true, container: box, voices, standing: true, standingAsOfMs: timers.now() });
        await settle();
        assert.deepEqual([out('camera'), out('microphone')], [true, true], 'standing there: seen and heard');
        assert.ok(voices.every((identity) => (told.at(-1) ?? []).includes(identity)), `the stage's voices reach the session: ${JSON.stringify(told)}`);

        // Their own microphone off (`me.muted`): still standing - the camera stays out, the microphone goes; Unmute again
        video.stage({ cameras: ['h:stagehost0001'], screen: null, live: true, container: box, voices: ['h:stagehost0001'], standing: true, standingAsOfMs: timers.now(), muted: true });
        await settle();
        assert.deepEqual([out('camera'), out('microphone')], [true, false], 'muted on the stage: seen, not heard');
        video.stage({ cameras: ['h:stagehost0001'], screen: null, live: true, container: box, voices, standing: true, standingAsOfMs: timers.now() });
        await settle();
        assert.deepEqual([out('camera'), out('microphone')], [true, true], 'unmuted: heard again');

        // Off the stage (Leave, a host's Thank you): the next read says so - both go
        video.stage({ cameras: ['h:stagehost0001'], screen: null, live: true, container: box, voices: ['h:stagehost0001'], standing: false, standingAsOfMs: timers.now() });
        await settle();
        assert.deepEqual([out('camera'), out('microphone')], [false, false]);
        video.stage({});
    },

    async 'the lounge\'s microphone: published for a venue read after the join, after a rejoin unpublished until a fresh read says so'() {
        const { video, rooms, timers, microphones } = runtime();
        let joined = 0;
        const voices = ['h:*', 'p:me'];
        video.apply({ ...HALL_CAMERA, camera: new FakeTrack() });
        await settle();
        const microphoneOf = (session) => session.published().filter(({ source }) => source === 'microphone');

        // A speak decided before the hall was there never publishes; the hall tells the panel it joined
        video.lounge({ voices, hear: true, speak: true, speakAsOfMs: timers.now() - 1, onHallJoined: () => { joined += 1; } });
        await settle();
        assert.deepEqual(microphoneOf(rooms.sessions[0]), [], 'an answer from before the join');
        assert.equal(video.loungeStatus().micOn, false);

        // A read after the join: the microphone goes out
        await timers.advance(1_000);
        video.lounge({ voices, hear: true, speak: true, speakAsOfMs: timers.now(), onHallJoined: () => { joined += 1; } });
        await settle();
        assert.equal(microphoneOf(rooms.sessions[0]).length, 1);
        assert.equal(video.loungeStatus().micOn, true);

        // Taken out: the server removes them - back in the hall at once, the microphone NOT published from the old answer
        rooms.sessions[0].disconnect(PARTICIPANT_REMOVED);
        await settle();
        await timers.advance(10_000);
        await settle();
        assert.equal(rooms.sessions.length, 2, 'joined again');
        assert.equal(joined, 1, 'the panel is told: it reads the venue again');
        assert.deepEqual(microphoneOf(rooms.sessions[1]), [], 'the stale speak publishes nothing');
        assert.equal(video.loungeStatus().micOn, false);
        // The panel draws again with the same old answer: still nothing
        video.lounge({ voices, hear: true, speak: true, speakAsOfMs: timers.now() - 10_000, onHallJoined: () => { joined += 1; } });
        await settle();
        assert.deepEqual(microphoneOf(rooms.sessions[1]), []);

        // The fresh read: the take out closed the voice - nothing; had the voice stayed, it goes out again
        await timers.advance(500);
        video.lounge({ voices: ['h:*'], hear: true, speak: false, speakAsOfMs: timers.now(), onHallJoined: () => { joined += 1; } });
        await settle();
        assert.deepEqual(microphoneOf(rooms.sessions[1]), []);
        video.lounge({ voices, hear: true, speak: true, speakAsOfMs: timers.now(), onHallJoined: () => { joined += 1; } });
        await settle();
        assert.equal(microphoneOf(rooms.sessions[1]).length, 1, 'let speak again');
        assert.ok(microphones.length >= 1);
    },

    async 'the page in the background: the lounge\'s microphone stopped at once (the track, not a mute), back by itself after a short while, after a long one by the Microphone tap'() {
        const { video, rooms, timers, microphones } = runtime();
        video.apply({ ...HALL_CAMERA, camera: new FakeTrack() });
        await settle();
        const hall = rooms.sessions[0];
        const speak = () => video.lounge({ voices: ['h:*', 'p:me'], hear: true, speak: true, speakAsOfMs: timers.now() });
        await timers.advance(1_000);
        speak();
        await settle();
        assert.equal(microphones.length, 1);
        assert.equal(video.microphoneOpen(), true, 'the audio session records (puzzler_away.js)');

        // Hidden: stopped in this very task - before any await could come back
        video.pageAway(true);
        assert.equal(microphones[0].readyState, 'ended', 'stopped at once');
        await settle();
        assert.deepEqual(hall.calls.filter(([name]) => name === 'unpublish').map(([, track]) => track), [microphones[0]]);
        assert.equal(video.loungeStatus().micOn, false);
        assert.equal(video.microphoneOpen(), false);
        // The panel draws again while hidden: nothing opens
        speak();
        await settle();
        assert.equal(microphones.length, 1, 'never asked while hidden');

        // Back after 30 s: by itself, as it was
        video.pageAway(false, 30_000);
        await settle();
        assert.equal(microphones.length, 2);
        assert.equal(hall.published().filter(({ source }) => source === 'microphone').at(-1).track, microphones[1]);
        assert.equal(video.loungeStatus().micOn, true);
        assert.equal(video.loungeStatus().micHeld, false);

        // Away a long while (iOS would ask again without a tap): shown off, held - the server still says speak
        video.pageAway(true);
        video.pageAway(false, BACK_BY_ITSELF_MS + 1);
        await settle();
        speak();
        await settle();
        assert.equal(microphones.length, 2, 'not asked by itself');
        assert.equal(video.loungeStatus().micOn, false);
        assert.equal(video.loungeStatus().micHeld, true, 'the lounge shows it off, the Microphone tap opens it');
        video.resumeLoungeMicrophone();
        await settle();
        assert.equal(microphones.length, 3, 'asked by the tap');
        assert.equal(video.loungeStatus().micOn, true);

        // Held, and the server closed the voice meanwhile (62 s without the page): nothing held any more
        video.pageAway(true);
        video.pageAway(false, Number.POSITIVE_INFINITY);
        await settle();
        video.lounge({ voices: ['h:*'], hear: true, speak: false, speakAsOfMs: timers.now() });
        await settle();
        assert.equal(video.loungeStatus().micHeld, false);
        speak();
        await settle();
        assert.equal(microphones.length, 4, 'let speak again: as ever');
    },

    async 'the page in the background on air in the studio: the microphone stopped and unpublished, back by itself as it was (muted stays muted), after a long while the Unmute tap asks for it'() {
        const { video, rooms, microphones } = runtime();
        const camera = new FakeTrack();
        video.apply({ ...HALL_CAMERA, camera, hall: null, publish: false, studio: true });
        await settle();
        const studio = rooms.sessions[0];
        assert.equal(video.snapshot().micOn, true);

        video.pageAway(true);
        assert.equal(microphones[0].readyState, 'ended', 'stopped at once');
        await settle();
        assert.deepEqual(studio.calls.filter(([name]) => name === 'unpublish').map(([, track]) => track), [microphones[0]]);
        assert.equal(video.snapshot().micOn, false);
        assert.equal(camera.stops, 0, 'the camera is the platform\'s to stop');

        // Back after 20 s: a new microphone, heard again
        video.pageAway(false, 20_000);
        await settle();
        assert.equal(microphones.length, 2);
        assert.equal(studio.published().filter(({ source }) => source === 'microphone').at(-1).track, microphones[1]);
        assert.equal(video.snapshot().micOn, true);
        assert.equal(studio.audible.at(-1), true);

        // Muted, hidden, back by itself: muted from the first moment
        video.toggleMicrophone();
        video.pageAway(true);
        video.pageAway(false, 10_000);
        await settle();
        assert.equal(microphones.length, 3);
        assert.equal(studio.audible.at(-1), false, 'never heard');
        assert.equal(video.snapshot().micMuted, true);
        video.toggleMicrophone();

        // A long while: not asked by itself, shown as muted - Unmute asks (inside the tap) and is heard
        video.pageAway(true);
        video.pageAway(false, Number.POSITIVE_INFINITY);
        await settle();
        assert.equal(microphones.length, 3, 'not asked by itself');
        assert.equal(video.snapshot().micMuted, true, 'the hosts see a muted guest');
        assert.equal(video.toggleMicrophone(), false, 'Unmute');
        await settle();
        assert.equal(microphones.length, 4);
        assert.equal(video.snapshot().micOn, true);
        assert.equal(studio.audible.at(-1), true);
    },

    async 'hidden and shown again quickly while the lounge\'s microphone is still being unpublished: it opens again once the unpublish is done'() {
        const { video, rooms, timers, microphones } = runtime();
        video.apply({ ...HALL_CAMERA, camera: new FakeTrack() });
        await settle();
        const hall = rooms.sessions[0];
        await timers.advance(1_000);
        video.lounge({ voices: ['h:*', 'p:me'], hear: true, speak: true, speakAsOfMs: timers.now() });
        await settle();
        assert.equal(microphones.length, 1);
        const unpublish = hall.unpublish.bind(hall);
        let release = () => {};
        hall.unpublish = (track) => new Promise((resolve) => { release = () => unpublish(track).then(resolve); });

        video.pageAway(true);
        await settle();
        video.pageAway(false, 3_000);
        await settle();
        assert.equal(microphones.length, 1, 'busy with the unpublish');
        release();
        await settle();
        assert.equal(microphones.length, 2, 'wanted again: opened once the unpublish was done');
        assert.equal(hall.published().filter(({ source }) => source === 'microphone').at(-1).track, microphones[1]);
        assert.equal(video.loungeStatus().micOn, true);
    },

    async 'the studio\'s microphone asked while the page is hidden, or one arriving while it is: thrown away and asked again on return'() {
        // Still being asked for (the person answers the browser later) when the page goes
        let answer = () => {};
        const pending = new Promise((resolve) => { answer = resolve; });
        const { video, rooms, microphones } = runtime({ microphone: pending });
        video.apply({ ...HALL_CAMERA, camera: new FakeTrack(), hall: null, publish: false, studio: true });
        await settle();
        const studio = rooms.sessions[0];
        video.pageAway(true);
        answer();
        await settle();
        assert.equal(microphones.length, 1);
        assert.equal(microphones[0].readyState, 'ended', 'arrived while hidden: thrown away');
        assert.equal(video.snapshot().micOn, false);
        video.pageAway(false, 10_000);
        await settle();
        assert.equal(microphones.length, 2, 'asked again on return');
        assert.equal(studio.published().filter(({ source }) => source === 'microphone').at(-1).track, microphones[1]);
        assert.equal(video.snapshot().micOn, true);

        // Joined while the page is hidden: nothing asked until it is back
        const later = runtime();
        later.video.pageAway(true);
        later.video.apply({ ...HALL_CAMERA, camera: new FakeTrack(), hall: null, publish: false, studio: true });
        await settle();
        assert.equal(later.microphones.length, 0, 'never asked while hidden');
        later.video.pageAway(false, 5_000);
        await settle();
        assert.equal(later.microphones.length, 1, 'asked on return');
        assert.equal(later.video.snapshot().micOn, true);
    },

    async 'a computer\'s hidden tab keeps its microphone (as hosts\' pages and calls); a page made while hidden on a phone starts away'() {
        const { video, rooms, timers, microphones } = runtime({ isPhone: () => false });
        video.apply({ ...HALL_CAMERA, camera: new FakeTrack() });
        await settle();
        const hall = rooms.sessions[0];
        await timers.advance(1_000);
        video.lounge({ voices: ['h:*', 'p:me'], hear: true, speak: true, speakAsOfMs: timers.now() });
        await settle();
        video.pageAway(true, 0, { microphones: false });
        await settle();
        assert.equal(microphones[0].readyState, 'live');
        assert.deepEqual(hall.calls.filter(([name]) => name === 'unpublish'), []);
        assert.equal(video.loungeStatus().micOn, true);
        video.pageAway(false, BACK_BY_ITSELF_MS + 1);
        await settle();
        assert.equal(microphones.length, 1);
        assert.equal(video.loungeStatus().micHeld, false, 'nothing held');

        let hidden = true;
        const late = runtime({ isVisible: () => !hidden, isPhone: () => true });
        late.video.apply({ ...HALL_CAMERA, camera: new FakeTrack() });
        await settle();
        await late.timers.advance(1_000);
        late.video.lounge({ voices: ['h:*', 'p:me'], hear: true, speak: true, speakAsOfMs: late.timers.now() });
        await settle();
        assert.equal(late.microphones.length, 0, 'never opened in a pocket');
        hidden = false;
        late.video.pageAway(false, 4_000);
        await settle();
        assert.equal(late.microphones.length, 1, 'shown: opened');
    },

    async 'the page shown again: a voice context that resumes by itself is no "Tap to hear" for that moment'() {
        const audioContext = { state: 'suspended' };
        const { video, timers } = runtime({ audioContext });
        video.hall.audio.set('h:host:microphone', {});
        assert.equal(video.audioBlocked(), true);
        video.pageAway(true);
        video.pageAway(false, 5_000);
        assert.equal(video.audioBlocked(), false, 'resuming');
        await timers.advance(AUDIO_RESUME_GRACE_MS);
        assert.equal(video.audioBlocked(), true, 'still held back: the tap is asked for');
        video.hall.audio.clear();
    },

    async 'the hall after "Only take out" joins again with a fresh key by itself, a ban is refused; the studio never'() {
        const run = async (rejoinAfterRemoval, answers) => {
            const timers = fakeTimers();
            const sessions = [];
            const refused = [];
            let asked = 0;
            const link = new RoomLink({
                requestToken: async () => answers[Math.min(asked++, answers.length - 1)],
                join: async () => {
                    const session = { listener: null, leave: async () => {}, onConnectionState: (fn) => { session.listener = fn; return () => {}; } };
                    sessions.push(session);

                    return session;
                },
                onSession: () => {},
                onRefused: (code) => refused.push(code),
                rejoinAfterRemoval,
                timers,
                random: () => 0.5,
            }).start();
            await settle();
            assert.equal(link.status, 'connected');
            sessions[0].listener({ state: 'disconnected', reason: PARTICIPANT_REMOVED });
            await settle();
            await timers.advance(10_000);
            await settle();

            return { link, sessions, refused, asked };
        };
        const ok = { kind: 'ok', data: { provider: 'realtimekit', token: 't' } };

        const hall = await run(true, [ok]);
        assert.equal(hall.sessions.length, 2, 'joined again - no reload');
        assert.equal(hall.link.status, 'connected');

        const banned = await run(true, [ok, { kind: 'forbidden', data: { error: 'video_banned' } }]);
        assert.equal(banned.sessions.length, 1, 'a ban: the key endpoint refuses');
        assert.deepEqual(banned.refused, ['video_banned']);
        assert.equal(banned.link.status, 'refused');

        const studio = await run(false, [ok]);
        assert.equal(studio.sessions.length, 1, '"Thank you" ends the studio for good');
        assert.equal(studio.link.status, 'ended');
    },

    async 'a key of the release before (a deploy): nothing joined, never "cannot be reached", joined with the next container\'s key'() {
        const timers = fakeTimers();
        const old = { kind: 'ok', data: { provider: 'livekit', url: 'wss://old', token: 'old', identity: 'p:1' } };
        const statuses = [];
        const refused = [];
        const joins = [];
        let asked = 0;
        const link = new RoomLink({
            requestToken: async () => (++asked <= 4 ? old : { kind: 'ok', data: { provider: 'realtimekit', token: 'new' } }),
            join: async (options) => {
                joins.push(options.token);

                return { leave: async () => {}, onConnectionState: () => () => {} };
            },
            joinOptions: () => ({}),
            onSession: () => {},
            onRefused: (code) => refused.push(code),
            onStatus: (status) => statuses.push(status),
            timers,
            random: () => 0.5,
        }).start();
        await settle();
        assert.deepEqual([asked, joins.length, link.status], [1, 0, 'retrying']);

        for (let i = 0; i < 4; i++) {
            await timers.advance(60000);
            await settle();
        }

        assert.deepEqual(joins, ['new']);
        assert.equal(link.status, 'connected');
        assert.deepEqual(refused, []);
        assert.equal(statuses.includes('unreachable'), false);
        await link.close();
    },

    async 'a room that never connects says the video server cannot be reached, keeps trying and tries at once on a tap'() {
        const timers = fakeTimers();
        const statuses = [];
        let joins = 0;
        const joined = { leave: async () => {}, onConnectionState: () => () => {} };
        let works = false;
        const link = new RoomLink({
            requestToken: async () => ({ kind: 'ok', data: { provider: 'realtimekit', token: 't' } }),
            join: async () => {
                joins += 1;

                if (!works) {
                    throw new Error('could not establish pc connection');
                }

                return joined;
            },
            joinOptions: () => ({}),
            onSession: () => {},
            onStatus: (status) => statuses.push(status),
            timers,
            random: () => 0.5,
        }).start();
        await settle();
        assert.equal(link.status, 'retrying', 'one failure: still "reconnecting"');
        await timers.advance(60000);
        await settle();
        assert.equal(link.status, 'unreachable');
        assert.ok(UNREACHABLE_AFTER >= 2 && joins >= UNREACHABLE_AFTER);
        const before = joins;
        link.retryNow();
        await settle();
        assert.equal(joins, before + 1, 'Try again joins at once');
        assert.equal(link.status, 'unreachable', 'and fails like before');
        works = true;
        link.retryNow();
        await settle();
        assert.equal(link.status, 'connected');
        assert.equal(link.joinFailures, 0);
        assert.ok(statuses.includes('unreachable'));
        await link.close();
    },

    // ---- a simple timer's hall (venue-parts.md §3 "As built: A4"): no puzzle camera, a talking camera by the person's tap

    'a simple timer: the hall only for what the page has - hearing the stage while solving, never a camera there'() {
        const simple = simpleTimerState();

        assert.equal(videoOn(simple), false, 'no puzzle camera');
        assert.equal(talkingHall(simple), true);
        assert.equal(hallOn(simple), true);
        assert.equal(talkingHall(state()), false, 'a camera round is no talking hall');
        assert.equal(talkingHall(state({ video: false })), false, 'no hall key, no hall');

        for (const screen of ['waiting', 'countdown', 'running', 'finished', 'timeup', 'after']) {
            assert.equal(plan({ state: simple, screen }).room, null, `${screen}: nothing wanted, no connection`);
        }

        for (const screen of ['countdown', 'running']) {
            assert.deepEqual(plan({ state: simple, screen, wants: { hear: true } }), { room: 'camera', publish: false, talking: true }, `${screen}: hears the stage`);
            assert.equal(plan({ state: simple, screen, wants: { stage: true, lounge: true, camera: true } }).room, null, `${screen}: never the stage's picture, the lounge or a camera`);
        }

        // RealtimeKit bills every connection: the lobby joins only with the hosts heard (a tap) or the person's own
        // camera open - being let into the Lounge, or a live Stage on the page, is no reason there
        const joins = (screen, wants) => plan({ state: simple, screen, wants }).room === 'camera';
        assert.equal(joins('waiting', { lounge: true }), false, 'the lobby (between two rounds too): in the Lounge is no reason');
        assert.equal(joins('waiting', { lounge: true, speaks: true }), true, 'the lobby: their own Microphone or table in the Lounge');
        assert.equal(joins('waiting', { stage: true }), false, 'the lobby: the Stage live, "Hear the hosts" not tapped');
        assert.deepEqual(plan({ state: simple, screen: 'waiting', wants: { stage: true, hosts: true } }), { room: 'camera', publish: false, talking: true, stageOnly: true }, 'the lobby: the hosts heard in this round - the Stage alone, never the Lounge');
        assert.equal(joins('waiting', { hosts: true }), false, 'no Stage live: nothing to hear');
        assert.equal(joins('waiting', { camera: true }), true, 'the lobby: their own camera open (their tap)');

        for (const screen of ['finished', 'timeup', 'after']) {
            for (const wants of [{ lounge: true }, { camera: true }, { stage: true, hosts: true }]) {
                assert.deepEqual(plan({ state: simple, screen, wants }), { room: 'camera', publish: false, talking: true }, `${screen} ${JSON.stringify(wants)}`);
            }

            assert.equal(joins(screen, { stage: true }), false, `${screen}: the Stage alone, outside the Lounge and "Hear the hosts" not tapped`);
            assert.equal(joins(screen, { hear: true }), false, `${screen}: hearing is the solve's`);
        }

        const wanted = { state: simple, screen: 'finished', wants: { lounge: true } };
        assert.equal(plan({ ...wanted, ready: false }).room, null, 'not the device holding the entry');
        assert.equal(plan({ ...wanted, takenOver: true }).room, null);
        assert.equal(plan({ ...wanted, secondScreen: true }).room, null, 'a pair\'s partner phone: "Watch the stage here"');
        assert.equal(plan({ ...wanted, inStudio: true }).room, null);
        assert.equal(plan({ ...wanted, preview: true }).room, null);
        assert.equal(plan({ ...wanted, linkDead: true }).room, null);
        assert.equal(plan({ ...wanted, available: false }).room, null);
        assert.equal(plan({ ...wanted, screen: 'checklist' }).room, null);
        assert.equal(talkingCameraAllowed('running'), false);
        assert.equal(talkingCameraAllowed('countdown'), false);
        assert.equal(talkingCameraAllowed('finished'), true);
    },

    // ---- hosts are heard in every round (venue-parts.md §3): the camera only for the photos, Live video off

    'a camera round without Live video: in the hall for the hosts alone, after a tap - no reason of the Lounge, never a camera'() {
        const listening = listeningState();
        assert.deepEqual([videoOn(listening), talkingHall(listening), hallOn(listening), onlyListens(listening)], [false, true, true, true]);
        assert.deepEqual([simpleTimerState(), state(), state({ video: false }), null].map(onlyListens), [false, false, false, false]);
        const joined = { room: 'camera', publish: false, talking: true, stageOnly: true, listen: true };
        const at = (screen, wants, more = {}) => plan({ state: listening, screen, wants, ...more });

        for (const screen of ['waiting', 'countdown', 'running', 'finished', 'timeup', 'after']) {
            assert.equal(at(screen, null).room, null, `${screen}: by itself never`);
            assert.equal(at(screen, { stage: true }).room, null, `${screen}: a live Stage connects nobody`);
            assert.equal(at(screen, { stage: true, lounge: true, speaks: true, camera: true }).room, null, `${screen}: nor the Lounge or a camera`);
            assert.equal(at(screen, { hosts: true, watch: true }).room, null, `${screen}: nobody live`);
        }

        for (const screen of ['countdown', 'running']) {
            assert.deepEqual(at(screen, { hear: true }), joined, screen);
            assert.equal(at(screen, { stage: true, watch: true, hosts: true }).room, null, `${screen}: no picture while solving`);
        }

        for (const screen of ['waiting', 'finished', 'timeup', 'after']) {
            assert.deepEqual(at(screen, { stage: true, watch: true }), joined, `${screen}: "Watch the stage here"`);
            assert.deepEqual(at(screen, { stage: true, hosts: true }), joined, `${screen}: the hosts heard in this round`);
        }

        for (const refused of [{ ready: false }, { takenOver: true }, { secondScreen: true }, { inStudio: true }, { preview: true }, { linkDead: true }, { available: false }]) {
            assert.equal(at('waiting', { stage: true, watch: true }, refused).room, null, JSON.stringify(refused));
        }

        assert.equal(at('checklist', { stage: true, watch: true }).room, null);
    },

    async 'a camera round without Live video: the page hears and watches the Stage, its puzzle camera never leaves it'() {
        let asked = 0;
        const page = videoPage({ talkingCamera: new TalkingCamera({ getUserMedia: async () => { asked += 1; throw new Error('never'); } }) });
        const input = { ...pageInput(), state: listeningState(), cameraStatus: 'live' };
        assert.ok(input.cameraTrack, 'the photo camera runs');
        const drawn = (more = {}) => {
            page.page.plan({ ...input, ...more });
            page.page.tick();

            return page.applied.at(-1);
        };
        const quiet = (applied, why) => {
            assert.deepEqual([applied.listen, applied.camera, applied.publish, applied.strip, applied.hostVideo], [true, null, false, false, false], why);
        };

        // The lobby: nothing before the tap, then the Stage
        assert.equal(drawn({ screen: 'waiting' }).hall, null);
        page.page.stage({ live: true, container: {}, cameras: ['h:host'] });
        assert.equal(drawn({ screen: 'waiting' }).hall, null, 'a live Stage alone connects nobody');
        assert.deepEqual([page.page.stageWatchOffered(), page.page.stageWatchInLobby()], [true, true]);
        page.page.watchStage(true);
        assert.equal(drawn({ screen: 'waiting' }).hall, 'camera');
        quiet(page.applied.at(-1), 'watching');
        page.snapshot.hall = 'connected';
        drawn({ screen: 'waiting' });
        assert.equal(page.fields.get('videoStatus'), '', 'never "Video on": it would read as their camera');

        // Solving: the voices go on
        page.page.stage({});
        page.page.watchStage(false);
        page.page.stage({ live: true, voices: ['h:host'] });
        assert.equal(drawn({ screen: 'running' }).hall, 'camera');
        quiet(page.applied.at(-1), 'solving');

        // After Done the Lounge is a chat: it opens no camera and brings no connection
        page.page.stage({});
        page.page.lounge({ owns: true, hear: true, voices: ['p:someone'], tiles: [{ identity: 'p:someone' }] });
        assert.equal(drawn({ screen: 'finished' }).hall, null);
        assert.equal(page.page.talkingCamera().needed, false);
        assert.equal(await page.page.openTalkingCamera(), 'failed');
        assert.equal(page.page.canStand() === true, false);
        // The server never has them stand there; were it said, no camera opens for it
        page.page.stage({ live: true, container: {}, cameras: ['h:host'], standing: true, standingAsOfMs: START });
        assert.equal(drawn({ screen: 'finished' }).hall, 'camera', 'the hosts were heard in this round');
        quiet(page.applied.at(-1), 'after Done');
        assert.equal(page.lounge.hear, false, 'nothing of the Lounge reaches the runtime');
        assert.equal(asked, 0, 'the browser was never asked for another camera');
    },

    'a camera round without Live video: somebody who solved without the hosts is asked again after Done'() {
        const page = videoPage();
        const done = { ...pageInput(), state: listeningState(), screen: 'finished' };
        page.page.stage({ live: true, container: {}, cameras: ['h:host'] });

        for (const screen of ['finished', 'timeup', 'after']) {
            page.page.plan({ ...done, screen });
            assert.equal(page.page.stageWatchOffered(), true, screen);
        }

        page.page.plan({ ...done, screen: 'running' });
        assert.equal(page.page.stageWatchOffered(), false, 'never while solving');
        page.page.plan({ ...done, state: simpleTimerState() });
        assert.equal(page.page.stageWatchOffered(), false, 'a simple timer: its Lounge brings the Stage, as before');
        page.page.watchStage(true);
        page.page.plan(done);
        page.page.tick();
        assert.deepEqual([page.applied.at(-1).hall, page.applied.at(-1).listen], ['camera', true]);
    },

    async 'the runtime with a key that only listens: nothing goes out whatever the plan says, and another kind of key is another room'() {
        const { video, rooms, server, timers } = runtime();
        const camera = new FakeTrack();
        // Everything that sends elsewhere, said at once
        video.apply({ ...HALL_CAMERA, camera, listen: true });
        await settle();
        video.lounge({ voices: ['h:*'], hear: true, speak: true, speakAsOfMs: timers.now() + 1, showCamera: true, cameraAsOfMs: timers.now() + 1, cameras: [], tiles: [] });
        video.stage({ live: true, container: new FakeElement('div'), cameras: [], standing: true, standingAsOfMs: timers.now() + 1 });
        await settle();
        assert.equal(rooms.sessions.length, 1);
        assert.deepEqual(rooms.sessions[0].published(), []);
        assert.equal(video.loungeStatus().canShowCamera, false);
        assert.equal(video.ownConnection(), null);
        video.stage({});
        video.lounge({ voices: null, hear: false, speak: false, showCamera: false, cameras: null, tiles: [] });

        // Live video turned on - in the middle of the round or with the next one: out, a new key, the camera goes out
        video.apply({ ...HALL_CAMERA, camera, listen: false });
        await settle();
        assert.deepEqual(server.requests.map(({ room, role }) => `${room} ${role}`), ['hall camera', 'hall camera']);
        assert.deepEqual(rooms.sessions.map((session) => session.left), [true, false]);
        assert.deepEqual(rooms.sessions[1].published().map(({ track }) => track), [camera]);

        // ... and off again: it leaves with what it sent, and only listens
        video.apply({ ...HALL_CAMERA, camera: null, publish: false, listen: true });
        await settle();
        assert.deepEqual(rooms.sessions.map((session) => session.left), [true, true, false]);
        assert.deepEqual(rooms.sessions[2].published(), []);

        // The same plan again is no new room
        video.apply({ ...HALL_CAMERA, camera: null, publish: false, listen: true });
        await settle();
        assert.equal(rooms.sessions.length, 3);
        assert.equal(camera.stops, 0, 'the page\'s camera is never stopped by any of it');
    },

    async 'a simple timer\'s talking camera: opened only by the tap, sent with the hall, closed at the countdown and when nothing holds it'() {
        const calls = [];
        let clock = START;
        let failWith = null;
        const camera = new TalkingCamera({
            getUserMedia: async (constraints) => {
                calls.push(constraints);

                if (failWith !== null) {
                    const error = new Error(failWith);
                    error.name = failWith;
                    throw error;
                }

                return { getVideoTracks: () => [track], getTracks: () => [track] };
            },
            release: () => null,
            now: () => clock,
        });
        const track = new FakeTrack();
        const page = videoPage({ talkingCamera: camera });
        const simple = simpleTimerState();
        const finished = { ...pageInput(), state: simple, screen: 'finished', cameraTrack: null, cameraStatus: 'off' };

        page.page.plan(finished);
        page.page.tick();
        assert.equal(page.applied.at(-1)?.hall ?? null, null, 'Done alone: no hall');
        assert.equal(calls.length, 0, 'never asked by itself');
        assert.deepEqual(page.page.talkingCamera(), { needed: true, live: false, error: null });

        // Inside the Lounge: in the hall without a camera - the Camera button is the one way to it
        page.page.lounge({ owns: true });
        page.page.plan(finished);
        page.page.tick();
        assert.equal(page.applied.at(-1).hall, 'camera');
        assert.equal(page.applied.at(-1).publish, false);
        assert.equal(page.applied.at(-1).camera, null);
        assert.equal(page.page.canStand(), false, 'no camera, never on the Stage');
        assert.equal(calls.length, 0);

        assert.equal(await page.page.openTalkingCamera(), 'ok');
        assert.equal(calls.length, 1);
        assert.equal(calls[0].audio, false, 'the microphone is asked by the voice alone');
        assert.equal(calls[0].video.facingMode, 'user');
        page.page.plan(finished);
        page.page.tick();
        assert.equal(page.applied.at(-1).camera, track, 'the talking camera goes to the hall');
        assert.equal(page.page.canStand(), true);

        // The server has not shown it yet: kept for the grace, then closed unless the Lounge shows it - never on one look
        clock += OPENED_GRACE_MS;
        page.page.plan(finished);
        assert.equal(track.stops, 0, 'one look with nothing holding it closes nothing');
        assert.ok(page.waits.some((wait) => wait.ms > TALKING_RELEASE_MS), 'looked at again by itself');
        page.clock += TALKING_RELEASE_MS - 1;
        page.page.plan(finished);
        assert.equal(track.stops, 0);
        page.clock += 1;
        page.page.plan(finished);
        assert.equal(track.stops, 1, 'nothing held it for a while: the lens goes off');
        assert.equal(page.page.talkingCamera().live, false);
        // ... and the server hears it at once: one beat right away says "camera off" (Bring refused from then on)
        assert.equal(page.beatsAtOnce, 1, 'a beat at once');
        assert.equal(page.page.takeCameraOff(), true);
        assert.equal(page.page.takeCameraOff(), false, 'said once');
        page.page.stopTalkingCamera();
        assert.equal(page.beatsAtOnce, 1, 'closing a closed camera says nothing');

        // Shown by the Lounge: kept
        const second = new FakeTrack();
        camera.getUserMedia = async () => ({ getVideoTracks: () => [second], getTracks: () => [second] });
        await page.page.openTalkingCamera();
        page.page.lounge({ owns: true, showCamera: true });
        clock += 10 * OPENED_GRACE_MS;
        page.page.plan(finished);
        assert.equal(second.stops, 0);

        // The Lounge mounted again on the next screen (time's up, after): a moment without its answer keeps the camera
        page.page.lounge({});
        page.page.plan({ ...finished, screen: 'after' });
        page.clock += TALKING_RELEASE_MS / 2;
        page.page.plan({ ...finished, screen: 'after' });
        page.page.lounge({ owns: true, showCamera: true });
        page.clock += TALKING_RELEASE_MS;
        page.page.plan({ ...finished, screen: 'after' });
        assert.equal(second.stops, 0, 'shown again in time: kept');

        // The countdown of the next round: off at once
        page.page.plan({ ...finished, screen: 'countdown' });
        assert.equal(second.stops, 1, 'never a camera while solving');
        page.page.tick();
        assert.equal(page.applied.at(-1).hall, null, 'nothing heard: out of the hall');
        assert.equal(await page.page.openTalkingCamera(), 'failed', 'not on a screen of the solve');

        // Refused by the browser: said, nothing sent
        page.page.plan(finished);
        failWith = 'NotAllowedError';
        camera.getUserMedia = async () => {
            const error = new Error('no');
            error.name = failWith;
            throw error;
        };
        assert.equal(await page.page.openTalkingCamera(), 'denied');
        assert.equal(page.page.talkingCamera().error, 'denied');
        assert.equal(page.page.talkingCamera().live, false);
        assert.equal(openFailure({ name: 'NotFoundError' }), 'none');
        assert.equal(openFailure({ name: 'NotReadableError' }), 'failed');
        assert.equal(openFailure(null), 'failed');

        // A camera round never gets it
        const cameraRound = videoPage();
        cameraRound.page.plan({ ...pageInput(), screen: 'finished' });
        assert.equal(cameraRound.page.talkingCamera().needed, false);
        assert.equal(await cameraRound.page.openTalkingCamera(), 'failed');
    },

    async 'a talking camera stopped while the browser still asks: the camera that arrives later is stopped, never left on'() {
        let answer = null;
        const late = new FakeTrack();
        const sound = new FakeTrack('audio');
        const camera = new TalkingCamera({
            getUserMedia: () => new Promise((resolve) => { answer = resolve; }),
            release: () => null,
        });
        const page = videoPage({ talkingCamera: camera });
        const finished = { ...pageInput(), state: simpleTimerState(), screen: 'finished', cameraTrack: null, cameraStatus: 'off' };
        page.page.lounge({ owns: true });
        page.page.plan(finished);

        const opening = page.page.openTalkingCamera();
        await Promise.resolve();
        assert.equal(typeof answer, 'function', 'the browser asks');

        // She leaves the page before answering (compete_video_page.js close())
        await page.page.close();
        answer({ getVideoTracks: () => [late], getTracks: () => [late, sound] });
        assert.equal(await opening, 'stopped');
        assert.equal(late.stops, 1, 'the lens light goes off');
        assert.equal(sound.stops, 1, 'nothing of the stream is kept');
        assert.equal(camera.isLive(), false);
        assert.equal(camera.track, null);
        assert.equal(camera.error, null, 'nothing went wrong to tell');

        // The next tap works as before
        const next = new FakeTrack();
        camera.getUserMedia = async () => ({ getVideoTracks: () => [next], getTracks: () => [next] });
        assert.equal(await camera.open(), 'ok');
        assert.equal(camera.isLive(), true);
        assert.equal(next.stops, 0);

        // Stopped while asking, then tapped again before the browser answered the first: the new tap asks anew and gets
        // its own camera; the old answer is stopped, a refusal of it says nothing
        camera.stop();
        let first = null;
        let second = null;
        camera.getUserMedia = () => new Promise((resolve, reject) => { first = { resolve, reject }; });
        const stale = camera.open();
        await Promise.resolve();
        camera.stop();
        camera.getUserMedia = () => new Promise((resolve) => { second = resolve; });
        const fresh = camera.open();
        assert.notEqual(fresh, stale, 'never handed the stopped question');
        await Promise.resolve();
        const third = new FakeTrack();
        second({ getVideoTracks: () => [third], getTracks: () => [third] });
        const refused = new Error('no');
        refused.name = 'NotAllowedError';
        first.reject(refused);
        assert.equal(await stale, 'stopped');
        assert.equal(await fresh, 'ok');
        assert.equal(camera.track, third);
        assert.equal(camera.error, null, 'the stopped question\'s refusal is nobody\'s');
        assert.equal(camera.opening, null);
    },

    'a simple timer: hearing the hosts joins the hall while solving, sound only; its end leaves it'() {
        const page = videoPage({ talkingCamera: new TalkingCamera({ getUserMedia: async () => { throw new Error('never'); } }) });
        const running = { ...pageInput(), state: simpleTimerState(), cameraTrack: null, cameraStatus: 'off' };

        page.page.plan(running);
        page.page.tick();
        assert.equal(page.applied.at(-1)?.hall ?? null, null, 'Hear off: no hall connection');

        page.page.stage({ live: true, voices: ['h:host'] });
        page.page.plan(running);
        page.page.tick();
        assert.equal(page.applied.at(-1).hall, 'camera');
        assert.equal(page.applied.at(-1).publish, false);
        assert.equal(page.applied.at(-1).camera, null, 'no camera while solving');

        page.page.stage({});
        page.page.plan(running);
        page.page.tick();
        assert.equal(page.applied.at(-1).hall, null);
    },

    'a simple timer\'s lobby: "Watch the stage here" by one tap - the Stage alone, never the Lounge, until the countdown'() {
        const storage = memoryStorage();
        const page = videoPage({ storage, talkingCamera: new TalkingCamera({ getUserMedia: async () => { throw new Error('never'); } }) });
        const waiting = { ...pageInput(), state: simpleTimerState(), screen: 'waiting', cameraTrack: null, cameraStatus: 'off' };
        const box = {};
        // Between two rounds the Lounge is open for them - its plan reaches the page as ever
        page.page.lounge({ owns: true, hear: true, voices: ['p:someone'], tiles: [{ identity: 'p:someone' }] });

        page.page.plan(waiting);
        page.page.tick();
        assert.equal(page.applied.at(-1)?.hall ?? null, null, 'nothing live: no hall');
        assert.equal(page.page.stageWatchOffered(), true, 'the offer waits for the Stage panel to show it with a live Stage');
        assert.equal(page.page.stageWatchInLobby(), true);

        // The Stage goes live: still no connection until the tap
        page.page.stage({ live: true, container: box, cameras: ['h:host'] });
        page.page.plan(waiting);
        page.page.tick();
        assert.equal(page.applied.at(-1)?.hall ?? null, null, 'a live Stage alone connects nobody');
        assert.equal(page.page.stageWatchOffered(), true);

        page.page.watchStage(true);
        page.page.plan(waiting);
        page.page.tick();
        assert.equal(page.applied.at(-1).hall, 'camera', 'in the hall on the tap');
        assert.equal(page.applied.at(-1).publish, false, 'nothing sent');
        assert.equal(page.applied.at(-1).camera, null);
        assert.equal(page.applied.at(-1).strip, false);
        assert.equal(page.lounge.hear, false, 'never the Lounge: no voices of it');
        assert.deepEqual(page.lounge.tiles, [], 'no tiles of it');
        assert.equal(page.lounge.voices, null);
        assert.equal(page.page.stageWatchOffered(), false, 'watching: no second offer');

        // The Lounge reads again meanwhile: still nothing of it reaches the runtime
        page.page.lounge({ owns: true, hear: true, voices: ['p:someone'], tiles: [{ identity: 'p:someone' }] });
        assert.equal(page.lounge.hear, false);

        // The countdown: the Stage panel goes (stage_panel.js unmount) - out of the hall, the Lounge's plan as it was
        page.page.stage({});
        page.page.watchStage(false);
        page.page.plan({ ...waiting, screen: 'countdown' });
        page.page.tick();
        assert.equal(page.applied.at(-1).hall, null, 'nobody heard: no connection while solving');
        assert.equal(page.lounge.hear, true, 'given back unchanged');

        // The tap counts as "Hear the hosts": the solve hears them from the countdown on, sound only (lounge_talk_panel.js)
        assert.equal(page.page.hostsWish(), 'hear');
        page.page.stage({ live: true, voices: ['h:host'] });
        page.page.plan({ ...waiting, screen: 'running' });
        page.page.tick();
        assert.equal(page.applied.at(-1).hall, 'camera');
        assert.equal(page.applied.at(-1).camera, null);

        // Never offered: before "I'm ready" here, taken over, a camera round's phone (in the hall anyway)
        assert.equal(page.page.lobbyWatchable({ ...waiting, ready: false }), false);
        assert.equal(page.page.lobbyWatchable({ ...waiting, takenOver: true }), false);
        assert.equal(page.page.lobbyWatchable({ ...waiting, screen: 'running' }), false);
        assert.equal(page.page.lobbyWatchable({ ...waiting, state: state() }), false);
        // The tap with the Stage not live: nothing to watch, no connection
        assert.equal(plan({ state: simpleTimerState(), screen: 'waiting', wants: { watch: true } }).room, null);
        assert.equal(plan({ state: simpleTimerState(), screen: 'finished', wants: { watch: true, stage: true } }).room, null, 'after Done the Lounge decides');
    },

    // ---- the page's part (compete_video_page.js): the controller's input in, the runtime's plan and the painting out

    async 'the page: an invitation from the heartbeat is offered after the finish, Join takes the phone into the studio'() {
        const page = videoPage();
        const finished = { ...pageInput(), screen: 'finished' };

        assert.equal(page.page.plan(finished), false, 'the round screens hold the camera themselves');
        page.page.tick();
        assert.deepEqual(page.applied.at(-1), {
            hall: 'camera', publish: true, listen: false, camera: finished.cameraTrack, holdCamera: false, strip: false, hostVideo: false, studio: false, voiceVolume: 1, hostsSilenced: false,
        });
        // Switch camera during the round: the controller's `cameraSwitching` reaches the runtime as `holdCamera`
        page.page.plan({ ...finished, cameraSwitching: true });
        page.page.tick();
        assert.equal(page.applied.at(-1).holdCamera, true);
        page.page.plan(finished);
        page.page.tick();

        page.page.heartbeat({ studioInviteId: INVITE }, page.now());
        page.page.plan(finished);
        page.page.tick();
        assert.equal(page.shown.get('videoInvite'), true);
        assert.equal(page.fields.get('videoInviteLeft'), 'video_invite_left time=2:00');

        await page.page.join();
        assert.deepEqual(page.answers, [{ inviteId: INVITE, answer: 'join' }]);
        page.page.plan(finished);
        page.page.tick();
        assert.equal(page.applied.at(-1).studio, true, 'joining: the studio wanted');
        assert.equal(page.applied.at(-1).hall, null, 'out of the hall');
        assert.equal(page.shown.get('videoInvite'), false);
        assert.equal(page.shown.get('videoStudio'), true);
        assert.equal(page.data.get('studio'), 'joining');

        page.events.onStudio({ type: 'connected' });
        page.page.plan(finished);
        page.page.tick();
        assert.equal(page.data.get('studio'), 'on_air');
        assert.equal(page.fields.get('videoStudioTitle'), 'video_studio_on_air');

        // Mute is its icon on a phone: the microphone as it is now, the name what a tap does
        for (const muted of [false, true]) {
            page.snapshot.micMuted = muted;
            page.page.plan(finished);
            page.page.tick();
            assert.deepEqual([page.shown.get('videoStudioMicOn'), page.shown.get('videoStudioMicOff')], [!muted, muted]);
            assert.equal(page.fields.get('videoStudioMic'), muted ? 'video_studio_unmute' : 'video_studio_mute');
        }

        page.snapshot.micMuted = false;

        // "Thank you": said once, back in the hall
        page.events.onStudio({ type: 'left', reason: PARTICIPANT_REMOVED });
        assert.deepEqual(page.notices, [['video_outcome_thanks', 'success']]);
        page.page.plan(finished);
        page.page.tick();
        assert.equal(page.applied.at(-1).hall, 'camera');
        assert.equal(page.applied.at(-1).studio, false);
        assert.equal(page.data.get('studio'), '');
        page.events.onStudio({ type: 'left', reason: CLIENT_INITIATED });
        assert.equal(page.notices.length, 1, 'never twice');
    },

    async 'the page: back after the server counted its guest as gone - said once, also after a reload, never "Thank you"'() {
        const onAirPage = async () => {
            const page = videoPage();
            const finished = { ...pageInput(), screen: 'finished' };
            page.page.heartbeat({ studioInviteId: INVITE }, page.now());
            page.page.plan(finished);
            page.page.tick();
            await page.page.join();
            page.events.onStudio({ type: 'connected' });
            page.page.heartbeat({ studioInviteId: null }, page.now());

            return page;
        };

        // A minute without a heartbeat is a short drop, and a "Thank you" stays one
        const short = await onAirPage();
        short.clock += 60_000;
        short.events.onStudio({ type: 'left', reason: PARTICIPANT_REMOVED });
        assert.deepEqual(short.notices, [['video_outcome_thanks', 'success']]);

        // Longer: the server took them out - before the page's first heartbeat, or right after it
        for (const beatsFirst of [false, true]) {
            const page = await onAirPage();
            page.clock += 63_000;

            if (beatsFirst) {
                page.page.heartbeat({ studioInviteId: null }, page.now());
            }

            page.events.onStudio({ type: 'left', reason: PARTICIPANT_REMOVED });
            page.page.plan({ ...pageInput(), screen: 'finished' });
            page.page.tick();
            assert.equal(page.shown.get('videoStudioLost'), true, `beats first: ${beatsFirst}`);
            assert.deepEqual(page.notices, [], 'a line that stays, not one that goes after seconds');
        }
    },

    async 'the page: "Your connection to the studio was lost" stays until it is closed or something new happens, also after a reload'() {
        const OTHER = INVITE.replace(/.$/, (last) => (last === '1' ? '2' : '1'));
        const open = (storage, { screen = 'finished', inviteId = INVITE } = {}) => {
            const page = videoPage({ storage });
            page.see = (on = screen) => {
                page.page.plan({ ...pageInput(), screen: on });
                page.page.tick();

                return page.shown.get('videoStudioLost');
            };
            page.page.stateStudio({ inviteId, status: 'ended', connectionLostAtMs: page.now() - 70_000 });

            return page;
        };

        // Not read before a reload: there again. A minute later still there - closed: never again on this device
        const storage = memoryStorage();
        assert.equal(open(storage).see(), true);
        const page = open(storage);
        assert.equal(page.see(), true);
        page.clock += 10 * MINUTE;
        assert.equal(page.see(), true);
        page.page.closeLost();
        assert.equal(page.see(), false);
        assert.equal(open(storage).see(), false);

        // Invited again: what matters now
        const invited = open(memoryStorage());
        assert.equal(invited.see(), true);
        invited.page.heartbeat({ studioInviteId: OTHER }, invited.now());
        assert.equal(invited.see(), false);

        // Never beside the clock of somebody who solves; a round that starts after it was read ends it
        const solving = open(memoryStorage(), { screen: 'running' });
        assert.equal(solving.see(), false);
        assert.equal(solving.see('finished'), true, 'nobody showed it before');
        assert.equal(solving.see('countdown'), false);
        assert.equal(solving.see('finished'), false);

        // Every screen: also the ones before the round's own, the first another phone shows
        const on = (screen, input = {}) => {
            const page = open(memoryStorage(), { screen });
            page.page.plan({ ...pageInput(), screen, ...input });
            page.page.tick();

            return page.shown.get('videoStudioLost');
        };

        for (const [screen, expected] of Object.entries({
            welcome: true, checklist: true, waiting: true, finished: true, timeup: true, after: true, countdown: false, running: false,
        })) {
            assert.equal(on(screen), expected, screen);
        }

        // Not on a device that is not the guest's: the organiser's preview, the one that gave way, a dead link, the second
        // screen - nor over the practice, which does not end it either
        assert.equal(on('welcome', { preview: true }), false, 'preview');
        assert.equal(on('taken_over', { takenOver: true }), false, 'taken over');
        assert.equal(on('dead_link', { linkDead: true }), false, 'dead link');
        assert.equal(on('second_screen', { secondScreen: true }), false, 'second screen');
        const practising = open(memoryStorage(), { screen: 'checklist' });
        assert.equal(practising.see(), true);
        practising.page.plan({ ...pageInput(), screen: 'practice', practice: true });
        practising.page.tick();
        assert.equal(practising.shown.get('videoStudioLost'), false, 'practice');
        assert.equal(practising.see(), true, 'after the practice');

        // An invitation that ended otherwise leaves no line
        const thanked = videoPage();
        thanked.page.stateStudio({ inviteId: INVITE, status: 'ended', connectionLostAtMs: null });
        thanked.page.plan({ ...pageInput(), screen: 'finished' });
        thanked.page.tick();
        assert.equal(thanked.shown.get('videoStudioLost'), false);
    },

    async 'the page: a reload on air sends nothing before "Go back to the studio", the microphone then as it was; Leave stays left'() {
        const storage = memoryStorage();
        const reload = () => {
            const page = videoPage({ storage });
            const finished = { ...pageInput(), screen: 'finished' };
            const step = () => {
                page.page.plan(finished);
                page.page.tick();

                return page.applied.at(-1);
            };

            return { page, step };
        };
        const onAir = (status = 'joined') => ({ inviteId: INVITE, status });
        // On air by an answer of this page, then the microphone off
        const first = reload();
        first.step();
        first.page.page.heartbeat({ studioInviteId: INVITE }, first.page.now());
        first.step();
        assert.equal(first.page.page.studioOnScreen, 'offer');
        await first.page.page.join();
        first.page.events.onStudio({ type: 'connected' });
        first.step();
        assert.equal(first.page.page.studioOnScreen, 'on');
        assert.deepEqual(first.page.startsMuted, [false]);
        first.page.page.mute();

        const muted = reload();
        muted.page.page.stateStudio(onAir());
        let plan = muted.step();
        assert.deepEqual([plan.studio, plan.hall], [false, 'camera']);
        assert.equal(muted.page.shown.get('videoStudioBack'), true);
        assert.equal(muted.page.shown.get('videoStudio'), false);
        assert.equal(muted.page.page.studioOnScreen, 'offer');
        muted.page.page.back();
        plan = muted.step();
        assert.deepEqual([plan.studio, plan.hall], [true, null]);
        assert.equal(muted.page.shown.get('videoStudioBack'), false);
        assert.deepEqual(muted.page.startsMuted, [true], 'the microphone starts off');
        muted.page.page.mute();

        const open = reload();
        open.page.page.stateStudio(onAir());
        open.step();
        open.page.page.back();
        assert.deepEqual(open.page.startsMuted, [false], 'turned on again before the reload');
        assert.deepEqual(open.page.answers, [], 'going back is no answer');

        // Leave: told until the server has it, once per try
        open.page.kinds.push('offline', 'server');
        open.page.page.leave();
        open.page.page.leave();
        await settle();
        assert.deepEqual(open.page.answers, [{ inviteId: INVITE, answer: 'leave' }]);
        assert.deepEqual(open.page.waits.map((wait) => wait.ms), [LEFT_RETRY_MS[0]]);
        open.page.page.networkIsBack();
        await settle();
        assert.equal(open.page.answers.length, 2, 'online again: at once');
        open.page.waits.at(-1).task();
        await settle();
        assert.equal(open.page.answers.length, 3);
        open.page.page.networkIsBack();
        await settle();
        assert.equal(open.page.answers.length, 3, 'the server has it');

        const left = reload();
        left.page.page.stateStudio(onAir('ended'));
        plan = left.step();
        assert.equal(plan.studio, false);
        assert.equal(left.page.shown.get('videoStudioBack'), false);
        assert.equal(left.page.page.studioOnScreen, null);
    },

    async 'the page: a Leave the server never heard of is told after a reload, by its own link - the invitation is never offered again'() {
        const storage = memoryStorage();
        const finished = { ...pageInput(), screen: 'finished' };
        const step = ({ page }) => {
            page.plan(finished);
            page.tick();
        };
        const before = videoPage({ storage, kinds: ['offline', 'offline', 'offline'] });
        before.page.stateStudio({ inviteId: INVITE, status: 'joined' });
        step(before);
        before.page.back();
        step(before);
        before.page.leave();
        await settle();
        assert.equal(before.answers.length, 1);
        before.page.close();

        // Another person's link on the same device has nothing to tell
        const other = videoPage({ storage, participantId: 'somebody-else' });
        await settle();
        assert.deepEqual(other.answers, []);

        // Still offline: kept for the next page, and the state that does not know yet offers nothing
        const offline = videoPage({ storage, kinds: ['server'] });
        offline.page.stateStudio({ inviteId: INVITE, status: 'joined' });
        step(offline);
        assert.equal(offline.page.studioOnScreen, null);
        await settle();
        assert.deepEqual(offline.answers, [{ inviteId: INVITE, answer: 'leave' }]);
        offline.page.close();

        // A newer invitation is its own: offered, and nothing is said of it
        const next = '018d0050-0000-7000-8000-0000000000bb';
        const told = videoPage({ storage });
        told.page.stateStudio({ inviteId: next, status: 'joined' });
        step(told);
        assert.equal(told.page.studioOnScreen, 'offer');
        await settle();
        assert.deepEqual(told.answers, [{ inviteId: INVITE, answer: 'leave' }]);

        const after = videoPage({ storage });
        await settle();
        assert.deepEqual(after.answers, [], 'the server has it');

        // The controller says whose link it is before it hands over the invitations it heard of meanwhile
        const controller = readFileSync(new URL('../assets/controllers/compete_controller.js', import.meta.url), 'utf8');
        assert.match(controller, /this\.videoPage\.of\(this\.leftStudios\);\s+for \(const \[kind, \.\.\.args\] of this\.videoHints/);

        // A device that keeps nothing still leaves
        const broken = { getItem: () => { throw new Error('off'); }, setItem: () => { throw new Error('off'); }, removeItem: () => { throw new Error('off'); } };
        const bare = videoPage({ storage: broken });
        bare.page.stateStudio({ inviteId: INVITE, status: 'joined' });
        step(bare);
        bare.page.leave();
        await settle();
        assert.equal(bare.answers.length, 1);
    },

    async 'the page: a Leave told before the video chunk came is not offered either - the state may be older than it'() {
        const storage = memoryStorage();
        const earlier = videoPage({ storage, kinds: ['offline'] });
        earlier.page.leftStudios.left(INVITE);
        await settle();
        earlier.page.close();

        // The controller tells it at the page's start, the chunk is still loading
        const told = new LeftStudios({ api: { studioAnswer: async () => ({ kind: 'ok' }) }, storage, participantId: PARTICIPANT });
        await settle();
        const late = videoPage();
        late.page.of(told);
        late.page.stateStudio({ inviteId: INVITE, status: 'joined' });
        late.page.plan({ ...pageInput(), screen: 'finished' });
        late.page.tick();
        assert.equal(late.page.studioOnScreen, null);
    },

    async 'a Leave the server never heard of is told by a page without live video too: no media server, no chunk'() {
        const storage = memoryStorage();
        const asked = [];
        const waits = [];
        const kinds = ['server', 'offline'];
        const timers = { set: (task, ms) => waits.push({ task, ms }), clear: () => {} };
        const page = () => new LeftStudios({
            api: createCompeteApi({
                urls: { studioAnswer: `/api/compete/t/studio-invites/${STUDIO_INVITE_PLACEHOLDER}` },
                fetch: async (url, { body }) => {
                    asked.push([url, JSON.parse(body)]);
                    const kind = kinds.shift();

                    if (kind === 'offline') {
                        throw new Error('offline');
                    }

                    return new Response(JSON.stringify({ studio: { inviteId: INVITE, status: 'ended' } }), { status: kind === 'server' ? 503 : 200, headers: { 'Content-Type': 'application/json' } });
                },
            }),
            storage,
            participantId: PARTICIPANT,
            timers,
        });
        const earlier = page();
        earlier.left(INVITE);
        await settle();
        earlier.close();

        const now = page();
        await settle();
        assert.equal(now.waiting.size, 1);
        assert.equal(waits.at(-1).ms, LEFT_RETRY_MS[0]);
        now.networkIsBack();
        await settle();
        assert.equal(now.waiting.size, 0);
        assert.deepEqual(asked, Array(3).fill([`/api/compete/t/studio-invites/${INVITE}`, { answer: 'leave' }]));
        page();
        await settle();
        assert.equal(asked.length, 3, 'the server has it');

        // The controller makes it before anything asks whether the page has live video, and tells again once online
        const controller = readFileSync(new URL('../assets/controllers/compete_controller.js', import.meta.url), 'utf8');
        assert.match(controller, /this\.clock\.sync\(\);\n[^}]*\n {8}this\.leftStudios = new LeftStudios\(\{ api: this\.api, storage: this\.storage, participantId: this\.participantId \}\);/);
        assert.match(controller, /studioAnswer: this\.urlsValue\?\.studioAnswer/);
        assert.match(controller, /this\.leftStudios\.networkIsBack\(\);/);
    },

    async 'the runtime: a studio joined again starts with the microphone as it was'() {
        for (const muted of [true, false]) {
            const { video, rooms } = runtime();
            video.startStudioMuted(muted);
            video.apply({ ...HALL_CAMERA, hall: null, publish: false, camera: new FakeTrack('video'), studio: true });
            await settle();
            assert.equal(video.snapshot().micMuted, muted);
            const microphone = rooms.sessions[0].published().find(({ source }) => source === 'microphone');
            assert.equal(microphone.track.enabled, !muted);
        }
    },

    'the organiser\'s switches reach an open page with its next state: video and "see each other" before, during and after the round - the same camera (stream SP)'() {
        const page = videoPage();
        const camera = new FakeTrack();
        // The page's input on a screen, with the round's switches as the newest state says
        const on = (screen, { video = true, seeEachOther = false, startedAtMs = null, stoppedAtMs = null, now = START - MINUTE } = {}) => {
            const s = state({ video, seeEachOther, startedAtMs, stoppedAtMs });
            page.clock = now;

            return { ...pageInput(), state: s, screen, view: deriveView(s, now), serverNowMs: now, cameraTrack: camera };
        };
        const step = (input) => {
            const holds = page.page.plan(input);
            page.page.tick();

            return { holds, applied: page.applied.at(-1) };
        };

        // Before the round (waiting): in the hall; "see each other" on - the strip shows; off again
        let now = step(on('waiting'));
        assert.equal(now.applied.hall, 'camera');
        assert.equal(now.applied.camera, camera);
        now = step(on('waiting', { seeEachOther: true }));
        assert.equal(now.applied.strip, true);
        assert.equal(page.shown.get('videoStrip'), false, 'no other camera yet: no empty box saying so');
        page.snapshot.cameras = 1;
        now = step(on('waiting', { seeEachOther: true }));
        assert.equal(now.applied.strip, true);
        assert.equal(page.shown.get('videoStrip'), true, 'the strip once it has a camera');
        assert.equal(page.shown.get('videoStripAway'), false);
        page.snapshot.picturesAway = true;
        step(on('waiting', { seeEachOther: true }));
        assert.equal(page.shown.get('videoStripAway'), true, 'why names stand where pictures were');
        page.snapshot.picturesAway = false;
        now = step(on('waiting', { seeEachOther: false }));
        assert.equal(now.applied.strip, false);
        assert.equal(page.shown.get('videoStrip'), false);

        // Video off: out of the hall, the quiet line empty - on again: back with the very same track
        now = step(on('waiting', { video: false }));
        assert.equal(now.applied.hall, null);
        assert.equal(now.applied.publish, false);
        assert.equal(page.fields.get('videoStatus'), '');
        now = step(on('waiting'));
        assert.equal(now.applied.hall, 'camera');
        assert.equal(now.applied.camera, camera);

        // During the solve: off and on again - the strip never shows while puzzling, the screen holds the camera itself
        const running = { startedAtMs: START, now: START + MINUTE };
        now = step(on('running', { ...running, seeEachOther: true }));
        assert.equal(now.applied.hall, 'camera');
        assert.equal(now.applied.strip, false, 'never during the solve');
        assert.equal(now.holds, false);
        now = step(on('running', { ...running, video: false }));
        assert.equal(now.applied.hall, null);
        assert.equal(now.holds, false, 'the round screens keep the camera without video');
        now = step(on('running', running));
        assert.equal(now.applied.hall, 'camera');

        // After the round: video holds the camera for the hall - switched off, the camera is let go as without video
        const after = { startedAtMs: START, stoppedAtMs: START + 2 * MINUTE, now: START + 3 * MINUTE };
        now = step(on('after', after));
        assert.equal(now.holds, true);
        assert.equal(now.applied.publish, true);
        now = step(on('after', { ...after, video: false }));
        assert.equal(now.holds, false);
        assert.equal(now.applied.hall, null);

        assert.equal(camera.stops, 0, 'the page\'s camera track is never stopped by video');
        assert.deepEqual(page.notices, []);
    },

    async 'video switched off while on air in the studio: the studio ends - switched on again, the phone is back in the hall (stream SP)'() {
        const page = videoPage();
        const finished = { ...pageInput(), screen: 'finished' };
        page.page.plan(finished);
        page.page.heartbeat({ studioInviteId: INVITE }, page.now());
        page.page.plan(finished);
        page.page.tick();
        await page.page.join();
        page.events.onStudio({ type: 'connected' });
        page.page.plan(finished);
        page.page.tick();
        assert.equal(page.data.get('studio'), 'on_air');

        const off = state({ video: false, startedAtMs: START });
        page.page.plan({ ...finished, state: off });
        page.page.tick();
        assert.equal(page.applied.at(-1).studio, false, 'the studio is left');
        assert.equal(page.applied.at(-1).hall, null);
        assert.equal(page.page.studio.outcome, 'unavailable');

        page.page.plan(finished);
        page.page.tick();
        assert.equal(page.applied.at(-1).hall, 'camera');
        assert.equal(page.applied.at(-1).studio, false, 'never back on air by itself');
    },

    async 'the runtime: the hall left when video goes off and joined again when it comes back - the camera track the same, never stopped (stream SP)'() {
        const { video, rooms, server } = runtime();
        const camera = new FakeTrack();

        video.apply({ ...HALL_CAMERA, camera });
        await settle();
        video.apply({ ...HALL_CAMERA, camera, hall: null, publish: false });
        await settle();
        assert.equal(rooms.sessions[0].left, true);
        assert.equal(video.snapshot().hall, 'off');

        video.apply({ ...HALL_CAMERA, camera });
        await settle();
        assert.equal(rooms.sessions.length, 2, 'a new connection');
        assert.deepEqual(server.requests, [{ room: 'hall', role: 'camera' }, { room: 'hall', role: 'camera' }]);
        assert.deepEqual(rooms.sessions[1].published(), [{ track: camera, source: 'camera' }]);
        assert.equal(camera.stops, 0);
        assert.equal(camera.readyState, 'live');
    },

    async 'the lounge\'s camera (F2): published only for a venue read after the join; the session filters by the lounge\'s list'() {
        const { video, rooms, timers } = runtime();
        const camera = new FakeTrack();
        // After the round: the puzzle camera does not go out for the round any more (publish false)
        video.apply({ ...HALL_CAMERA, camera, publish: false });
        await settle();
        const [session] = rooms.sessions;
        const cameraOut = () => {
            const calls = session.calls.filter(([name, track]) => (name === 'publish' || name === 'unpublish') && track === camera);

            return calls.at(-1)?.[0] === 'publish';
        };
        const seen = ['h:*', `p:${OTHER}`];
        assert.equal(cameraOut(), false);
        assert.equal(session.calls.some(([name]) => name === 'setCameras'), false, 'no list: nothing filtered (every page but the lounge)');

        // An answer from before the join never publishes
        video.lounge({ cameras: seen, showCamera: true, cameraAsOfMs: timers.now() - 1 });
        await settle();
        assert.equal(cameraOut(), false, 'a stale answer');
        assert.deepEqual(session.calls.filter(([name]) => name === 'setCameras').at(-1), ['setCameras', seen]);
        assert.equal(video.loungeStatus().cameraShown, false);

        await timers.advance(1_000);
        video.lounge({ cameras: seen, showCamera: true, cameraAsOfMs: timers.now() });
        await settle();
        assert.equal(cameraOut(), true, 'a read after the join');
        assert.equal(video.loungeStatus().cameraShown, true);

        // Stopped by a host / turned off: the next read says so - unpublished
        video.lounge({ cameras: seen, showCamera: false, cameraAsOfMs: timers.now() });
        await settle();
        assert.equal(cameraOut(), false);

        // Taken out: a rejoin never publishes from the old answer
        video.lounge({ cameras: seen, showCamera: true, cameraAsOfMs: timers.now() });
        await settle();
        assert.equal(cameraOut(), true);
        session.disconnect(PARTICIPANT_REMOVED);
        await settle();
        await timers.advance(10_000);
        await settle();
        const again = rooms.sessions[1];
        assert.ok(again);
        assert.equal(again.calls.some(([name, track]) => name === 'publish' && track === camera), false, 'the stale answer publishes nothing after a rejoin');
        assert.deepEqual(again.calls.filter(([name]) => name === 'setCameras').at(-1), ['setCameras', seen], 'the list goes to the new session');

        // Leaving the lounge: the filter is lifted
        video.lounge({});
        await settle();
        assert.deepEqual(again.calls.filter(([name]) => name === 'setCameras').at(-1), ['setCameras', null]);
    },

    async 'the lounge-only camera goes out at most 640x360 (LOUNGE_CAMERA_SIZE); the round\'s puzzle camera at its own size'() {
        const { video, rooms, timers } = runtime();
        const camera = new FakeTrack();
        video.apply({ ...HALL_CAMERA, camera, publish: false });
        await settle();
        const [session] = rooms.sessions;
        const limit = () => session.calls.filter(([name]) => name === 'limitCamera').at(-1)?.[1];
        assert.equal(limit(), undefined, 'nothing out: nothing asked');

        await timers.advance(1_000);
        video.lounge({ cameras: ['h:*'], showCamera: true, cameraAsOfMs: timers.now() });
        await settle();
        assert.deepEqual(limit(), { width: 640, height: 360 });
        assert.deepEqual(LOUNGE_CAMERA_SIZE, { width: 640, height: 360 });

        // The round's camera (publish): its own size, also while the lounge shows it
        video.apply({ ...HALL_CAMERA, camera, publish: true });
        video.lounge({ cameras: ['h:*'], showCamera: true, cameraAsOfMs: timers.now() });
        await settle();
        assert.equal(limit(), null);
        assert.equal(session.calls.filter(([name]) => name === 'limitCamera').length, 2, 'asked only when it changes');
    },

    async 'a reload with the venue held back (#1053 walk, ~4.5 s): what goes out is the round\'s puzzle camera to the hosts (plan.publish on finished / after), never the lounge\'s'() {
        // The finished screen and the after screen inside AFTER_ROUND_CAMERA_MS publish the puzzle camera by the round's
        // rules (hallPlan) - to the hosts only; no venue answer is needed for it, and it is not the lounge's camera
        const ended = state({ startedAtMs: START, stoppedAtMs: START + 10 * MINUTE, entry: { finishedAtMs: START + 9 * MINUTE } });
        const endAt = START + 10 * MINUTE;
        assert.equal(plan({ state: ended, screen: 'finished', serverNowMs: endAt + MINUTE }).publish, true, 'finished: the puzzle camera');
        assert.equal(plan({ state: ended, screen: 'after', serverNowMs: endAt + MINUTE }).publish, true, 'after, inside the window: the puzzle camera');

        for (const publish of [true, false]) {
            const { video, rooms, timers } = runtime();
            const camera = new FakeTrack();
            video.apply({ ...HALL_CAMERA, camera, publish });
            await settle();
            await timers.advance(4_500);
            await settle();
            const [session] = rooms.sessions;
            const out = session.calls.filter(([name, track]) => (name === 'publish' || name === 'unpublish') && track === camera).at(-1)?.[0] === 'publish';
            assert.equal(out, publish, publish ? 'the puzzle camera goes out at once after the join - no venue read needed' : 'no venue read yet: nothing of the lounge goes out');
            assert.equal(video.loungeStatus().cameraShown, false, 'not the lounge\'s camera');
        }
    },

    async 'the lounge\'s tiles (F2): only the cameras shown are received - small layer, the spotlight the top one, a page turn spread, gone = let go'() {
        const { video, rooms, timers } = runtime();
        video.apply({ ...HALL_CAMERA, camera: new FakeTrack(), publish: false });
        await settle();
        const [session] = rooms.sessions;
        const ids = Array.from({ length: 10 }, (_, i) => `018d0050-0000-0000-0000-0000000003${String(i).padStart(2, '0')}`);
        const people = ids.map((id, i) => participantCamera(id, `P${i}`));
        session.setList([moderator(), ...people]);
        await settle();
        assert.ok(people.every((person) => person.camera.isDesired === false), 'no tiles: nobody received (no auto-subscribe)');

        const elements = ids.map(() => new FakeElement('video'));
        const tile = (i, high = false) => ({ key: `participant:${ids[i]}`, identity: `p:${ids[i]}`, element: elements[i], high });
        video.lounge({ cameras: ['h:*', ...ids.map((id) => `p:${id}`)], tiles: [0, 1, 2, 3, 4, 5].map((i) => tile(i)) });
        await settle();
        const received = () => people.map((person) => person.camera.isDesired);
        assert.equal(received().filter(Boolean).length, LOUNGE_NEW_TILES_PER_STEP, 'at most 4 new at once - each starts on the top layer');
        // A subscription that lands re-reports the room (TrackSubscribed / videoUpdate): still the same step
        session.setList([moderator(), ...people]);
        await settle();
        assert.equal(received().filter(Boolean).length, LOUNGE_NEW_TILES_PER_STEP, 'the room reported again within the step: no more');
        assert.equal(video.loungeStatus().canShowCamera, true, 'this device holds the camera in the hall');
        await timers.advance(LOUNGE_TILE_STEP_MS);
        await settle();
        assert.deepEqual(received(), [true, true, true, true, true, true, false, false, false, false]);
        assert.ok(people.slice(0, 6).every((person) => person.camera.dimensions === STRIP_LAYER), 'tiles take the small layer');
        assert.equal(session.calls.filter(([name, sid, tag]) => name === 'attach' && sid.startsWith('cam-') && tag === 'VIDEO').length, 6, 'each into its tile');

        // Tapped: the spotlight's layer
        video.lounge({ cameras: ['h:*', ...ids.map((id) => `p:${id}`)], tiles: [tile(0, true), tile(1), tile(2), tile(3), tile(4), tile(5)] });
        await settle();
        assert.equal(people[0].camera.dimensions, SPOTLIGHT_LAYER);
        assert.equal(people[1].camera.dimensions, STRIP_LAYER);

        // The next page: the old ones are let go at once
        video.lounge({ cameras: ['h:*', ...ids.map((id) => `p:${id}`)], tiles: [6, 7, 8, 9].map((i) => tile(i)) });
        await settle();
        assert.ok(received().slice(0, 6).every((value) => value === false), 'the old page is let go at once');
        assert.ok(received().slice(6).filter(Boolean).length <= LOUNGE_NEW_TILES_PER_STEP);
        await timers.advance(LOUNGE_TILE_STEP_MS);
        await settle();
        assert.deepEqual(received(), [false, false, false, false, false, false, true, true, true, true]);
        assert.ok(session.calls.some(([name, sid]) => name === 'detach' && sid === `cam-${ids[0]}`));

        // Out of the lounge: nothing received
        video.lounge({});
        await settle();
        assert.ok(received().every((value) => value === false));
    },

    async 'voices first: the strip lets its cameras go on a line that loses both, names stand on the cards, and they come back in parts'() {
        const { video, rooms, timers, containers } = runtime({ voicesFirst: true });
        const { session, line } = await thinLine(video, rooms, timers);
        video.apply({ ...HALL_CAMERA, camera: new FakeTrack(), publish: false, strip: true });
        const people = Array.from({ length: 12 }, (_, i) => participantCamera(`018d0050-0000-0000-0000-0000000003${String(i).padStart(2, '0')}`, `P${String(i).padStart(2, '0')}`));
        people[0].country = 'cz';
        session.setList([moderator(), ...people]);
        await settle();
        const received = () => people.filter((person) => person.camera.isDesired).length;
        const cards = () => containers.strip.children.filter((tile) => tile.classList.contains('is-without-picture'));
        const nameOf = (tile) => tile.children[1].textContent;
        await line(30, 0, 0);
        assert.deepEqual([received(), cards().length, video.snapshot().picturesAway], [12, 0, false]);
        assert.equal(nameOf(containers.strip.children[0]), 'P00');

        await line(HEAVY_SECONDS, 40, 30);
        assert.deepEqual([received(), cards().length, video.snapshot().picturesAway], [0, 12, true]);
        assert.ok(people.every((person) => person.camera.atOnce), 'the line is free now, not in 10-15 s');
        assert.equal(nameOf(containers.strip.children[0]), '\u{1F1E8}\u{1F1FF} P00');
        session.setList([moderator(), ...people]);
        await settle();
        assert.equal(received(), 0, 'the room reported again changes nothing');

        await line(CLEAN_SECONDS, 0, 0);
        assert.deepEqual([received(), cards().length], [2, 10]);
        await line(STEP_AFTER_MS / 1000, 0, 0);
        assert.equal(received(), 8);
        await line(STEP_AFTER_MS / 1000, 0, 0);
        assert.deepEqual([received(), cards().length, video.snapshot().picturesAway], [12, 0, false]);
        assert.equal(nameOf(containers.strip.children[0]), 'P00');
    },

    async 'voices first: the lounge lets its tiles go and asks for none of them again meanwhile; who stands on the stage stays'() {
        const { video, rooms, timers } = runtime({ voicesFirst: true });
        const { session, line } = await thinLine(video, rooms, timers);
        video.apply({ ...HALL_CAMERA, camera: new FakeTrack(), publish: false });
        const ids = [OTHER, '018d0050-0000-0000-0000-000000000204', '018d0050-0000-0000-0000-000000000205'];
        const people = ids.map((id, i) => participantCamera(id, `P${i}`));
        let again = 0;
        people.forEach((person) => {
            person.camera.resubscribe = async () => { again++; };
        });
        const elements = ids.map(() => Object.assign(new FakeElement('video'), { frames: 0, getVideoPlaybackQuality() { return { totalVideoFrames: this.frames++ }; } }));
        session.setList([moderator(), ...people]);
        await settle();
        video.stage({ cameras: [`p:${ids[2]}`], live: true, container: new FakeElement('div') });
        video.lounge({ cameras: ['h:*', ...ids.map((id) => `p:${id}`)], tiles: ids.map((id, i) => ({ key: `participant:${id}`, identity: `p:${id}`, element: elements[i], high: i === 0 })) });
        await settle();
        await line(5, 0, 0);
        assert.deepEqual(people.map((person) => person.camera.dimensions), [SPOTLIGHT_LAYER, STRIP_LAYER, SPOTLIGHT_LAYER]);
        await line(HEAVY_SECONDS, 40, 30);
        assert.deepEqual(people.map((person) => person.camera.isDesired), [false, false, true]);
        assert.deepEqual([video.loungeStatus().picturesAway, video.loungeStatus().withoutPicture], [true, [`p:${ids[0]}`, `p:${ids[1]}`]]);
        elements.forEach((element) => { element.getVideoPlaybackQuality = () => ({ totalVideoFrames: 7 }); });
        elements[2].getVideoPlaybackQuality = function () { return { totalVideoFrames: this.frames++ }; };
        await line(40, 40, 0);
        assert.equal(again, 0);
        // The next page of the lounge meanwhile: a card at once, never asked for
        const late = participantCamera('018d0050-0000-0000-0000-000000000206', 'P3');
        const tile = (id, i) => ({ key: `participant:${id}`, identity: `p:${id}`, element: elements[i] ?? new FakeElement('video'), high: i === 0 });
        session.setList([moderator(), ...people, late]);
        video.lounge({ cameras: ['h:*', ...ids.map((id) => `p:${id}`), late.identity], tiles: [tile(ids[0], 0), tile(late.identity.slice(2), 3)] });
        await settle();
        assert.deepEqual([late.camera.isDesired, video.loungeStatus().withoutPicture], [false, [`p:${ids[0]}`, late.identity]]);
        video.lounge({ cameras: ['h:*', ...ids.map((id) => `p:${id}`)], tiles: ids.map(tile) });
        await settle();
        await line(CLEAN_SECONDS, 0, 0);
        assert.deepEqual([people[0].camera.isDesired, people[0].camera.dimensions, people[1].camera.isDesired], [true, STRIP_LAYER, false], 'the large one first, and small');
    },

    async 'voices first: a second screen lets the host\'s camera go, takes it back small, then large; off, nothing is read and nothing let go'() {
        const { video, rooms, timers, containers } = runtime({ voicesFirst: true });
        const { session, line } = await thinLine(video, rooms, timers, { ...HALL_CAMERA, hall: 'screen', camera: null, publish: false, hostVideo: true });
        const host = moderator({ camera: remotePublication('cam-host') });
        session.setList([host]);
        await settle();
        await line(5, 0, 0);
        assert.deepEqual([host.camera.isDesired, host.camera.dimensions], [true, SPOTLIGHT_LAYER], 'large on a good line');
        await line(HEAVY_SECONDS, 40, 30);
        assert.deepEqual([host.camera.isDesired, containers.host.children.length, containers.host.children[0].classList.contains('is-without-picture')], [false, 1, true]);
        await line(CLEAN_SECONDS, 0, 0);
        assert.deepEqual([host.camera.isDesired, host.camera.dimensions], [true, STRIP_LAYER]);
        await line(600, 0, 0);
        assert.equal(host.camera.dimensions, SPOTLIGHT_LAYER);
        await line(HEAVY_SECONDS, 40, 30);
        assert.equal(host.camera.isDesired, false);

        const off = runtime();
        const other = await thinLine(off.video, off.rooms, off.timers);
        const camera = participantCamera(OTHER, 'P');
        off.video.apply({ ...HALL_CAMERA, camera: new FakeTrack(), publish: false, strip: true });
        other.session.setList([moderator(), camera]);
        await settle();
        await other.line(30, 40, 30);
        assert.deepEqual([other.reads(), camera.camera.isDesired, off.video.snapshot().picturesAway], [0, true, false]);
    },

    async 'voices first: pictures that break alone, a voice that breaks alone and a round without live video change nothing'() {
        const { video, rooms, timers } = runtime({ voicesFirst: true });
        const { session, line, reads } = await thinLine(video, rooms, timers);
        video.apply({ ...HALL_CAMERA, camera: new FakeTrack(), publish: false, strip: true });
        const person = participantCamera(OTHER, 'P');
        session.setList([moderator(), person]);
        await settle();
        const same = () => [person.camera.isDesired, person.camera.dimensions, video.snapshot().picturesAway];
        await line(60, 0, 80);
        assert.deepEqual(same(), [true, STRIP_LAYER, false], 'only the pictures');
        await line(60, 80, 0);
        assert.deepEqual(same(), [true, STRIP_LAYER, false], 'only the voice: its own sender');

        // The round's video turned off: out of the hall, nothing is read any more
        const before = reads();
        video.apply({ ...HALL_CAMERA, hall: null, camera: null, publish: false });
        await settle();
        await timers.advance(60_000);
        assert.ok(reads() <= before + 1);

        // ... or never on: no room, no reading, nothing said
        const without = runtime({ voicesFirst: true });
        without.video.apply({ ...HALL_CAMERA, hall: null, camera: null, publish: false });
        await without.timers.advance(60_000);
        assert.deepEqual([without.rooms.sessions.length, without.video.snapshot().picturesAway, without.video.loungeStatus().picturesAway], [0, false, false]);
    },

    async 'voices first: the last voice leaves while the pictures are let go - nothing is received then, and they come back'() {
        const { video, rooms, timers } = runtime({ voicesFirst: true });
        const { session, line } = await thinLine(video, rooms, timers);
        video.apply({ ...HALL_CAMERA, camera: new FakeTrack(), publish: false, strip: true });
        const person = participantCamera(OTHER, 'P');
        session.setList([moderator(), person]);
        await settle();
        await line(5, 50, 50);
        assert.equal(person.camera.isDesired, false);
        session.received = async () => [];
        await timers.advance(120_000);
        await settle();
        assert.equal(person.camera.isDesired, true);
    },

    async 'a tile scrolled out of sight is not without a picture: WebKit\'s own count stands there, the other one goes on'() {
        const { video, rooms, timers } = runtime();
        video.apply({ ...HALL_CAMERA, camera: new FakeTrack(), publish: false });
        await settle();
        const person = participantCamera(OTHER, 'P');
        let again = 0;
        person.camera.resubscribe = async () => { again++; };
        let drawn = () => {};
        const element = Object.assign(new FakeElement('video'), {
            getVideoPlaybackQuality: () => ({ totalVideoFrames: 40 }),
            requestVideoFrameCallback: (fn) => { drawn = fn; return 1; },
            cancelVideoFrameCallback: () => { drawn = () => {}; },
        });
        rooms.sessions[0].setList([moderator(), person]);
        await settle();
        video.lounge({ cameras: ['h:*', `p:${OTHER}`], tiles: [{ key: 'one', identity: `p:${OTHER}`, element, high: false }] });
        await settle();

        for (let second = 0; second < 60; second++) {
            drawn();
            await timers.advance(PICTURE_CHECK_MS);
            await settle();
        }

        assert.deepEqual([again, video.loungeStatus().withoutPicture], [0, []]);
    },

    async 'the large tile stands still: small first, nothing subscribed to again; large again after it moved for a while'() {
        const { tile, person, again, seconds, sync } = await largeTile();
        await seconds(10, 20);
        assert.deepEqual([person.camera.dimensions, again.length], [SPOTLIGHT_LAYER, 0]);
        await seconds(4, 0);
        assert.deepEqual([person.camera.dimensions, again.length], [STRIP_LAYER, 0], 'small, the same subscription');
        await sync();
        assert.equal(person.camera.dimensions, STRIP_LAYER, 'the next change of the room does not make it large again');
        await seconds(LARGE_AFTER_MS / 1000 - 1, 20);
        assert.equal(person.camera.dimensions, STRIP_LAYER);
        await seconds(3, 20);
        assert.deepEqual([person.camera.dimensions, again.length], [SPOTLIGHT_LAYER, 0]);

        // That one stood still as well: the wait for the next large one doubles
        await seconds(4, 0);
        await seconds(LARGE_AFTER_MS / 1000 + 5, 20);
        assert.equal(person.camera.dimensions, STRIP_LAYER);
        await seconds(LARGE_AFTER_MS / 1000, 20);
        assert.equal(person.camera.dimensions, SPOTLIGHT_LAYER);

        // Small again by a tap: watched as the others are
        await seconds(4, 0);
        await tile(false);
        assert.equal(person.camera.dimensions, STRIP_LAYER);
        await tile(true);
        assert.equal(person.camera.dimensions, SPOTLIGHT_LAYER, 'opened anew');
    },

    async 'a host\'s picture on a second screen stands still: small first, then subscribed to again, large after it moved - the tile stays as it is'() {
        const hosted = async (tells, options = {}) => {
            const { video, rooms, timers, containers } = runtime({ random: () => 0, ...options });
            let drawn = () => {};
            let stopped = 0;
            const create = video.createElement;
            video.createElement = (tag) => (tag === 'video' && tells
                ? Object.assign(create(tag), { requestVideoFrameCallback: (fn) => { drawn = fn; return 1; }, cancelVideoFrameCallback: () => { stopped++; } })
                : create(tag));
            video.apply({ ...HALL_CAMERA, hall: 'screen', camera: null, publish: false, hostVideo: true });
            await settle();
            const host = moderator({ camera: remotePublication('cam-host') });
            let again = 0;
            host.camera.resubscribe = async () => { again++; };
            const sync = async () => { rooms.sessions[0].setList([host]); await settle(); };
            await sync();

            return {
                video, host, containers, sync, again: () => again, stopped: () => stopped,
                seconds: async (count, each) => {
                    for (let second = 0; second < count; second++) {
                        Array.from({ length: each }).forEach(() => drawn());
                        await timers.advance(PICTURE_CHECK_MS);
                        await settle();
                    }
                },
            };
        };
        const page = await hosted(true);
        const [tile] = page.containers.host.children;
        await page.seconds(10, 20);
        assert.deepEqual([page.host.camera.dimensions, page.again()], [SPOTLIGHT_LAYER, 0], 'moving: large');
        await page.seconds(4, 0);
        assert.deepEqual([page.host.camera.dimensions, page.again()], [STRIP_LAYER, 0]);
        await page.sync();
        assert.equal(page.host.camera.dimensions, STRIP_LAYER, 'the next change of the room leaves it small');
        await page.seconds(5, 0);
        assert.equal(page.again(), 1);
        await page.seconds(60, 0);
        assert.deepEqual([page.containers.host.children, tile.classList.contains('is-without-picture')], [[tile], false]);
        await page.seconds(LARGE_AFTER_MS / 1000 + 3, 20);
        assert.equal(page.host.camera.dimensions, SPOTLIGHT_LAYER);

        // The host goes: nothing is counted any more
        const { again } = page;
        const before = again();
        page.host.camera = null;
        await page.sync();
        await page.seconds(30, 0);
        assert.deepEqual([page.containers.host.children.length, page.stopped(), again()], [0, 1, before]);

        // Every second screen sees it at once: each asks at a moment of its own, and the pauses after it stay apart
        const late = await hosted(true, { random: () => 0.99 });
        await late.seconds(10, 20);
        await late.seconds(5, 0);
        assert.equal(late.host.camera.dimensions, SPOTLIGHT_LAYER, 'the other one asked two seconds ago');
        await late.seconds(2, 0);
        assert.deepEqual([late.host.camera.dimensions, late.again()], [STRIP_LAYER, 0]);
        await late.seconds(5, 0);
        assert.equal(late.again(), 1);
        // It moves again on all of them at once, too: large at a moment of its own
        await late.seconds(LARGE_AFTER_MS / 1000 + 3, 20);
        assert.equal(late.host.camera.dimensions, STRIP_LAYER, 'the other one is large by now');
        await late.seconds(4, 20);
        assert.equal(late.host.camera.dimensions, SPOTLIGHT_LAYER);

        const silent = await hosted(false);
        await silent.seconds(60, 0);
        assert.deepEqual([silent.host.camera.dimensions, silent.again()], [SPOTLIGHT_LAYER, 0], 'a browser that does not tell its pictures: nothing is claimed');
    },

    async 'a host\'s picture made small: large again with the host\'s next tile, the session remembers a person\'s size'() {
        const { page, host, sync, seconds } = await hostOnASecondScreen();
        await seconds(10, 20);
        await seconds(5, 0);
        assert.equal(host.camera.dimensions, STRIP_LAYER);

        // Gone and back: the same session, the same camera to it
        const { camera } = host;
        host.camera = null;
        await sync();
        assert.equal(page.containers.host.children.length, 0);
        host.camera = camera;
        await sync();
        assert.equal(camera.dimensions, SPOTLIGHT_LAYER);
        await seconds(10, 20);
        await sync();
        assert.equal(camera.dimensions, SPOTLIGHT_LAYER);
    },

    async 'a host\'s tile in a part of the page that is not shown is not judged, and its time starts anew when it is'() {
        let isShown = false;
        const { page, host, again, seconds } = await hostOnASecondScreen({ getClientRects: () => (isShown ? [{}] : []) });
        await seconds(10 * 60, 0);
        assert.deepEqual([host.camera.dimensions, again()], [SPOTLIGHT_LAYER, 0], 'no picture is drawn there, none is missing');
        isShown = true;
        await seconds(2, 0);
        assert.equal(host.camera.dimensions, SPOTLIGHT_LAYER, 'two seconds since it is shown');
        await seconds(3, 0);
        assert.deepEqual([host.camera.dimensions, again()], [STRIP_LAYER, 0]);
        isShown = false;
        await seconds(10 * 60, 0);
        assert.deepEqual([again(), page.containers.host.children.length], [0, 1]);
    },

    async 'a host\'s picture that stands still for long is asked for once a minute, only while the page is visible and the host is there'() {
        let isVisible = true;
        const { video, rooms, timers } = (() => {
            const it = runtime({ random: () => 0, isVisible: () => isVisible });
            const create = it.video.createElement;
            it.video.createElement = (tag) => (tag === 'video' ? Object.assign(create(tag), { requestVideoFrameCallback: () => 1, cancelVideoFrameCallback: () => {} }) : create(tag));

            return it;
        })();
        video.apply({ ...HALL_CAMERA, hall: 'screen', camera: null, publish: false, hostVideo: true });
        await settle();
        const host = moderator({ camera: remotePublication('cam-host') });
        const asked = [];
        host.camera.resubscribe = async () => { asked.push(timers.now()); };
        const sync = async () => { rooms.sessions[0].setList([host]); await settle(); };
        const pass = async (seconds) => {
            for (let second = 0; second < seconds; second++) {
                await timers.advance(PICTURE_CHECK_MS);
                await settle();
            }
        };
        await sync();
        await pass(10 * 60);
        const late = asked.slice(3);
        assert.equal(late.length, 9, 'three in the first minute, one in each after it');
        assert.deepEqual(late.slice(1).map((ms, n) => ms - late[n]), Array(8).fill(RARELY_EVERY_MS));

        isVisible = false;
        await pass(5 * 60);
        assert.equal(asked.length, 12, 'nobody sees it');
        isVisible = true;
        await pass(10);
        assert.ok(asked.length > 12, 'somebody looks again');

        host.camera = null;
        const before = asked.length;
        await sync();
        await pass(5 * 60);
        assert.equal(asked.length, before, 'the host left');
    },

    async 'the large tile: small brings nothing - subscribed to again, three times a minute at most, then the name alone until it moves'() {
        const { video, tile, again, seconds } = await largeTile();
        await seconds(10, 20);
        const stopped = again.now();
        await seconds(6, 0);
        assert.equal(again.length, 0, 'the small size has its time');
        await seconds(3, 0);
        assert.equal(again.length, 1);
        await seconds(LARGE_NO_PICTURE_MS / 1000 - 12, 0);
        assert.deepEqual(video.loungeStatus().withoutPicture, []);
        await seconds(6, 0);
        assert.deepEqual(video.loungeStatus().withoutPicture, [`p:${OTHER}`]);
        assert.ok(again.filter((at) => at - stopped < 60_000).length <= SUBSCRIPTIONS_A_MINUTE);
        const tried = again.length;
        await seconds(180, 0);
        assert.equal(again.length, tried, 'never more');

        // Closed and opened by a tap: asked for once more, the name stays until a picture comes
        await tile(false);
        await seconds(60, 0);
        assert.equal(again.length, tried);
        await tile(true);
        await seconds(10, 0);
        assert.deepEqual([again.length, video.loungeStatus().withoutPicture], [tried + 1, [`p:${OTHER}`]]);
        await seconds(3, 20);
        assert.deepEqual(video.loungeStatus().withoutPicture, []);
    },

    async 'the large tile: nothing is asked for while nobody could see it, for the Stage, for a browser that does not tell its pictures, or while it is let go for the voices'() {
        const shown = { drawn: true, visible: true };
        const covered = await largeTile({ isVisible: () => shown.visible, nextDraw: (fn) => shown.drawn && fn() });
        await covered.seconds(5, 20);
        shown.drawn = false;
        await covered.seconds(60, 0);
        shown.drawn = true;
        await covered.seconds(2, 20);
        shown.visible = false;
        await covered.seconds(60, 0);
        shown.visible = true;
        covered.person.camera.isMuted = true;
        await covered.seconds(60, 0);
        assert.deepEqual([covered.person.camera.dimensions, covered.again.length], [SPOTLIGHT_LAYER, 0]);

        const silent = await largeTile({ tells: false });
        await silent.seconds(5, 20);
        await silent.seconds(5, 0);
        assert.deepEqual([silent.person.camera.dimensions, silent.again.length], [SPOTLIGHT_LAYER, 0], 'as before');
        await silent.seconds(3, 0);
        assert.equal(silent.again.length, 1, 'as every other tile: after 6 s');

        const onStage = await largeTile();
        onStage.video.stage({ cameras: [`p:${OTHER}`], live: true, container: new FakeElement('div') });
        await settle();
        await onStage.seconds(5, 20);
        await onStage.seconds(5, 0);
        assert.equal(onStage.person.camera.dimensions, SPOTLIGHT_LAYER);

        const thin = await largeTile({ voicesFirst: true });
        await thin.line(5, 0, 0, 20);
        await thin.line(HEAVY_SECONDS, 40, 30, 20);
        assert.equal(thin.person.camera.isDesired, false);
        await thin.line(4, 40, 0, 0);
        assert.deepEqual([thin.person.camera.isDesired, thin.again.length], [false, 0]);
        // Back small for the voices, and it moves: the large one waits for the line, not for the picture
        await thin.line(CLEAN_SECONDS + 40, 0, 0, 20);
        assert.deepEqual([thin.person.camera.isDesired, thin.person.camera.dimensions], [true, STRIP_LAYER]);
    },

    async 'a tile without a picture (the walk: 6 of ~200 empty for 36-261 s): subscribed to again after 6 s, 3 times with a growing wait, then the name alone - until a frame comes'() {
        let visible = true;
        const { video, rooms, timers, events } = runtime({ isVisible: () => visible });
        video.apply({ ...HALL_CAMERA, camera: new FakeTrack(), publish: false });
        await settle();
        const [session] = rooms.sessions;
        const ids = [OTHER, '018d0050-0000-0000-0000-000000000204'];
        const people = ids.map((id, i) => participantCamera(id, `P${i}`));
        const again = [];
        // With an identity of its own: a subscription from nothing. Without: off and on
        people[0].camera.resubscribe = async () => {
            again.push(timers.now());
        };
        const elements = ids.map(() => Object.assign(new FakeElement('video'), { frames: 0, getVideoPlaybackQuality() { return { totalVideoFrames: this.frames }; } }));
        session.setList([moderator(), ...people]);
        await settle();
        const tiles = ids.map((id, i) => ({ key: `participant:${id}`, identity: `p:${id}`, element: elements[i], high: false }));
        video.lounge({ cameras: ['h:*', ...ids.map((id) => `p:${id}`)], tiles });
        await settle();
        const from = timers.now();
        // The second one's picture comes, 20 frames a second; the first one's never
        const pass = async (ms) => {
            for (let i = 0; i < ms / PICTURE_CHECK_MS; i++) {
                elements[1].frames += 20;
                await timers.advance(PICTURE_CHECK_MS);
                await settle();
            }
        };
        await pass(NO_PICTURE_MS - PICTURE_CHECK_MS);
        assert.deepEqual(again, [], 'a first frame may take a while');
        await pass(120_000);
        const waits = Array.from({ length: NO_PICTURE_TRIES }, (_, i) => NO_PICTURE_MS * NO_PICTURE_GROWTH ** i);
        const gaps = again.map((at, i) => at - (i === 0 ? from : again[i - 1]));
        assert.equal(again.length, NO_PICTURE_TRIES, 'never more');
        gaps.forEach((gap, i) => assert.ok(gap >= waits[i] && gap <= waits[i] + PICTURE_CHECK_MS, `try ${i + 1} after ${gap} ms`));
        assert.deepEqual(video.loungeStatus().withoutPicture, [`p:${OTHER}`], 'the name alone; the one with a picture is left alone');
        assert.equal(people[1].camera.isDesired, true);

        // It comes after all: the picture is back at once
        const changes = events.changes;
        elements[0].frames = 3;
        await pass(PICTURE_CHECK_MS);
        assert.deepEqual(video.loungeStatus().withoutPicture, []);
        assert.ok(events.changes > changes, 'the panel is told');

        // A frame or two, then still again: no endless row of new subscriptions - the tries start over only after a lasting picture
        await pass(60_000);
        assert.equal(again.length, NO_PICTURE_TRIES);
        assert.deepEqual(video.loungeStatus().withoutPicture, [`p:${OTHER}`]);

        for (let i = 0; i <= PICTURE_LASTS_MS / PICTURE_CHECK_MS; i++) {
            elements[0].frames += 20;
            await pass(PICTURE_CHECK_MS);
        }

        // Nobody could see one: the camera paused by its person, the page hidden - nothing is tried
        people[0].camera.isMuted = true;
        await pass(60_000);
        people[0].camera.isMuted = false;
        visible = false;
        await pass(60_000);
        visible = true;
        assert.equal(again.length, NO_PICTURE_TRIES, 'nothing to try');
        await pass(NO_PICTURE_MS);
        assert.equal(again.length, NO_PICTURE_TRIES + 1, 'a picture that lasted and stopped: tried again');

        // Without resubscribe(): off and on
        const calls = [];
        people[1].camera.setSubscribed = function (on) {
            this.isDesired = on;
            calls.push(on);
        };
        const stopped = elements[1].frames;

        for (let i = 0; i < NO_PICTURE_MS / PICTURE_CHECK_MS + 1; i++) {
            elements[1].frames = stopped;
            await timers.advance(PICTURE_CHECK_MS);
        }

        assert.deepEqual(calls.slice(0, 2), [false, true]);

        // Gone from the lounge: nothing is looked at any more
        video.lounge({});
        await settle();
        const tried = again.length;
        await timers.advance(60_000);
        assert.equal(again.length, tried);

        // A browser that counts nothing: the picture's own clock
        assert.equal(framesOf({ videoWidth: 320, currentTime: 4.5, getVideoPlaybackQuality: () => ({ totalVideoFrames: 0 }) }), 4.5);
        assert.equal(framesOf({ videoWidth: 0, currentTime: 4.5 }), 0, 'no picture at all');
    },

    'the page (F2): the lounge\'s camera holds the camera, and the strip steps aside while the lounge shows the cameras'() {
        const page = videoPage();
        const ended = state({ startedAtMs: START, stoppedAtMs: START - 20 * MINUTE, seeEachOther: true });
        const at = START + 60 * MINUTE;
        const input = { ...pageInput(), state: ended, screen: 'finished', view: deriveView(ended, at), serverNowMs: at };
        assert.equal(page.events.serverNow(), page.now(), 'since when the camera goes out is said by the server\'s clock');
        page.page.plan(input);
        page.page.tick();
        const held = page.page.plan(input);
        page.page.lounge({ cameras: ['h:*'], showCamera: true, cameraAsOfMs: 5, owns: true });
        assert.equal(page.page.plan(input), true, 'the lounge\'s camera keeps it running');
        assert.equal(held, false, 'the round alone does not hold it any more');
        page.page.tick();
        assert.equal(page.applied.at(-1).strip, false, 'no strip beside the tiles');
        assert.deepEqual(page.lounge.cameras, ['h:*']);
        page.page.lounge({});
        assert.equal(page.page.plan(input), held);
    },

    'the page: an invitation never shown (the participant was solving) ends without a word'() {
        const page = videoPage();
        const running = { ...pageInput(), screen: 'running' };
        page.page.plan(running);
        page.page.heartbeat({ studioInviteId: INVITE }, page.now());
        page.page.tick();
        assert.equal(page.shown.get('videoInvite'), false, 'never during the solve');
        page.clock += INVITE_ANSWER_MS;
        page.page.plan(running);
        page.page.tick();
        assert.equal(page.page.studio.outcome, 'expired');
        assert.deepEqual(page.notices, []);
    },

    'the page: the after screen holds the camera for the hall; a second screen gets the line and the host'() {
        const page = videoPage();
        const ended = state({ startedAtMs: START, stoppedAtMs: START + MINUTE });
        const at = START + 2 * MINUTE;
        assert.equal(page.page.plan({ ...pageInput(), state: ended, screen: 'after', view: deriveView(ended, at), serverNowMs: at }), true);

        const second = videoPage();
        const running = state({ startedAtMs: START });
        const input = { ...pageInput(), state: running, screen: 'second_screen', view: deriveView(running, START + MINUTE), serverNowMs: START + MINUTE, secondScreen: true, ready: false };
        assert.equal(second.page.plan(input), false);
        second.page.tick();
        assert.equal(second.applied.at(-1).hall, 'screen');
        assert.equal(second.applied.at(-1).hostVideo, true);
        assert.equal(second.fields.get('videoSecondLine'), 'left time=29:00');
        assert.equal(second.shown.get('videoWatchLink'), true);

        // The camera phone was invited: the second screen only says so
        second.page.heartbeat({ studioInviteId: INVITE }, START + MINUTE);
        second.page.tick();
        assert.equal(second.shown.get('videoInviteElsewhere'), true);
        assert.equal(second.shown.get('videoInvite'), false);
    },

    'the page: "Watch the stage here" on a pair\'s following phone only - in the hall as a screen for the stage alone after the tap, out again after'() {
        const finished = state({ startedAtMs: START, stoppedAtMs: START + MINUTE });
        const at = START + 2 * MINUTE;
        const following = { ...pageInput(), state: { ...finished, team: { id: 'team-1' } }, screen: 'finished', view: deriveView(finished, at), serverNowMs: at, ready: false };
        const one = videoPage();
        one.page.plan(following);
        one.page.tick();
        assert.equal(one.page.stageWatchOffered(), true, 'offered');
        assert.equal(one.applied.at(-1).hall, null, 'never by itself');
        one.page.watchStage(true);
        one.page.plan(following);
        one.page.tick();
        assert.deepEqual([one.applied.at(-1).hall, one.applied.at(-1).publish, one.applied.at(-1).hostVideo], ['screen', false, false]);
        // "Participants see each other" on: still the stage alone - never the participants' strip (review of #1398)
        const seeing = state({ seeEachOther: true, startedAtMs: START, stoppedAtMs: START + MINUTE });
        const followingSeeing = { ...following, state: { ...seeing, team: { id: 'team-1' } }, view: deriveView(seeing, at) };
        one.page.plan(followingSeeing);
        one.page.tick();
        assert.deepEqual([one.applied.at(-1).hall, one.applied.at(-1).strip], ['screen', false], 'no strip on a phone watching the stage only');
        one.page.watchStage(false);
        one.page.plan(following);
        one.page.tick();
        assert.equal(one.applied.at(-1).hall, null, 'the stage gone: out of the hall');

        // A person's own phone before its "I'm ready", a page without an entry: nothing offered
        const own = videoPage();
        own.page.plan({ ...following, state: finished });
        assert.equal(own.page.stageWatchOffered(), false);
        const none = videoPage();
        none.page.plan({ ...following, state: { ...state({ entry: null }), team: { id: 'team-1' } } });
        assert.equal(none.page.stageWatchOffered(), false);
    },

    // Coordinator after the walk of #1398: the stage panel asks whether this device would go on air (the plan, never the join)
    'the page: canStand() = the hall gives this device the camera role - null before a plan, false without "I\'m ready" here'() {
        const page = videoPage();
        assert.equal(page.page.canStand(), null, 'no plan yet');
        page.page.plan(pageInput());
        assert.equal(page.page.canStand(), true, 'ready here: the camera role');
        page.page.plan({ ...pageInput(), ready: false });
        assert.equal(page.page.canStand(), false, 'never "I\'m ready" on this device');
        page.page.plan({ ...pageInput(), secondScreen: true });
        assert.equal(page.page.canStand(), false, 'a screen only');
    },

    // Coordinator: somebody the stage shows is above - never a Lounge tile too (their camera stays for the stage's tile)
    'the page: the lounge\'s cameras leave out whoever the stage shows on this page, and take them back when it no longer does'() {
        const page = videoPage();
        page.loungeCameras = [{ identity: 'p:olivia', kind: 'participant', id: 'o' }, { identity: 'p:arthur', kind: 'participant', id: 'a' }];
        assert.deepEqual(page.page.loungeCameras().map((camera) => camera.identity), ['p:olivia', 'p:arthur']);
        const box = {};
        page.page.stage({ cameras: ['p:olivia', 'h:anna'], live: true, container: box });
        assert.deepEqual(page.page.loungeCameras().map((camera) => camera.identity), ['p:arthur'], 'on the stage: not in the lounge');
        assert.deepEqual(page.stagePlan.cameras, ['p:olivia', 'h:anna'], 'the stage still asks for her camera');
        page.page.stage({ cameras: ['p:olivia'], live: true, container: null });
        assert.deepEqual(page.page.loungeCameras().map((camera) => camera.identity), ['p:olivia', 'p:arthur'], 'no stage drawn here: back in the lounge');
        page.page.stage();
        assert.deepEqual(page.page.loungeCameras().map((camera) => camera.identity), ['p:olivia', 'p:arthur']);
    },

    // 2026-12-24: the stage's Mute reached the runtime only through the page - and the lounge panel asks the page whether
    // its person stands on the stage (its own microphone, camera and Raise hand step aside)
    'the page: standing and muted go to the runtime; who listens hears when standing changes, once'() {
        const page = videoPage();
        const told = [];
        const off = page.page.onStageStanding((on) => told.push(on));
        assert.equal(page.page.standsOnStage(), false);
        page.page.stage({ cameras: [], live: true, container: {}, standing: true, standingAsOfMs: 1, muted: true });
        assert.equal(page.stagePlan.muted, true, 'Mute reaches the runtime: the camera alone goes out');
        assert.equal(page.page.standsOnStage(), true);
        page.page.stage({ cameras: [], live: true, container: {}, standing: true, standingAsOfMs: 2 });
        assert.equal(page.stagePlan.muted, false, 'Unmute');
        page.page.stage({ cameras: [], live: true, container: {}, standing: false, muted: true });
        assert.equal(page.stagePlan.muted, false, 'never muted off the stage');
        assert.deepEqual(told, [true, false], 'told on each change only');
        off();
        page.page.stage({ cameras: [], live: true, container: {}, standing: true });
        assert.deepEqual(told, [true, false], 'stopped listening');
    },

    'the page: "speaking" of a second screen only while the hall is there; the tap for the sound is a banner only where the row of the hosts does not ask'() {
        const page = videoPage();
        page.snapshot.speaking = ['Hannah Host'];
        page.page.plan(pageInput());
        page.page.tick();
        assert.equal(page.shown.get('videoSpeaking'), true);
        assert.equal(page.fields.get('videoSpeaking'), 'video_host_speaking_name name=Hannah Host');

        // The SDK resuming a dropped connection: the voice is not there now
        page.snapshot.hall = 'reconnecting';
        page.page.tick();
        assert.equal(page.shown.get('videoSpeaking'), false);
        assert.equal(page.data.get('video'), 'retrying');

        page.snapshot.hall = 'connected';
        page.snapshot.audioBlocked = true;
        page.page.tick({ wakeTapShown: false });
        assert.equal(page.shown.get('videoAudioTap'), false, 'the row asks');
        page.page.plan({ ...pageInput(), screen: 'checklist' });
        page.page.tick({ wakeTapShown: true });
        assert.equal(page.shown.get('videoAudioTap'), false, 'its tap lets the voice go too');
        page.page.tick({ wakeTapShown: false });
        assert.equal(page.shown.get('videoAudioTap'), true);
    },

    // ---- the hosts' row (hosts_voice.js, _hosts_row.html.twig, venue-parts.md §2 "As built: hearing the hosts")

    'the row: empty until a host was live, who talks by the level, "Nobody is talking" only after 10 s without a word'() {
        const page = videoPage();
        const row = rowOf(page);
        page.page.plan(pageInput());
        assert.equal(row(), 'none');
        // Quiet for ever: no host was live in this round
        page.wall += QUIET_AFTER_MS * 6;
        assert.equal(row(), 'none');
        // Live, not a word yet
        page.page.stageAir(true);
        assert.equal(row(), 'quiet');
        assert.equal(page.fields.get('hostsLine'), 'video_hosts_quiet');
        page.snapshot.talking = ['Ida'];
        assert.equal(row(), 'talking');
        assert.equal(page.fields.get('hostsLine'), 'video_hosts_talking_name name=Ida');
        // A breath, a longer pause: the words stand still
        page.snapshot.talking = [];

        for (const pause of [500, QUIET_AFTER_MS - 501]) {
            page.wall += pause;
            assert.equal(row(), 'talking', `${pause} ms`);
        }

        page.wall += 1;
        assert.equal(row(), 'quiet');
        // Two at once: the name shown stays, no flicker between them
        page.snapshot.talking = ['Ben'];
        assert.equal(row(), 'talking');
        page.snapshot.talking = ['Ida', 'Ben'];
        row();
        assert.equal(page.fields.get('hostsLine'), 'video_hosts_talking_name name=Ben');
        page.snapshot.talking = ['Ida'];
        row();
        assert.equal(page.fields.get('hostsLine'), 'video_hosts_talking_name name=Ida');
        // Nobody live any more: said at once, not after the ten seconds of a pause - and the row stays, nothing jumps
        page.snapshot.talking = [];
        page.page.stageAir(false);
        assert.equal(row(), 'not_live');
        assert.equal(page.fields.get('hostsLine'), 'video_hosts_not_live');
        page.wall += QUIET_AFTER_MS * 10;
        assert.equal(row(), 'not_live');
        // One part of the row at a time
        assert.deepEqual(ROW_PARTS.filter((part) => page.shown.get(part)), ['hostsVoice']);
    },

    'the row: a host who left the Stage is not "talking" for ten more seconds, with another one still live; a call counts as live while it lasts'() {
        const page = videoPage();
        const row = rowOf(page);
        page.page.plan(pageInput());
        page.page.stageAir(true);
        Object.assign(page.snapshot, { hostHere: true, talking: ['Ida'], listed: ['Ida', 'Ben'] });
        assert.equal(row(), 'talking');
        // A pause of somebody who is there
        page.snapshot.talking = [];
        page.wall += 1000;
        assert.equal(row(), 'talking');
        // Ida left, Ben is live and silent
        page.snapshot.listed = ['Ben'];
        assert.equal(row(), 'quiet');
        page.snapshot.talking = ['Ben'];
        row();
        assert.equal(page.fields.get('hostsLine'), 'video_hosts_talking_name name=Ben');

        // The one named dies while the other one talks: still on the server's list, the other one is named at once
        Object.assign(page.snapshot, { listed: ['Ida', 'Ben'], talking: ['Ben', 'Ida'] });
        row();
        assert.equal(page.fields.get('hostsLine'), 'video_hosts_talking_name name=Ben');
        page.snapshot.talking = ['Ida'];
        assert.equal(row(), 'talking');
        assert.equal(page.fields.get('hostsLine'), 'video_hosts_talking_name name=Ida');

        // Nobody on the Stage, a call from the control room: live as long as the microphone is open
        Object.assign(page.snapshot, { talking: ['Eva'], calling: true, listed: null });
        page.page.stageAir(false);
        assert.equal(row(), 'talking');
        page.snapshot.talking = [];
        assert.equal(row(), 'talking', 'a breath');
        page.snapshot.calling = false;
        assert.equal(row(), 'not_live');
    },

    'the row: a live host\'s page dies - "lost the connection", then "No host is live right now", never "Nobody is talking"'() {
        const page = videoPage();
        const row = rowOf(page);
        page.page.plan(pageInput());
        page.page.stageAir(true);
        Object.assign(page.snapshot, { hostHere: true, talking: ['Ida'], listed: ['Ida'] });
        row();
        // Gone from the video, still on the server's list for its 30 s
        Object.assign(page.snapshot, { hostHere: false, talking: [], hostLost: 'Ida' });
        page.wall += 6000;
        assert.equal(row(), 'lost');
        // The server let them go
        Object.assign(page.snapshot, { hostLost: null, listed: null });
        page.page.stageAir(false);
        page.wall += 24_000;
        assert.equal(row(), 'lost');
        page.wall += LOST_KEPT_MS;
        assert.equal(row(), 'not_live');
        // Back on the Stage
        page.page.stageAir(true);
        page.snapshot.hostHere = true;
        assert.equal(row(), 'quiet');
    },

    'the heartbeat says whether this device hears the hosts: on, silenced, waiting for a tap - nothing where it is not its matter'() {
        const page = videoPage();
        const row = rowOf(page);
        const says = () => { row(); return page.page.hearing(); };
        assert.equal(page.page.hearing(), null, 'before the first frame');
        page.page.plan(pageInput());
        assert.equal(says(), 'on');
        page.snapshot.audioBlocked = true;
        assert.equal(says(), 'waiting');
        page.page.silenceHosts();
        assert.equal(says(), 'silenced');
        // Whether the row has to stay for "Sound on" in a round still to solve (compete.scss)
        assert.equal(page.data.get('hostsLive'), '0');
        page.page.stageAir(true);
        row();
        assert.equal(page.data.get('hostsLive'), '1');
        page.snapshot.audioBlocked = false;
        page.page.hearHosts();
        assert.equal(says(), 'on');
        page.page.plan({ ...pageInput(), soundHere: false });
        assert.equal(says(), null, 'the other device has the sound');

        const simple = videoPage();
        simple.page.plan({ ...pageInput(), state: simpleTimerState({ startedAtMs: START }), cameraTrack: null, cameraStatus: 'off' });
        rowOf(simple)();
        assert.equal(simple.page.hearing(), 'waiting', '"Hear the hosts" not tapped');
    },

    'the row: "Sound off" for this round on this device, also after a reload; the next round begins with the sound'() {
        const storage = memoryStorage();
        const page = videoPage({ storage });
        const row = rowOf(page);
        page.page.plan(pageInput());
        page.snapshot.talking = ['Ida'];
        assert.equal(row(), 'talking');
        assert.equal(page.applied.at(-1).hostsSilenced, false);
        const told = [];
        page.page.onHosts(() => told.push(page.page.hostsWish()));
        page.page.silenceHosts();
        assert.equal(row(), 'silenced');
        assert.equal(page.applied.at(-1).hostsSilenced, true);
        assert.deepEqual(told, ['none']);
        assert.deepEqual(ROW_PARTS.filter((part) => page.shown.get(part)), ['hostsSilenced']);

        // The page loaded again
        const again = videoPage({ storage });
        again.page.plan(pageInput());
        assert.equal(rowOf(again)(), 'silenced', 'before anybody is live or talks too: the way back is there');
        assert.equal(again.applied.at(-1).hostsSilenced, true);

        // The next round
        const next = { ...pageInput(), state: state({ startedAtMs: START }) };
        next.state.round.id = 'another-round';
        again.page.plan(next);
        again.snapshot.talking = ['Ida'];
        assert.equal(rowOf(again)(), 'talking');
        assert.equal(again.applied.at(-1).hostsSilenced, false);

        page.page.hearHosts();
        assert.equal(row(), 'talking');
        assert.deepEqual(told, ['none', 'hear']);
    },

    'the row: one request to tap at a time - none beside "Tap here once", nor in the moment its tap needs to work'() {
        const page = videoPage();
        const row = rowOf(page);
        page.page.plan(pageInput());
        page.snapshot.talking = ['Ida'];
        page.snapshot.audioBlocked = true;
        page.wall += TAP_AFTER_MS * 5;
        assert.equal(row({ wakeTapShown: true }), 'none');
        // Tapped: the browser starts the sound a moment later
        assert.equal(row({ wakeTapShown: false }), 'talking');
        page.wall += TAP_AFTER_MS - 1;
        assert.equal(row(), 'talking');
        page.snapshot.audioBlocked = false;
        page.wall += 10;
        assert.equal(row(), 'talking', 'never a blink of "Tap here to hear the hosts"');
        // Held back later (a call, an alarm): the row asks, by itself
        page.snapshot.audioBlocked = true;
        row();
        page.wall += TAP_AFTER_MS;
        assert.equal(row(), 'tap');
        assert.deepEqual(ROW_PARTS.filter((part) => page.shown.get(part)), ['hostsTap']);
    },

    'the row: sound held back before the first host of the round - it asks at once, on every screen that has it'() {
        for (const screen of ['waiting', 'countdown', 'running', 'finished']) {
            const page = videoPage();
            const row = rowOf(page);
            page.page.plan({ ...pageInput(), screen });
            page.snapshot.audioBlocked = true;
            row();
            page.wall += TAP_AFTER_MS;
            assert.equal(row(), 'tap', screen);
            assert.equal(page.shown.get('videoAudioTap'), false, `${screen}: asked once`);
            page.snapshot.audioBlocked = false;
            assert.equal(row(), 'none', `${screen}: nobody was live, the row is empty again`);
        }
    },

    'the row does not ask (silenced, a simple timer that never asked for the hosts): the banner does, for a voice of the Lounge only'() {
        const silenced = videoPage();
        silenced.page.plan({ ...pageInput(), screen: 'finished' });
        silenced.page.silenceHosts();
        const timer = videoPage();
        timer.page.plan({ ...pageInput(), state: simpleTimerState(), screen: 'finished', cameraTrack: null, cameraStatus: 'off' });

        for (const page of [silenced, timer]) {
            const row = rowOf(page);
            page.snapshot.audioBlocked = true;
            row();
            page.wall += TAP_AFTER_MS;
            assert.notEqual(row(), 'tap');
            assert.equal(page.shown.get('videoAudioTap'), false, 'nothing to hear');
            page.snapshot.loungeVoices = 1;
            row();
            assert.equal(page.shown.get('videoAudioTap'), true);
            row({ wakeTapShown: true });
            assert.equal(page.shown.get('videoAudioTap'), false, 'one request at a time');
        }

        silenced.page.plan(pageInput());
        rowOf(silenced)();
        assert.equal(silenced.shown.get('videoAudioTap'), false, 'never while solving');
    },

    'the row: a host who fell out, and no connection - with what to do; another host still live is no loss'() {
        const page = videoPage();
        const row = rowOf(page);
        page.page.plan(pageInput());
        page.page.stageAir(true);
        page.snapshot.hostHere = true;
        assert.equal(row(), 'quiet');
        page.snapshot.hostHere = false;
        page.snapshot.hostLost = 'Ida';
        assert.equal(row(), 'lost');
        assert.deepEqual([page.fields.get('hostsNoteTitle'), page.fields.get('hostsNoteText')], ['video_hosts_lost_name name=Ida', 'video_hosts_lost_solving']);
        page.page.plan({ ...pageInput(), screen: 'waiting' });
        row();
        assert.equal(page.fields.get('hostsNoteText'), 'video_hosts_lost_waiting');
        // Nobody of the stage any more: said until somebody is back
        page.snapshot.hostLost = null;
        assert.equal(row(), 'lost');
        page.snapshot.hostHere = true;
        assert.equal(row(), 'quiet');
        page.snapshot.hostHere = false;
        page.snapshot.hostLost = 'Ida';
        row();
        page.snapshot.hostLost = null;
        page.wall += LOST_KEPT_MS;
        assert.equal(row(), 'quiet', 'never for the rest of the round');

        // No answers, or the video hall away
        page.page.plan({ ...pageInput(), online: false });
        assert.equal(row(), 'offline');
        assert.deepEqual([page.fields.get('hostsNoteTitle'), page.fields.get('hostsNoteText')], ['video_hosts_offline', 'video_hosts_offline_help']);
        page.page.plan({ ...pageInput(), screen: 'waiting', online: false });
        assert.notEqual(row(), 'offline', 'the lobby: the page\'s own banner says it');
        page.page.plan(pageInput());
        page.snapshot.hall = 'reconnecting';
        assert.equal(row(), 'offline');

        // A round nobody hosted: the page's own banner, the row stays empty
        const alone = videoPage();
        alone.page.plan({ ...pageInput(), online: false });
        assert.equal(rowOf(alone)(), 'none');
    },

    'the row of a simple timer: "Hear the hosts" while they are live, one tap for the round, no connection before it'() {
        const storage = memoryStorage();
        const page = videoPage({ storage });
        const row = rowOf(page);
        const solving = { ...pageInput(), state: simpleTimerState({ startedAtMs: START }), cameraTrack: null, cameraStatus: 'off' };
        page.snapshot.hall = 'off';
        page.page.plan(solving);
        assert.equal(page.page.hostsWish(), 'ask');
        assert.equal(row(), 'none');
        page.page.stageAir(true);
        assert.equal(row(), 'hear');
        assert.equal(page.applied.at(-1)?.hall ?? null, null, 'a connection each: none before the tap');
        page.page.stageAir(false);
        assert.equal(row(), 'none', 'nothing to hear, nothing offered');

        page.page.hearHosts();
        assert.equal(page.page.hostsWish(), 'hear');
        page.page.stage({ live: true, voices: ['h:ida'] });
        page.page.plan(solving);
        page.page.tick();
        assert.equal(page.applied.at(-1).hall, 'camera');
        page.snapshot.hall = 'connected';
        page.snapshot.talking = ['Ida'];
        assert.equal(row(), 'talking');

        // Loaded again: heard on without another tap
        const again = videoPage({ storage });
        again.page.plan(solving);
        assert.equal(again.page.hostsWish(), 'hear');
    },

    'the row is on the one device with the sound that holds the entry - not on the filming phone, a taken over page or a practice'() {
        const page = videoPage();
        const row = rowOf(page);
        page.snapshot.talking = ['Ida'];

        for (const [change, expected] of [[{}, 'talking'], [{ soundHere: false }, 'none'], [{ practice: true }, 'none'], [{ screen: 'checklist' }, 'none'], [{ screen: 'finished' }, 'talking'], [{ takenOver: true }, 'none']]) {
            page.page.plan({ ...pageInput(), ...change });
            assert.equal(row(), expected, JSON.stringify(change));
        }
    },

    async 'the page tells the audio session: a microphone before the browser is asked for it, a host who talks'() {
        const page = videoPage();
        const { mediaDevices } = globalThis.navigator;
        let openWhenAsked = null;
        Object.defineProperty(globalThis.navigator, 'mediaDevices', {
            configurable: true,
            value: { getUserMedia: async () => { openWhenAsked = audioSession.microphones.size; } },
        });

        try {
            await page.events.getMicrophone();
        } finally {
            Object.defineProperty(globalThis.navigator, 'mediaDevices', { configurable: true, value: mediaDevices });
        }

        assert.equal(openWhenAsked, 1);
        page.page.plan(pageInput());
        page.snapshot.speaking = ['Hannah Host'];
        page.page.tick();
        assert.equal(audioSession.microphones.size, 0, 'the frame says what is open now');
        assert.equal(audioSession.hostTalking, true);
        page.snapshot.speaking = [];
        page.page.tick();
        assert.equal(audioSession.hostTalking, false);
        audioSession.release();
    },

    async 'a microphone counts as open from the moment it is asked for until its track is stopped'() {
        const { video, rooms } = runtime();
        video.apply({ ...HALL_CAMERA, camera: new FakeTrack() });
        await settle();
        assert.equal(video.microphoneOpen(), false);
        video.lounge({ voices: ['h:*', 'p:me'], hear: true, speak: true, speakAsOfMs: Number.MAX_SAFE_INTEGER });
        assert.equal(video.microphoneOpen(), true, 'asked, no answer yet');
        await settle();
        assert.equal(video.microphoneOpen(), true);
        // The server closes the voice: the track captures until it is unpublished
        const [session] = rooms.sessions;
        let gone = null;
        session.unpublish = () => new Promise((resolve) => { gone = resolve; });
        video.lounge({ voices: ['h:*'], hear: true, speak: false });
        assert.equal(video.microphoneOpen(), true, 'still captures');
        gone();
        await settle();
        assert.equal(video.microphoneOpen(), false);
    },

    'a round solved in advance has not ended: only the hosts may watch, and the page says so to its person': async () => {
        const page = videoPage();
        const input = { ...pageInput(), state: state({ startedAtMs: START, seeEachOther: true }) };
        page.page.plan(input);
        page.page.tick();
        assert.equal(page.shown.get('videoHostsOnly'), false);

        page.page.people.take({ people: [], hosts: [], self: 'a', cameraHostsOnly: 'Heat 1' });
        page.page.plan(input);
        page.page.tick();
        assert.equal(page.applied.at(-1).publish, true, 'the hosts\' picture stays');
        assert.equal(page.shown.get('videoHostsOnly'), true);
        assert.equal(page.fields.get('videoHostsOnly'), 'video_hosts_only round=Heat 1');
    },

    'a round without the box picture: whoever has finished reads why nobody is there yet - never while puzzling, nor in another round': async () => {
        const page = videoPage();
        // The view goes by the clock alone: whoever has finished has a running round, whoever waits a scheduled one
        const says = (screen, clock, camerasAfterRound) => {
            const input = { ...pageInput(), state: state({ startedAtMs: START, seeEachOther: true }), screen, view: { screen: clock } };
            page.page.people.take({ people: [], hosts: [], self: 'a', ...(camerasAfterRound ? { camerasAfterRound } : {}) });
            page.page.plan(input);
            page.page.tick();

            return ['videoStripAfterRound', 'videoStripEmpty'].filter((line) => page.shown.get(line) === true);
        };
        // One line at a time: the reason, or that no camera is there yet
        assert.deepEqual(says('finished', 'running', true), ['videoStripAfterRound']);
        assert.deepEqual(says('running', 'running', true), []);
        assert.deepEqual(says('waiting', 'scheduled', true), ['videoStripEmpty']);
        assert.deepEqual(says('finished', 'running', false), ['videoStripEmpty']);
    },
};

// The parts of the hosts' row, one shown at a time
const ROW_PARTS = ['hostsVoice', 'hostsSilenced', 'hostsTap', 'hostsHear', 'hostsNote'];
/** One frame of the page: what its row says */
const rowOf = (page) => (frame = {}) => {
    const { now } = Date;
    Date.now = () => page.wall;

    try {
        page.page.tick(frame);
    } finally {
        Date.now = now;
    }

    return page.data.get('hosts');
};

/**
 * compete_video_page.js with a fake runtime and painters that remember the last value
 */
function videoPage({ storage = memoryStorage(), participantId = PARTICIPANT, kinds = [], talkingCamera = null } = {}) {
    const result = {
        applied: [],
        answers: [],
        // Kinds of the next answers, then 'ok'
        kinds: [...kinds],
        waits: [],
        startsMuted: [],
        notices: [],
        fields: new Map(),
        shown: new Map(),
        data: new Map(),
        events: null,
        // The server's time - pageInput()'s moment
        clock: START + MINUTE,
        // This device's clock (rowOf())
        wall: START + MINUTE,
        now: () => result.clock,
    };
    const snapshot = {
        hall: 'connected', quality: 'good', speaking: [], cameras: 0, hostTiles: 0, studio: 'connected', studioQuality: 'good',
        studioNames: [], micOn: true, micMuted: false, micError: null, audioBlocked: false,
        talking: [], calling: false, hostHere: false, hostLost: null,
    };
    const params = (values) => Object.entries(values ?? {}).map(([name, value]) => ` ${name}=${value}`).join('');
    result.snapshot = snapshot;

    const api = {
        videoToken: async () => ({ kind: 'ok', data: {} }),
        studioAnswer: async (answer) => {
            result.answers.push(answer);
            const kind = result.kinds.shift() ?? 'ok';

            if (kind !== 'ok') {
                return { kind };
            }

            return { kind: 'ok', data: { studio: { inviteId: answer.inviteId, status: answer.answer === 'join' ? 'joined' : 'declined' } } };
        },
    };
    const timers = {
        set: (task, ms) => result.waits.push({ task, ms }),
        clear: () => {},
    };
    result.page = new CompeteVideoPage({
        api,
        deviceId: 'device',
        storage,
        timers,
        parts: new Map(),
        paint: {
            field: (name, text) => result.fields.set(name, text),
            shown: (name, visible) => result.shown.set(name, visible),
            data: (name, value) => result.data.set(name, value),
            t: (key, values) => `${key}${params(values)}`,
            tc: (key, count) => `${key} ${count}`,
            notify: (text, level) => result.notices.push([text, level]),
        },
        serverNow: () => result.clock,
        requestRender: () => {},
        onOwnConnection: () => { result.beatsAtOnce = (result.beatsAtOnce ?? 0) + 1; },
        talkingCamera: talkingCamera ?? new TalkingCamera({ getUserMedia: async () => { throw new Error('the harness opens no camera'); } }),
        createVideo: (options) => {
            result.events = options;

            return {
                apply: (plan) => result.applied.push(plan),
                lounge: (plan) => { result.lounge = plan; },
                loungeCameras: () => result.loungeCameras ?? [],
                stage: (plan) => { result.stagePlan = plan; },
                snapshot: () => snapshot,
                startStudioMuted: (muted) => result.startsMuted.push(muted),
                toggleMicrophone: () => {
                    result.micMuted = !(result.micMuted ?? result.startsMuted.at(-1));

                    return result.micMuted;
                },
                unlockAudio: () => {},
                audioBlocked: () => false,
                close: async () => {},
            };
        },
    });
    // As the controller does, before any invitation is heard of
    result.page.of(new LeftStudios({ api, storage, participantId, timers }));

    return result;
}

function pageInput() {
    const s = state({ startedAtMs: START });
    const at = START + MINUTE;

    return {
        state: s,
        screen: 'running',
        view: deriveView(s, at),
        serverNowMs: at,
        ready: true,
        claimPending: false,
        takenOver: false,
        preview: false,
        linkDead: false,
        secondScreen: false,
        cameraStatus: 'live',
        cameraTrack: new FakeTrack(),
        practice: false,
        otherDeviceActive: false,
    };
}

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
