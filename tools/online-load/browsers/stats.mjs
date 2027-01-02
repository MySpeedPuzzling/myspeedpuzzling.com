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

import { voiceOf } from './voice.mjs';

export const LAYER_MAX_FPS = { q: 20, h: 24, host: 30 };
export const HEALTHY_SHARE = 0.9;
/**
 * RealtimeKit's 1206 in a console line, an answer body or a signalling text frame. One code, two meanings (checked in
 * the SDK chunk, 2026-12-21): Cloudflare's error list says 1206 = "Max participants limit reached", but the web SDK
 * itself throws 1206 for "MANUAL subscription mode was not activated" (view modes). So:
 *   'full'  - 1206 next to the words of a full meeting (max participants, limit reached, full, capacity): the verdict's 1206
 *   'other' - 1206 in the shape of an error code ("code": 1206, Error 1206, code=1206) without those words: a hint
 *             to read (`1206_other`), never the verdict - it may be the subscription one
 *   'hint'  - any other number 1206 ("took 1206 ms"): counted as `1206_hint` only, to see if the shapes miss one
 *   null    - none
 */
export function meeting1206(text) {
    const value = String(text ?? '');

    if (!/\b1206\b/.test(value)) {
        return null;
    }

    const fullWords = '(?:max(?:imum)?\\s+participants?|limit\\s+reached|meeting\\s+(?:is\\s+)?full|room\\s+(?:is\\s+)?full|capacity)';

    if (new RegExp(`\\b1206\\b.{0,80}${fullWords}`, 'is').test(value) || new RegExp(`${fullWords}.{0,80}\\b1206\\b`, 'is').test(value)) {
        return 'full';
    }

    return /(?:error|code|status)\D{0,5}1206\b/i.test(value) ? 'other' : 'hint';
}

/**
 * Where the text was seen decides too: in an error (a console error, a page error, a refused key, a text frame of the
 * signalling socket) any 1206 that is not a full meeting's is at least `other` - "Failed to join: 1206" could be one
 */
export function kind1206(text, { inError = false } = {}) {
    const kind = meeting1206(text);

    return kind === 'hint' && inError ? 'other' : kind;
}

export function isMeetingFull(text) {
    return meeting1206(text) === 'full';
}

/**
 * Every 1206 of a run, of all kinds: `full` and `other` fail their device; `hint` (a console log line) and `ws`
 * (bytes in a binary socket frame) do not, but doc §5.2 step 2's probe needs none of any kind - so the run's verdict
 * names them
 */
export function codes1206Of(devices) {
    const sum = (code) => devices.reduce((total, device) => total + (device.codes?.[code] ?? 0), 0);
    const tally = { full: sum('1206'), other: sum('1206_other'), hint: sum('1206_hint'), ws: sum('ws_1206') };

    return { ...tally, any: tally.full + tally.other + tally.hint + tally.ws };
}

export function runVerdict(summaries) {
    const bad = summaries.filter((summary) => summary.verdict !== 'ok').length;
    const devices = bad === 0 ? `ok - all ${summaries.length} devices` : `${bad} of ${summaries.length} devices with problems`;
    const tally = codes1206Of(summaries);

    if (tally.any === 0) {
        return `${devices}; no 1206 of any kind`;
    }

    const parts = [['full', 'next to a full meeting\'s words'], ['other', 'of unknown meaning'], ['hint', 'in log lines'], ['ws', 'in binary socket frames']]
        .filter(([key]) => tally[key] > 0)
        .map(([key, words]) => `${tally[key]} ${words}`);

    return `${devices}; 1206 seen: ${parts.join(', ')} - read the errors (step 2 needs none of any kind)`;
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
                rows.push({ t: 'in', id: s.trackIdentifier ?? s.id ?? null, fps: s.framesPerSecond ?? null, h: s.frameHeight ?? null, frames: s.framesDecoded ?? 0, dropped: s.framesDropped ?? 0, lost: s.packetsLost ?? 0, received: s.packetsReceived ?? 0, freezes: s.freezeCount ?? 0, freezeS: s.totalFreezesDuration ?? 0 });
            } else if (s.type === 'media-source' && s.kind === 'video') {
                // What the camera delivers to the encoder - tells a slow source from a starved encoder
                rows.push({ t: 'src', fps: s.framesPerSecond ?? null, h: s.height ?? null });
            } else if (s.type === 'remote-inbound-rtp' && s.kind === 'video') {
                rows.push({ t: 'rin', loss: s.fractionLost ?? null, rtt: s.roundTripTime ?? null });
            } else if (s.type === 'outbound-rtp' && s.kind === 'audio') {
                rows.push({ t: 'aout', bytes: s.bytesSent ?? 0 });
            } else if (s.type === 'media-source' && s.kind === 'audio') {
                // The microphone itself: a tone has energy, silence or a muted track none
                rows.push({ t: 'asrc', level: s.audioLevel ?? null, energy: s.totalAudioEnergy ?? null });
            } else if (s.type === 'inbound-rtp' && s.kind === 'audio') {
                rows.push({ t: 'ain', bytes: s.bytesReceived ?? 0, energy: s.totalAudioEnergy ?? null });
            }
        });
    }

    // What the page shows: every <video> - the lounge's tiles, the stage's card - with the frames it really painted
    const videos = [];

    for (const element of document.querySelectorAll('video')) {
        const quality = typeof element.getVideoPlaybackQuality === 'function' ? element.getVideoPlaybackQuality() : null;
        const stream = element.srcObject;
        const track = stream && typeof stream.getVideoTracks === 'function' ? stream.getVideoTracks()[0] ?? null : null;
        const box = element.getBoundingClientRect();
        const area = element.classList.contains('compete-lounge__tile-video') ? 'tile' : element.closest('.compete-live-stage') ? 'stage' : 'other';
        // Where it stands: the nearest container with a compete-/online- class (class names only, for the census)
        let holder = element;
        let where = null;

        while (holder && where === null) {
            where = [...(holder.classList ?? [])].find((name) => /^(compete|online)-/.test(name)) ?? null;
            holder = holder.parentElement;
        }

        videos.push({ area, where, track: track ? track.id : null, w: element.videoWidth, h: element.videoHeight, ready: element.readyState, frames: quality ? quality.totalVideoFrames : null, dropped: quality ? quality.droppedVideoFrames : null, shown: box.width > 0 && box.height > 0 });
    }

    // The voice's readings since the last look (voice.mjs VOICE_WATCH): taken along, the page keeps nothing
    const watched = window.__mspVoice;
    const voice = watched ? { reads: watched.reads.splice(0), agreed: watched.agreed.splice(0), tookMs: watched.tookMs.splice(0) } : null;

    return { atMs: Date.now(), visible: document.visibilityState, rows, videos, voice };
}

// A lounge tile is the small layer (320 × 180, ≤ 20 fps): healthy from 18 fps, the plan's "stays at 320 × 180" = 180 high
export const TILE_MIN_HEIGHT = 180;
export const TILE_HEALTHY_FPS = LAYER_MAX_FPS.q * HEALTHY_SHARE;
// A tile's first seconds (subscribed, the decoder starting) are not judged
export const TILE_WARM_UP_MS = 10000;

/**
 * The tiles a page painted, from its <video> elements (COLLECT `videos`): per tile (track id) its fps between two
 * samples from the painted frames, its height. Only samples from `sinceMs` on (a lounge viewer: after its Finished tap)
 */
export function tilesOf(samples, { sinceMs = null, area = 'tile', minTiles = 1 } = {}) {
    const last = {};
    const firstSeen = {};
    const fps = [];
    const counts = [];
    // Tiles at once, from the tap's first 10 s on (the tiles still arriving before that)
    let countedSamples = 0;
    let enoughSamples = 0;
    let heightSamples = 0;
    let heightOk = 0;
    let painted = 0;
    let dropped = 0;

    for (const sample of samples) {
        if (sinceMs !== null && sample.atMs < sinceMs) {
            continue;
        }

        const tiles = (sample.videos ?? []).filter((video) => video.area === area && video.track !== null);
        counts.push(tiles.length);

        if (sinceMs === null || sample.atMs - sinceMs >= TILE_WARM_UP_MS) {
            countedSamples += 1;

            if (tiles.length >= minTiles) {
                enoughSamples += 1;
            }
        }

        for (const tile of tiles) {
            firstSeen[tile.track] ??= sample.atMs;
            const before = last[tile.track];
            last[tile.track] = { atMs: sample.atMs, frames: tile.frames, dropped: tile.dropped };

            if (sample.atMs - firstSeen[tile.track] < TILE_WARM_UP_MS) {
                continue;
            }

            heightSamples += 1;

            if (tile.h >= TILE_MIN_HEIGHT) {
                heightOk += 1;
            }

            if (before && Number.isFinite(tile.frames) && Number.isFinite(before.frames) && sample.atMs > before.atMs && tile.frames >= before.frames) {
                fps.push(((tile.frames - before.frames) * 1000) / (sample.atMs - before.atMs));
                painted += tile.frames - before.frames;
                dropped += Math.max(0, (tile.dropped ?? 0) - (before.dropped ?? 0));
            }
        }
    }

    return {
        distinct: Object.keys(firstSeen).length,
        shownMax: counts.length === 0 ? 0 : Math.max(...counts),
        shownMedian: quantile(counts, 0.5),
        minTiles,
        // The share of samples (after the first 10 s) with at least minTiles tiles at once - one full moment is not enough
        enoughTilesShare: countedSamples === 0 ? null : enoughSamples / countedSamples,
        fpsMedian: quantile(fps, 0.5),
        fpsP5: quantile(fps, 0.05),
        healthyShare: fps.length === 0 ? null : fps.filter((value) => value >= TILE_HEALTHY_FPS).length / fps.length,
        heightOkShare: heightSamples === 0 ? null : heightOk / heightSamples,
        droppedShare: painted + dropped === 0 ? null : dropped / (painted + dropped),
        judgedSamples: fps.length,
    };
}

export function videoCensus(samples) {
    const most = {};

    for (const sample of samples) {
        const now = {};

        for (const video of sample.videos ?? []) {
            const key = `${video.area}${video.area === 'other' && video.where ? `(${video.where})` : ''}${video.track === null ? '' : '+track'}${video.h > 0 ? '+picture' : ''}`;
            now[key] = (now[key] ?? 0) + 1;
        }

        for (const [key, n] of Object.entries(now)) {
            most[key] = Math.max(most[key] ?? 0, n);
        }
    }

    return most;
}

/**
 * Sound and the stage's picture: the microphone's energy and bytes (a host on air), what reached this page
 */
export function audioOf(samples) {
    let micEnergy = null;
    let micEnergyFirst = null;
    let micFirstAtMs = null;
    let micLastAtMs = null;
    let sentBytes = 0;
    let sentFirst = null;
    let sentFirstAtMs = null;
    let sentLastAtMs = null;
    let heardSamples = 0;
    let lastIn = null;
    let stageSamples = 0;
    let stageFirst = null;
    const lastStage = {};

    for (const sample of samples) {
        let inBytes = 0;

        for (const row of sample.rows) {
            if (row.t === 'asrc' && Number.isFinite(row.energy)) {
                micEnergyFirst ??= row.energy;
                micFirstAtMs ??= sample.atMs;
                micLastAtMs = sample.atMs;
                micEnergy = Math.max(micEnergy ?? 0, row.energy);
            } else if (row.t === 'aout') {
                sentFirst ??= row.bytes;
                sentFirstAtMs ??= sample.atMs;
                sentLastAtMs = sample.atMs;
                sentBytes = Math.max(sentBytes, row.bytes);
            } else if (row.t === 'ain') {
                inBytes += row.bytes;
            }
        }

        if (lastIn !== null && inBytes > lastIn) {
            heardSamples += 1;
        }

        lastIn = inBytes;

        // The stage card's picture moved since the last sample
        let stageMoved = false;

        for (const video of (sample.videos ?? []).filter((one) => one.area === 'stage' && one.track !== null)) {
            const before = lastStage[video.track];
            lastStage[video.track] = video.frames;

            if (Number.isFinite(before) && Number.isFinite(video.frames) && video.frames > before) {
                stageMoved = true;
            }
        }

        if (stageMoved) {
            stageSamples += 1;
            stageFirst ??= sample.atMs;
        }
    }

    return {
        micEnergy: micEnergy === null ? null : micEnergy - (micEnergyFirst ?? 0),
        // Per second: the speech-like file gives ~0.17 through the page's noise suppression, a steady sine ~0.00002
        micEnergyPerS: micEnergy === null || micLastAtMs <= micFirstAtMs ? null : ((micEnergy - (micEnergyFirst ?? 0)) * 1000) / (micLastAtMs - micFirstAtMs),
        sentKb: sentFirst === null ? null : Math.round((sentBytes - sentFirst) / 1024),
        // Opus sends a few kbit/s for silence (or nothing, with DTX) and ~24-32 for a voice
        sentKbps: sentFirst === null || sentLastAtMs <= sentFirstAtMs ? null : Math.round(((sentBytes - sentFirst) * 8) / (sentLastAtMs - sentFirstAtMs)),
        heardSamples,
        stageSamples,
        stageFirstAtMs: stageFirst,
    };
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
    if (role === 'host' || role === 'stage') {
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
    // Judged on what they send: the puzzle cameras and the stage host (its camera; device.capFps = what its clip can give,
    // ≤ 30). A lounge viewer sends too (its camera in the lounge) but is judged on its tiles; a spectator receives only
    // what is on air
    const sending = device.role === 'camera' || device.role === 'stage';
    const needsVideo = device.role === 'host' || device.role === 'second';
    // The stage host's camera may go out in layers: only its biggest counts in a sample
    const biggestOnly = device.role === 'stage';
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

        const biggest = biggestOnly ? sample.rows.filter((row) => row.t === 'out' && row.active && row.frames > 0).sort((a, b) => (b.h ?? 0) - (a.h ?? 0))[0] ?? null : null;

        for (const row of sample.rows) {
            if (row.t === 'out' && row.active && row.frames > 0 && (biggest === null || row === biggest)) {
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

    const mainLayer = device.role === 'host' || device.role === 'stage' ? 'host' : 'h';
    const main = out[mainLayer];
    // The stage host's camera can give at most its clip's rate (24 fps) - judged against that, not the 30 fps it may send
    const capFps = Number.isFinite(device.capFps) ? Math.min(device.capFps, LAYER_MAX_FPS[mainLayer]) : LAYER_MAX_FPS[mainLayer];
    const healthyFps = capFps * HEALTHY_SHARE;
    const tiles = device.role === 'lounge' ? tilesOf(device.samples, { sinceMs: device.loungeAtMs ?? Infinity, minTiles: device.minTiles ?? 1 }) : null;
    const audio = audioOf(device.samples);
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
        received: { fpsMedian: quantile(inFps, 0.5), lossP95: quantile(lossFractions, 0.95), heardSamples: audio.heardSamples, stageSamples: audio.stageSamples },
        audio: device.role === 'stage' ? { micEnergy: audio.micEnergy, micEnergyPerS: audio.micEnergyPerS, sentKb: audio.sentKb, sentKbps: audio.sentKbps, onAirAtMs: device.onAirAtMs ?? null } : null,
        tiles,
        voice: voiceOf(device.samples),
        // What the page had on screen at most: <video> elements by area (tile, stage, other), and of them with a picture
        videoElements: videoCensus(device.samples),
        connectedShare: device.samples.length === 0 ? null : connectedSamples / device.samples.length,
        failedSamples,
        errors: device.errors.length,
        codes: device.codes,
        verdict: verdictOf({ role: device.role, sending, needsVideo, firstSendMs, firstReceiveMs, healthyShare, limits, codes: device.codes, connectedShare: device.samples.length === 0 ? null : connectedSamples / device.samples.length, tiles, audio, onAirAtMs: device.onAirAtMs ?? null, loungeAtMs: device.loungeAtMs ?? null, minTiles: device.minTiles ?? 1 }),
    };
}

// Below this the stage host's sound is no voice (Opus: a few kbit/s for silence, ~24-32 for speech)
export const STAGE_MIN_SOUND_KBPS = 12;
// The microphone's energy per second on air (totalAudioEnergy): measured 0.17 for the speech-like file, 0.00002 for a
// steady sine the noise suppression took away (2026-12-21)
export const STAGE_MIN_MIC_ENERGY_PER_S = 0.01;

function verdictOf({ role, sending, needsVideo, firstSendMs, firstReceiveMs, healthyShare, limits, codes, connectedShare, tiles = null, audio = null, onAirAtMs = null, loungeAtMs = null, minTiles = 1 }) {
    const problems = [];

    // The stage host: on air, its microphone (the speech-like file) going out - at a voice's bitrate, with energy in the
    // source (both: Opus may send its full rate for silence, a disabled track has no energy)
    if (role === 'stage') {
        if (onAirAtMs === null) {
            problems.push('never went on air');
        } else if (!(audio?.sentKb > 0)) {
            problems.push('never sent sound');
        } else if (!(audio?.sentKbps >= STAGE_MIN_SOUND_KBPS)) {
            problems.push(`sound out at only ${audio?.sentKbps ?? 0} kbit/s (silence?)`);
        } else if (!(audio?.micEnergyPerS >= STAGE_MIN_MIC_ENERGY_PER_S)) {
            problems.push('microphone (nearly) silent: muted, a silent file, or a steady tone the noise suppression removed');
        }
    }

    // A lounge viewer: its tiles after the Finished tap (venue-parts.md §4 F2: the small layer, 16 a page on a computer)
    if (role === 'lounge') {
        if (loungeAtMs === null) {
            problems.push('never got into the lounge');
        } else if (!tiles || tiles.distinct === 0) {
            problems.push('no lounge tile shown');
        } else {
            // Run B wants a full page all the time: --lounge-min-tiles 16 in ≥ 95 % of the samples after the first 10 s
            // (16 once and 4 afterwards is no full page)
            if (tiles.shownMax < minTiles) {
                problems.push(`at most ${tiles.shownMax} tiles at once (expected ≥ ${minTiles})`);
            } else if (tiles.enoughTilesShare !== null && tiles.enoughTilesShare < 0.95) {
                problems.push(`≥ ${minTiles} tiles at once in only ${Math.round(tiles.enoughTilesShare * 100)} % of samples`);
            }

            if (tiles.heightOkShare !== null && tiles.heightOkShare < 0.95) {
                problems.push(`tiles at ≥ ${TILE_MIN_HEIGHT}p in ${Math.round(tiles.heightOkShare * 100)} % of samples`);
            }

            if (tiles.healthyShare !== null && tiles.healthyShare < 0.95) {
                problems.push(`tiles ≥ ${TILE_HEALTHY_FPS} fps in ${Math.round(tiles.healthyShare * 100)} % of samples`);
            }

            if (tiles.judgedSamples === 0) {
                problems.push('no tile painted long enough to judge');
            }
        }
    }

    if (connectedShare !== null && connectedShare < 0.9) {
        problems.push(`connected in ${Math.round(connectedShare * 100)} % of samples`);
    }

    if ((codes?.['1206'] ?? 0) > 0) {
        problems.push('1206 (meeting full?)');
    }

    // An error-shaped 1206 without a full meeting's words: maybe the SDK's own (manual subscription), maybe a full
    // meeting saying it differently - never let through unread
    if ((codes?.['1206_other'] ?? 0) > 0) {
        problems.push('1206 of unknown meaning - read its line in the errors');
    }

    if ((codes?.['429'] ?? 0) > 0) {
        problems.push('429 from the video API');
    }

    // The key endpoints: a refusal (403 = banned / not allowed), a full stage meeting or the video server out of reach
    // (5xx) fails the device; their 409s and 422s are the pages' normal "not yet" (not the active device, not joined yet)
    for (const [code, n] of Object.entries(codes ?? {})) {
        if (code === '403' || /^5\d\d$/.test(code)) {
            problems.push(`${code} from a key endpoint ×${n}`);
        }
    }

    if ((codes?.stage_full ?? 0) > 0) {
        problems.push(`stage full ×${codes.stage_full}`);
    }

    // A spectator's 404 = the stage is closed to spectators ("Allow spectators" off, no live video that day, a draft)
    if (role === 'spectator' && (codes?.['404'] ?? 0) > 0) {
        problems.push(`stage closed (404 ×${codes['404']}) - is "Allow spectators" on?`);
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
