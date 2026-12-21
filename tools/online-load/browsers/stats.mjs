/**
 * What the browser runner reads from each page (run.mjs) and what it makes of it - pure, pinned by stats.test.mjs.
 *
 * PEER_HOOK runs in every page before any of its scripts (Playwright addInitScript): it keeps each RTCPeerConnection
 * the page makes - RealtimeKit's SDK included - so COLLECT can ask getStats() of them every 5 s. Nothing of the page's
 * behaviour changes.
 *
 * Thresholds (load-test.md §2.5): the puzzle camera sends two layers (realtimekit_session.js cameraLayers(): `q` at
 * most 20 fps, `h` at most 24 fps); a layer counts as healthy at ≥ 90 % of its cap. 30 fps for a host's camera.
 */

export const LAYER_MAX_FPS = { q: 20, h: 24, host: 30 };
export const HEALTHY_SHARE = 0.9;
/**
 * RealtimeKit's "meeting full" (1206) in a console line, an answer body or a signalling text frame - only in the shape
 * of an error code ("code": 1206, Error 1206, 1206 … full), never any number 1206 ("took 1206 ms")
 */
export function isMeetingFull(text) {
    const value = String(text ?? '');

    return /(?:error|code|status)\D{0,5}1206\b/i.test(value) || /\b1206\b.{0,40}\b(?:full|capacity|limit)/i.test(value) || /\b(?:full|capacity|limit)\b.{0,40}\b1206\b/i.test(value);
}

// The encoder and the bandwidth estimate ramp up after a join (~20 s locally, 2026-12-21)
export const WARM_UP_MS = 20000;

export const PEER_HOOK = `(() => {
    const Native = window.RTCPeerConnection;
    if (typeof Native !== 'function' || window.__mspPeers) { return; }
    const peers = [];
    window.__mspPeers = peers;
    const Hooked = function (...args) {
        const pc = new Native(...args);
        peers.push(pc);
        return pc;
    };
    Hooked.prototype = Native.prototype;
    Object.setPrototypeOf(Hooked, Native);
    window.RTCPeerConnection = Hooked;
    if (window.webkitRTCPeerConnection) { window.webkitRTCPeerConnection = Hooked; }
})();`;

/**
 * Runs in the page: the video streams of every connection still open, the connection states
 */
export async function COLLECT() {
    const rows = [];
    const peers = window.__mspPeers ?? [];

    for (const pc of peers) {
        rows.push({ t: 'pc', state: pc.connectionState });

        if (pc.connectionState === 'closed') {
            continue;
        }

        let report;

        try {
            report = await pc.getStats();
        } catch (e) {
            continue;
        }

        report.forEach((s) => {
            if (s.type === 'outbound-rtp' && s.kind === 'video') {
                rows.push({ t: 'out', rid: s.rid ?? null, fps: s.framesPerSecond ?? null, w: s.frameWidth ?? null, h: s.frameHeight ?? null, q: s.qualityLimitationReason ?? null, frames: s.framesEncoded ?? 0, bytes: s.bytesSent ?? 0, active: s.active !== false });
            } else if (s.type === 'inbound-rtp' && s.kind === 'video') {
                rows.push({ t: 'in', fps: s.framesPerSecond ?? null, h: s.frameHeight ?? null, frames: s.framesDecoded ?? 0, lost: s.packetsLost ?? 0, received: s.packetsReceived ?? 0, freezes: s.freezeCount ?? 0 });
            } else if (s.type === 'media-source' && s.kind === 'video') {
                // What the camera delivers to the encoder - tells a slow source from a starved encoder
                rows.push({ t: 'src', fps: s.framesPerSecond ?? null, h: s.height ?? null });
            } else if (s.type === 'remote-inbound-rtp' && s.kind === 'video') {
                rows.push({ t: 'rin', loss: s.fractionLost ?? null, rtt: s.roundTripTime ?? null });
            }
        });
    }

    return { atMs: Date.now(), visible: document.visibilityState, rows };
}

export function quantile(values, q) {
    const sorted = values.filter(Number.isFinite).sort((a, b) => a - b);

    if (sorted.length === 0) {
        return null;
    }

    const at = (sorted.length - 1) * q;
    const low = Math.floor(at);
    const high = Math.ceil(at);

    return sorted[low] + (sorted[high] - sorted[low]) * (at - low);
}

/**
 * The layer a sending stream is: q / h by its rid, else by its height (one layer only: h)
 */
export function layerOf(row, role) {
    if (role === 'host') {
        return 'host';
    }

    if (row.rid === 'q' || row.rid === 'h') {
        return row.rid;
    }

    return Number.isFinite(row.h) && row.h > 0 && row.h <= 200 ? 'q' : 'h';
}

/**
 * One device's samples → its verdict
 *
 * @param {{role: string, startedAtMs: number, samples: Array<{atMs: number, rows: object[]}>, errors: string[], codes: object}} device
 * @param {{sinceMs?: number|null}} options sinceMs: judge the frame rates from then on only (a calibration step)
 */
export function summarise(device, { sinceMs = null } = {}) {
    // Only the cameras publish (the runner's host does not go on air yet); a spectator receives only what is on air
    const sending = device.role === 'camera';
    const needsVideo = device.role === 'host' || device.role === 'second';
    const out = { q: [], h: [], host: [] };
    const kbps = { q: [], h: [], host: [] };
    const lastBytes = {};
    const heights = {};
    const limits = {};
    const inFps = [];
    const srcFps = [];
    const lossFractions = [];
    let firstSendMs = null;
    let firstSentAtMs = null;
    let firstReceiveMs = null;
    let connectedSamples = 0;
    let failedSamples = 0;

    for (const sample of device.samples) {
        let sentNow = false;
        let receivedNow = false;
        const states = sample.rows.filter((row) => row.t === 'pc').map((row) => row.state);

        if (states.includes('connected')) {
            connectedSamples += 1;
        } else if (states.some((state) => state === 'failed' || state === 'disconnected')) {
            failedSamples += 1;
        }

        for (const row of sample.rows) {
            if (row.t === 'out' && row.active && row.frames > 0) {
                const layer = layerOf(row, device.role);
                sentNow = true;

                // The encoder ramps up after the join: the first WARM_UP_MS of sending do not count
                if (Number.isFinite(row.fps) && firstSentAtMs !== null && sample.atMs - firstSentAtMs >= WARM_UP_MS && (sinceMs === null || sample.atMs >= sinceMs)) {
                    out[layer].push(row.fps);
                }

                // The layer's bitrate between two samples (a calm clip encodes far below a real table)
                const key = `${layer}:${row.rid ?? '-'}`;
                const before = lastBytes[key];

                if (before && sample.atMs > before.atMs && row.bytes >= before.bytes) {
                    kbps[layer].push(((row.bytes - before.bytes) * 8) / (sample.atMs - before.atMs));
                }

                lastBytes[key] = { atMs: sample.atMs, bytes: row.bytes };

                if (layer !== 'q' && Number.isFinite(row.h)) {
                    heights[row.h] = (heights[row.h] ?? 0) + 1;
                }

                if (sinceMs === null || sample.atMs >= sinceMs) {
                    const reason = row.q ?? 'none';
                    limits[reason] = (limits[reason] ?? 0) + 1;
                }
            } else if (row.t === 'in' && row.frames > 0) {
                receivedNow = true;

                if (Number.isFinite(row.fps)) {
                    inFps.push(row.fps);
                }
            } else if (row.t === 'rin' && Number.isFinite(row.loss)) {
                lossFractions.push(row.loss);
            } else if (row.t === 'src' && Number.isFinite(row.fps)) {
                srcFps.push(row.fps);
            }
        }

        if (sentNow && firstSendMs === null) {
            firstSendMs = sample.atMs - device.startedAtMs;
            firstSentAtMs = sample.atMs;
        }

        if (receivedNow && firstReceiveMs === null) {
            firstReceiveMs = sample.atMs - device.startedAtMs;
        }
    }

    const mainLayer = device.role === 'host' ? 'host' : 'h';
    const main = out[mainLayer];
    const healthyFps = LAYER_MAX_FPS[mainLayer] * HEALTHY_SHARE;
    const healthyShare = main.length === 0 ? null : main.filter((fps) => fps >= healthyFps).length / main.length;
    const limited = Object.entries(limits).filter(([reason]) => reason !== 'none').reduce((sum, [, n]) => sum + n, 0);
    const limitedTotal = Object.values(limits).reduce((a, b) => a + b, 0);

    return {
        role: device.role,
        label: device.label,
        joinMs: sending ? firstSendMs : firstReceiveMs,
        sent: {
            hFpsP5: quantile(out[mainLayer], 0.05),
            hFpsMedian: quantile(out[mainLayer], 0.5),
            qFpsMedian: quantile(out.q, 0.5),
            sourceFpsMedian: quantile(srcFps, 0.5),
            hKbpsMedian: quantile(kbps[mainLayer], 0.5) === null ? null : Math.round(quantile(kbps[mainLayer], 0.5)),
            qKbpsMedian: quantile(kbps.q, 0.5) === null ? null : Math.round(quantile(kbps.q, 0.5)),
            healthyFps,
            healthyShare,
            judgedSamples: main.length,
            heights,
            limits,
            cpuLimitedShare: limitedTotal === 0 ? null : (limits.cpu ?? 0) / limitedTotal,
            limitedShare: limitedTotal === 0 ? null : limited / limitedTotal,
        },
        received: { fpsMedian: quantile(inFps, 0.5), lossP95: quantile(lossFractions, 0.95) },
        connectedShare: device.samples.length === 0 ? null : connectedSamples / device.samples.length,
        failedSamples,
        errors: device.errors.length,
        codes: device.codes,
        verdict: verdictOf({ sending, needsVideo, firstSendMs, firstReceiveMs, healthyShare, limits, codes: device.codes, connectedShare: device.samples.length === 0 ? null : connectedSamples / device.samples.length }),
    };
}

function verdictOf({ sending, needsVideo, firstSendMs, firstReceiveMs, healthyShare, limits, codes, connectedShare }) {
    const problems = [];

    if (connectedShare !== null && connectedShare < 0.9) {
        problems.push(`connected in ${Math.round(connectedShare * 100)} % of samples`);
    }

    if ((codes?.['1206'] ?? 0) > 0) {
        problems.push('1206 (meeting full?)');
    }

    if ((codes?.['429'] ?? 0) > 0) {
        problems.push('429 from the video API');
    }

    if (sending && firstSendMs === null) {
        problems.push('never sent video');
    }

    if (needsVideo && firstReceiveMs === null) {
        problems.push('never received video');
    }

    if (sending && firstSendMs !== null && firstSendMs > 60000) {
        problems.push('joined after 60 s');
    }

    if (sending && healthyShare !== null && healthyShare < 0.95) {
        problems.push(`main layer healthy in ${Math.round(healthyShare * 100)} % of samples`);
    }

    if ((limits?.cpu ?? 0) > 0) {
        problems.push('qualityLimitationReason=cpu');
    }

    return problems.length === 0 ? 'ok' : problems.join('; ');
}

/**
 * Calibration (load-test.md §5 step 1): may another step of browsers start on this box?
 *
 * @param {{cpuBusy: number|null, cameras: Array<object>}} now   cpuBusy = 0-1 over the last 30 s; cameras = summarise() of
 *                                                                the cameras over the last step only
 * @returns {string|null} why not - null: go on
 */
export function calibrationStop({ cpuBusy, cameras, maxCpu = 0.75, minHealthy = 0.9 }) {
    if (Number.isFinite(cpuBusy) && cpuBusy > maxCpu) {
        return `CPU ${Math.round(cpuBusy * 100)} % > ${Math.round(maxCpu * 100)} %`;
    }

    // Pooled over the step's cameras, not the worst single sample: a camera dips for one 5-s sample whenever another
    // joins (keyframes for the new subscriber, seen locally 2026-12-21) - that is the meeting, not the box
    const floor = LAYER_MAX_FPS.h * HEALTHY_SHARE;
    const judged = cameras.filter((camera) => (camera.sent.judgedSamples ?? 0) > 0);
    const total = judged.reduce((sum, camera) => sum + camera.sent.judgedSamples, 0);
    const healthy = judged.reduce((sum, camera) => sum + camera.sent.healthyShare * camera.sent.judgedSamples, 0);

    if (total > 0 && healthy / total < minHealthy) {
        return `main layer ≥ ${floor.toFixed(1)} fps in only ${Math.round((healthy / total) * 100)} % of the cameras' samples`;
    }

    const slowest = judged.map((camera) => camera.sent.hFpsMedian).filter(Number.isFinite);

    if (slowest.length > 0 && Math.min(...slowest) < floor) {
        return `a camera's main layer at ${Math.min(...slowest).toFixed(1)} fps (median) < ${floor.toFixed(1)}`;
    }

    const limitTotal = cameras.reduce((sum, camera) => sum + Object.values(camera.sent.limits ?? {}).reduce((a, b) => a + b, 0), 0);
    const cpuLimited = cameras.reduce((sum, camera) => sum + (camera.sent.limits?.cpu ?? 0), 0);

    if (limitTotal > 0 && cpuLimited / limitTotal > 0.1) {
        return `qualityLimitationReason=cpu in ${Math.round((cpuLimited / limitTotal) * 100)} % of the cameras' samples`;
    }

    return null;
}

/**
 * The box's CPU from two /proc/stat readings ("cpu  user nice system idle iowait irq softirq steal …") - busy share 0-1
 */
export function cpuBusyBetween(before, after) {
    const parse = (text) => {
        const fields = String(text).split('\n')[0].trim().split(/\s+/).slice(1).map(Number);
        const idle = (fields[3] ?? 0) + (fields[4] ?? 0);
        const total = fields.reduce((a, b) => a + b, 0);

        return { idle, total };
    };
    const a = parse(before);
    const b = parse(after);
    const total = b.total - a.total;

    return total <= 0 ? null : 1 - (b.idle - a.idle) / total;
}
