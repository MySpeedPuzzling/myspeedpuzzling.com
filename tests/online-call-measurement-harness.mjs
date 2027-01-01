// The measuring page's counting (assets/online/call_measurement.js) run under node by OnlineCallMeasurementScriptTest.
import assert from 'node:assert/strict';
import { registerHooks } from 'node:module';
import { MeasurementLog, STEPS, gapWithin95, measurementPlan, resultRows, resultText, resultToSave, stepAt } from '../assets/online/call_measurement.js';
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
    assert.deepEqual(short.steps.map((step) => step.key), Object.keys(STEPS).filter((key) => STEPS[key].onlyIn === null));
    assert.equal(short.steps.length, 9);
    assert.ok(short.totalMs <= 25 * 60000);
});

await scenario('the run about the big picture\'s size: as a round asks, with "keep", alone', () => {
    const sizes = measurementPlan('sizes');
    assert.deepEqual(sizes.steps.map(({ small, big, keep }) => [small, big, keep]), [[4, true, false], [4, true, true], [0, true, false]]);
    assert.equal(sizes.totalMs, 9 * 60000);
});

await scenario('the run on a thin line has one step, and only that one follows our own rules', () => {
    const rules = measurementPlan('rules');
    assert.deepEqual(rules.steps.map(({ small, big, keep, ownRules }) => [small, big, keep, ownRules]), [[4, true, true, true]]);
    assert.equal(rules.totalMs, 3 * 60000);
    assert.deepEqual(measurementPlan('thin').steps.map(({ small, big, keep, ownRules, watchVoice }) => [small, big, keep, ownRules, watchVoice]), [[4, true, false, false, true]]);
    assert.equal(measurementPlan('short').steps.some((step) => step.ownRules || step.watchVoice), false, 'the phone\'s long run is measured as before');
});

await scenario('a freeze, a late picture and an event are told with their second, also before a step is judged', () => {
    const log = newLog();
    const picture = (freezeCount, totalFreezesDuration) => ({ id: 'a', kind: 'received', each: true, counters: { framesDecoded: 1, freezeCount, totalFreezesDuration }, values: { size: '1280x720' } });
    log.sample(T0 + 5000, { groups: [picture(0, 0)] });
    log.sample(T0 + 10000, { groups: [picture(2, 0.5)] });
    log.sample(T0 + 15000, { groups: [picture(2, 0.5)] });
    log.ring(T0 + 20000);
    log.ring(T0 + 20450);
    log.timelapse(T0 + 21000);
    log.timelapse(T0 + 27000);
    log.event('camera mute', 0, T0 + 30000);
    assert.deepEqual(log.toJSON().moments.map(({ s, what }) => `${s} ${what}`), [
        '10 a received picture froze (1280x720) 2 times, 0.5 s together',
        '20 a gap in the pictures around a finish, 450 ms',
        '27 a late time-lapse picture, 6000 ms',
        '30 camera mute',
    ]);
    assert.match(resultText(log.toJSON(), plan), /\n10 s: a received picture froze/);
});

await scenario('the voice is told second by second, a second not read is no loss', () => {
    const log = newLog();
    [[0, 0], [1, 33.4], [3, null], [4, 78]].forEach(([s, lost]) => log.voiceSecond(T0 + s * 1000, lost));
    assert.match(resultText(log.toJSON(), plan), /second by second.*\n0 33 - - 78$/);
    assert.doesNotMatch(resultText(newLog().toJSON(), plan), /second by second/);
});

await scenario('a moment that comes all the time does not fill the result, a run saved before moments goes on', () => {
    const log = newLog();

    for (let s = 0; s < 5000; s += 1) {
        log.event('hands up seen', 0, T0 + s * 1000);
    }

    log.event('hidden', 0, T0 + 5000 * 1000);
    assert.equal(log.toJSON().moments.length, 61);
    assert.match(log.toJSON().moments[59].what, /later ones are not kept/);
    assert.ok(resultText(log.toJSON(), plan).length < 20000);

    const { moments, ...old } = newLog().toJSON();
    const next = MeasurementLog.fromJSON(old, plan);
    next.event('hidden', 0, T0);
    assert.equal(next.toJSON().moments.length, 1);
    delete old.moments;
    assert.doesNotThrow(() => resultText(old, plan));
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
    assert.deepEqual(groups.map((group) => group.kind), ['camera', 'camera', 'camera', 'received', 'voice', 'transport']);
    assert.deepEqual(groups[0].values, { size: '1280x720', limit: 'cpu', encoder: 'VP8 libvpx' });
    assert.deepEqual(groups[0].counters, { framesLarge: 240 });
    assert.deepEqual(groupsOf(new Map([
        ['f', { id: 'f', type: 'outbound-rtp', kind: 'video', rid: 'f', framesEncoded: 5, totalEncodeTime: 0.25 }],
        ['h', { id: 'h', type: 'outbound-rtp', kind: 'video', rid: 'h', framesEncoded: 6 }],
    ]), 0, { middleSize: true }).map((group) => group.counters), [{ framesLarge: 5, encodeMs: 250 }, { framesMiddle: 6 }]);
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

const SAVED = 'msp-call-measurement';
const shortSteps = { mode: 'short', stepMs: 60000, settleMs: 10000 };
const runSaved = (runId, startedAtMs) => ({ atMs: Date.now(), log: new MeasurementLog({ runId, plan, startedAtMs }).toJSON(), settings: shortSteps });
const finishedRun = () => runSaved('old-run', Date.now() - plan.totalMs - 1000);

/** A phone's browser: its tabs share what is saved. `openRun` = the run the server still has open */
function phone({ saved = null, openRun = null } = {}) {
    // What reached the server; `online` false = it does not answer
    const server = { online: true, results: [] };
    const storage = new Map(saved === null ? [] : [[SAVED, JSON.stringify(saved)]]);
    const stub = (name, value) => Object.defineProperty(globalThis, name, { value, configurable: true, writable: true });
    const document = { visibilityState: 'visible', removeEventListener: () => {} };
    const window = { removeEventListener: () => {}, location: {} };
    stub('localStorage', {
        getItem: (key) => storage.get(key) ?? null,
        setItem: (key, value) => { storage.set(key, value); },
        removeItem: (key) => { storage.delete(key); },
    });
    stub('document', document);
    stub('window', window);
    stub('fetch', async (url, { body }) => {
        if (url !== '/result') {
            return { ok: true, json: async () => ({ run: openRun }) };
        }

        if (!server.online) {
            throw new Error('No connection');
        }

        server.results.push(JSON.parse(body));

        return { ok: true, json: async () => ({ saved: true }) };
    });

    const openTab = () => {
        const listeners = {};
        const listen = (type, listener) => { listeners[type] = listener; };
        document.addEventListener = listen;
        window.addEventListener = listen;
        const page = Object.assign(new PhonePage(), {
            urlValue: '/',
            resultUrlValue: '/result',
            csrfTokenValue: 'token',
            setupTarget: { hidden: false },
            phoneTarget: { value: '' },
            warmthTarget: { value: '' },
            outboxTarget: { hidden: true },
            outboxTextTarget: {},
            sendAgainTarget: { hidden: true },
            lastTarget: { hidden: true },
            runningTarget: { hidden: true },
            resultTarget: { hidden: true },
            batteryAfterTarget: { value: '' },
            textTarget: { value: '' },
            errorTarget: { hidden: true },
            errorTextTarget: {},
            unlockSound: () => {},
            openCamera: async () => {},
            join: async () => {},
            measure: () => { page.measures = true; },
        });
        page.connect();

        return {
            page,
            // The order of a real browser: pagehide first, then hidden
            close: () => {
                listeners.pagehide();
                document.visibilityState = 'hidden';
                listeners.visibilitychange();
                document.visibilityState = 'visible';
            },
        };
    };

    return { openTab, window, server, saved: () => JSON.parse(storage.get(SAVED) ?? 'null') };
}

const showsStart = (page) => !page.setupTarget.hidden && page.resultTarget.hidden && page.textTarget.value === '';

await scenario('a finished run, the page loaded again: the start form, and the result only when asked for', async () => {
    const browser = phone({ saved: finishedRun() });
    let tab = browser.openTab();
    await turn();
    assert.equal(showsStart(tab.page), true);
    assert.equal(tab.page.lastTarget.hidden, false);

    tab.page.showLast();
    assert.equal(tab.page.resultTarget.hidden, false);
    assert.match(tab.page.textTarget.value, /old-run/);
    assert.equal(tab.page.plan.totalMs, plan.totalMs, 'with the length of its own steps');
    tab.page.batteryAfterTarget.value = '66';
    tab.page.retell();
    assert.match(tab.page.textTarget.value, /Battery at the end \(typed\): 66/);

    // "New run"
    browser.window.location.reload = () => {
        tab.close();
        tab = browser.openTab();
    };
    tab.page.again();
    await turn();
    assert.equal(showsStart(tab.page), true);
    assert.equal(tab.page.log, undefined);
    assert.deepEqual(browser.saved().settings, shortSteps);
});

await scenario('nothing saved: no last result to show', async () => {
    const { page } = phone().openTab();
    await turn();
    assert.deepEqual([showsStart(page), page.lastTarget.hidden], [true, true]);
});

await scenario('an unfinished run goes on by itself after the page was loaded again', async () => {
    const browser = phone({ saved: runSaved('running', Date.now() - 90000), openRun: { id: 'running', codec: 'VP8' } });
    const { page } = browser.openTab();
    await turn();
    assert.equal(page.measures, true);
    assert.equal(page.lastTarget.hidden, true);
    assert.equal(page.log.data.boots, 2);
    page.save();
    assert.equal(browser.saved().log.boots, 2);
});

await scenario('a run closed before its end waits behind the button too, and says so', async () => {
    const { page } = phone({ saved: runSaved('closed', Date.now() - 90000) }).openTab();
    await turn();
    assert.deepEqual([showsStart(page), page.lastTarget.hidden, page.measures], [true, false, undefined]);
    page.showLast();
    assert.match(page.textTarget.value, /Cut short: the run was closed before its end/);
});

await scenario('an old tab never writes over the run another tab began later', async () => {
    const browser = phone({ saved: finishedRun() });
    const finished = browser.openTab();
    finished.page.showLast();
    // Its run was closed by the new one's start, it does not know yet
    const overtaken = browser.openTab();
    Object.assign(overtaken.page, { log: new MeasurementLog({ runId: 'overtaken', plan, startedAtMs: Date.now() - 60000 }), settings: shortSteps });
    overtaken.page.save();
    assert.equal(browser.saved().log.runId, 'overtaken', 'a running run of its own is saved');

    const running = browser.openTab();
    Object.assign(running.page, { log: new MeasurementLog({ runId: 'new-run', plan, startedAtMs: Date.now() }), settings: shortSteps });
    running.page.save();
    finished.close();
    overtaken.close();
    assert.equal(browser.saved().log.runId, 'new-run');
    running.close();
    assert.equal(browser.saved().log.runId, 'new-run');
});

await scenario('a finished run goes to the server by itself, and again with what is typed after the end', async () => {
    const browser = phone();
    const { page } = browser.openTab();
    page.settings = shortSteps;
    page.plan = plan;
    page.phoneTarget.value = 'the cheap one';
    page.log = new MeasurementLog({ runId: 'done', plan, startedAtMs: Date.now() - plan.totalMs });
    page.log.tell('Codec', 'H264');
    page.log.tell('Hands-up detection', 'off');
    page.log.tell('Battery at the start (typed)', '79');
    page.beat = async () => {};
    page.stopEverything = () => {};
    page.closeRun = async () => {};
    page.finish();
    await turn();
    await turn();
    const [first] = browser.server.results;
    assert.deepEqual(
        [first.runId, first.mode, first.codec, first.detection, first.phoneName, first.batteryBefore, first.batteryAfter, first.warmth, first.durationSeconds],
        ['done', 'short', 'H264', false, 'the cheap one', 79, undefined, undefined, plan.totalMs / 1000],
    );
    assert.match(page.outboxTextTarget.textContent, /^Saved/);
    assert.equal(page.sendAgainTarget.hidden, true);

    page.batteryAfterTarget.value = '66';
    page.warmthTarget.value = 'warm';
    page.retell();
    await turn();
    await turn();
    const second = browser.server.results.at(-1);
    assert.deepEqual([browser.server.results.length, second.batteryAfter, second.warmth], [2, 66, 'warm']);
    assert.match(second.text, /Battery at the end \(typed\): 66/);
});

await scenario('a result that did not reach the server stays on the phone, over a reload and the next run, until it is saved', async () => {
    const browser = phone({ saved: finishedRun() });
    browser.server.online = false;
    const tab = browser.openTab();
    tab.page.phoneTarget.value = 'the old one';
    tab.page.showLast();
    await turn();
    await turn();
    assert.match(tab.page.outboxTextTarget.textContent, /^Not saved yet: No connection/);
    assert.equal(tab.page.sendAgainTarget.hidden, false);
    assert.match(tab.page.textTarget.value, /old-run/, 'copying keeps working');
    tab.close();

    // The next run takes the place of the last one
    const next = browser.openTab();
    await turn();
    await turn();
    assert.match(next.page.outboxTextTarget.textContent, /^Not saved yet/);
    Object.assign(next.page, { log: new MeasurementLog({ runId: 'next', plan, startedAtMs: Date.now() }), settings: shortSteps });
    next.page.save();
    assert.equal(browser.saved().log.runId, 'next');

    browser.server.online = true;
    next.page.sendResults();
    await turn();
    await turn();
    assert.deepEqual(browser.server.results.map(({ runId, phoneName: name }) => [runId, name]), [['old-run', 'the old one']]);
    assert.match(next.page.outboxTextTarget.textContent, /^Saved/);
    next.page.sendResults();
    await turn();
    assert.equal(browser.server.results.length, 1, 'once');
});

await scenario('the last result shown again brings back what was typed, so nothing is told away', async () => {
    const saved = finishedRun();
    Object.assign(saved.log.environment, { 'Phone (typed)': 'mine', 'Battery at the end (typed)': '66', 'Warmth of the phone (chosen)': 'hot' });
    const browser = phone({ saved });
    const { page } = browser.openTab();
    page.showLast();
    await turn();
    const [sent] = browser.server.results;
    assert.deepEqual([sent.phoneName, sent.batteryAfter, sent.warmth], ['mine', 66, 'hot']);
    assert.match(sent.text, /Battery at the end \(typed\): 66/);
});

await scenario('battery: what the browser tells goes before what is typed; a run cut short is as long as it was measured', () => {
    const log = newLog();
    log.tell('Battery at the start (typed)', '12');
    [[15000, 0.8], [20000, 0.79], [plan.totalMs - 5000, 0.61]].forEach(([ms, level]) => log.sample(T0 + ms, { battery: { level, charging: false } }));
    const result = resultToSave(log.toJSON(), plan, { endedAtMs: T0 + 90000 });
    assert.deepEqual([result.batteryBefore, result.batteryAfter, result.durationSeconds], [80, 61, 90]);
    assert.equal(resultToSave(newLog().toJSON(), plan).batteryBefore, null, 'neither told nor typed');
    assert.equal(resultToSave(newLog().toJSON(), plan).durationSeconds, plan.totalMs / 1000);
});

process.stdout.write(JSON.stringify(results));
