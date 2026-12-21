// The browser runner's verdicts (stats.mjs): `node --test tools/online-load/browsers/stats.test.mjs`
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { calibrationStop, cpuBusyBetween, isMeetingFull, layerOf, quantile, summarise } from './stats.mjs';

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

test('1206 only in the shape of an error code', () => {
    for (const text of ['{"code":1206,"message":"Meeting is full"}', 'Error 1206: the meeting has reached its participant limit', 'RTKError code=1206', 'meeting full (1206)', 'status: 1206']) {
        assert.equal(isMeetingFull(text), true, text);
    }

    for (const text of ['video-token took 1206 ms', 'frame 1206 decoded', 'error: request took 1206 ms', 'peer 01a2-1206-7c1c joined', '', null]) {
        assert.equal(isMeetingFull(text), false, String(text));
    }
});
