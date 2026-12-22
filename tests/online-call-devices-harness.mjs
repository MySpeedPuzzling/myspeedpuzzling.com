// Choose camera and microphone (docs/features/online-competitions/venue-parts.md §3 "As built: choose camera and
// microphone"), for tests/OnlineCallDevicesScriptTest.php, with fake devices: the lists and their names (front / back,
// the apps' unnamed cameras, "System default (…)"), what getUserMedia is asked, the memory per browser and its fallback,
// the speaker only where it can be chosen, HostPublisher.useDevice() keeping the publication and the mute, a phone's one
// camera at a time, the level meter's own clone (never a microphone held open by it), "You're muted" after 1.5 s of
// talking, and the bar's ▾ menu in jsdom (pick, Escape, outside tap, unplugged → the default + a notice, the speaker on
// every player). The same switch against the real realtimekit_session.js: tests/online-realtimekit-harness.mjs.
// Prints {scenario: "ok" | error}.

import assert from 'node:assert/strict';
import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');

const { window } = new JSDOM('<!DOCTYPE html><html><body></body></html>', { url: 'https://msp.test/stage', pretendToBeVisual: true });
globalThis.window = window;
globalThis.document = window.document;

process.on('unhandledRejection', (error) => {
    console.log(JSON.stringify({ unhandled: String(error?.stack ?? error) }));
    process.exit(0);
});

const { constraintFor, dismissEchoHint, ECHO_HINT_KEY, echoHintWanted, facingOf, fallbackFor, FACING_PREFIX, idOfTrack, looksLikeHeadset, readDevices, rememberDevice, shortName, speakerChoosable, STORAGE_KEY, storedDevices } = await import('../assets/online/call_devices.js');
const { HINT_QUIET_MS, MicMeter, MutedSpeech, SPEECH_FOR_MS } = await import('../assets/online/mic_meter.js');
const { CallDevicesUi, NOTICE_MS } = await import('../assets/online/call_devices_ui.js');
const { HostPublisher } = await import('../assets/online/host_publisher.js');
const { onTrackRelease } = await import('../assets/online/track_copies.js');

const TEXTS = {
    camera: 'Camera',
    microphone: 'Microphone',
    speaker: 'Speaker',
    front: 'Front camera',
    back: 'Back camera',
    choose_microphone_only: 'Choose a microphone',
    numbered_camera: 'Camera %number%',
    numbered_microphone: 'Microphone %number%',
    numbered_speaker: 'Speaker %number%',
    system_default: 'System default (%device%)',
    system_default_plain: 'System default',
    none: 'None found',
    unplugged_camera: 'Camera unplugged - using %device%',
    unplugged_microphone: 'Microphone unplugged - using %device%',
    unplugged_speaker: 'Speaker unplugged - using %device%',
    switch_failed: 'That device could not start',
    muted_key: "You're muted - press %key% to talk",
    muted_tap: "You're muted - tap the microphone to talk",
    camera_lost: 'No camera - tap the camera to try again',
    microphone_lost: 'No microphone - choose one',
    one_moment: 'One moment…',
    hold_space: 'Hold Space to talk',
};
const t = (key, params = {}) => Object.entries(params).reduce((text, [name, value]) => text.split(name).join(value), TEXTS[key] ?? key);

const settle = async () => {
    for (let i = 0; i < 10; i++) {
        await new Promise((resolve) => setImmediate(resolve));
    }
};

class FakeTrack {
    constructor(kind, { deviceId = 'cam-1', facing = null } = {}) {
        this.kind = kind;
        this.deviceId = deviceId;
        this.facing = facing;
        this.readyState = 'live';
        this.enabled = true;
        this.muted = false;
        this.stops = 0;
        this.listeners = {};
        this.clones = [];
    }

    getSettings() {
        return { deviceId: this.deviceId, ...(this.facing ? { facingMode: this.facing } : {}) };
    }

    clone() {
        const clone = new FakeTrack(this.kind, { deviceId: this.deviceId, facing: this.facing });
        clone.enabled = this.enabled;
        this.clones.push(clone);

        return clone;
    }

    stop() {
        this.stops += 1;
        this.readyState = 'ended';
    }

    end() {
        this.readyState = 'ended';
        [...(this.listeners.ended ?? [])].forEach((listener) => listener());
    }

    addEventListener(type, listener) {
        (this.listeners[type] ??= new Set()).add(listener);
    }

    removeEventListener(type, listener) {
        this.listeners[type]?.delete(listener);
    }
}

const device = (kind, deviceId, label = '', facing = null) => ({ kind, deviceId, label, groupId: 'g', getCapabilities: () => (facing === null ? {} : { facingMode: [facing] }) });

/** A computer with two cameras, two microphones, two speakers; `oneCameraAtATime`: a phone */
function fakeMedia({ devices = null, oneCameraAtATime = false, refuse = new Set() } = {}) {
    const media = {
        asked: [],
        opened: [],
        listeners: {},
        devices: devices ?? [
            device('audioinput', 'default', 'Default - MacBook Pro Microphone (Built-in)'),
            device('audioinput', 'communications', 'Communications - MacBook Pro Microphone'),
            device('audioinput', 'mic-usb', 'Yeti Stereo Microphone'),
            device('audioinput', 'mic-mac', 'MacBook Pro Microphone (Built-in)'),
            device('videoinput', 'cam-1', 'FaceTime HD Camera'),
            device('videoinput', 'cam-2', 'Logitech C920'),
            device('audiooutput', 'default', 'Default - MacBook Pro Speakers'),
            device('audiooutput', 'spk-2', 'External Headphones'),
        ],
        async enumerateDevices() {
            return media.devices;
        },
        async getUserMedia(constraints) {
            media.asked.push(constraints);
            const tracks = [];

            for (const [key, kind] of [['video', 'video'], ['audio', 'audio']]) {
                const wanted = constraints[key];

                if (!wanted) {
                    continue;
                }

                const exact = wanted.deviceId?.exact ?? null;
                const fallback = kind === 'video' ? 'cam-1' : 'default';

                // A device that is not there: refused when asked exactly, another one when only wished for
                if (exact !== null && refuse.has(exact)) {
                    // One ask is all or nothing, as in a browser
                    tracks.forEach((track) => track.stop());

                    throw Object.assign(new Error('refused'), { name: 'OverconstrainedError' });
                }

                const ideal = wanted.deviceId?.ideal ?? null;
                const id = exact ?? (ideal !== null && !refuse.has(ideal) ? ideal : fallback);

                if (kind === 'video' && oneCameraAtATime && media.opened.some((track) => track.kind === 'video' && track.readyState === 'live')) {
                    throw Object.assign(new Error('busy'), { name: 'NotReadableError' });
                }

                const facing = wanted.facingMode?.exact ?? wanted.facingMode?.ideal ?? null;
                const track = new FakeTrack(kind, { deviceId: id, facing });
                media.opened.push(track);
                tracks.push(track);
            }

            return { getVideoTracks: () => tracks.filter((track) => track.kind === 'video'), getAudioTracks: () => tracks.filter((track) => track.kind === 'audio'), getTracks: () => tracks };
        },
        addEventListener(type, listener) {
            (media.listeners[type] ??= new Set()).add(listener);
        },
        removeEventListener(type, listener) {
            media.listeners[type]?.delete(listener);
        },
        emit(type) {
            [...(media.listeners[type] ?? [])].forEach((listener) => listener());
        },
    };

    return media;
}

/** A session as realtimekit_session.js offers it: publish, unpublish, replaceTrack keeping the publication's mute */
function fakeSession() {
    const session = { published: new Map(), calls: [] };
    const publication = (track) => {
        const entry = {
            track,
            isMuted: false,
            async mute() {
                entry.isMuted = true;
                session.calls.push(['mute', track.kind]);
            },
            async unmute() {
                entry.isMuted = false;
                session.calls.push(['unmute', track.kind]);
            },
        };

        return entry;
    };
    session.publish = async (track) => {
        session.calls.push(['publish', track.kind]);
        const entry = publication(track);
        session.published.set(track, entry);

        return entry;
    };
    session.unpublish = async (track) => {
        session.calls.push(['unpublish', track.kind]);
        session.published.delete(track);
    };
    session.replaceTrack = async (oldTrack, newTrack) => {
        session.calls.push(['replace', newTrack.kind]);
        const entry = session.published.get(oldTrack);

        if (entry === undefined) {
            return session.publish(newTrack);
        }

        session.published.delete(oldTrack);
        entry.track = newTrack;
        session.published.set(newTrack, entry);

        // The SDK turning the new one on takes a while (`hold`: a test does something meanwhile)
        if (session.hold) {
            await session.hold;
        }

        return entry;
    };

    return session;
}

function memoryStorage() {
    const values = new Map();

    return { getItem: (key) => values.get(key) ?? null, setItem: (key, value) => values.set(key, String(value)), values };
}

/** A fake audio context: the analyser reads the level set on it */
function fakeAudio() {
    const audio = { contexts: [], level: 0, sources: [] };
    audio.AudioContext = class {
        constructor() {
            this.closed = false;
            audio.contexts.push(this);
        }

        resume() {
            return Promise.resolve();
        }

        close() {
            this.closed = true;
        }

        createMediaStreamSource(stream) {
            const source = { stream, connected: [], disconnected: false, connect: (node) => source.connected.push(node), disconnect: () => { source.disconnected = true; } };
            audio.sources.push(source);

            return source;
        }

        createAnalyser() {
            return {
                fftSize: 512,
                getByteTimeDomainData: (samples) => {
                    // A wave of the wanted height around the middle (128)
                    samples.fill(128 + Math.round(audio.level * 63));
                },
            };
        }
    };

    return audio;
}

function manualTimers() {
    const timers = { tasks: new Map(), next: 1 };
    timers.set = (task) => {
        const id = timers.next++;
        timers.tasks.set(id, task);

        return id;
    };
    timers.clear = (id) => timers.tasks.delete(id);
    timers.tick = () => [...timers.tasks.values()].forEach((task) => task());

    return timers;
}

const scenarios = {
    'the lists: names from the page, "System default (…)", no Windows twin, numbered when unnamed'() {
        const lists = readDevices(fakeMedia().devices, { t });
        assert.deepEqual(lists.microphone.map((item) => item.label), ['System default (MacBook Pro Microphone (Built-in))', 'Yeti Stereo Microphone', 'MacBook Pro Microphone (Built-in)']);
        assert.equal(shortName(lists.microphone[0]), 'MacBook Pro Microphone (Built-in)', 'a notice says the device, nested brackets too');
        assert.deepEqual(lists.camera.map((item) => [item.id, item.label]), [['cam-1', 'FaceTime HD Camera'], ['cam-2', 'Logitech C920']]);
        assert.deepEqual(lists.speaker.map((item) => item.id), ['default', 'spk-2']);

        const unnamed = readDevices([device('audioinput', 'a'), device('audioinput', 'b'), device('videoinput', 'c')], { t });
        assert.deepEqual(unnamed.microphone.map((item) => item.label), ['Microphone 1', 'Microphone 2']);
        assert.deepEqual(unnamed.camera.map((item) => item.label), ['Camera 1']);

        // Before anything is allowed: no ids - nothing to choose from
        assert.deepEqual(readDevices([device('audioinput', ''), device('videoinput', '')], { t }), { camera: [], microphone: [], speaker: [] });
    },

    'the apps: front and back cameras by facing, Android\'s "camera2 1, facing front", and unnamed phones'() {
        const android = readDevices([device('videoinput', 'x1', 'camera2 1, facing front'), device('videoinput', 'x0', 'camera2 0, facing back')], { t, phone: true });
        assert.deepEqual(android.camera.map((item) => [item.id, item.label]), [['x1', 'Front camera'], ['x0', 'Back camera']]);

        const ios = readDevices([device('videoinput', 'i1', '', 'user'), device('videoinput', 'i2', '', 'environment')], { t, phone: true });
        assert.deepEqual(ios.camera.map((item) => item.label), ['Front camera', 'Back camera']);

        // A web view listing cameras without names or facings: the two a phone surely has, chosen by facing
        const webView = readDevices([device('videoinput', 'w1'), device('videoinput', 'w2'), device('audioinput', 'm')], { t, phone: true });
        assert.deepEqual(webView.camera.map((item) => [item.id, item.label]), [[`${FACING_PREFIX}user`, 'Front camera'], [`${FACING_PREFIX}environment`, 'Back camera']]);
        assert.deepEqual(constraintFor('camera', `${FACING_PREFIX}environment`, { exact: true }).facingMode, { exact: 'environment' });

        // A computer with unnamed cameras keeps them numbered (no facing invented)
        assert.deepEqual(readDevices([device('videoinput', 'w1')], { t, phone: false }).camera.map((item) => item.label), ['Camera 1']);
        assert.equal(facingOf(device('videoinput', 'a', 'Back Camera')), 'environment');
        assert.equal(idOfTrack(new FakeTrack('video', { deviceId: 'w1', facing: 'user' }), webView.camera), `${FACING_PREFIX}user`);
    },

    'what getUserMedia is asked: the page\'s constraints + the device, exact when picked, ideal when remembered'() {
        assert.deepEqual(constraintFor('camera', 'cam-2', { exact: true }), { width: { ideal: 1280 }, height: { ideal: 720 }, frameRate: { ideal: 30 }, deviceId: { exact: 'cam-2' } });
        assert.deepEqual(constraintFor('microphone', 'mic-usb'), { echoCancellation: true, noiseSuppression: true, autoGainControl: true, deviceId: { ideal: 'mic-usb' } });
        assert.deepEqual(constraintFor('microphone', null), { echoCancellation: true, noiseSuppression: true, autoGainControl: true });
    },

    '"Use headphones to avoid echo": on air without a headset by its name, until dismissed in this browser'() {
        const storage = memoryStorage();
        const worn = ['AirPods Pro', 'Jabra Evolve2 65', 'Headset Microphone (Plantronics)', 'External Headphones', 'Galaxy Buds2', 'Bose QC45', 'WH-1000XM5', 'Hands-Free AG Audio', 'Bluetooth Audio'];
        const open = ['MacBook Pro Microphone', 'Default - Microphone Array (Realtek)', 'MacBook Pro Speakers', 'Studio Display Speakers', '', null];

        for (const label of worn) {
            assert.equal(looksLikeHeadset([label]), true, label);
            assert.equal(echoHintWanted({ onAir: true, labels: ['MacBook Pro Microphone', label], storage }), false, `the speaker ${label} is enough`);
        }

        for (const label of open) {
            assert.equal(looksLikeHeadset([label]), false, String(label));
        }

        // Nothing known (no names before the permission, Safari lists no speakers): the hint - it is only a hint
        assert.equal(echoHintWanted({ onAir: true, labels: ['', ''], storage }), true);
        assert.equal(echoHintWanted({ onAir: false, labels: ['MacBook Pro Microphone'], storage }), false, 'never off the stage');
        dismissEchoHint(storage);
        assert.equal(storage.values.get(ECHO_HINT_KEY), 'dismissed');
        assert.equal(echoHintWanted({ onAir: true, labels: ['MacBook Pro Microphone'], storage }), false, 'remembered');
        const blocked = { getItem: () => { throw new Error('blocked'); }, setItem: () => { throw new Error('blocked'); } };
        assert.equal(echoHintWanted({ onAir: true, labels: [], storage: blocked }), true);
        dismissEchoHint(blocked);
    },

    'the memory per browser, by device id, and where an unplugged device goes'() {
        const storage = memoryStorage();
        assert.deepEqual(storedDevices(storage), { camera: null, microphone: null, speaker: null });
        rememberDevice(storage, 'microphone', 'mic-usb');
        rememberDevice(storage, 'speaker', 'spk-2');
        assert.deepEqual(storedDevices(storage), { camera: null, microphone: 'mic-usb', speaker: 'spk-2' });
        assert.deepEqual(JSON.parse(storage.values.get(STORAGE_KEY)), { camera: null, microphone: 'mic-usb', speaker: 'spk-2' });
        storage.setItem(STORAGE_KEY, '{broken');
        assert.deepEqual(storedDevices(storage), { camera: null, microphone: null, speaker: null });
        rememberDevice({ getItem: () => { throw new Error('blocked'); }, setItem: () => { throw new Error('blocked'); } }, 'camera', 'x');

        const lists = readDevices(fakeMedia().devices, { t });
        assert.equal(fallbackFor(lists.microphone, 'mic-usb').id, 'default');
        assert.equal(fallbackFor(lists.camera, 'cam-2').id, 'cam-1', 'no default camera: the first one left');
        assert.equal(fallbackFor([{ id: 'only', label: 'x' }], 'only'), null);
    },

    'the speaker: only where setSinkId exists, never Safari or iOS'() {
        const win = (agent, sink = true, touch = 0) => ({ navigator: { userAgent: agent, maxTouchPoints: touch }, HTMLMediaElement: { prototype: sink ? { setSinkId() {} } : {} } });
        assert.equal(speakerChoosable(win('Mozilla/5.0 (Macintosh) AppleWebKit Chrome/131.0 Safari/537.36')), true);
        assert.equal(speakerChoosable(win('Mozilla/5.0 (Windows NT 10.0) Gecko/20100101 Firefox/133.0')), true);
        assert.equal(speakerChoosable(win('Mozilla/5.0 (Macintosh) AppleWebKit/605 Version/18.2 Safari/605.1.15')), false, 'Safari');
        assert.equal(speakerChoosable(win('Mozilla/5.0 (iPhone; CPU iPhone OS 18_2) AppleWebKit/605 CriOS/131 Mobile Safari/604.1')), false, 'iOS');
        assert.equal(speakerChoosable(win('Mozilla/5.0 (Macintosh) AppleWebKit/605 Chrome/131.0 Safari/605', true, 5)), false, 'an iPad saying Macintosh');
        assert.equal(speakerChoosable(win('Mozilla/5.0 (X11; Linux) Chrome/131.0 Safari/537.36', false)), false, 'no setSinkId');
    },

    async 'useDevice: the new camera in the same publication, the old one stopped after, the choice kept'() {
        const media = fakeMedia();
        const session = fakeSession();
        const publisher = new HostPublisher({ media, session: () => session, devices: { camera: 'cam-1', microphone: null } });
        await publisher.start();
        assert.deepEqual(media.asked[0].video.deviceId, { exact: 'cam-1' }, 'the remembered camera, exactly (Chrome leaves an ideal id aside)');
        const before = publisher.local.camera;
        const publication = before.publication;

        assert.deepEqual(await publisher.useDevice('camera', 'cam-2'), { ok: true });
        assert.deepEqual(media.asked.at(-1).video.deviceId, { exact: 'cam-2' });
        assert.equal(publisher.local.camera.publication, publication, 'the same publication: watchers keep it');
        assert.equal(publisher.track('camera').deviceId, 'cam-2');
        assert.equal(before.track.stops, 1, 'the old camera stopped');
        assert.equal(session.calls.filter(([call]) => call === 'unpublish').length, 0, 'never unpublished');
        assert.equal(publisher.chosen.camera, 'cam-2');

        // A device that cannot open: the old one stays, the choice too
        const refusing = fakeMedia({ refuse: new Set(['cam-9']) });
        publisher.media = refusing;
        assert.deepEqual(await publisher.useDevice('camera', 'cam-9'), { ok: false, error: 'camera_missing' });
        assert.equal(publisher.chosen.camera, 'cam-2');
        assert.equal(publisher.track('camera').readyState, 'live');
    },

    async 'useDevice: a muted microphone stays muted, a camera turned off stays dark'() {
        const media = fakeMedia();
        const session = fakeSession();
        const publisher = new HostPublisher({ media, session: () => session });
        await publisher.start({ muted: true });
        await publisher.camera(false);
        const mic = publisher.local.microphone.publication;
        assert.equal(mic.isMuted, true);

        await publisher.useDevice('microphone', 'mic-usb');
        assert.equal(publisher.local.microphone.publication, mic);
        assert.equal(mic.isMuted, true, 'still muted');
        assert.equal(session.calls.filter(([call, kind]) => call === 'unmute' && kind === 'audio').length, 0, 'never heard for a moment');

        await publisher.useDevice('camera', 'cam-2');
        assert.equal(publisher.track('camera').enabled, false, 'the new camera dark as the old one');
        assert.equal(publisher.cameraIsOn(), false);

        await publisher.setMuted(false);
        assert.equal(mic.isMuted, false);
    },

    async 'useDevice: unplugged (ended) - the new device takes the same place in the room'() {
        const media = fakeMedia();
        const session = fakeSession();
        const publisher = new HostPublisher({ media, session: () => session });
        await publisher.start();
        const publication = publisher.local.microphone.publication;
        publisher.local.microphone.track.end();
        assert.equal(publisher.local.microphone.publication, null);

        await publisher.useDevice('microphone', 'default', { exact: false });
        assert.equal(publisher.local.microphone.publication, publication, 'replaced, not a second publication');
        assert.equal(session.published.size, 2, 'the camera and one microphone');
        assert.equal(session.calls.filter(([call, kind]) => call === 'publish' && kind === 'audio').length, 1);
    },

    async 'useDevice: a phone opens one camera at a time - the old one stops first, never two; a computer keeps its camera'() {
        const media = fakeMedia({ oneCameraAtATime: true });
        const session = fakeSession();
        const publisher = new HostPublisher({ media, session: () => session, phone: () => true });
        await publisher.start();
        const old = publisher.track('camera');

        assert.deepEqual(await publisher.useDevice('camera', `${FACING_PREFIX}environment`), { ok: true });
        assert.equal(old.readyState, 'ended');
        assert.equal(publisher.track('camera').facing, 'environment');
        assert.equal(media.opened.filter((track) => track.kind === 'video' && track.readyState === 'live').length, 1);

        // A computer: the other camera busy in another app is a refusal - the working camera is never stopped for it
        const busy = fakeMedia({ oneCameraAtATime: true });
        const desk = new HostPublisher({ media: busy, session: () => fakeSession() });
        await desk.start();
        const working = desk.track('camera');
        assert.deepEqual(await desk.useDevice('camera', 'cam-2'), { ok: false, error: 'camera_failed' });
        assert.equal(working.readyState, 'live');
        assert.equal(desk.track('camera'), working);
        assert.equal(desk.chosen.camera, null, 'the choice before stays');
    },

    async 'useDevice: away, or nothing open yet - only remembered'() {
        const media = fakeMedia();
        const publisher = new HostPublisher({ media, session: () => fakeSession() });
        assert.deepEqual(await publisher.useDevice('microphone', 'mic-usb'), { ok: true });
        assert.equal(media.asked.length, 0);
        await publisher.start();
        assert.deepEqual(media.asked[0].audio.deviceId, { exact: 'mic-usb' });

        publisher.pause();
        await publisher.useDevice('microphone', 'mic-mac');
        assert.equal(media.asked.length, 1, 'nothing opened while away');
        await publisher.resume();
        assert.deepEqual(media.asked.at(-1).audio.deviceId, { exact: 'mic-mac' });
    },

    async 'a remembered device that is gone: the browser\'s own, never a refusal'() {
        const media = fakeMedia({ refuse: new Set(['mic-gone']) });
        const publisher = new HostPublisher({ media, session: () => fakeSession(), devices: { camera: null, microphone: 'mic-gone' } });
        assert.deepEqual(await publisher.start(), { ok: true });
        assert.deepEqual(media.asked.map((asked) => asked.audio.deviceId), [{ exact: 'mic-gone' }, { ideal: 'mic-gone' }]);
        assert.equal(publisher.track('microphone').readyState, 'live');

        // A refusal stays a refusal (never asked twice)
        const denied = fakeMedia();
        denied.getUserMedia = async (constraints) => {
            (denied.asked ??= []).push(constraints);

            throw Object.assign(new Error('no'), { name: 'NotAllowedError' });
        };
        const refused = new HostPublisher({ media: denied, session: () => fakeSession(), devices: { camera: 'cam-1', microphone: null } });
        assert.deepEqual(await refused.start(), { ok: false, error: 'camera_denied' });
        assert.equal(denied.asked.length, 1);
    },

    'the meter: its own clone, always enabled, released when the call\'s microphone stops'() {
        const audio = fakeAudio();
        const timers = manualTimers();
        const levels = [];
        const meter = new MicMeter({ AudioContext: audio.AudioContext, timers, onLevel: (level) => levels.push(level) });
        const track = new FakeTrack('audio', { deviceId: 'default' });
        track.enabled = false;
        meter.follow(track);
        assert.equal(track.clones.length, 1);
        assert.equal(track.clones[0].enabled, true, 'a muted call still heard by the hint');
        audio.level = 0.5;
        timers.tick();
        assert.ok(levels.at(-1) > 0.4, `level ${levels.at(-1)}`);

        meter.follow(track);
        assert.equal(track.clones.length, 1, 'the same track: the same clone');

        // Away / Leave: the call's track stops - the clone goes at the next tick, never holding the microphone
        track.stop();
        timers.tick();
        assert.equal(track.clones[0].readyState, 'ended');
        assert.equal(timers.tasks.size, 0);
        assert.equal(levels.at(-1), 0);

        const next = new FakeTrack('audio', { deviceId: 'mic-usb' });
        meter.follow(next);
        meter.follow(null);
        assert.equal(next.clones[0].readyState, 'ended');
        meter.stop();
        assert.equal(audio.contexts[0].closed, true);
    },

    'the muted hint: 1.5 s of talking into a muted microphone, pauses between words count, gone when unmuted or quiet'() {
        const speech = new MutedSpeech();
        const said = [];

        // Every 100 ms (as the meter), a short pause between words at 200-400 ms
        for (let at = 0; at <= SPEECH_FOR_MS; at += 100) {
            said.push(speech.feed(at >= 200 && at <= 400 ? 0.02 : 0.5, true, at));
        }

        assert.deepEqual(said.slice(0, -1).filter((change) => change !== null), [], 'nothing before 1.5 s');
        assert.equal(said.at(-1), 'show');
        assert.equal(speech.feed(0.5, true, SPEECH_FOR_MS + 100), null, 'said once');
        assert.equal(speech.feed(0, true, SPEECH_FOR_MS + 100 + HINT_QUIET_MS), 'hide');

        const cough = new MutedSpeech();
        assert.equal(cough.feed(0.6, true, 0), null);
        assert.equal(cough.feed(0.0, true, 900), null, 'a long pause starts again');
        assert.equal(cough.feed(0.6, true, 1000), null);
        assert.equal(cough.feed(0.6, true, 2000), null, 'one second of talking is no hint');

        const unmuted = new MutedSpeech();
        assert.equal(unmuted.feed(0.6, false, 0), null);
        assert.equal(unmuted.feed(0.6, false, 5000), null, 'heard: never a hint');
        for (let at = 6000; at <= 6000 + SPEECH_FOR_MS; at += 100) {
            unmuted.feed(0.6, true, at);
        }

        assert.equal(unmuted.shown, true);
        assert.equal(unmuted.feed(0.6, false, 7600), 'hide');
    },

    async 'the bar: ▾ opens the cameras, a pick switches and is remembered, Escape and an outside tap close'() {
        const { ui, chevrons, bar, used, storage, media } = barWith();
        chevrons.camera.click();
        await settle();
        const menu = bar.querySelector('.online-stage-devices');
        assert.ok(menu !== null);
        assert.equal(chevrons.camera.getAttribute('aria-expanded'), 'true');
        assert.deepEqual([...menu.querySelectorAll('[role="menuitemradio"]')].map((item) => [item.textContent, item.getAttribute('aria-checked')]), [['FaceTime HD Camera', 'true'], ['Logitech C920', 'false']]);
        assert.equal(document.activeElement, menu.querySelectorAll('[role="menuitemradio"]')[0], 'the checked one focused');

        menu.querySelectorAll('[role="menuitemradio"]')[1].click();
        await settle();
        assert.deepEqual(used, [['camera', 'cam-2', true]]);
        assert.equal(storedDevices(storage).camera, 'cam-2');
        assert.equal(bar.querySelector('.online-stage-devices'), null, 'closed after the pick');

        chevrons.microphone.click();
        await settle();
        assert.deepEqual([...bar.querySelectorAll('.online-stage-devices__title')].map((title) => title.textContent), ['Microphone', 'Speaker']);
        document.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Escape' }));
        assert.equal(bar.querySelector('.online-stage-devices'), null);
        assert.equal(document.activeElement, chevrons.microphone, 'focus back on the ▾');

        chevrons.microphone.click();
        await settle();
        document.body.dispatchEvent(new window.Event('pointerdown', { bubbles: true }));
        assert.equal(bar.querySelector('.online-stage-devices'), null, 'an outside tap closes');

        // Two quick taps: one menu, never an orphan
        chevrons.camera.click();
        chevrons.microphone.click();
        await settle();
        assert.equal(bar.querySelectorAll('.online-stage-devices').length, 1);
        assert.equal(media.asked, undefined, 'the lists never open a device');
        ui.stop();
        assert.equal(bar.querySelector('.online-stage-devices'), null);
    },

    async 'the bar without setSinkId (Safari, iOS): no speaker section'() {
        const { ui, chevrons, bar } = barWith({ sink: false });
        chevrons.microphone.click();
        await settle();
        assert.deepEqual([...bar.querySelectorAll('.online-stage-devices__title')].map((title) => title.textContent), ['Microphone']);
        ui.stop();
    },

    async 'unplugged: devicechange, then the track\'s ended - one switch to the default, said with its name'() {
        const { ui, media, used, notice, tracks, win } = barWith();
        tracks.microphone = new FakeTrack('audio', { deviceId: 'mic-usb' });
        media.devices = media.devices.filter((item) => item.deviceId !== 'mic-usb');
        media.emit('devicechange');
        // The same unplug's other signal while the switch is under way: its answer, never a second switch (the
        // control room would have dropped the call on a `false` here)
        tracks.microphone.readyState = 'ended';
        const second = ui.recover('microphone');
        await settle();
        assert.equal(await second, true);
        assert.deepEqual(used, [['microphone', 'default', false]]);
        assert.equal(notice.hidden, false);
        assert.equal(notice.textContent, 'Microphone unplugged - using MacBook Pro Microphone (Built-in)');
        win.runTimers();
        assert.equal(notice.hidden, true, `gone after ${NOTICE_MS} ms`);
        ui.stop();
    },

    async 'unplugged: the track ends first, the list changes a moment later - switched once the list says so'() {
        const { ui, media, used, tracks, win } = barWith();
        tracks.microphone = new FakeTrack('audio', { deviceId: 'mic-usb' });
        tracks.microphone.readyState = 'ended';
        const answer = ui.recover('microphone');
        await settle();
        assert.deepEqual(used, [], 'still listed: waits');
        media.devices = media.devices.filter((item) => item.deviceId !== 'mic-usb');
        media.emit('devicechange');
        await settle();
        win.runTimers();
        assert.equal(await answer, true);
        assert.deepEqual(used, [['microphone', 'default', false]]);
        ui.stop();
    },

    async 'an ended device that is still listed (taken by another app) is no unplug: nothing moves, nothing said'() {
        const { ui, used, notice, tracks, win } = barWith();
        tracks.camera = new FakeTrack('video', { deviceId: 'cam-2' });
        tracks.camera.readyState = 'ended';
        const answer = ui.recover('camera');
        await settle();
        win.runTimers();
        assert.equal(await answer, false);
        assert.deepEqual(used, []);
        assert.equal(notice.hidden, true);

        // A phone's front / back camera: never "unplugged"
        tracks.camera = new FakeTrack('video', { deviceId: 'x', facing: 'user' });
        tracks.camera.readyState = 'ended';
        ui.phone = true;
        assert.equal(await ui.unplugged('camera', tracks.camera, readDevices([device('videoinput', 'w1')], { t, phone: true })).gone, false);
        ui.stop();
    },

    async 'the system\'s default ended: the default opened again (now another device), named as it opened'() {
        const { ui, media, used, notice, tracks, opens } = barWith();
        tracks.microphone = new FakeTrack('audio', { deviceId: 'default' });
        tracks.microphone.readyState = 'ended';
        media.devices = media.devices.map((item) => (item.deviceId === 'default' && item.kind === 'audioinput' ? device('audioinput', 'default', 'Default - Yeti Stereo Microphone') : item));
        opens.set('default', 'mic-usb');
        assert.equal(await ui.recover('microphone'), true);
        assert.deepEqual(used, [['microphone', 'default', false]]);
        assert.equal(notice.textContent, 'Microphone unplugged - using Yeti Stereo Microphone', 'the device that opened');
        ui.stop();
    },

    async 'hidden (a phone in a pocket): never moved behind the host\'s back'() {
        const { ui, media, used, tracks, win } = barWith();
        win.document.visibility = 'hidden';
        tracks.camera = new FakeTrack('video', { deviceId: 'cam-2' });
        media.devices = media.devices.filter((item) => item.deviceId !== 'cam-2');
        assert.equal(await ui.recover('camera'), false);
        assert.deepEqual(used, []);
        ui.stop();
    },

    async 'the control room: no speaker section, the ▾ says "Choose a microphone"'() {
        const { ui, chevrons, bar } = barWith({ speaker: false });
        assert.equal(chevrons.microphone.getAttribute('aria-label'), 'Choose a microphone');
        chevrons.microphone.click();
        await settle();
        assert.deepEqual([...bar.querySelectorAll('.online-stage-devices__title')].map((title) => title.textContent), ['Microphone']);
        ui.stop();
    },

    async 'the level on Mic and "You\'re muted - press ⌘D" only when the host muted themselves and would be heard'() {
        const audio = fakeAudio();
        const timers = manualTimers();
        let now = 0;
        const state = { muted: true, hintable: true };
        const { ui, hint, micIcon } = barWith({
            meter: new MicMeter({ AudioContext: audio.AudioContext, timers, onLevel: (level) => ui.level(level) }),
            muted: () => state.muted,
            hintable: () => state.hintable,
            now: () => now,
        });
        audio.level = 0.6;

        for (now = 0; now <= SPEECH_FOR_MS; now += 100) {
            timers.tick();
        }

        assert.equal(hint.hidden, false);
        assert.equal(hint.textContent, "You're muted - press ⌘D to talk");
        assert.equal(micIcon.style.getPropertyValue('--online-mic-level'), '0', 'muted: no level shown');

        state.muted = false;
        state.hintable = false;
        ui.refresh();
        assert.equal(hint.hidden, true, 'unmuted: gone at once');
        timers.tick();
        assert.ok(Number(micIcon.style.getPropertyValue('--online-mic-level')) > 0.4);

        // Off air (muted by the stage, not by the host): never a hint
        state.muted = true;
        state.hintable = false;

        for (now = 5000; now <= 5000 + 2 * SPEECH_FOR_MS; now += 100) {
            timers.tick();
        }

        assert.equal(hint.hidden, true);
        ui.stop();
    },

    async 'the speaker: every player under the page plays on the chosen one, new ones too'() {
        const { ui, chevrons, bar, root, storage } = barWith();
        const sinks = [];
        const player = () => {
            const element = document.createElement('audio');
            element.sinkId = '';
            element.setSinkId = async (id) => {
                element.sinkId = id;
                sinks.push(id);
            };

            return element;
        };
        root.append(player());
        chevrons.microphone.click();
        await settle();
        const speaker = [...bar.querySelectorAll('[role="menuitemradio"]')].find((item) => item.textContent === 'External Headphones');
        speaker.click();
        await settle();
        assert.deepEqual(sinks, ['spk-2']);
        assert.equal(storedDevices(storage).speaker, 'spk-2');
        root.append(player());
        await settle();
        assert.deepEqual(sinks, ['spk-2', 'spk-2'], 'a voice that joined later');
        ui.stop();
    },

    async 'two remembered devices, one gone: the other still opened exactly - each kind falls back alone'() {
        const media = fakeMedia({ refuse: new Set(['mic-gone']) });
        const publisher = new HostPublisher({ media, session: () => fakeSession(), devices: { camera: 'cam-2', microphone: 'mic-gone' } });
        assert.deepEqual(await publisher.start(), { ok: true });
        assert.equal(publisher.track('camera').deviceId, 'cam-2', 'the remembered camera, never the default for a microphone\'s sake');
        assert.equal(publisher.track('microphone').deviceId, 'default');
        assert.deepEqual(media.asked.map((asked) => [asked.video ? asked.video.deviceId : false, asked.audio ? asked.audio.deviceId : false]), [
            [{ exact: 'cam-2' }, { exact: 'mic-gone' }],
            [{ exact: 'cam-2' }, false],
            [false, { exact: 'mic-gone' }],
            [false, { ideal: 'mic-gone' }],
        ]);
        assert.equal(media.opened.filter((track) => track.readyState === 'live').length, 2, 'nothing opened twice');

        // The microphone refused for real (not allowed): the camera opened alone goes too, the refusal is said
        const denied = fakeMedia({ refuse: new Set(['cam-gone']) });
        const ask = denied.getUserMedia;
        denied.getUserMedia = async (constraints) => {
            if (constraints.audio && !constraints.video) {
                throw Object.assign(new Error('no'), { name: 'NotAllowedError' });
            }

            return ask(constraints);
        };
        const refused = new HostPublisher({ media: denied, session: () => fakeSession(), devices: { camera: 'cam-gone', microphone: 'mic-usb' } });
        assert.deepEqual(await refused.start(), { ok: false, error: 'camera_denied' });
        assert.equal(denied.opened.filter((track) => track.readyState === 'live').length, 0, 'no camera left running');
    },

    async 'useDevice: away or Leave while the room takes the new track - nothing left published, no microphone open while away'() {
        const media = fakeMedia();
        const session = fakeSession();
        const publisher = new HostPublisher({ media, session: () => session });
        await publisher.start();
        let release;
        session.hold = new Promise((resolve) => {
            release = resolve;
        });
        const switching = publisher.useDevice('microphone', 'mic-usb');
        await settle();
        publisher.pause();
        release();
        assert.deepEqual(await switching, { ok: false, error: null });
        const usb = media.opened.find((track) => track.deviceId === 'mic-usb');
        assert.equal(usb.readyState, 'ended', 'the new microphone stopped');
        assert.equal([...session.published.keys()].some((track) => track.kind === 'audio'), false, 'no microphone in the room while away');
        assert.equal(publisher.chosen.microphone, null, 'the choice before');
        session.hold = null;
        await publisher.resume();
        assert.equal([...session.published.keys()].filter((track) => track.kind === 'audio' && track.readyState === 'live').length, 1, 'back: one microphone again');

        // The camera, away: the old one stays the page's and goes out again on the way back
        session.hold = new Promise((resolve) => {
            release = resolve;
        });
        const oldCamera = publisher.track('camera');
        const camera = publisher.useDevice('camera', 'cam-2');
        await settle();
        publisher.pause();
        release();
        assert.deepEqual(await camera, { ok: false, error: null });
        assert.equal(publisher.track('camera'), oldCamera);
        assert.equal([...session.published.keys()].some((track) => track.deviceId === 'cam-2'), false);
        session.hold = null;
        await publisher.resume();
        assert.equal(session.published.has(oldCamera), true, 'the camera out again after away');
        assert.equal(publisher.sending('camera'), true);

        // Leave: every track goes - the new one too
        session.hold = new Promise((resolve) => {
            release = resolve;
        });
        const leaving = publisher.useDevice('camera', 'cam-2');
        await settle();
        const left = publisher.stopAll();
        release();
        await left;
        assert.deepEqual(await leaving, { ok: false, error: null });
        assert.equal(session.published.size, 0, 'nothing published after Leave');
        assert.equal(media.opened.filter((track) => track.readyState === 'live').length, 0, 'nothing running after Leave');
    },

    async 'a phone whose cameras both fail: camera_lost - out of the room, shown off, the Camera button opens one again'() {
        const media = fakeMedia({ oneCameraAtATime: true });
        const session = fakeSession();
        const changes = [];
        const publisher = new HostPublisher({ media, session: () => session, phone: () => true, onChange: (what) => changes.push(what) });
        await publisher.start();
        const old = publisher.track('camera');
        // The SDK's clone lets the lens go before the old camera stops (track_copies.js)
        const released = [];
        onTrackRelease(old, () => released.push(old.readyState));
        const working = media.getUserMedia;
        media.getUserMedia = async () => {
            throw Object.assign(new Error('busy'), { name: 'NotReadableError' });
        };

        assert.deepEqual(await publisher.useDevice('camera', `${FACING_PREFIX}environment`), { ok: false, error: 'camera_lost' });
        assert.deepEqual(released, ['live'], 'the copies first, while the camera still ran');
        assert.equal(old.readyState, 'ended');
        assert.equal(publisher.local.camera.publication, null);
        assert.equal(session.published.has(old), false, 'out of the room');
        assert.equal(publisher.sending('camera'), false, 'the beat says no camera');
        assert.equal(publisher.cameraIsOn(), false, 'the bar shows it off');
        assert.ok(changes.includes('camera_ended'));

        media.getUserMedia = working;
        assert.equal(await publisher.camera(true), true);
        assert.equal(publisher.sending('camera'), true, 'tapped: a camera again');
    },

    async 'the bar\'s menu: one group per section named by its title, Tab closes back to the ▾, Home / End, Space picks'() {
        const { ui, chevrons, bar } = barWith();
        chevrons.microphone.click();
        await settle();
        const menu = bar.querySelector('.online-stage-devices');
        assert.equal(menu.getAttribute('role'), 'menu');
        const groups = [...menu.children];
        assert.deepEqual(groups.map((group) => group.getAttribute('role')), ['group', 'group'], 'nothing but groups in the menu');
        assert.deepEqual(groups.map((group) => document.getElementById(group.getAttribute('aria-labelledby'))?.textContent), ['Microphone', 'Speaker']);
        assert.equal(groups[0].querySelector('.online-stage-devices__title').getAttribute('aria-hidden'), 'true');
        const items = [...menu.querySelectorAll('[role="menuitemradio"]')];
        document.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'End' }));
        assert.equal(document.activeElement, items.at(-1));
        document.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Home' }));
        assert.equal(document.activeElement, items[0]);
        document.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Tab' }));
        assert.equal(bar.querySelector('.online-stage-devices'), null, 'Tab leaves the menu');
        assert.equal(document.activeElement, chevrons.microphone, 'and the browser steps on from the ▾');
        ui.stop();
    },

    async 'a pick while a switch is under way: "One moment…", then that pick - never dropped'() {
        const { ui, chevrons, bar, used, notice, storage } = barWith();
        let release;
        const gate = new Promise((resolve) => {
            release = resolve;
        });
        const use = ui.use;
        ui.use = async (kind, id, options) => {
            if (id === 'cam-2') {
                await gate;
            }

            return use(kind, id, options);
        };
        chevrons.camera.click();
        await settle();
        bar.querySelectorAll('[role="menuitemradio"]')[1].click();
        await settle();
        chevrons.camera.click();
        await settle();
        bar.querySelectorAll('[role="menuitemradio"]')[0].click();
        await settle();
        assert.equal(notice.hidden, false);
        assert.equal(notice.textContent, 'One moment…');
        assert.equal(bar.querySelector('[data-call-devices-live]').textContent, 'One moment…', 'heard through the one live region');
        release();
        await settle();
        assert.deepEqual(used, [['camera', 'cam-2', true], ['camera', 'cam-1', true]], 'the second pick right after the first');
        assert.equal(storedDevices(storage).camera, 'cam-1');
        assert.equal(notice.hidden, true, '"One moment…" gone once done');
        ui.stop();
    },

    async 'a failed pick says what is on: "still on the one before" only while that one works'() {
        const { ui, tracks, notice } = barWith();
        ui.use = async () => ({ ok: false, error: 'camera_failed' });
        await ui.pick('camera', { id: 'cam-2', label: 'Logitech C920' });
        assert.equal(notice.textContent, 'That device could not start');

        tracks.camera.readyState = 'ended';
        await ui.pick('camera', { id: 'cam-2', label: 'Logitech C920' });
        assert.equal(notice.textContent, 'No camera - tap the camera to try again', 'nothing on: never "still on the one before"');

        tracks.camera = new FakeTrack('video', { deviceId: 'cam-1' });
        ui.use = async () => ({ ok: false, error: 'camera_lost' });
        await ui.pick('camera', { id: 'cam-2', label: 'Logitech C920' });
        assert.equal(notice.textContent, 'No camera - tap the camera to try again');

        // A Leave or away during the switch: nothing to say
        ui.use = async () => ({ ok: false, error: null });
        notice.hidden = true;
        await ui.pick('camera', { id: 'cam-2', label: 'Logitech C920' });
        assert.equal(notice.hidden, true);
        ui.stop();
    },

    async 'away (nothing open): the menu checks the remembered device; the speaker is watched only once one is chosen'() {
        const { ui, chevrons, bar, tracks, storage, root } = barWith();
        tracks.camera = null;
        rememberDevice(storage, 'camera', 'cam-2');
        chevrons.camera.click();
        await settle();
        assert.deepEqual([...bar.querySelectorAll('[role="menuitemradio"]')].map((item) => item.getAttribute('aria-checked')), ['false', 'true']);
        ui.close();

        assert.equal(ui.observer, null, 'the system\'s speaker: nothing watched');
        root.append(document.createElement('audio'));
        await ui.pick('speaker', { id: 'spk-2', label: 'External Headphones' });
        assert.notEqual(ui.observer, null);
        ui.applySpeaker('');
        assert.equal(ui.observer, null, 'back to the system\'s: watched no more');
        ui.stop();
    },

    async 'unplugged behind another tab: moved when the page is in front again; the meter lets go while hidden'() {
        const followed = [];
        const { ui, media, used, tracks, win, notice } = barWith({ meter: { follow: (track) => followed.push(track), wake() {}, stop() {} } });
        win.document.visibility = 'hidden';
        tracks.microphone = new FakeTrack('audio', { deviceId: 'mic-usb' });
        media.devices = media.devices.filter((item) => item.deviceId !== 'mic-usb');
        media.emit('devicechange');
        await settle();
        tracks.microphone.readyState = 'ended';
        assert.equal(await ui.recover('microphone'), false);
        assert.deepEqual(used, []);
        win.document.dispatchEvent(new window.Event('visibilitychange'));
        await settle();
        assert.equal(followed.at(-1), null, 'hidden: no clone of the microphone kept');

        win.document.visibility = 'visible';
        win.document.dispatchEvent(new window.Event('visibilitychange'));
        await settle();
        assert.deepEqual(used, [['microphone', 'default', false]], 'in front again: moved once');
        assert.equal(notice.textContent, 'Microphone unplugged - using MacBook Pro Microphone (Built-in)');
        ui.stop();

        // Away (the stage's track() says nothing while paused): never raced with the way back
        const away = barWith();
        away.tracks.camera = null;
        away.tracks.microphone = null;
        away.media.devices = [];
        away.win.document.dispatchEvent(new window.Event('visibilitychange'));
        await settle();
        assert.deepEqual(away.used, []);
        away.ui.stop();
    },

    async 'the control room\'s hints: "Hold Space to talk" once a page, Meet\'s "You\'re muted" whenever it applies'() {
        const audio = fakeAudio();
        const timers = manualTimers();
        let now = 0;
        const state = { kind: 'hold' };
        const { ui, hint } = barWith({
            meter: new MicMeter({ AudioContext: audio.AudioContext, timers, onLevel: (level) => ui.level(level) }),
            muted: () => true,
            hintable: () => state.kind,
            now: () => now,
        });
        const talk = (from, ms) => {
            audio.level = 0.6;

            for (now = from; now <= from + ms; now += 100) {
                timers.tick();
            }
        };
        const quiet = (from, ms) => {
            audio.level = 0;

            for (now = from; now <= from + ms; now += 100) {
                timers.tick();
            }
        };

        talk(0, SPEECH_FOR_MS);
        assert.equal(hint.hidden, false);
        assert.equal(hint.textContent, 'Hold Space to talk');
        quiet(2000, HINT_QUIET_MS + 200);
        assert.equal(hint.hidden, true);

        talk(10000, 3 * SPEECH_FOR_MS);
        assert.equal(hint.hidden, true, 'said once a page');

        state.kind = 'muted';
        talk(20000, SPEECH_FOR_MS + 100);
        assert.equal(hint.hidden, false);
        assert.equal(hint.textContent, "You're muted - press ⌘D to talk");
        ui.stop();
    },
};

/** The bar's parts in jsdom, a fake window with the speaker or without */
function barWith({ sink = true, speaker = true, meter = null, muted = () => false, hintable = () => false, now = () => 0 } = {}) {
    document.body.innerHTML = '';
    const root = document.createElement('div');
    const bar = document.createElement('div');
    bar.dataset.callDevicesTexts = JSON.stringify(TEXTS);
    const above = document.createElement('div');
    const hint = document.createElement('span');
    hint.hidden = true;
    const notice = document.createElement('span');
    notice.hidden = true;
    above.append(hint, notice);
    const micIcon = document.createElement('span');
    const chevrons = {};

    for (const kind of ['microphone', 'camera']) {
        const chevron = document.createElement('button');
        chevron.dataset.callDevices = kind;
        chevron.setAttribute('aria-label', `Choose a ${kind}`);
        chevrons[kind] = chevron;
    }

    bar.append(above, micIcon, chevrons.microphone, chevrons.camera);
    root.append(bar);
    document.body.append(root);
    const media = fakeMedia();
    delete media.asked;
    media.getUserMedia = undefined;
    const storage = memoryStorage();
    const used = [];
    const tracks = { camera: new FakeTrack('video', { deviceId: 'cam-1' }), microphone: new FakeTrack('audio', { deviceId: 'default' }) };
    const opens = new Map();
    const pending = new Map();
    let ids = 0;
    const win = {
        document: Object.assign(document, { visibility: 'visible' }),
        navigator: { userAgent: 'Mozilla/5.0 (Macintosh) AppleWebKit Chrome/131.0 Safari/537.36', maxTouchPoints: 0 },
        HTMLMediaElement: { prototype: sink ? { setSinkId() {} } : {} },
        MutationObserver: window.MutationObserver,
        setTimeout: (task) => {
            const id = ++ids;
            pending.set(id, task);

            return id;
        },
        clearTimeout: (id) => pending.delete(id),
        runTimers: () => {
            [...pending.values()].forEach((task) => task());
            pending.clear();
        },
    };
    Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => document.visibility });
    const ui = new CallDevicesUi({
        bar,
        chevrons,
        micIcon,
        hint,
        notice,
        root,
        track: (kind) => tracks[kind] ?? null,
        use: async (kind, id, { exact }) => {
            used.push([kind, id, exact]);
            // What really opens (an asked device is not always the one the browser gives)
            tracks[kind] = new FakeTrack(kind === 'camera' ? 'video' : 'audio', { deviceId: opens.get(id) ?? id });

            return { ok: true };
        },
        speaker,
        muted,
        hintable,
        keyLabel: () => '⌘D',
        media,
        storage,
        win,
        meter: meter ?? { follow() {}, wake() {}, stop() {} },
        now,
    });

    return { ui, bar, root, chevrons, hint, notice, micIcon, media, storage, used, tracks, opens, win };
}

const results = {};

for (const [name, scenario] of Object.entries(scenarios)) {
    try {
        await scenario();
        results[name] = 'ok';
    } catch (error) {
        results[name] = String(error?.stack ?? error?.message ?? error);
    }
}

console.log(JSON.stringify(results));
process.exit(0);
