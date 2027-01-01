// What the real @cloudflare/realtimekit (the project's node_modules) sends off a device named "Anna's AirPods", for
// tests/OnlineRealtimeKitSdkScriptTest.php. The SDK is loaded twice: as it is (it must give the name away - otherwise
// this harness sees nothing and proves nothing), and the way webpack builds it, through
// assets/build/realtimekit-navigator-loader.js. Every request, socket and beacon is written down; nothing leaves.
// By hand: node tests/online-realtimekit-sdk-harness.mjs

import { readdirSync, readFileSync } from 'node:fs';
import { createRequire, registerHooks } from 'node:module';
import { dirname, join } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { gunzipSync } from 'node:zlib';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const { withOurCalls, withQuietNavigator, LAYERS_MODULE, NAVIGATOR_MODULE } = require('../assets/build/realtimekit-navigator-loader.js');
const sdkFile = join(dirname(require.resolve('@cloudflare/realtimekit')), 'index.es.js');
const sdkUrl = pathToFileURL(sdkFile).href;
const ONLINE = dirname(LAYERS_MODULE);

registerHooks({
    load(url, context, nextLoad) {
        if (!url.startsWith(sdkUrl)) {
            return nextLoad(url, context);
        }

        const source = readFileSync(fileURLToPath(sdkUrl), 'utf8');

        return {
            format: 'module',
            shortCircuit: true,
            source: url.endsWith('?as-it-is') ? source : withOurCalls(withQuietNavigator(source, pathToFileURL(NAVIGATOR_MODULE).href), pathToFileURL(LAYERS_MODULE).href),
        };
    },
});

// ---- a page with a personal link in its address, title and referrer

const PRIVATE = {
    "the device's name": /Anna|AirPods/i,
    "the device's id": /device-id-of-anna|group-id-of-anna/,
    'the address of the page': /en\/compete/i,
    'the personal link': /SECRETLINK/i,
    "the event's slug": /wroclaw-open/i,
    'an id of ours': /018d0000-0000-0000-0000-0000000a11ce/i,
    'the title of the page': /Wroclaw Open/i,
    'the page before': /before-this-page/i,
    'our own storage': /stored-by-us/i,
};

const dom = new JSDOM('<!doctype html><title>Wroclaw Open - Anna</title><main data-round-id="018d0000-0000-0000-0000-0000000a11ce"></main><audio></audio>', {
    url: 'https://page.test/en/compete/SECRETLINK?event=wroclaw-open-2027&round=018d0000-0000-0000-0000-0000000a11ce',
    referrer: 'https://page.test/before-this-page',
    pretendToBeVisual: true,
});
const { window } = dom;
window.localStorage.setItem('ours', 'stored-by-us');
window.document.cookie = 'ours=stored-by-us';

const sent = [];
const write = (channel, ...parts) => sent.push([channel, ...parts.map((part) => {
    if (part instanceof ArrayBuffer || ArrayBuffer.isView(part)) {
        const bytes = Buffer.from(ArrayBuffer.isView(part) ? part.buffer.slice(part.byteOffset, part.byteOffset + part.byteLength) : part);

        try {
            return gunzipSync(bytes).toString();
        } catch {
            return bytes.toString();
        }
    }

    return typeof part === 'string' ? part : JSON.stringify(part) ?? '';
})].join(' '));

class Track extends EventTarget {
    constructor(kind) {
        super();
        Object.assign(this, { kind, id: `track-${kind}`, enabled: true, muted: false, readyState: 'live' });
    }

    get label() {
        return "Anna's AirPods";
    }

    getSettings() {
        return { deviceId: 'device-id-of-anna', groupId: 'group-id-of-anna', width: 640, height: 480 };
    }

    getConstraints() {
        return { deviceId: { exact: 'device-id-of-anna' } };
    }

    getCapabilities() {
        return { deviceId: 'device-id-of-anna' };
    }

    applyConstraints() {
        return Promise.resolve();
    }

    clone() {
        return new Track(this.kind);
    }

    stop() {
        this.readyState = 'ended';
    }
}

class Stream {
    constructor(tracks = []) {
        this.tracks = [...tracks];
    }

    getTracks() {
        return this.tracks;
    }

    getAudioTracks() {
        return this.tracks.filter((track) => track.kind === 'audio');
    }

    getVideoTracks() {
        return this.tracks.filter((track) => track.kind === 'video');
    }

    addTrack(track) {
        this.tracks.push(track);
    }

    removeTrack(track) {
        this.tracks = this.tracks.filter((other) => other !== track);
    }
}

// The browser's own objects refuse a call on anything but themselves ("Illegal invocation")
class MediaDevices extends EventTarget {
    extra = [];

    #own = true;

    async enumerateDevices() {
        void this.#own;

        return [
            ...['audioinput', 'videoinput', 'audiooutput'].map((kind) => ({
                kind, label: "Anna's AirPods", deviceId: `device-id-of-anna-${kind}`, groupId: 'group-id-of-anna',
            })),
            ...this.extra,
        ];
    }

    async getUserMedia({ audio, video }) {
        void this.#own;

        return new Stream([...(audio ? [new Track('audio')] : []), ...(video ? [new Track('video')] : [])]);
    }

    getSupportedConstraints() {
        return {};
    }
}

class Navigator {
    #devices = new MediaDevices();

    userAgent = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36';

    language = 'en';

    onLine = true;

    hardwareConcurrency = 8;

    get mediaDevices() {
        return this.#devices;
    }

    get permissions() {
        void this.#devices;

        return { query: async () => Object.assign(new EventTarget(), { state: 'granted' }) };
    }

    sendBeacon(url, body) {
        write('beacon', String(url), body);

        return true;
    }
}

class PeerConnection extends EventTarget {
    addTransceiver() {
        return { sender: {}, mid: '0' };
    }

    close() {}
}

class Sound extends EventTarget {
    state = 'running';

    destination = {};

    audioWorklet = { addModule: async () => {} };

    constructor() {
        super();

        // Every node of a sound graph: connected, set, never heard
        for (const name of ['createGain', 'createAnalyser', 'createMediaStreamSource', 'createMediaStreamDestination']) {
            this[name] = () => ({ connect() {}, disconnect() {}, gain: { value: 1 }, stream: new Stream(), getFloatTimeDomainData() {}, getByteFrequencyData() {}, frequencyBinCount: 32 });
        }
    }

    async resume() {}

    async close() {}
}

// The SDK's timers live in a worker (worker-timers): its messages, on the timers of this process
// and twenty times as fast - the SDK waits seconds before it connects again
class TimerWorker extends EventTarget {
    timers = new Map();

    postMessage({ id, method, params: { timerId, timerType, delay } }) {
        const key = `${timerType}-${timerId}`;

        if (method === 'set') {
            this.timers.set(key, setTimeout(() => this.answer({ id: null, method: 'call', params: { timerId, timerType } }), delay / 20));
        } else {
            clearTimeout(this.timers.get(key));
            setTimeout(() => this.answer({ error: null, id }));
        }
    }

    answer(data) {
        this.dispatchEvent(Object.assign(new Event('message'), { data }));
    }

    terminate() {}
}

class Rtp {
    static getCapabilities() {
        return { codecs: ['video/VP8', 'video/H264', 'audio/opus'].map((mimeType) => ({ mimeType, clockRate: 90000 })), headerExtensions: [] };
    }
}

class Socket extends EventTarget {
    static CONNECTING = 0;

    static OPEN = 1;

    static CLOSING = 2;

    static CLOSED = 3;

    static open = [];

    // While the SDK starts: with a socket it would wait for what only the real service answers
    static refused = true;

    readyState = 0;

    constructor(url) {
        super();
        write('socket', String(url));
        setTimeout(() => {
            if (Socket.refused) {
                this.close();

                return;
            }

            Socket.open.push(this);
            this.readyState = 1;
            this.tell('open');
        }, 5);
    }

    tell(type) {
        const event = Object.assign(new Event(type), { code: 1006, reason: '', wasClean: false });
        this[`on${type}`]?.(event);
        this.dispatchEvent(event);
    }

    send(data) {
        write('socket', data);
    }

    close() {
        Socket.open = Socket.open.filter((socket) => socket !== this);
        this.readyState = 3;
        this.tell('close');
    }
}

class Request extends EventTarget {
    open(method, url) {
        write('xhr', method, String(url));
    }

    setRequestHeader(name, value) {
        write('xhr', name, value);
    }

    send(body) {
        write('xhr', body ?? '');
    }
}

const PARTICIPANT = {
    participant: { id: 'x1', name: 'Guest', custom_participant_id: 'p:0011', picture: null, organization_id: 'org' },
    meeting: { id: 'm1', title: 'msp' },
    preset: {
        id: 'preset',
        name: 'competitor',
        config: {
            view_type: 'GROUP_CALL',
            max_video_streams: { desktop: 6, mobile: 4 },
            max_screenshare_count: 1,
            media: { video: { quality: 'vga', frame_rate: 24 }, screenshare: { quality: 'hd', frame_rate: 5 }, audio: { enable_stereo: false, enable_high_bitrate: false } },
        },
        permissions: {
            accept_waiting_requests: false,
            media: { audio: { can_produce: 'ALLOWED' }, video: { can_produce: 'ALLOWED' }, screenshare: { can_produce: 'NOT_ALLOWED' } },
            chat: { public: { can_send: false, text: false, files: false }, private: { can_send: false, can_receive: false, text: false, files: false } },
            polls: { can_create: false, can_vote: false, can_view: false },
            plugins: { can_start: false, can_close: false, can_edit_config: false, config: {} },
            connected_meetings: {},
            hidden_participant: false,
            recorder_type: 'NONE',
            show_participant_list: true,
            waiting_room_type: 'SKIP',
        },
        ui: {
            design_tokens: {
                border_radius: 'rounded',
                border_width: 'thin',
                spacing_base: 4,
                theme: 'dark',
                logo: '',
                colors: { brand: {}, background: {}, danger: '#f00', success: '#0f0', warning: '#ff0', text: '#fff', text_on_brand: '#fff', video_bg: '#000' },
            },
        },
    },
};

const fetched = async (input, init = {}) => {
    const url = String(input?.url ?? input);
    const headers = [...new Headers(init.headers ?? input?.headers ?? {})].map((pair) => pair.join(': '));
    write('fetch', url, headers.join(' '), init.body ?? (typeof input?.clone === 'function' ? await input.clone().arrayBuffer() : ''));

    const data = /participant-details/.test(url) ? PARTICIPANT : { iceServers: [] };

    return new Response(JSON.stringify({ success: true, data, iceServers: [] }), { headers: { 'content-type': 'application/json' } });
};

const realNavigator = new Navigator();
const globals = {
    window,
    document: window.document,
    location: window.location,
    localStorage: window.localStorage,
    sessionStorage: window.sessionStorage,
    navigator: realNavigator,
    HTMLElement: window.HTMLElement,
    Audio: window.Audio,
    MediaStream: Stream,
    MediaStreamTrack: Track,
    AudioContext: Sound,
    Worker: TimerWorker,
    RTCPeerConnection: PeerConnection,
    RTCRtpSender: Rtp,
    RTCRtpReceiver: Rtp,
    RTCRtpTransceiver: Rtp,
    WebSocket: Socket,
    XMLHttpRequest: Request,
    fetch: fetched,
};

for (const [name, value] of Object.entries(globals)) {
    for (const home of [globalThis, window]) {
        if (home[name] !== value) {
            Object.defineProperty(home, name, { value, configurable: true, writable: true });
        }
    }
}

// The SDK logs what our made-up service does not answer
for (const name of ['log', 'info', 'warn', 'error', 'debug', 'table']) {
    console[name] = () => {};
}
process.on('unhandledRejection', (error) => process.stderr.write(`Not handled by the SDK: ${error?.stack}\n`));
process.on('uncaughtException', (error) => process.stderr.write(`${error?.stack}\n`));
// An SDK that waits for something made up here for ever
setTimeout(() => {
    process.stderr.write('The walk did not end\n');
    process.exit(1);
}, 60_000).unref();

const wait = (ms) => new Promise((done) => {
    setTimeout(done, ms);
});

// ---- the walk: both SDKs do the same

const { startMeeting } = await import('../assets/online/realtimekit_session.js');
const { unnamedTrack } = await import('../assets/online/realtimekit_navigator.js');

const encoded = (value) => Buffer.from(JSON.stringify(value)).toString('base64url');
const token = [{ alg: 'HS256' }, { orgId: 'org', meetingId: 'm1', participantId: 'x1', presetId: 'preset' }].map(encoded).concat('signature').join('.');

async function walk(url, handed) {
    sent.length = 0;
    const steps = {};
    const step = async (name, run) => {
        try {
            steps[name] = (await run()) ?? 'done';
        } catch (error) {
            steps[name] = `${error?.name}: ${error?.message}`;
        }
    };
    const module = await import(url);
    Socket.refused = true;
    const meeting = await startMeeting(module, token);
    Socket.refused = false;
    const statistics = meeting.__internals__.callStats;

    await step('joined', () => statistics.roomJoined({ userId: 'x1', deviceInfo: {}, metaData: {} }));
    await step('camera', async () => {
        await meeting.self.enableVideo(handed(new Track('video')));

        return meeting.self.videoEnabled;
    });
    await step('microphone', async () => {
        await meeting.self.enableAudio(handed(new Track('audio')));

        return meeting.self.audioEnabled;
    });
    const connected = async () => {
        for (let i = 0; i < 100 && Socket.open.length === 0; i++) {
            await wait(100);
        }

        return Socket.open.length > 0;
    };
    await step('connected', connected);
    // Nobody answers it here - what it says is written down
    await step('asked to join', () => Promise.race([meeting.join(), wait(500)]));
    await step('connection lost and found', () => {
        Socket.open[0]?.close();

        return connected();
    });
    // Another lens: off and on again
    await step('camera again', async () => {
        await meeting.self.disableVideo();
        await meeting.self.enableVideo(handed(new Track('video')));

        return meeting.self.videoEnabled;
    });
    await step('microphone off', async () => {
        await meeting.self.disableAudio();

        return meeting.self.audioEnabled;
    });
    const change = async (label) => {
        realNavigator.mediaDevices.extra.push({ kind: 'audioinput', label, deviceId: `device-id-of-anna-${label}`, groupId: 'group-id-of-anna-2' });
        realNavigator.mediaDevices.dispatchEvent(new Event('devicechange'));
        window.document.dispatchEvent(new window.Event('visibilitychange'));
        await wait(700);
    };
    await change("Anna's headphones");
    const seen = await meeting.self.getAllDevices();
    const flush = async () => {
        statistics.callEnded();
        await wait(300);
    };
    await flush();
    const during = sent.length;
    await step('left', () => Promise.race([meeting.leave(), wait(1000)]));
    // The SDK's own listeners may outlive the room
    await change("Anna's speaker");
    await flush();
    realNavigator.mediaDevices.extra.length = 0;

    return {
        steps,
        seen: seen.map(({ kind, label, deviceId, groupId }) => [kind, label, deviceId, groupId].join('|')),
        requests: sent.length,
        afterLeaving: sent.length - during,
        channels: [...new Set(sent.map((entry) => entry.split(' ')[0]))].sort(),
        statisticsPosted: sent.filter((entry) => /^fetch \S*telemetry/.test(entry)).length,
        statisticsNameCamera: sent.some((entry) => entry.includes('telemetry') && entry.includes('"camera"')),
        found: Object.fromEntries(Object.entries(PRIVATE).map(([what, pattern]) => [what, sent.filter((entry) => pattern.test(entry)).length])),
    };
}

// Reaching for the browser's navigator another way would go past the build's one
const stopsTheBuild = (source) => {
    try {
        withQuietNavigator(source, './realtimekit_navigator.js');

        return false;
    } catch {
        return true;
    }
};

const asItIs = await walk(`${sdkUrl}?as-it-is`, (track) => track);
const built = await walk(sdkUrl, unnamedTrack);
const ours = await realNavigator.mediaDevices.enumerateDevices();

// Our calls (realtimekit_layers.js): each in its place, and an SDK changed at any of them stops the build
const sdkSource = readFileSync(sdkFile, 'utf8');
const builtSource = withOurCalls(sdkSource, './realtimekit_layers.js');
const changedStops = (from, to) => {
    const changed = sdkSource.replace(from, to);

    if (changed === sdkSource) {
        return 'not there';
    }

    try {
        withOurCalls(changed, './realtimekit_layers.js');

        return false;
    } catch {
        return true;
    }
};

// The way of a changed layer through the SDK (its room → client → transport → request), each of its own functions run on
// its own: what every one hands on for a size of ours - "keep" is no layer the SDK knows, it must only pass it
const { simulcastLayer } = await import('../assets/online/realtimekit_layers.js');
const layerFunctions = [...builtSource.matchAll(/\n {2}switchConsumersToLayer\((\w+), (\w+)\) \{\n[\s\S]*?\n {2}\}/g)].map(([code]) => code.trim());
const handedOn = (code, layer) => {
    let handed = null;
    const next = {
        switchConsumersToLayer: (consumers, asked) => { handed = asked; },
        updateConsumersSimulcastConfig: ({ requests }) => { handed = requests.map((request) => request.simulcast); },
        info() {},
    };
    const consumer = { id: 'producer-1', producingTransportId: 'transport-1', localId: '0' };
    const room = { socketHandler: next, recvTransport: { serverId: 'transport-2' }, getConsumers: () => new Map([['consumer-1', consumer]]) };
    // `h` runs the SDK's generators, `n` reads its private fields: whatever is behind them is the next one on the way
    const names = { simulcastLayer, h: (self, args, run) => { const steps = run.apply(self, args ?? []); while (!steps.next().done); }, n: () => next };
    const scope = new Proxy(names, { has: (target, name) => name in target || !(name in globalThis), get: (target, name) => target[name] });
    const run = new Function('scope', `with (scope) { return { ${code} }; }`)(scope).switchConsumersToLayer;
    run.call(room, code.includes('getConsumers()') ? ['consumer-1'] : [consumer], layer);

    return handed;
};

process.stdout.write(JSON.stringify({
    layersHandedOn: Object.fromEntries([0, 1, 'keep'].map((layer) => [layer, layerFunctions.map((code) => handedOn(code, layer))])),
    // The SDK changes a layer by itself only for a picture it draws itself: ours never are
    drawnByTheSdk: readdirSync(ONLINE).filter((file) => file.endsWith('.js') && readFileSync(join(ONLINE, file), 'utf8').includes('.registerVideoElement(')),
    ourCalls: {
        simulcastOf: builtSource.split(' simulcastOf(').length - 1,
        simulcastLayer: builtSource.split(' simulcastLayer(').length - 1,
        keepRoom: builtSource.split(' keepRoom(this), ').length - 1,
        addSender: builtSource.split(' addSender(this.pc, ').length - 1,
        saysModified: builtSource.startsWith('/*! @license') && /^[^\n]*Apache-2\.0[^\n]*modified by MySpeedPuzzling/.test(builtSource) ? 1 : 0,
        otherLayersLeft: builtSource.split('preferredRid').length - 1,
    },
    anotherSdkStopsTheBuild: [
        ['preferredRid: "f"', 'preferredRid: "a"'],
        [/preferredRid: \w+ === 0/, 'preferredRid: layer < 1'],
        ['"updateConsumerSpatialLayers"', '"updateLayers"'],
        [/this\.pc\.addTransceiver\(t, /, 'this.connection.addTransceiver(t, '],
        ['"videoPeerConsumerMap"', '"consumersByPeer"'],
        ['get roomNodeClient()', 'get mediaClient()'],
        ['closeConsumersById(t) {', 'closeById(t) {'],
        ['this.peerId = r.producingPeerId', 'this.personId = r.producingPeerId'],
        ['getConsumers() {', 'getStreams() {'],
        ['scheduleSyncConsumers(t) {', 'scheduleSync(t) {'],
    ].map(([from, to]) => changedStops(from, to)),
    version: JSON.parse(readFileSync(join(dirname(sdkFile), '../package.json'), 'utf8')).version,
    asItIs,
    built,
    anotherWayStopsTheBuild: ['window.navigator.mediaDevices', 'globalThis["navigator"]', 'self?.navigator', 'MediaDevices.prototype.enumerateDevices'].map(stopsTheBuild),
    page: {
        labels: [...new Set(ours.map((device) => device.label))],
        ownProperties: Object.getOwnPropertyNames(realNavigator.mediaDevices),
    },
}), () => process.exit(0));
