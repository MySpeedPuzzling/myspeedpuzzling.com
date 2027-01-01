/**
 * What the RealtimeKit SDK (2.2.0) has no setting for (docs/features/online-competitions/venue.md §2.1 "Layers"): which of a
 * camera's two layers (cameraLayers() in realtimekit_session.js: `q` small, `h` large) each subscription gets, what our own
 * camera may send, and a subscription made anew. The build puts calls to the four functions below into the SDK
 * (assets/build/realtimekit-navigator-loader.js - it stops when the SDK changed at one of those places):
 *
 * - **simulcastOf()** - the SDK asks for every new camera with a layer we do not have (`f`) and lets the server choose by
 *   bandwidth, so a tile of 160 px got 1.5 Mbit/s. Here a small tile asks for `q` with `priorityOrdering: none` ("keep
 *   sending the layer selected by preferredRid"): the server never climbs. A large one asks for `h` and the server may
 *   step down when the viewer's line is too thin - which it also does on a good line (big only half of the time, measured
 *   31 Dec 2026): `keep` asks for `h` with `none`, and the page steps down itself. Who never says a size (the studio,
 *   watching) gets what the SDK asks.
 * - **simulcastLayer()** - the same when a subscription changes its layer: the SDK's own way sent a small tile back up.
 * - **keepRoom()** - the SDK's controller of a room, to change a layer at once (wantLayer()) and to close a subscription for
 *   good (newSubscription(): unsubscribe() keeps it for 10-15 s and gives the same one back).
 * - **addSender()** - the sender of our camera, to hold its bitrate and the sizes of its layers (sendLayers()): a smaller
 *   picture alone does not lower the bitrate, and the SDK reads its encodings once.
 *
 * No DOM at import; pinned by tests/online-realtimekit-harness.mjs and, inside the real SDK, by
 * tests/online-realtimekit-sdk-harness.mjs.
 */

const AS_THE_SDK_ASKS = Object.freeze({ preferredRid: 'f', priorityOrdering: 'asciibetical', ridNotAvailable: 'asciibetical' });
const LARGE = Object.freeze({ preferredRid: 'h', priorityOrdering: 'asciibetical', ridNotAvailable: 'asciibetical' });
const KEPT_LARGE = Object.freeze({ preferredRid: 'h', priorityOrdering: 'none', ridNotAvailable: 'asciibetical' });
const SMALL = Object.freeze({ preferredRid: 'q', priorityOrdering: 'none', ridNotAvailable: 'asciibetical' });

// What a page may want of a camera → the layer handed through the SDK (only 0 is small to it) and what the server is asked
const SIZES = {
    small: { layer: 0, asks: SMALL },
    large: { layer: 1, asks: LARGE },
    keep: { layer: 'keep', asks: KEPT_LARGE },
};

// Peer id (one connection of one person, never the same twice) → the size our page wants / the server was asked for
const wantedSizes = new Map();
const askedSizes = new Map();
const rooms = new Set();
const senders = new Set();
const layersOfTracks = new WeakMap();

const alive = (refs) => [...refs].map((ref) => {
    const value = ref.deref();

    if (value === undefined) {
        refs.delete(ref);
    }

    return value;
}).filter((value) => value !== undefined);

const roomOf = (peerId) => alive(rooms).find((room) => room.participants?.joined?.get?.(peerId) !== undefined) ?? null;

// ---- called by the SDK

export function simulcastOf(producer) {
    if (producer.kind !== 'video' || producer.screenShare) {
        return { ...AS_THE_SDK_ASKS };
    }

    const size = wantedSizes.get(producer.producingPeerId);
    // No size said (yet): the large one, as the SDK asks
    askedSizes.set(producer.producingPeerId, size ?? 'large');

    return size === undefined ? { ...AS_THE_SDK_ASKS } : { ...SIZES[size].asks };
}

export function simulcastLayer(layer) {
    return { ...(Object.values(SIZES).find((size) => size.layer === layer)?.asks ?? LARGE) };
}

export function keepRoom(room) {
    rooms.add(new WeakRef(room));
}

export function addSender(connection, track, init) {
    const layers = typeof track === 'object' ? layersOfTracks.get(track) : undefined;
    const transceiver = connection.addTransceiver(track, layers === undefined ? init : { ...init, sendEncodings: layers.map((layer) => ({ ...layer })) });

    if (transceiver?.sender) {
        senders.add(new WeakRef(transceiver.sender));
    }

    return transceiver;
}

// ---- called by realtimekit_session.js

/**
 * The layer a peer's camera is wanted in - the running subscription is changed at once; one that is just being made is
 * caught up by the next call (the session calls again with every look at the room)
 *
 * @param {string} peerId
 * @param {'small'|'large'|'keep'} size  `keep` = the large one, and the server never steps down by itself
 */
export function wantLayer(peerId, size) {
    wantedSizes.set(peerId, size);
    const asked = askedSizes.get(peerId);

    if (asked === undefined || asked === size) {
        return;
    }

    const room = roomOf(peerId);
    const consumer = room?.videoPeerConsumerMap?.get(peerId);

    if (consumer === undefined) {
        return;
    }

    askedSizes.set(peerId, size);

    Promise.resolve(room.roomNodeClient.switchConsumersToLayer([consumer], SIZES[size].layer)).catch(() => {
        askedSizes.set(peerId, asked);
    });
}

export function forgetPeer(peerId) {
    wantedSizes.delete(peerId);
    askedSizes.delete(peerId);
}

/**
 * The peer's camera no longer comes, at once: after unsubscribe() alone it takes room on the line for another 10-15 s
 */
export async function closeSubscription(peerId) {
    const room = roomOf(peerId);
    const consumer = room?.videoPeerConsumerMap?.get(peerId);

    if (consumer !== undefined) {
        await room.roomNodeClient.closeConsumersById([consumer]);
    }
}

/**
 * The peer's camera subscribed to again from nothing
 */
export async function newSubscription(peerId) {
    const room = roomOf(peerId);

    if (room === null) {
        return false;
    }

    await closeSubscription(peerId);
    room.scheduleSyncConsumers({ source: 'NEW_SUBSCRIPTION' });

    return true;
}

// Enough to tell whether the pictures lose packets, too
const PICTURES_READ = 4;
// A connection that dies while it is asked may never answer: whoever reads every second would wait for good
export const STATS_WAIT_MS = 5000;

/** What the browser counted of one stream - null: closed meanwhile, or no answer */
async function statsOf(consumer) {
    let timer = null;
    const tooLate = new Promise((resolve) => {
        timer = setTimeout(() => resolve(null), STATS_WAIT_MS);
    });

    try {
        return await Promise.race([consumer.getStats(), tooLate]);
    } catch (e) {
        return null;
    } finally {
        clearTimeout(timer);
    }
}

/**
 * What the browser counted of the streams received in the room this peer is in: every voice, a few pictures. The SDK keeps
 * its connection to itself, each stream it hands out can be asked. Each count says `from` whom it is (customParticipantId,
 * null: not known) - asked before the count: the service may hand a stream on to another person (the SDK's reassignPeer())
 *
 * @returns {Promise<Map<string, object>|null>}  their RTCStatsReports as one; empty = nothing is received (the pictures let
 *   go, and the last voice gone with its person); null = not in a room, nothing to say
 */
export async function readReceived(peerId) {
    const room = roomOf(peerId);
    const all = room?.roomNodeClient?.getConsumers?.();

    if (!all) {
        return null;
    }

    const consumers = [...all.values()].filter((consumer) => !consumer.closed);
    const read = [...consumers.filter(({ kind }) => kind === 'audio'), ...consumers.filter(({ kind }) => kind === 'video').slice(0, PICTURES_READ)];
    const people = read.map((consumer) => room.participants.joined.get(consumer.peerId)?.customParticipantId ?? null);
    // One without an answer is left out
    const reports = await Promise.all(read.map(statsOf));

    return new Map(reports.flatMap((report, n) => [...(report?.entries() ?? [])].map(([id, stat]) => [id, { ...stat, from: people[n] }])));
}

/**
 * The same of one person's camera alone - null: it is not received
 *
 * @returns {Promise<Map<string, object>|null>}
 */
export async function readPicture(peerId) {
    const room = roomOf(peerId);
    const consumer = room?.roomNodeClient?.getConsumers?.()?.get(room.videoPeerConsumerMap?.get(peerId));

    return consumer === undefined || consumer.closed ? null : statsOf(consumer);
}

/**
 * What goes out of one of our tracks: its sender now, and whichever the SDK makes for it later (a reconnect)
 *
 * @param {MediaStreamTrack} track
 * @param {Array<{rid: string}>} layers  RTCRtpEncodingParameters
 */
export async function sendLayers(track, layers) {
    layersOfTracks.set(track, layers);

    for (const sender of alive(senders).filter((candidate) => candidate.track === track)) {
        const parameters = sender.getParameters();
        parameters.encodings = (parameters.encodings ?? []).map((encoding) => ({ ...encoding, ...layers.find((layer) => layer.rid === encoding.rid) }));

        await sender.setParameters(parameters);
    }
}
