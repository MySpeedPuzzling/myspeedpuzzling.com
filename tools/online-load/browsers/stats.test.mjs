// The browser runner's verdicts (stats.mjs): `node --test tools/online-load/browsers/stats.test.mjs`
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { calibrationStop, codes1206Of, cpuBusyBetween, isMeetingFull, kind1206, layerOf, meeting1206, quantile, runVerdict, summarise } from './stats.mjs';

function camera(fps, { q = 'none', h = 720, codes = {}, startDelayMs = 4000 } = {}) {
    const samples = [];

    for (let i = 0; i < 20; i++) {
        samples.push({
            atMs: 1000 + startDelayMs + i * 5000,
            rows: [
                { t: 'pc', state: 'connected' },
                { t: 'out', rid: 'q', fps: 20, h: 180, q, frames: 100 + i, active: true },
                { t: 'out', rid: 'h', fps: Array.isArray(fps) ? fps[i % fps.length] : fps, h, q, frames: 100 + i, active: true },
            ],
        });
    }

    return { role: 'camera', label: 'Camera 1', startedAtMs: 1000, samples, errors: [], codes };
}

test('quantiles', () => {
    assert.equal(quantile([1, 2, 3, 4, 5], 0.5), 3);
    assert.equal(quantile([], 0.5), null);
    assert.equal(quantile([10, 20], 0.05), 10.5);
});

test('layers by rid, else by height; a host has one', () => {
    assert.equal(layerOf({ rid: 'q' }, 'camera'), 'q');
    assert.equal(layerOf({ rid: null, h: 180 }, 'camera'), 'q');
    assert.equal(layerOf({ rid: null, h: 720 }, 'camera'), 'h');
    assert.equal(layerOf({ rid: 'h' }, 'host'), 'host');
});

test('a healthy camera: joined at its first sample, 24 fps on the main layer, ok', () => {
    const summary = summarise(camera(24));

    assert.equal(summary.joinMs, 4000);
    assert.equal(summary.sent.hFpsMedian, 24);
    assert.equal(summary.sent.healthyShare, 1);
    assert.deepEqual(summary.sent.heights, { 720: 20 });
    assert.equal(summary.connectedShare, 1);
    assert.equal(summary.verdict, 'ok');
});

test('a starved camera: low fps and a CPU limit are named', () => {
    const summary = summarise(camera([24, 12, 14, 24], { q: 'cpu' }));

    assert.match(summary.verdict, /healthy in 50 %/);
    assert.match(summary.verdict, /qualityLimitationReason=cpu/);
    assert.equal(summary.sent.cpuLimitedShare, 1);
});

test('1206 and a late join fail the device', () => {
    assert.match(summarise(camera(24, { codes: { 1206: 1 } })).verdict, /1206/);
    assert.match(summarise(camera(24, { startDelayMs: 70000 })).verdict, /after 60 s/);
    // A second device must see the stage; a spectator sees only what is on air, so nothing received is fine there
    assert.match(summarise({ role: 'second', label: 'D', startedAtMs: 0, samples: [], errors: [], codes: {} }).verdict, /never received/);
    assert.equal(summarise({ role: 'spectator', label: 'S', startedAtMs: 0, samples: [], errors: [], codes: {} }).verdict, 'ok');
});

test('calibration stops at CPU, at low fps and at a CPU limit', () => {
    const fine = summarise(camera(24));

    assert.equal(calibrationStop({ cpuBusy: 0.5, cameras: [fine] }), null);
    assert.match(calibrationStop({ cpuBusy: 0.8, cameras: [fine] }), /CPU 80 %/);
    assert.match(calibrationStop({ cpuBusy: 0.5, cameras: [summarise(camera(18))] }), /in only 0 %/);
    assert.match(calibrationStop({ cpuBusy: 0.5, cameras: [summarise(camera(24, { q: 'cpu' }))] }), /cpu in 100 %/);
    // One camera dipping for one sample while another joins does not stop the calibration
    const dip = summarise(camera([24, 24, 24, 24, 24, 24, 24, 24, 24, 24, 24, 24, 3, 24, 24, 24, 24, 24, 24, 24]));
    assert.equal(calibrationStop({ cpuBusy: 0.5, cameras: [fine, dip] }), null);
    // Only the step's own window counts
    assert.equal(summarise(camera([3, 3, 3, 3, 3, 3, 3, 3, 3, 3, 24, 24, 24, 24, 24, 24, 24, 24, 24, 24]), { sinceMs: 1000 + 4000 + 10 * 5000 }).sent.healthyShare, 1);
});

test('CPU busy from /proc/stat', () => {
    const before = 'cpu  100 0 100 800 0 0 0 0 0 0\ncpu0 …';
    const after = 'cpu  200 0 200 1000 0 0 0 0 0 0\ncpu0 …';

    assert.equal(cpuBusyBetween(before, after), 0.5);
});

test('1206 counts as a full meeting only with a full meeting\'s words', () => {
    // Cloudflare's error list: 1206 = "Max participants limit reached"
    for (const text of ['{"code":1206,"message":"Max participants limit reached"}', 'Error 1206: meeting is full', 'RTKError: maximum participants (1206)', '1206 - The meeting has reached its maximum participant capacity']) {
        assert.equal(meeting1206(text), 'full', text);
        assert.equal(isMeetingFull(text), true, text);
    }

    // The web SDK's own 1206 (checked in its chunk): an error, but not a full meeting - a hint to read, never the verdict
    for (const text of ['RTKError: MANUAL subscription mode was not activated. code: 1206', '{"code":"1206"}', 'status=1206']) {
        assert.equal(meeting1206(text), 'other', text);
        assert.equal(isMeetingFull(text), false, text);
    }

    for (const text of ['video-token took 1206 ms', 'frame 1206 decoded', 'error: request took 1206 ms', 'peer 01a2-1206-7c1c joined']) {
        assert.equal(meeting1206(text), 'hint', text);
        assert.equal(isMeetingFull(text), false, text);
    }

    for (const text of ['', null, 'code 12060', 'took 41206 ms']) {
        assert.equal(meeting1206(text), null, String(text));
    }
});

// A lounge viewer after its Finished tap: `count` tiles painting `fps` frames a second at height `h`
function viewer({ count = 16, fps = 20, h = 180, loungeAtMs = 1000, samples: n = 12 } = {}) {
    const samples = [];

    for (let i = 0; i < n; i++) {
        const atMs = 1000 + i * 5000;
        samples.push({
            atMs,
            rows: [{ t: 'pc', state: 'connected' }],
            videos: [...Array(typeof count === 'function' ? count(i) : count).keys()].map((k) => ({ area: 'tile', track: `t${k}`, w: h * 16 / 9, h, ready: 4, frames: i * 5 * (Array.isArray(fps) ? fps[k % fps.length] : fps), dropped: 0, shown: true })),
        });
    }

    return { role: 'lounge', label: 'Lounge 1', startedAtMs: 0, samples, errors: [], codes: {}, loungeAtMs };
}

test('lounge tiles: 16 small tiles at 20 fps are ok; a tile per track, its first 10 s not judged', () => {
    const summary = summarise(viewer());

    assert.equal(summary.tiles.distinct, 16);
    assert.equal(summary.tiles.shownMax, 16);
    assert.equal(summary.tiles.fpsMedian, 20);
    assert.equal(summary.tiles.heightOkShare, 1);
    assert.equal(summary.verdict, 'ok');
});

test('lounge tiles: too small, too slow, none, never in the lounge', () => {
    assert.match(summarise(viewer({ h: 90 })).verdict, /tiles at ≥ 180p in 0 %/);
    assert.match(summarise(viewer({ fps: [20, 12] })).verdict, /tiles ≥ 18 fps in 50 %/);
    assert.match(summarise(viewer({ count: 0 })).verdict, /no lounge tile shown/);
    assert.match(summarise(viewer({ loungeAtMs: null })).verdict, /never got into the lounge/);
    // Only what came after the tap counts
    assert.equal(summarise(viewer({ loungeAtMs: 1000 + 11 * 5000 })).tiles.judgedSamples, 0);
    // Run B's full page: fewer tiles than asked for is a problem
    assert.match(summarise({ ...viewer({ count: 3 }), minTiles: 16 }).verdict, /at most 3 tiles at once \(expected ≥ 16\)/);
    assert.equal(summarise({ ...viewer(), minTiles: 16 }).verdict, 'ok');
});

test('a full page once is not enough: --lounge-min-tiles counts in 95 % of the samples after the first 10 s', () => {
    // 16 tiles in the first samples, 4 afterwards: shownMax is 16, the page was not full
    const fading = { ...viewer({ count: (i) => (i < 4 ? 16 : 4) }), minTiles: 16 };
    assert.match(summarise(fading).verdict, /≥ 16 tiles at once in only \d+ % of samples/);

    // Tiles still arriving in the first 10 s after the tap do not count against it
    const arriving = { ...viewer({ count: (i) => (i < 2 ? 3 : 16) }), minTiles: 16 };
    assert.equal(summarise(arriving).tiles.enoughTilesShare, 1);
    assert.equal(summarise(arriving).verdict, 'ok');
});

test('a key endpoint\'s 403, 5xx or full stage fails the device, its 409 does not', () => {
    assert.match(summarise(camera(24, { codes: { 403: 1 } })).verdict, /403 from a key endpoint ×1/);
    assert.match(summarise(camera(24, { codes: { 503: 2 } })).verdict, /503 from a key endpoint ×2/);
    assert.match(summarise({ role: 'spectator', label: 'S', startedAtMs: 0, samples: [], errors: [], codes: { 409: 1, stage_full: 1 } }).verdict, /stage full ×1/);
    assert.equal(summarise(camera(24, { codes: { 409: 3, 422: 1 } })).verdict, 'ok');
});

test('a spectator whose stage watch key answers 404 fails: the stage is closed to spectators', () => {
    assert.match(summarise({ role: 'spectator', label: 'S', startedAtMs: 0, samples: [], errors: [], codes: { 404: 1 } }).verdict, /stage closed \(404 ×1\)/);
});

test('the run\'s verdict names every 1206, also the ones no device\'s verdict counts', () => {
    const clean = [summarise(camera(24))];
    assert.equal(runVerdict(clean), 'ok - all 1 devices; no 1206 of any kind');

    const hinted = [summarise(camera(24, { codes: { '1206_hint': 2 } })), summarise(camera(24, { codes: { ws_1206: 1 } }))];
    assert.deepEqual(codes1206Of(hinted), { full: 0, other: 0, hint: 2, ws: 1, any: 3 });
    assert.equal(runVerdict(hinted), 'ok - all 2 devices; 1206 seen: 2 in log lines, 1 in binary socket frames - read the errors (step 2 needs none of any kind)');

    const full = [summarise(camera(24, { codes: { 1206: 1 } }))];
    assert.match(runVerdict(full), /^1 of 1 devices with problems; 1206 seen: 1 next to a full meeting's words/);
});

test('a 1206 seen in an error is at least of unknown meaning, the same in a log line only a hint', () => {
    for (const text of ['Failed to join: 1206', 'peer 01a2-1206-7c1c left', '{"t":"x","v":1206}']) {
        assert.equal(kind1206(text, { inError: true }), 'other', text);
        assert.equal(kind1206(text, { inError: false }), 'hint', text);
    }

    assert.equal(kind1206('1206: Max participants limit reached', { inError: false }), 'full');
    assert.equal(kind1206('all fine', { inError: true }), null);
});

test('an error-shaped 1206 of unknown meaning is in the verdict, a loose number 1206 is not', () => {
    assert.match(summarise(camera(24, { codes: { '1206_other': 1 } })).verdict, /1206 of unknown meaning/);
    assert.equal(summarise(camera(24, { codes: { '1206_hint': 3 } })).verdict, 'ok');
});

// The stage host: its camera (the clip's 24 fps, simulcast layers) and its microphone
function stageHost({ fps = 24, energy = true, bytes = true, onAirAtMs = 1000, bytesPerSample = 20000 } = {}) {
    const samples = [];

    for (let i = 0; i < 12; i++) {
        samples.push({
            atMs: 1000 + i * 5000,
            rows: [
                { t: 'pc', state: 'connected' },
                { t: 'out', rid: 'f', fps, h: 720, q: 'none', frames: 100 + i, bytes: i * 400000, active: true },
                { t: 'out', rid: 'q', fps: 15, h: 180, q: 'none', frames: 100 + i, bytes: i * 50000, active: true },
                { t: 'aout', bytes: bytes ? i * bytesPerSample : 0 },
                { t: 'asrc', level: energy ? 0.3 : 0, energy: energy ? i * 0.5 : 0 },
            ],
            videos: [],
        });
    }

    return { role: 'stage', label: 'Stage host 1', startedAtMs: 0, samples, errors: [], codes: {}, capFps: 24, onAirAtMs };
}

test('the stage host: judged on its biggest layer against its clip\'s rate, with sound', () => {
    const summary = summarise(stageHost());

    assert.equal(summary.sent.hFpsMedian, 24);
    assert.equal(summary.sent.healthyFps, 24 * 0.9);
    assert.ok(summary.audio.sentKb > 0);
    assert.ok(summary.audio.micEnergy > 0);
    assert.equal(summary.verdict, 'ok');

    assert.match(summarise(stageHost({ energy: false })).verdict, /microphone \(nearly\) silent/);
    assert.ok(summarise(stageHost()).audio.micEnergyPerS >= 0.01);
    assert.match(summarise(stageHost({ bytes: false })).verdict, /never sent sound/);
    assert.match(summarise(stageHost({ onAirAtMs: null })).verdict, /never went on air/);
    // 2,000 bytes per 5 s = 3 kbit/s: silence, not a voice
    assert.equal(summarise(stageHost({ bytesPerSample: 2000 })).audio.sentKbps, 3);
    assert.match(summarise(stageHost({ bytesPerSample: 2000 })).verdict, /sound out at only 3 kbit\/s/);
    assert.match(summarise(stageHost({ fps: 15 })).verdict, /main layer healthy in 0 %/);
});

test('a page that received the stage: its stage card moved, sound came in', () => {
    const device = camera(24);
    device.samples.forEach((sample, i) => {
        sample.rows.push({ t: 'ain', bytes: i * 1000, energy: i });
        sample.videos = [{ area: 'stage', track: 's1', w: 1280, h: 720, ready: 4, frames: i * 100, dropped: 0, shown: true }];
    });
    const summary = summarise(device);

    assert.equal(summary.received.heardSamples, 19);
    assert.equal(summary.received.stageSamples, 19);
});
