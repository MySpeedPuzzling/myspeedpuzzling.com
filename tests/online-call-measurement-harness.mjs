// The measuring page's counting (assets/online/call_measurement.js) run under node by OnlineCallMeasurementScriptTest.
import assert from 'node:assert/strict';
import { registerHooks } from 'node:module';
import { MeasurementLog, STEPS, gapWithin95, measurementPlan, resultRows, resultText, stepAt } from '../assets/online/call_measurement.js';
import { groupsOf, hookPeers, limitSending } from '../assets/online/call_measurement_peers.js';

const T0 = 1_800_000_000_000;
const results = {};

async function scenario(name, run) {
    try {
        await run();
        results[name] = 'ok';
    } catch (e) {
        results[name] = String(e.message ?? e);
    }
}

const plan = measurementPlan('short', { stepMs: 60000, settleMs: 10000 });
const newLog = () => new MeasurementLog({ runId: 'r1', plan, startedAtMs: T0 });
const rowOf = (log, key) => resultRows(log.toJSON(), plan).find((row) => row.key === key);
// A step is told once the connection was read twice in it
const readTwice = (log) => [10000, 15000].forEach((ms) => log.sample(T0 + ms));
const received = (id, framesDecoded, framesDropped = 0) => ({ id, kind: 'received', each: true, counters: { framesDecoded, framesDropped } });

await scenario('the short run has every step once and stays within 25 minutes', () => {
    const short = measurementPlan('short');
    assert.deepEqual(short.steps.map((step) => step.key), Object.keys(STEPS));
    assert.ok(short.totalMs <= 25 * 60000);
});

await scenario('the long run is an hour', () => {
    assert.equal(measurementPlan('long').totalMs, 60 * 60000);
});

await scenario('the first seconds of a step are not judged, the end of the run is told', () => {
    assert.equal(stepAt(plan, 9999).judged, false);
    assert.equal(stepAt(plan, 10000).judged, true);
    assert.equal(stepAt(plan, 60000).step.key, 'small1');
    assert.equal(stepAt(plan, 60000).judged, false);
    assert.equal(stepAt(plan, plan.totalMs), null);
});

await scenario('received pictures are counted per picture and second', () => {
    const log = newLog();
    const from = 120000;

    for (let s = 10; s <= 50; s += 5) {
        log.sample(T0 + from + s * 1000, { groups: [received('a', s * 20, s), received('b', s * 10, 0)] });
    }

    const row = rowOf(log, 'small4');
    assert.equal(row.receivedFps, 15);
    assert.ok(Math.abs(row.droppedShare - (40 / 1240) * 100) < 0.001);
});

await scenario('it is told how long the big picture really was big', () => {
    const log = newLog();
    const from = 240000;
    const picture = (id, s, size) => ({ id, kind: 'received', each: true, counters: { framesDecoded: s * 20 }, values: { size } });

    for (let s = 10; s <= 50; s += 10) {
        log.sample(T0 + from + s * 1000, { groups: [picture('big', s, s <= 20 ? '1280x720' : '320x180'), picture('small', s, '320x180')] });
    }

    assert.equal(rowOf(log, 'big4').reallyBigShare, 25);
    assert.match(resultText(log.toJSON(), plan), /really was big 25 % of the time/);
});

await scenario('a new connection starts its counters again and adds nothing wrong', () => {
    const log = newLog();
    log.sample(T0 + 10000, { groups: [received('a', 1000)] });
    log.sample(T0 + 15000, { groups: [received('a', 1100)] });
    log.sample(T0 + 20000, { groups: [received('a', 5)] });
    log.sample(T0 + 25000, { groups: [received('a', 105)] });
    assert.equal(rowOf(log, 'none').receivedFps, 20);
});

await scenario('what a browser does not tell is "not told", never 0', () => {
    const log = newLog();
    log.sample(T0 + 10000);
    log.sample(T0 + 15000);
    const row = rowOf(log, 'none');
    assert.equal(row.receivedFps, null);
    assert.equal(row.limitedShare, null);
    assert.equal(row.freezes, null);
    assert.equal(row.batteryPerHour, null);
    assert.match(resultText(log.toJSON(), plan), /battery not told/);
});

await scenario('both sizes of the camera share one time, the limits are shares of it', () => {
    const log = newLog();
    const camera = (s, limit) => [
        { id: 'h', kind: 'camera', counters: { framesLarge: s * 24 }, values: { limit } },
        { id: 'q', kind: 'camera', counters: { framesSmall: s * 20 } },
    ];
    log.sample(T0 + 10000, { groups: camera(10, 'none') });
    log.sample(T0 + 15000, { groups: camera(15, 'none') });
    log.sample(T0 + 20000, { groups: camera(20, 'cpu') });
    const row = rowOf(log, 'none');
    assert.equal(row.sentLargeFps, 24);
    assert.equal(row.sentSmallFps, 20);
    assert.equal(row.limitedShare, 50);
});

await scenario('late pictures around a finish are found', () => {
    const log = newLog();
    readTwice(log);
    let at = T0 + 10000;

    for (let i = 0; i < 200; i += 1) {
        at += i === 100 ? 700 : 100;
        log.ring(at, 20000);
    }

    const row = rowOf(log, 'none');
    assert.equal(row.ringLate, 1);
    assert.equal(row.ringMaxMs, 700);
    assert.equal(row.ringWithin95Ms, 110);
    assert.equal(row.pictures.ring.averageKb, 20);
});

await scenario('a skipped time-lapse picture is missed, a slow one is late', () => {
    const log = newLog();
    readTwice(log);

    for (const ms of [10000, 13000, 16700, 22700, 25700]) {
        log.timelapse(T0 + ms, { bytes: 90000, size: '1280x720' });
    }

    const row = rowOf(log, 'none');
    assert.equal(row.timelapseMissed, 1);
    assert.equal(row.timelapseLate, 2);
    assert.deepEqual(row.pictures.timelapse.sizes, { '1280x720': 5 });
});

await scenario('the time a page was hidden is told as such, not as a late picture', () => {
    const log = newLog();
    log.ring(T0 + 12000);
    log.timelapse(T0 + 12000);
    log.event('hidden', 20000);
    log.ring(T0 + 32000);
    log.timelapse(T0 + 32000);
    const data = JSON.parse(JSON.stringify(log));
    assert.equal(data.steps.none.ring.count, 0);
    assert.equal(data.steps.none.timelapseMissed, 0);
    assert.deepEqual(data.events.hidden, { count: 1, ms: 20000 });
});

await scenario('a reload goes on with the saved run and is counted', () => {
    const log = newLog();
    log.sample(T0 + 10000, { groups: [received('a', 0)] });
    log.sample(T0 + 20000, { groups: [received('a', 200)] });
    const again = MeasurementLog.fromJSON(JSON.parse(JSON.stringify(log)), plan);
    again.sample(T0 + 40000, { groups: [received('a', 3)] });
    again.sample(T0 + 50000, { groups: [received('a', 203)] });
    assert.equal(rowOf(again, 'none').receivedFps, 20);
    assert.match(resultText(again.toJSON(), plan), /Page loaded 2 times/);
});

await scenario('battery is an hourly rate, a charging phone tells none', () => {
    const log = newLog();
    log.sample(T0 + 10000, { battery: { level: 0.8, charging: false } });
    log.sample(T0 + 46000, { battery: { level: 0.79, charging: false } });
    assert.ok(Math.abs(rowOf(log, 'none').batteryPerHour - 100) < 0.001);
    log.sample(T0 + 50000, { battery: { level: 0.79, charging: true } });
    assert.equal(rowOf(log, 'none').batteryPerHour, null);
});

await scenario('what the other side told is kept per step with its sizes', () => {
    const log = newLog();
    log.sample(T0 + 10000, { judge: { fps: 20, size: '1280x720' }, source: null });
    log.sample(T0 + 15000, { judge: { fps: 10, size: '320x180' }, source: { fps: 24, size: null } });
    const text = resultText(log.toJSON(), plan);
    assert.match(text, /host sees of this phone: 15\.0 a second, at least 10\.0; 1280x720 50 %, 320x180 50 %/);
    assert.match(text, /sent the big picture: 24\.0 a second, at least 24\.0; size not told 100 %/);
});

await scenario('no gap at all has no value', () => {
    assert.equal(gapWithin95({ count: 0, sumMs: 0, maxMs: 0, late: 0, buckets: {} }), null);
});

await scenario('a connection is read into sizes, limits and codecs, and a missing counter stays missing', () => {
    const report = new Map([
        ['c1', { id: 'c1', type: 'codec', mimeType: 'video/VP8' }],
        ['o1', { id: 'o1', type: 'outbound-rtp', kind: 'video', rid: 'h', framesEncoded: 240, frameWidth: 1280, frameHeight: 720, qualityLimitationReason: 'cpu', codecId: 'c1', encoderImplementation: 'libvpx' }],
        ['o2', { id: 'o2', type: 'outbound-rtp', kind: 'video', rid: 'q', framesEncoded: 200 }],
        ['o3', { id: 'o3', type: 'outbound-rtp', kind: 'video', rid: 'h', framesEncoded: 0, qualityLimitationReason: 'none', codecId: 'c1' }],
        ['i1', { id: 'i1', type: 'inbound-rtp', kind: 'video', framesDecoded: 100 }],
        ['i2', { id: 'i2', type: 'inbound-rtp', kind: 'audio', packetsLost: 9 }],
        ['p1', { id: 'p1', type: 'candidate-pair', nominated: true, bytesSent: 10, bytesReceived: 20 }],
    ]);
    const groups = groupsOf(report, 0);
    assert.deepEqual(groups.map((group) => group.kind), ['camera', 'camera', 'camera', 'received', 'transport']);
    assert.deepEqual(groups[0].values, { size: '1280x720', limit: 'cpu', encoder: 'VP8 libvpx' });
    assert.deepEqual(groups[0].counters, { framesLarge: 240 });
    // A spare sender of the SDK says nothing about the camera
    assert.deepEqual(groups[2].values, {});
    assert.deepEqual(groups[3].counters, { framesDecoded: 100 });
});

await scenario('the power-saving steps change the sender and give back what was set before', async () => {
    let encodings = [{ rid: 'q', active: true, maxFramerate: 20 }, { rid: 'h', active: true, maxFramerate: 24 }];
    const sender = {
        track: { kind: 'video' },
        getParameters: () => ({ encodings: encodings.map((encoding) => ({ ...encoding })) }),
        setParameters: async (parameters) => { encodings = parameters.encodings; },
    };
    const peers = [{ connectionState: 'connected', getSenders: () => [sender] }];
    const before = await limitSending(peers);
    assert.deepEqual((await limitSending(peers, { maxFps: 10 })).map((layer) => layer.maxFramerate), [10, 10]);
    assert.deepEqual((await limitSending(peers, { smallLayerOnly: true })).map((layer) => layer.active), [true, false]);
    assert.deepEqual(await limitSending(peers), before);
});

await scenario('connections are noted while they are made and the browser gets its own back', () => {
    class Native {}
    const target = { RTCPeerConnection: Native };
    const { peers, restore } = hookPeers(target);
    const made = new target.RTCPeerConnection();
    assert.ok(made instanceof Native);
    assert.deepEqual(peers, [made]);
    restore();
    assert.equal(target.RTCPeerConnection, Native);
});

// ---- the computer's page (call_measurement_pictures_controller.js)

registerHooks({
    resolve: (specifier, context, nextResolve) => (specifier === '@hotwired/stimulus'
        ? { url: 'data:text/javascript,export class Controller {}', format: 'module', shortCircuit: true }
        : nextResolve(specifier, context)),
});

const { default: PicturesPage } = await import('../assets/controllers/call_measurement_pictures_controller.js');

/** The page with a run waiting; `clicked`: whether the browser lets it make sound - if not, resume() never answers */
function picturesPage({ clicked }) {
    const contexts = [];
    globalThis.AudioContext = class {
        constructor() {
            this.state = 'suspended';
            this.clicked = clicked;
            contexts.push(this);
        }

        addEventListener(type, listener) {
            this.changed = listener;
        }

        resume() {
            if (!this.clicked) {
                return new Promise(() => {});
            }

            this.state = 'running';
            this.changed();

            return Promise.resolve();
        }

        close() {
            return Promise.resolve();
        }
    };
    const said = [];
    const joined = [];
    const page = Object.assign(new PicturesPage(), {
        api: { ask: async (what) => { said.push(what); return { run: { id: 'r1', codec: 'VP8' }, other: { step: 'big4' } }; } },
        people: [],
        over: new Set(),
        readBefore: new Map(),
        picturesValue: 9,
        lineTarget: {},
        judgeTarget: {},
        resultTarget: {},
        silentTarget: { hidden: true },
        joinAs: async (index) => { joined.push(index); },
    });

    return { page, said, joined, contexts };
}

const turn = () => new Promise((resolve) => { setTimeout(resolve, 0); });

await scenario('the computer\'s page loaded again without a click joins all the same and says that the voice is missing', async () => {
    const { page, said, joined, contexts } = picturesPage({ clicked: false });
    page.look();
    await turn();
    assert.equal(joined.length, 10, 'one host and nine puzzlers');
    assert.equal(page.busy, false, 'the next look is not kept out');
    assert.equal(page.silentTarget.hidden, false);
    await page.look();
    assert.equal(said.at(-1).says.voice, false, 'the phone writes it into its result');

    contexts[0].clicked = true;
    page.startVoice();
    assert.equal(page.silentTarget.hidden, true);
    await page.look();
    assert.equal(said.at(-1).says.voice, true);
    assert.equal(contexts.length, 1);
});

await scenario('the computer\'s page with sound allowed says nothing, and nothing once the run is over', async () => {
    const { page, joined } = picturesPage({ clicked: true });
    await page.look();
    assert.deepEqual([joined.length, page.silentTarget.hidden, page.hasVoice()], [10, true, true]);

    const silent = picturesPage({ clicked: false }).page;
    await silent.look();
    silent.leave();
    assert.equal(silent.silentTarget.hidden, true, 'no run, no voice needed');
});

const { default: PhonePage } = await import('../assets/controllers/call_measurement_phone_controller.js');

/** A phone whose browser keeps what the page saves; `load()` = the page opened, the one before it says goodbye first */
function phone(saved) {
    const storage = new Map([['msp-call-measurement', JSON.stringify(saved)]]);
    let listeners = {};
    const listen = {
        addEventListener: (type, listener) => { listeners[type] = listener; },
        removeEventListener: () => {},
    };
    const stub = (name, value) => Object.defineProperty(globalThis, name, { value, configurable: true, writable: true });
    const document = { ...listen, visibilityState: 'visible' };
    const load = () => {
        // The order of a real browser: pagehide first, then hidden
        listeners.pagehide?.();
        document.visibilityState = 'hidden';
        listeners.visibilitychange?.();
        document.visibilityState = 'visible';
        listeners = {};

        const page = Object.assign(new PhonePage(), {
            urlValue: '/',
            csrfTokenValue: 'token',
            setupTarget: { hidden: false },
            runningTarget: { hidden: true },
            resultTarget: { hidden: true },
            batteryAfterTarget: { value: '' },
            textTarget: { value: '' },
        });
        page.connect();

        return page;
    };
    let page = null;
    stub('localStorage', {
        getItem: (key) => storage.get(key) ?? null,
        setItem: (key, value) => { storage.set(key, value); },
        removeItem: (key) => { storage.delete(key); },
    });
    stub('document', document);
    stub('window', { ...listen, location: { reload: () => { page = load(); } } });
    page = load();

    return { storage, page: () => page };
}

await scenario('a finished run, the page loaded again, "New run": a clean start', () => {
    const settings = { mode: 'short', stepMs: 60000, settleMs: 10000 };
    const log = new MeasurementLog({ runId: 'old-run', plan, startedAtMs: Date.now() - plan.totalMs - 1000 });
    const { storage, page } = phone({ log: log.toJSON(), settings });
    assert.equal(page().resultTarget.hidden, false, 'the result is still there after the load');
    assert.match(page().textTarget.value, /old-run/);

    page().batteryAfterTarget.value = '66';
    page().retell();
    assert.match(page().textTarget.value, /Battery at the end \(typed\): 66/);

    window.location.reload();
    assert.match(page().textTarget.value, /old-run/, 'loading again alone loses nothing');
    assert.deepEqual(JSON.parse(storage.get('msp-call-measurement')).settings, settings, 'nor the length of the steps');

    page().again();
    assert.equal(storage.has('msp-call-measurement'), false, 'the page that goes writes nothing back');
    assert.deepEqual([page().setupTarget.hidden, page().resultTarget.hidden, page().log], [false, true, undefined]);
});

process.stdout.write(JSON.stringify(results));
