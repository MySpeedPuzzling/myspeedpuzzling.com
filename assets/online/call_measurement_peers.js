/**
 * The measuring page's look into the call's connections: which pictures go out and come in, and the sender's limits for the
 * power-saving steps. RealtimeKit keeps its RTCPeerConnections to itself, so they are noted while the page makes them
 * (hookPeers() before the SDK loads) - on the measuring page only, never on the compete page.
 * Pure but for the WebRTC objects handed in - tests/online-call-measurement-harness.mjs.
 */

/**
 * @returns {{peers: Array<RTCPeerConnection>, restore: () => void}}
 */
export function hookPeers(target = globalThis) {
    const Native = target.RTCPeerConnection;
    const peers = [];

    if (typeof Native !== 'function') {
        return { peers, restore: () => {} };
    }

    const Noted = function (...args) {
        const peer = new Native(...args);
        peers.push(peer);

        return peer;
    };
    Noted.prototype = Native.prototype;
    Object.setPrototypeOf(Noted, Native);
    target.RTCPeerConnection = Noted;

    return {
        peers,
        restore: () => {
            target.RTCPeerConnection = Native;
        },
    };
}

// Only what the browser told: a missing counter must stay missing ("not told"), never become 0
function told(counters) {
    return Object.fromEntries(Object.entries(counters).filter(([, value]) => typeof value === 'number' && Number.isFinite(value)));
}

function sizeOf(stat) {
    return stat.frameWidth && stat.frameHeight ? `${stat.frameWidth}x${stat.frameHeight}` : null;
}

function codecOf(stat, report) {
    const mime = stat.codecId ? report.get(stat.codecId)?.mimeType : null;

    return mime ? mime.replace(/^video\//i, '') : null;
}

// "VP8 libvpx", "H264 VideoToolbox (saves power)" - as much of it as the browser tells
function madeBy(stat, report, implementation, powerEfficient) {
    const parts = [codecOf(stat, report), implementation ?? null, powerEfficient === true ? '(saves power)' : null].filter((part) => part !== null);

    return parts.length === 0 ? null : parts.join(' ');
}

/**
 * One connection's report as groups for MeasurementLog.sample().
 */
export function groupsOf(report, prefix) {
    const groups = [];
    const stats = [...report.values()];
    const id = (stat) => `${prefix}:${stat.id}`;

    for (const stat of stats) {
        if (stat.type === 'outbound-rtp' && stat.kind === 'video') {
            // cameraLayers(): `q` is the small size, `h` the camera's own
            const small = stat.rid === 'q';
            groups.push({
                id: id(stat),
                kind: 'camera',
                counters: told(small ? { framesSmall: stat.framesEncoded, bytesSmall: stat.bytesSent } : { framesLarge: stat.framesEncoded, bytesLarge: stat.bytesSent }),
                // The SDK keeps spare senders that never sent anything: their "no limit" says nothing about the camera
                values: small || !(stat.framesEncoded > 0) ? {} : {
                    size: sizeOf(stat),
                    limit: stat.qualityLimitationReason ?? null,
                    encoder: madeBy(stat, report, stat.encoderImplementation, stat.powerEfficientEncoder),
                },
            });
        } else if (stat.type === 'media-source' && stat.kind === 'video') {
            groups.push({ id: id(stat), kind: 'source', counters: told({ frames: stat.frames }) });
        } else if (stat.type === 'inbound-rtp' && stat.kind === 'video') {
            groups.push({
                id: id(stat),
                kind: 'received',
                each: true,
                track: stat.trackIdentifier ?? null,
                counters: told({
                    framesDecoded: stat.framesDecoded,
                    framesDropped: stat.framesDropped,
                    freezeCount: stat.freezeCount,
                    totalFreezesDuration: stat.totalFreezesDuration,
                    packetsLost: stat.packetsLost,
                    packetsReceived: stat.packetsReceived,
                }),
                values: { size: sizeOf(stat), decoder: madeBy(stat, report, stat.decoderImplementation, stat.powerEfficientDecoder) },
            });
        }
    }

    // The whole line: the transport's own bytes, else those of the pairs in use (a browser that has no transport entry)
    const transports = stats.filter((stat) => stat.type === 'transport' && typeof stat.bytesSent === 'number');
    const lines = transports.length > 0 ? transports : stats.filter((stat) => stat.type === 'candidate-pair' && stat.nominated === true);

    for (const stat of lines) {
        groups.push({ id: id(stat), kind: 'transport', counters: told({ bytesSent: stat.bytesSent, bytesReceived: stat.bytesReceived }) });
    }

    return groups;
}

/**
 * What the received pictures and our own camera say between two readings, as signs for StepLadder.look() (call_plan.js).
 *
 * @param {Array<object>|null} before  groupsOf() of the reading before
 * @param {Set<string>} tracks  ids of the tracks wanted at both readings: a picture just let go stands still as well
 */
export function signsBetween(before, now, spanMs, tracks) {
    if (before === null) {
        return null;
    }

    const earlier = new Map(before.map((group) => [group.id, group]));
    const signs = {};
    const worst = (name, value) => {
        if (Number.isFinite(value)) {
            signs[name] = Math.max(signs[name] ?? 0, value);
        }
    };

    for (const { id, kind, track, counters, values } of now) {
        const from = earlier.get(id)?.counters;

        if (kind === 'camera' && values.limit) {
            signs.slowedByProcessor = signs.slowedByProcessor === true || values.limit === 'cpu';
        }

        if (kind !== 'received' || from === undefined || !tracks.has(track)) {
            continue;
        }

        const grown = (name) => counters[name] - from[name];
        const share = (part, whole) => (part + whole > 0 ? (Math.max(0, part) / (Math.max(0, part) + whole)) * 100 : NaN);
        worst('lostShare', share(grown('packetsLost'), grown('packetsReceived')));
        worst('droppedShare', share(grown('framesDropped'), grown('framesDecoded')));
        // A freeze is counted once it is over: no new picture at all is one that still lasts
        worst('frozenMs', grown('framesDecoded') === 0 ? spanMs : grown('totalFreezesDuration') * 1000);
    }

    return signs;
}

export function rttOf(report) {
    const seconds = [...report.values()]
        .filter((stat) => stat.type === 'candidate-pair' && stat.nominated === true && typeof stat.currentRoundTripTime === 'number')
        .map((stat) => stat.currentRoundTripTime);

    return seconds.length === 0 ? null : Math.max(...seconds) * 1000;
}

/**
 * @returns {Promise<{groups: Array<object>, rttMs: number|null}>}
 */
export async function readPeers(peers) {
    const groups = [];
    let rttMs = null;

    for (const [index, peer] of peers.entries()) {
        if (peer.connectionState === 'closed') {
            continue;
        }

        try {
            const report = await peer.getStats();
            const rtt = rttOf(report);
            groups.push(...groupsOf(report, index));
            rttMs = rtt === null ? rttMs : Math.max(rttMs ?? 0, rtt);
        } catch (e) {
            // Closed while it was asked
        }
    }

    return { groups, rttMs };
}

const originals = new WeakMap();

/**
 * The power-saving steps: fewer pictures a second, or only the small size. The sender alone changes - never the track, from
 * which the proof pictures are taken. null / false give back what the session had set.
 *
 * @returns {Promise<Array<{rid: string|null, active: boolean, maxFramerate: number|null}>>} what the browser says it does now
 */
export async function limitSending(peers, { maxFps = null, smallLayerOnly = false } = {}) {
    const now = [];

    for (const peer of peers) {
        if (peer.connectionState === 'closed') {
            continue;
        }

        for (const sender of peer.getSenders()) {
            if (sender.track?.kind !== 'video') {
                continue;
            }

            const parameters = sender.getParameters();

            if (!parameters.encodings?.length) {
                continue;
            }

            if (!originals.has(sender)) {
                originals.set(sender, parameters.encodings.map(({ active, maxFramerate }) => ({ active: active !== false, maxFramerate })));
            }

            originals.get(sender).forEach((original, index) => {
                const encoding = parameters.encodings[index];
                const fps = maxFps === null ? original.maxFramerate : Math.min(maxFps, original.maxFramerate ?? maxFps);

                if (fps === undefined) {
                    delete encoding.maxFramerate;
                } else {
                    encoding.maxFramerate = fps;
                }

                encoding.active = original.active && !(smallLayerOnly && encoding.rid !== 'q' && parameters.encodings.length > 1);
            });

            await sender.setParameters(parameters);
            now.push(...sender.getParameters().encodings.map(({ rid, active, maxFramerate }) => ({ rid: rid ?? null, active: active !== false, maxFramerate: maxFramerate ?? null })));
        }
    }

    return now;
}
