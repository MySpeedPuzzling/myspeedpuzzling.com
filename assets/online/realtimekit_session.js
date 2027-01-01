/**
 * Live video of the online competitions on Cloudflare RealtimeKit (docs/features/online-competitions/venue.md §2.4):
 * joinRoom() resolves to the session of live_session.js (SESSION_METHODS) with the participant entries and publications
 * the participant page, the console, the studio and the watch page work with. live_session.js picks this adapter when the key answer says `provider: "realtimekit"`. The SDK
 * (@cloudflare/realtimekit, Apache-2.0, about 680 kB) is loaded only here, a chunk of its own.
 *
 * What RealtimeKit does differently, measured on 2026-12-17 (venue.md §2.1) and handled here:
 * - **MANUAL mode**: nothing arrives that was not asked for. A publication's setSubscribed(true) asks; pages that
 *   auto-subscribe (the studio, the watch page: `connectOptions.autoSubscribe` not false) get every camera and screen
 *   and every voice that may be heard.
 * - **Who may be heard** comes from our server (`voices` of the key; setVoices() later): `*` everybody, `h:*` every
 *   host, else exact identities. A microphone of anybody else is not even shown to the page; a voice taken off the
 *   list is muted on the page at once - RealtimeKit keeps delivering it for about 14 s after an unsubscribe.
 * - **Whose camera may be seen** (setCameras(), the lounge's, venue-parts.md §4 "As built: F2"; null = not filtered,
 *   the default of every other page): a camera not on the list is not shown to the page, never asked for, and a
 *   subscription to it is dropped at once.
 * - **Peer ids change** on every reconnect and reload, and one person's devices share one `customParticipantId`: an
 *   entry is a person (identity), its camera / microphone / screen comes from whichever of their peers publishes it,
 *   and subscriptions follow the person (re-made whenever peers come and go). `connectionOf` names the one peer a
 *   camera may come from (the lounge's, F2); this page's own id there is ownConnection().
 * - **Nobody can be kept from watching**: the server never gives a key to somebody
 *   who may not be in the room, and our pages show only what they should.
 * - **The page's tracks stay the page's**: RealtimeKit stops what it is given, so it gets a clone - stopped here when
 *   unpublished, when the page's own track ends, and before camera.js opens a camera again (track_copies.js: a clone
 *   keeps the lens busy). The puzzle camera goes out in two layers (cameraLayers()).
 * - **Turning a track on can fail silently**: the SDK ignores enableVideo() / enableAudio() while the source is still on
 *   and swallows what goes wrong inside, so what a failure left on is turned off first, the result is read back, and a
 *   failed track leaves nothing behind - the page's next try starts from nothing. One change per source at a time.
 * - **Muting never waits for the SDK**, but the SDK is asked first, in the same tick (letGo()): its disable…() does
 *   nothing once the track it was given is silent or stopped, and then nobody is told - every other page kept a muted
 *   host as talking (measured 2026-12-19). A microphone given silent is published muted, the SDK not asked at all.
 * - **Voices play through the page's AudioContext** when it has one (`roomOptions.webAudioMix`): iOS
 *   ignores `element.volume`, and the host's voice is lowered under the beeps.
 * - **`isKnown`** (our server's people, live_session.js): somebody it does not know - blocked by the viewer, or not read
 *   yet - is listed without a camera or a voice, never asked for, never heard; a host among them keeps the voice
 *   (instructions of the round) and the screen. peopleChanged() looks again: a block counts at once, without a new key.
 *   One exception: a participant's camera the lounge's own list names (setCameras()) is the server's decision for this
 *   viewer already - shown at once, marked `listed` (F2: no wait for the next read of the people).
 * - **No names**: RealtimeKit calls everybody `Guest` - an entry's `name` is empty here, live_session.js fills it. Nor does
 *   the SDK learn the names of the person's devices, which its statistics would post: realtimekit_navigator.js.
 * - **Layers**: no option of the SDK picks one; what the page asks (setVideoDimensions()) is asked of the server through
 *   realtimekit_layers.js (venue.md §2.1 "Layers").
 * - **limitCamera({width, height} | null)**: the camera's clone at most that size (applyConstraints on the clone only -
 *   the page's own track and its evidence keep their size): the lounge-only camera goes out at 640×360
 *   (compete_video_runtime.js LOUNGE_CAMERA_SIZE), the round's camera at its own size again with null. Kept for the
 *   next clone (a camera opened again). The bitrate goes with it (cameraLayers(), sendLayers()).
 * - **No data messages**: the studio invitation reaches the phone through the heartbeat and a Mercure hint
 *   (StudioLiveUpdates).
 * - **Connection**: `roomLeft` `disconnected` is RealtimeKit reconnecting by itself (state `reconnecting`); still not
 *   back after reconnectGiveUpMs, the session reports `disconnected` and the page asks for a new key (a key that
 *   expired lets a connected page stay, never reconnect). **Back under another peer id, a page that published is not
 *   seen any more** (measured 2026-12-19: the signalling alone dropped, the media went on): the SDK keeps its old
 *   producers and says everything is on, the server never tells the others of them - every other page shows the camera
 *   and the microphone off for good. Nothing of the SDK shows it, so such a session ends with REJOIN_NEEDED and the
 *   page's link joins again and publishes anew. Deleted by the server (a ban, the host's "Thank you") =
 *   PARTICIPANT_REMOVED. Two tabs of one moderator both stay in.
 *
 * Plain module, no DOM at import: the SDK and the window are injected - pinned by
 * tests/online-realtimekit-harness.mjs against a fake SDK.
 */

import { hostPerson } from './host_voices.js';
import { SOURCE_CAMERA, SOURCE_MICROPHONE, SOURCE_SCREEN_SHARE } from './live_sources.js';
import { unnamedTrack } from './realtimekit_navigator.js';
import { askForLargest, closeSubscription, forgetPeer, newSubscription, sendLayers, wantLayer } from './realtimekit_layers.js';
import { onTrackRelease } from './track_copies.js';
import { ConnectionQuality, RECOVER_MS } from './connection_quality.js';

// A poor connection is asked again this long after it was told (nothing else may come to say it is good again)
const QUALITY_RECHECK_MS = RECOVER_MS + 500;

// Why a session ended, as the pages understand it (compete_video.js, console_room.js)
export const CLIENT_INITIATED = 1;
export const PARTICIPANT_REMOVED = 4;
// Ours: connected again, but what this page publishes reaches nobody - join again at once (console_room.js)
export const REJOIN_NEEDED = 'rejoin_needed';

// Cameras met within this time of the page's own joining are new to the page, not back (confirming_reads.js `own`)
export const OWN_RETURN_MS = 5000;

// Said once per page: a camera nobody sees for a reason nobody sees (the SDK's source says it cannot happen). Not of one met
// a moment ago: somebody who just joined, or everybody while the page joins, is listed before their producers are
// (measured: 0.2 s, the walk of #1053: at 48 page loads, every camera there seconds later)
export const NO_PRODUCER_AFTER_MS = 5000;
let toldOfNoProducer = false;
const tellOfNoProducer = () => {
    if (!toldOfNoProducer) {
        toldOfNoProducer = true;
        globalThis.console?.warn?.('Live video: a camera is not shown - RealtimeKit gives no producer id for it');
    }
};

// A camera's two layers: ~180 px for tiles, its own picture for the spotlight and the hosts (venue.md §2.1 "Layers")
export const SMALL_TILE_PX = 180;
const SMALL_BITRATE = 150_000;
const LOUNGE_BITRATE = 450_000;
const PUZZLE_BITRATE = 900_000;
// Between the two, only where a page asks for it (joinRoom()'s `middleSize`, the measuring page so far): a browser turns the
// large size off completely when it thinks the line is too weak, and 180 px are nothing to judge a puzzle by
const MIDDLE_PX = 480;
const MIDDLE_BITRATE = 400_000;
// A host's camera and the studio's (it may be broadcast): by the shorter side of the picture, the first that fits
const HOST_BITRATES = [[1000, 2_500_000], [700, 1_500_000], [0, 900_000]];

/**
 * What a camera of this size sends. `limit`: the size it is to be held to (limitCamera(): the lounge's) - where the
 * browser did not make the track smaller, the encoder does. `puzzleCamera`: a participant's in the hall (joinRoom()).
 * With a middle size that one is `h` and the large one `f`: the video service prefers them by the alphabet
 */
export function cameraLayers(size, limit = null, puzzleCamera = false, middleSize = false) {
    const shorter = Math.min(Number(size?.width) || 1280, Number(size?.height) || 720);
    const down = limit === null ? 1 : Math.max(1, shorter / Math.min(limit.width, limit.height));
    const host = limit === null && !puzzleCamera;
    const bitrate = host
        ? HOST_BITRATES.find(([from]) => shorter >= from)[1]
        : (limit === null ? PUZZLE_BITRATE : LOUNGE_BITRATE);

    const middle = middleSize && limit === null && shorter > MIDDLE_PX;

    return [
        { rid: 'q', scaleResolutionDownBy: Math.max(down, shorter / SMALL_TILE_PX), maxBitrate: SMALL_BITRATE, maxFramerate: 20 },
        ...(middle ? [{ rid: 'h', scaleResolutionDownBy: shorter / MIDDLE_PX, maxBitrate: MIDDLE_BITRATE, maxFramerate: 24 }] : []),
        { rid: middle ? 'f' : 'h', scaleResolutionDownBy: down, maxBitrate: bitrate, maxFramerate: host ? 30 : 24 },
    ];
}

export const EVERYBODY = '*';
export const EVERY_HOST = 'h:*';
export const DEFAULT_RECONNECT_GIVE_UP_MS = 20_000;
// Producers of peers nobody subscribed to change without an event: looked at this often
export const PEERS_POLL_MS = 2000;
// leave(): how long it waits for our tracks being turned off, and how long after a refused goodbye it says it again - both
// together longer than the SDK's own lock on a source (3 s), so the second one finds it free
export const LEAVE_WAITS_FOR_TRACKS_MS = 1500;
export const LEAVE_AGAIN_MS = 2000;

const PARTICIPANT_IDENTITY = /^p:([0-9a-z]+)$/i;
const HOST_IDENTITY = /^h:([0-9a-z]+)$/i;
const VIEWER_IDENTITY = /^s:([0-9a-z]+)$/i;

const KINDS = ['video', 'audio', 'screen'];
const SOURCE_OF_KIND = { video: SOURCE_CAMERA, audio: SOURCE_MICROPHONE, screen: SOURCE_SCREEN_SHARE };
const SDK_KINDS = { video: ['video'], audio: ['audio'], screen: ['screenshareVideo', 'screenshareAudio'] };
// RealtimeKit unsubscribes a camera only with both video kinds (venue.md §2.1)
const SDK_UNSUBSCRIBE_KINDS = { video: ['video', 'screenshareVideo'], audio: ['audio', 'screenshareAudio'], screen: ['screenshareVideo', 'screenshareAudio'] };

/**
 * What an identity is (src/Value/LiveVideoIdentity.php): {kind: 'participant' | 'moderator' | 'spectator' | 'unknown',
 * id} - the id a random number, who it is our server says (people.js); a host is a `moderator` for the pages
 */
export function parseIdentity(identity) {
    if (typeof identity !== 'string') {
        return { kind: 'unknown', id: null };
    }

    let match = PARTICIPANT_IDENTITY.exec(identity);

    if (match !== null) {
        return { kind: 'participant', id: match[1].toLowerCase() };
    }

    match = HOST_IDENTITY.exec(identity);

    if (match !== null) {
        return { kind: 'moderator', id: match[1].toLowerCase() };
    }

    match = VIEWER_IDENTITY.exec(identity);

    if (match !== null) {
        return { kind: 'spectator', id: match[1].toLowerCase() };
    }

    return { kind: 'unknown', id: null };
}

/**
 * May this identity be heard, by the server's list (`*`, `h:*` or exact identities)?
 */
export function voiceAllowed(identity, voices) {
    if (typeof identity !== 'string' || !Array.isArray(voices)) {
        return false;
    }

    return voices.includes(EVERYBODY)
        || voices.includes(identity)
        || (voices.includes(EVERY_HOST) && parseIdentity(identity).kind === 'moderator');
}

/**
 * What a peer publishes now: {video, audio, screen} each `null` (nothing), `'open'` or `'paused'` - from its producers
 * (known also before subscribing), else from what a subscription showed
 */
export function publishedBy(peer) {
    const found = { video: null, audio: null, screen: null };

    for (const producer of Array.isArray(peer?.producers) ? peer.producers : []) {
        const kind = producer?.screenShare ? (producer.kind === 'video' ? 'screen' : null) : producer?.kind;

        if (kind === 'video' || kind === 'audio' || kind === 'screen') {
            const state = producer.pause ? 'paused' : 'open';
            found[kind] = found[kind] === 'open' ? 'open' : state;
        }
    }

    found.video ??= peer?.videoEnabled ? 'open' : null;
    found.audio ??= peer?.audioEnabled ? 'open' : null;
    found.screen ??= peer?.screenShareEnabled ? 'open' : null;

    return found;
}

/**
 * The peer of a person that carries one kind: an open one before a paused one, the latest to join on a tie (a reload
 * leaves the old peer listed for about 10 s)
 */
export function pickPeer(peers, kind) {
    let paused = null;

    for (let i = peers.length - 1; i >= 0; i--) {
        const state = publishedBy(peers[i])[kind];

        if (state === 'open') {
            return peers[i];
        }

        if (state === 'paused' && paused === null) {
            paused = peers[i];
        }
    }

    return paused;
}

/**
 * The peers of the room by person (customParticipantId), in the SDK's order
 */
export function peersByIdentity(peers) {
    const byIdentity = new Map();

    for (const peer of peers) {
        const identity = typeof peer?.customParticipantId === 'string' && peer.customParticipantId !== '' ? peer.customParticipantId : `peer:${peer?.id}`;

        if (!byIdentity.has(identity)) {
            byIdentity.set(identity, []);
        }

        byIdentity.get(identity).push(peer);
    }

    return byIdentity;
}

function sdkTrackOf(peer, kind) {
    if (!peer) {
        return null;
    }

    const track = kind === 'video' ? peer.videoTrack : kind === 'audio' ? peer.audioTrack : peer.screenShareTracks?.video;

    return track && track.readyState !== 'ended' ? track : null;
}

// The SDK's log sender posts every 7 s to Cloudflare, with the address of the page in each post - on the compete page
// that is the participant's personal link. Only the log level 'off' stops it (`tracing: false` alone does not, 2.2.0);
// the options are merged one level deep, so `devTools` is given whole. Check it again with every version of the SDK
// (venue.md §2.7).
export const QUIET_MODULES = Object.freeze({ tracing: false, devTools: Object.freeze({ logs: false, logLevel: 'off' }) });

async function loadSdk() {
    const module = await import(/* webpackChunkName: "realtimekit" */ '@cloudflare/realtimekit');

    // Built without assets/build/realtimekit-navigator-loader.js it would tell Cloudflare the names of people's devices
    if (module.WITHOUT_DEVICE_NAMES !== true) {
        throw new Error('The RealtimeKit SDK was built with the real navigator');
    }

    return module;
}

/**
 * Exported for tests/online-realtimekit-sdk-harness.mjs, which starts the real SDK with it
 */
export function startMeeting(module, token, { puzzleCamera = false, middleSize = false } = {}) {
    return (module?.default ?? module).init({
        authToken: token,
        defaults: { audio: false, video: false, viewMode: 'MANUAL' },
        overrides: { simulcastConfig: { encodings: cameraLayers(null, null, puzzleCamera, middleSize) } },
        modules: QUIET_MODULES,
    });
}

/**
 * @param {object} options
 * @param {string} options.token                    the key's `token`
 * @param {string} [options.identity]               the key's `identity` (this device's person)
 * @param {string[]} [options.voices]               the key's `voices`
 * @param {function(string): boolean} [options.isKnown]  may the viewer know of this identity? (people.js)
 * @param {function({identity: string, sinceMs: number, returned: boolean, alone: boolean}): boolean} [options.vouches]  do
 *   the server's answers the page holds still speak for this participant's camera? `sinceMs` = since when this very
 *   publication is in the room (a new connection or a camera on again starts anew; Infinity: it has no id to know it by),
 *   `returned` = a camera of theirs was here before, `alone` = no other connection of theirs holds a camera (two of their
 *   devices carry one identity). Not vouched for = reported as none, with `unvouchedSinceMs`, and not received. Asked again
 *   on peopleChanged() / setCameras(). None = every camera is shown (hosts, the watch page)
 * @param {function(string): string|null|undefined} [options.connectionOf]  which connection of this participant is the camera
 *   the server means: only that one is shown and received, whatever else of theirs is in the room; null = the server does
 *   not know (yet): none; undefined = nothing said about them: the latest to join. Asked again as `vouches` is
 * @param {function(): number} [options.now]       the clock of `sinceMs` (the page's)
 * @param {object} [options.roomOptions]           `webAudioMix.audioContext` = the page's context the voices play in
 * @param {MediaStreamTrack|null} [options.publishTrack]  the page's camera, published at once (a clone of it)
 * @param {boolean} [options.middleSize]           our camera goes out in a third size between the two. Not for a page of a
 *                                                round yet
 * @param {'h'|'f'} [options.largestSize]          the name a large picture is asked for by: `f` in a room where cameras go
 *                                                out in three sizes. One for the whole page: everybody who joins from it
 *                                                says the same
 * @param {boolean} [options.puzzleCamera]         what is published is a participant's puzzle camera: up to 150 at once, a
 *   smaller bitrate than a host's or the studio's (cameraLayers())
 * @param {object} [options.connectOptions]        `autoSubscribe: false` = only what the page asks for
 * @param {function(): Promise<object>} [options.loadClient]   @cloudflare/realtimekit - its own chunk
 * @param {number} [options.reconnectGiveUpMs]
 * @param {Window|null} [options.window]
 */
export async function joinRoom({
    token,
    identity: ownIdentity = null,
    voices: initialVoices = [EVERY_HOST],
    isKnown = () => true,
    vouches = null,
    connectionOf = null,
    now = () => Date.now(),
    roomOptions = {},
    publishTrack = null,
    puzzleCamera = false,
    middleSize = false,
    largestSize = 'h',
    connectOptions = {},
    loadClient = loadSdk,
    reconnectGiveUpMs = DEFAULT_RECONNECT_GIVE_UP_MS,
    window: win = globalThis.window ?? null,
}) {
    const module = await loadClient();
    const meeting = await startMeeting(module, token, { puzzleCamera, middleSize });
    askForLargest(largestSize);

    const autoSubscribe = connectOptions?.autoSubscribe !== false;
    let voices = Array.isArray(initialVoices) ? [...initialVoices] : [];
    // null: no camera filtered (setCameras() - the lounge's)
    let cameras = null;
    let left = false;
    let canPlaybackAudio = true;
    // The `<audio>` elements the browser did not let play - played again with the first sound that plays
    const refusedAudio = new Set();
    let giveUpTimer = null;

    const roomListeners = new Map();
    const emitRoom = (event, ...args) => [...(roomListeners.get(event) ?? [])].forEach((listener) => listener(...args));
    const participantListeners = new Set();
    const connectionListeners = new Set();
    const sdkOffs = [];

    // Who the page wants: `${identity}|${kind}` → true
    const wanted = new Set();
    // What is asked of RealtimeKit now: `${peerId}|${kind}`
    const subscribed = new Set();
    // The cameras that must free the line at once when they are let go: by their key, asking for the same person's voice
    // changes nothing
    const droppedAtOnce = new Set();
    // Elements a publication's track plays in: `${identity}|${kind}` → Set<element>
    const attached = new Map();
    const volumes = new Map();
    const voiceContext = roomOptions?.webAudioMix?.audioContext ?? null;
    // Voices playing in the page's AudioContext: `${identity}|audio` → {sdkTrack, source, gain}
    const voiceNodes = new Map();
    const facades = new Map();
    // The size a page said for a camera: identity → small | large | keep - and the peers told to realtimekit_layers.js
    const sizes = new Map();
    const sizedPeers = new Set();
    let lastSignature = null;
    let applying = null;
    // The peer id the room knows us by (the SDK has it before join()), and whether the SDK ever made a producer. Never
    // back to false: an unpublish only pauses the producer, and published again after a drop it is never seen (measured
    // 2026-12-19, twice; a page publishing for the first time then is) - a needless rejoin costs seconds
    let peerId = meeting.self?.id ?? null;
    let hasProduced = false;

    const peersNow = () => (typeof meeting.participants?.joined?.toArray === 'function' ? meeting.participants.joined.toArray() : []);
    const keyOf = (identity, kind) => `${identity}|${kind}`;
    // Another device of this page's own person is in the room: never its voice (an echo) - a host's other page too, which
    // has an id of its own (host_voices.js)
    const isHidden = (identity) => !isKnown(identity) && parseIdentity(identity).kind !== 'moderator';
    const mayHear = (identity) => hostPerson(identity) !== hostPerson(ownIdentity) && !isHidden(identity) && voiceAllowed(identity, voices);
    // A participant's camera the lounge's list names by itself (setCameras(), F2): the server decided this viewer sees it -
    // shown before `people` knows the person (it names them by the venue answer), and gone with the list
    const listedCamera = (identity) => cameras !== null && parseIdentity(identity).kind === 'participant' && voiceAllowed(identity, cameras);
    // Since when the camera each person shows now is in the room: identity → {peerId, producer, sinceMs, returned, alone, own}. Another
    // connection, another publication, or the same one on again after it was off is another camera: what the server said
    // about the one before says nothing about it (the walk of #1053: a lounge camera that lapsed came back as the puzzle
    // camera and was shown) - the page's `vouches` decides
    const cameraSince = new Map();
    const hadCamera = new Set();
    // Since when this page itself is (again) in the room: whoever is there then did not come, the page did
    let joinedAtMs = null;
    // The id the others see this page under - null while it is not in the room
    let ownConnection = null;
    const noteCamera = (identity, group) => {
        // First: it looks at whether a camera of theirs was here before
        noteConnections(identity, group);
        const peer = pickPeer(group, 'video');

        if (peer === null || publishedBy(peer).video !== 'open') {
            cameraSince.delete(identity);

            return;
        }

        const producer = openProducer(peer);
        const alone = group.filter((other) => publishedBy(other).video !== null).length === 1;
        const before = cameraSince.get(identity);

        if (before !== undefined && before.peerId === peer.id && before.producer === producer) {
            before.alone = alone;

            return;
        }

        cameraSince.set(identity, { peerId: peer.id, producer, ...newCamera(identity, producer), alone });
        hadCamera.add(identity);
    };
    // Measured (venue.md §2.1): every remote camera has its producer's id, and keeps it when it goes off and on and over a
    // reconnect - what tells a new camera is the connection, or having seen it off. One without could change unseen: nobody
    // vouches for it
    const newCamera = (identity, producer) => ({
        sinceMs: producer === null ? Infinity : now(),
        metAtMs: now(),
        returned: producer === null || hadCamera.has(identity),
        own: joinedAtMs === null || now() - joinedAtMs < OWN_RETURN_MS,
    });
    const openProducer = (peer) => (Array.isArray(peer.producers) ? peer.producers : [])
        .find((entry) => entry?.kind === 'video' && !entry.screenShare && !entry.pause)?.producerId ?? null;
    // ... and of every connection by itself, whichever is picked: peer id → {identity, producer, sinceMs, returned, own} -
    // what `connectionOf` names may have been here long before it was named
    const connectionSince = new Map();
    const noteConnections = (identity, group) => {
        const open = group.filter((peer) => publishedBy(peer).video === 'open');

        for (const [peerId, camera] of [...connectionSince]) {
            if (camera.identity === identity && !open.some(({ id }) => id === peerId)) {
                connectionSince.delete(peerId);
            }
        }

        const came = open.filter((peer) => connectionSince.get(peer.id)?.producer !== openProducer(peer) || !connectionSince.has(peer.id))
            .map((peer) => [peer.id, { identity, producer: openProducer(peer), ...newCamera(identity, openProducer(peer)) }]);
        came.forEach(([peerId, camera]) => connectionSince.set(peerId, camera));
    };
    const noteCameras = (groups = peersByIdentity(peersNow())) => {
        for (const identity of [...cameraSince.keys()]) {
            if (!groups.has(identity)) {
                cameraSince.delete(identity);
                noteConnections(identity, []);
            }
        }

        for (const [identity, group] of groups) {
            noteCamera(identity, group);
        }
    };
    const namedOf = (identity) => (connectionOf === null || parseIdentity(identity).kind !== 'participant' ? undefined : connectionOf(identity));
    // The peer that carries what the page may show of a person: their camera by the connection the server names, when it does
    const peerOf = (identity, group, kind) => {
        const named = kind === 'video' ? namedOf(identity) : undefined;

        return named === undefined ? pickPeer(group, kind) : pickPeer(group.filter(({ id }) => id === named), kind);
    };
    // A camera not looked at yet is nobody's, and one that is off is not kept subscribed either: it would be received the
    // moment it is on again, before anybody looked
    const isVouched = (identity) => {
        if (vouches === null || parseIdentity(identity).kind !== 'participant') {
            return true;
        }

        const named = namedOf(identity);
        const camera = named === undefined ? cameraSince.get(identity) : connectionSince.get(named);

        if (camera?.sinceMs === Infinity && now() - camera.metAtMs >= NO_PRODUCER_AFTER_MS) {
            tellOfNoProducer();
        }

        return camera !== undefined
            && vouches({ identity, sinceMs: camera.sinceMs, returned: camera.returned, alone: camera.alone, named: named !== undefined }) === true;
    };
    // A camera of theirs the answers held do not speak for: the page reads again. With a named connection the latest one that
    // joined since counts too (`unnamed`), also while the named one is still listed - its page came back as another one
    const waitingCamera = (identity, group) => {
        const named = namedOf(identity);

        if (named === undefined) {
            return cameraSince.has(identity) && !isVouched(identity) ? cameraSince.get(identity) : null;
        }

        if (connectionSince.has(named)) {
            return isVouched(identity) ? newcomer(group, named) : connectionSince.get(named);
        }

        return newcomer(group, named);
    };
    const newcomer = (group, named) => {
        const latest = pickPeer(group, 'video');
        const camera = latest === null || latest.id === named ? undefined : connectionSince.get(latest.id);

        return camera === undefined ? null : { ...camera, unnamed: true };
    };
    // The person's peers now - their camera looked at first, so that nothing is decided by the one before
    const lookAt = (identity) => {
        const group = peersByIdentity(peersNow()).get(identity) ?? [];
        noteCamera(identity, group);

        return group;
    };
    const mayShow = (identity, kind) => (kind !== 'video' || cameras === null || voiceAllowed(identity, cameras))
        && (isKnown(identity) || (kind === 'screen' && !isHidden(identity)) || (kind === 'video' && listedCamera(identity)));
    const maySee = (identity, kind) => mayShow(identity, kind) && (kind !== 'video' || isVouched(identity));
    const isWanted = (identity, kind) => {
        if (kind === 'audio' ? !mayHear(identity) : !maySee(identity, kind)) {
            return false;
        }

        return wanted.has(keyOf(identity, kind)) || (autoSubscribe && parseIdentity(identity).kind !== 'spectator');
    };

    // One facade per SDK track: pages compare `publication.track` by identity (console_video.js)
    const trackFacades = new Map();
    const trackFacade = (identity, kind, sdkTrack) => {
        const key = keyOf(identity, kind);
        const cached = trackFacades.get(key);

        if (cached?.sdkTrack === sdkTrack) {
            return cached.facade;
        }

        const facade = makeTrackFacade(identity, kind, sdkTrack);
        trackFacades.set(key, { sdkTrack, facade });

        return facade;
    };
    const makeTrackFacade = (identity, kind, sdkTrack) => ({
        kind: kind === 'audio' ? 'audio' : 'video',
        mediaStreamTrack: sdkTrack,
        attach(element) {
            attachElement(identity, kind, element);

            return element;
        },
        detach(element) {
            detachElement(identity, kind, element);
        },
        setVolume(volume) {
            const key = keyOf(identity, kind);
            volumes.set(key, Math.max(0, Math.min(1, volume)));

            if (voiceNodes.has(key)) {
                voiceNodes.get(key).gain.gain.value = volumes.get(key);

                return;
            }

            (attached.get(key) ?? new Set()).forEach((element) => {
                element.volume = volumes.get(key);

                // iOS ignores `volume` - off is off there too
                if (kind === 'audio' && currentTrack(identity, kind) !== null) {
                    element.muted = volumes.get(key) === 0;
                }
            });
        },
    });

    const dropVoice = (key) => {
        const voice = voiceNodes.get(key);

        if (voice === undefined) {
            return;
        }

        voiceNodes.delete(key);
        voice.gain.gain.value = 0;

        try {
            voice.source.disconnect();
            voice.gain.disconnect();
        } catch (e) {
            // The context is closed
        }
    };

    // The voice through the page's context, at the volume the page asked for - false: it plays in its element instead
    const playVoice = (key, sdkTrack) => {
        if (voiceContext === null || voiceContext.state === 'closed') {
            return false;
        }

        if (voiceNodes.get(key)?.sdkTrack === sdkTrack) {
            return true;
        }

        dropVoice(key);

        try {
            const source = voiceContext.createMediaStreamSource(new MediaStream([sdkTrack]));
            const gain = voiceContext.createGain();
            gain.gain.value = volumes.get(key) ?? 1;
            source.connect(gain);
            gain.connect(voiceContext.destination);
            voiceNodes.set(key, { sdkTrack, source, gain });

            return true;
        } catch (e) {
            return false;
        }
    };

    const publicationOf = (identity, kind) => {
        const key = keyOf(identity, kind);

        if (facades.has(key)) {
            return facades.get(key);
        }

        const publication = {
            kind: kind === 'audio' ? 'audio' : 'video',
            source: SOURCE_OF_KIND[kind],
            trackSid: key,
            identity,
            get isDesired() {
                lookAt(identity);

                return isWanted(identity, kind);
            },
            get isSubscribed() {
                return currentTrack(identity, kind) !== null;
            },
            get isMuted() {
                const peer = peerOf(identity, peersByIdentity(peersNow()).get(identity) ?? [], kind);

                return peer !== null && publishedBy(peer)[kind] === 'paused';
            },
            get track() {
                const sdkTrack = currentTrack(identity, kind);

                return sdkTrack === null ? undefined : trackFacade(identity, kind, sdkTrack);
            },
            // `atOnce`: a camera let go stops coming now, not 10-15 s later - for a line that has no room
            setSubscribed(on, { atOnce = false } = {}) {
                if (on) {
                    wanted.add(key);
                    droppedAtOnce.delete(key);
                } else {
                    wanted.delete(key);

                    if (atOnce && kind === 'video') {
                        droppedAtOnce.add(key);
                    }

                    silence(identity, kind);
                }

                scheduleApply();
            },
            // A tile (SMALL_TILE_PX high at most): the small layer, always; larger: the large one, smaller only when the
            // viewer's line is too thin (realtimekit_layers.js). `keep`: never smaller by itself - for a page that steps
            // down on its own
            setVideoDimensions(dimensions) {
                if (kind === 'video') {
                    const small = Math.min(Number(dimensions?.width) || 0, Number(dimensions?.height) || 0) <= SMALL_TILE_PX;
                    const large = dimensions?.keep === true ? 'keep' : 'large';
                    sizes.set(identity, small ? 'small' : large);
                    followSizes();
                }
            },
            // Received again from nothing (no picture came): off and on is not enough, RealtimeKit keeps a camera let go
            // for 10-15 s and gives the same one back
            async resubscribe() {
                const group = lookAt(identity);
                const peer = isWanted(identity, kind) ? peerOf(identity, group, kind) : null;

                return peer !== null && kind === 'video' ? newSubscription(peer.id) : false;
            },
        };

        facades.set(key, publication);

        return publication;
    };

    const currentTrack = (identity, kind) => {
        const group = lookAt(identity);

        if (!isWanted(identity, kind)) {
            return null;
        }

        return sdkTrackOf(peerOf(identity, group, kind), kind);
    };

    // A voice nobody may hear any more is silent at once - RealtimeKit keeps sending it for a while
    const silence = (identity, kind) => {
        if (kind !== 'audio') {
            return;
        }

        dropVoice(keyOf(identity, kind));
        (attached.get(keyOf(identity, kind)) ?? new Set()).forEach((element) => {
            element.muted = true;
        });
    };

    const play = (element) => {
        const result = element.play?.();
        const isAudio = element.tagName?.toLowerCase?.() === 'audio';

        if (result && typeof result.then === 'function') {
            result.then(() => {
                // Sound plays after all, by whatever tap: what was refused before plays now too. A muted element may
                // always play - it says nothing
                if (!isAudio || element.muted === true || !element.srcObject) {
                    return;
                }

                refusedAudio.delete(element);

                if (!canPlaybackAudio) {
                    canPlaybackAudio = true;
                    // Only those: one refused again is not asked without end
                    refusedAudio.forEach((refused) => play(refused));
                    emitRoom('audioPlaybackChanged', canPlaybackAudio);
                }
            }, () => {
                if (!isAudio || !element.srcObject) {
                    return;
                }

                refusedAudio.add(element);

                if (canPlaybackAudio) {
                    canPlaybackAudio = false;
                    emitRoom('audioPlaybackChanged', false);
                }
            });
        }
    };

    const fillElement = (identity, kind, element) => {
        const sdkTrack = currentTrack(identity, kind);
        const playing = element.srcObject?.getTracks?.()?.[0] ?? null;
        const key = keyOf(identity, kind);

        if (sdkTrack === null) {
            if (kind === 'audio') {
                dropVoice(key);
                element.muted = true;
            }

            return;
        }

        // In the page's context the element stays silent - still attached: a browser may hand a remote track's sound to
        // the context only while an element plays it
        const inContext = kind === 'audio' && playVoice(key, sdkTrack);

        if (kind === 'audio') {
            element.muted = inContext || volumes.get(key) === 0;

            if (volumes.has(key)) {
                element.volume = volumes.get(key);
            }
        }

        if (playing !== sdkTrack) {
            element.srcObject = new MediaStream([sdkTrack]);
            play(element);
        }
    };

    const attachElement = (identity, kind, element) => {
        const key = keyOf(identity, kind);

        if (!attached.has(key)) {
            attached.set(key, new Set());
        }

        attached.get(key).add(element);
        fillElement(identity, kind, element);
    };

    const detachElement = (identity, kind, element) => {
        const key = keyOf(identity, kind);
        attached.get(key)?.delete(element);
        refusedAudio.delete(element);

        if (kind === 'audio') {
            element.muted = true;

            if ((attached.get(key)?.size ?? 0) === 0) {
                dropVoice(key);
            }
        }

        element.srcObject = null;
    };

    // The layer of every camera whose size a page said sits with whichever peer of the person carries the camera now
    const followSizes = () => {
        for (const [identity, size] of sizes) {
            const group = lookAt(identity);
            const peer = isWanted(identity, 'video') ? peerOf(identity, group, 'video') : null;

            if (peer !== null) {
                sizedPeers.add(peer.id);
                wantLayer(peer.id, size);
            }
        }
    };

    const entries = () => {
        const list = [];
        // Who is muted among the hosts is for a host's page only (the stage's preview): a puzzler's or a spectator's page
        // never gets microphoneState, heard or not
        const asHost = parseIdentity(ownIdentity ?? meeting.self?.customParticipantId ?? '').kind === 'moderator';

        for (const [identity, peers] of peersByIdentity(peersNow())) {
            const published = { video: null, audio: null, screen: null };

            for (const kind of KINDS) {
                const peer = peerOf(identity, peers, kind);

                if (peer !== null && (kind === 'audio' ? mayHear(identity) : maySee(identity, kind))) {
                    published[kind] = publicationOf(identity, kind);
                }
            }

            const waiting = identity !== ownIdentity && mayShow(identity, 'video') ? waitingCamera(identity, peers) : null;
            const parsed = parseIdentity(identity);
            const micPeer = asHost && parsed.kind === 'moderator' ? pickPeer(peers, 'audio') : null;

            list.push({
                identity,
                name: '',
                ...parsed,
                // A host's microphone as their page publishes it - 'open', 'paused' (muted) or null (none) - also when this
                // page does not hear them: the other hosts see who is muted (venue-parts.md §3 "As built: two hosts")
                ...(asHost && parsed.kind === 'moderator' ? { microphoneState: micPeer === null ? null : publishedBy(micPeer).audio } : {}),
                camera: published.video,
                microphone: published.audio,
                screen: published.screen,
                participant: peers[peers.length - 1],
                // Unknown to `people` but on the lounge's list: its camera is shown all the same (live_session.js)
                ...(!isKnown(identity) && listedCamera(identity) ? { listed: true } : {}),
                // A camera the page would show, but no answer read since it is here speaks for it: the page reads again
                ...(waiting === null ? {} : { unvouchedSinceMs: waiting.sinceMs, unvouchedOwn: waiting.own, ...(waiting.unnamed === true ? { unvouchedUnnamed: true } : {}) }),
                // What somebody the page does not know yet would show or say: it asks for them by this (live_session.js)
                heldBack: isKnown(identity) ? null : {
                    camera: pickPeer(peers, 'video') !== null,
                    microphone: pickPeer(peers, 'audio') !== null && voiceAllowed(identity, voices),
                },
            });
        }

        return list.sort((a, b) => (a.identity < b.identity ? -1 : a.identity > b.identity ? 1 : 0));
    };

    // What RealtimeKit should send: per person and kind the peer that carries it, if the page wants it
    const applySubscriptions = async () => {
        noteCameras();
        // First: a new subscription is asked for in the right layer at once
        followSizes();

        const desired = new Map();
        const peers = peersNow();
        const joined = new Set(peers.map((peer) => peer.id));
        const identities = new Map();

        for (const [identity, group] of peersByIdentity(peers)) {
            group.forEach(({ id }) => identities.set(id, identity));

            for (const kind of KINDS) {
                if (!isWanted(identity, kind)) {
                    continue;
                }

                const peer = peerOf(identity, group, kind);

                if (peer !== null) {
                    desired.set(`${peer.id}|${kind}`, { peerId: peer.id, kind });
                }
            }
        }

        const toSubscribe = [...desired.entries()].filter(([key]) => !subscribed.has(key));
        const toDrop = [...subscribed].filter((key) => !desired.has(key));

        for (const key of toDrop) {
            subscribed.delete(key);
            const [peerId, kind] = key.split('|');

            if (joined.has(peerId)) {
                const keepScreen = kind === 'video' && desired.has(`${peerId}|screen`);

                try {
                    await meeting.participants.unsubscribe([peerId], keepScreen ? ['video'] : SDK_UNSUBSCRIBE_KINDS[kind]);

                    if (kind === 'video' && droppedAtOnce.has(keyOf(identities.get(peerId), kind))) {
                        await closeSubscription(peerId);
                    }
                } catch (e) {
                    // Gone meanwhile
                }
            }
        }

        for (const [key, { peerId, kind }] of toSubscribe) {
            subscribed.add(key);

            try {
                await meeting.participants.subscribe([peerId], SDK_KINDS[kind]);
            } catch (e) {
                subscribed.delete(key);
            }
        }
    };

    const refresh = () => {
        if (left) {
            return;
        }

        noteCameras();
        followSizes();

        for (const [key, elements] of attached) {
            const [identity, kind] = key.split('|');
            elements.forEach((element) => fillElement(identity, kind, element));
        }

        const list = entries();
        const signature = JSON.stringify(list.map((entry) => [
            entry.identity,
            isKnown(entry.identity),
            entry.heldBack,
            entry.camera !== null,
            entry.microphone !== null,
            entry.screen !== null,
            entry.microphoneState ?? null,
            entry.unvouchedSinceMs ?? null,
            ...KINDS.map((kind) => {
                const peer = peerOf(entry.identity, peersByIdentity(peersNow()).get(entry.identity) ?? [], kind);

                return [peer?.id ?? null, peer ? publishedBy(peer)[kind] : null, sdkTrackOf(peer, kind)?.id ?? null];
            }),
        ]));

        if (signature !== lastSignature) {
            lastSignature = signature;
            participantListeners.forEach((listener) => listener(list));
        }
    };

    const scheduleApply = () => {
        if (applying !== null) {
            applying.again = true;

            return;
        }

        applying = { again: false };
        Promise.resolve().then(async () => {
            try {
                do {
                    applying.again = false;
                    await applySubscriptions();
                    refresh();
                } while (applying.again && !left);
            } finally {
                applying = null;
            }
        });
    };

    const peersChanged = () => {
        scheduleApply();
        refresh();
    };

    const onSdk = (emitter, event, listener) => {
        if (typeof emitter?.on !== 'function') {
            return;
        }

        emitter.on(event, listener);
        sdkOffs.push(() => emitter.off?.(event, listener) ?? emitter.removeListener?.(event, listener));
    };

    const joined = meeting.participants?.joined;
    ['participantJoined', 'participantLeft', 'videoUpdate', 'audioUpdate', 'screenShareUpdate'].forEach((event) => onSdk(joined, event, peersChanged));

    const reportConnection = (state, reason = null) => connectionListeners.forEach((listener) => listener({ state, reason }));

    const clearGiveUp = () => {
        if (giveUpTimer !== null) {
            (win ?? globalThis).clearTimeout(giveUpTimer);
            giveUpTimer = null;
        }
    };

    onSdk(meeting.self, 'roomJoined', () => {
        clearGiveUp();
        subscribed.clear();
        const before = peerId;
        peerId = meeting.self?.id ?? before;

        // Nobody sees this connection's camera, and the page is about to join anew: its id is nobody's to show
        if (before !== null && peerId !== before && hasProduced) {
            reportConnection('disconnected', REJOIN_NEEDED);

            return;
        }

        joinedAtMs = now();
        // Never read before this: while it tries to come back `self.id` runs through ids that never join (measured)
        ownConnection = typeof meeting.self.id === 'string' && meeting.self.id !== '' ? meeting.self.id : null;
        reportConnection('connected');
        quality.joined();
        tellQuality(true);
        peersChanged();
    });

    // How good this page's own connection is (connection_quality.js) - what the host's page and the puzzler's bar show
    const quality = new ConnectionQuality({ now });
    let toldQuality = null;
    let qualityTimer = null;
    const tellQuality = (always = false) => {
        const value = quality.value();

        if (always || value !== toldQuality) {
            toldQuality = value;
            emitRoom('connectionQualityChanged', value, roomFacade.localParticipant);
        }

        // "poor" turns good by time alone (connection_quality.js RECOVER_MS) - a muted page may get no score to say so
        (win ?? globalThis).clearTimeout(qualityTimer);
        qualityTimer = value === 'poor' ? (win ?? globalThis).setTimeout(() => tellQuality(), QUALITY_RECHECK_MS) : null;
    };

    onSdk(meeting.self, 'mediaScoreUpdate', (event) => {
        quality.score(event?.isScreenshare === true ? 'screen' : String(event?.kind ?? ''), Number(event?.score));
        tellQuality();
    });
    onSdk(meeting.meta, 'poorConnection', () => {
        quality.poor();
        tellQuality();
    });
    onSdk(meeting.meta, 'socketConnectionUpdate', (event) => {
        quality.socketState(event?.state);
        tellQuality();
    });
    onSdk(meeting.meta, 'mediaConnectionUpdate', (event) => {
        quality.transport(event?.transport, event?.state);
        tellQuality();
    });

    onSdk(meeting.self, 'roomLeft', (event) => {
        const state = event?.state ?? null;

        // Not in the room: no id to tell of
        ownConnection = null;

        if (state === 'disconnected') {
            joinedAtMs = null;
            reportConnection('reconnecting');

            if (giveUpTimer === null) {
                giveUpTimer = (win ?? globalThis).setTimeout(() => {
                    giveUpTimer = null;
                    reportConnection('disconnected', null);
                }, reconnectGiveUpMs);
            }

            return;
        }

        clearGiveUp();

        if (state === 'left') {
            reportConnection('disconnected', CLIENT_INITIATED);
        } else if (state === 'kicked' || state === 'ended') {
            // A meeting that ended counts as a removal too: the hall then asks for a key again (RoomLink
            // rejoinAfterRemoval, with its waits) - nothing of ours ends a hall meeting on purpose
            reportConnection('disconnected', PARTICIPANT_REMOVED);
        } else {
            reportConnection('disconnected', null);
        }
    });

    // What peers publish changes without an event for the peers nobody subscribed to: looked at, and subscribed, again
    const pollTimer = (win ?? globalThis).setInterval?.(() => peersChanged(), PEERS_POLL_MS) ?? null;

    // ---- the page's own tracks

    const sdkEnable = async (source, clone) => {
        if (source === SOURCE_MICROPHONE) {
            await meeting.self.enableAudio(clone);

            return meeting.self.audioEnabled === true;
        }

        if (source === SOURCE_SCREEN_SHARE) {
            const devices = win?.navigator?.mediaDevices ?? globalThis.navigator?.mediaDevices;
            const had = devices ? Object.prototype.hasOwnProperty.call(devices, 'getDisplayMedia') : false;
            const own = devices?.getDisplayMedia;

            if (devices) {
                devices.getDisplayMedia = async () => new MediaStream([clone]);
            }

            try {
                await meeting.self.enableScreenShare();
            } finally {
                if (devices) {
                    if (had) {
                        devices.getDisplayMedia = own;
                    } else {
                        delete devices.getDisplayMedia;
                    }
                }
            }

            return meeting.self.screenShareEnabled === true;
        }

        await meeting.self.enableVideo(clone);

        return meeting.self.videoEnabled === true;
    };

    const sdkDisable = async (source) => {
        if (source === SOURCE_MICROPHONE) {
            await meeting.self.disableAudio();
        } else if (source === SOURCE_SCREEN_SHARE) {
            await meeting.self.disableScreenShare();
        } else {
            await meeting.self.disableVideo();
        }
    };

    const isOn = (source) => {
        if (source === SOURCE_MICROPHONE) {
            return meeting.self.audioEnabled === true;
        }

        return source === SOURCE_SCREEN_SHARE ? meeting.self.screenShareEnabled === true : meeting.self.videoEnabled === true;
    };

    // One change per source at a time: the SDK drops an enable that comes while another one runs
    const changes = new Map();
    const inOrder = (source, change) => {
        const run = (changes.get(source) ?? Promise.resolve()).then(change);
        changes.set(source, run.catch(() => {}));

        return run;
    };
    // Whose clone the SDK has, per source
    const owners = new Map();

    // Silent and dark at once, whatever the SDK does afterwards - the device is free for another lens
    const dropClone = (entry) => {
        const clone = entry.clone;
        entry.clone = null;

        if (clone !== null) {
            clone.enabled = false;
            clone.stop();
        }
    };

    // Mute, unpublish, the lens wanted elsewhere: the SDK is asked first, then the clone goes - all in this one tick, the
    // SDK stops the clone itself before it waits for anything. A clone silenced or stopped before would make the SDK's
    // disable…() do nothing at all (it reads "on" from the track), and nobody in the room would be told
    const letGo = (entry) => {
        if (entry.clone !== null && owners.get(entry.source) === entry && isOn(entry.source)) {
            entry.goingOff = sdkDisable(entry.source);
            entry.goingOff.catch(() => {});
        }

        dropClone(entry);
    };

    const refused = () => Object.assign(new Error('RealtimeKit refused the track'), { name: 'PublishRefused' });

    // The size the camera's clone is held to (limitCamera()) - null: as the page's track
    let cameraLimit = null;

    const limitClone = async (entry) => {
        const clone = entry.clone;

        if (clone === null || entry.source !== SOURCE_CAMERA || typeof clone.applyConstraints !== 'function') {
            return;
        }

        // The page's own size, taken before the first limit: a browser that shares the capture between a track and its
        // clone would report the limited size afterwards, and "back" would keep the next round's camera small
        if (entry.ownSize === undefined) {
            const own = entry.track.getSettings?.() ?? {};
            entry.ownSize = { width: own.width, height: own.height };
        }

        // The limit is said for a wide picture; a phone held upright films a tall one - the same limit, turned
        const tall = entry.ownSize.height > entry.ownSize.width;
        const size = cameraLimit === null
            ? entry.ownSize
            : { width: tall ? cameraLimit.height : cameraLimit.width, height: tall ? cameraLimit.width : cameraLimit.height };

        try {
            await clone.applyConstraints(cameraLimit === null
                ? { ...(Number.isFinite(size.width) ? { width: { ideal: size.width } } : {}), ...(Number.isFinite(size.height) ? { height: { ideal: size.height } } : {}) }
                : { width: { max: size.width }, height: { max: size.height } });
        } catch (e) {
            // The browser keeps the size it has - the camera still goes out, made smaller by the encoder (cameraLayers())
        }
    };

    // A smaller picture alone does not lower the bitrate, and the SDK keeps the encodings of its first camera
    const sizeLayers = async (entry) => {
        if (entry.clone === null || entry.source !== SOURCE_CAMERA) {
            return;
        }

        try {
            await sendLayers(entry.clone, cameraLayers(entry.clone.getSettings?.(), cameraLimit, puzzleCamera, middleSize));
        } catch (e) {
            // The sender is being replaced: told again with its next track
        }
    };

    const turnOn = (entry) => inOrder(entry.source, async () => {
        const { source } = entry;

        // Muted or let go before its turn came
        if (entry.off) {
            return;
        }

        if (left || entry.track.readyState === 'ended') {
            throw refused();
        }

        // Another track's, or left on by a failure: the SDK would ignore the new one and say it is on
        if (isOn(source)) {
            await sdkDisable(source);

            if (isOn(source)) {
                throw refused();
            }
        }

        owners.set(source, entry);
        hasProduced = true;
        const clone = unnamedTrack(entry.track.clone());
        entry.clone = clone;

        if (cameraLimit !== null) {
            await limitClone(entry);
        }

        // Before: a sender made for it; after: the one it was put into
        await sizeLayers(entry);

        try {
            if (!(await sdkEnable(source, clone))) {
                throw refused();
            }

            await sizeLayers(entry);
        } catch (e) {
            clone.enabled = false;
            clone.stop();

            if (entry.clone === clone) {
                entry.clone = null;
            }

            if (isOn(source)) {
                await sdkDisable(source).catch(() => {});
            }

            if (!isOn(source)) {
                owners.delete(source);
            }

            throw e;
        }
    });

    const turnOff = (entry) => inOrder(entry.source, async () => {
        if (owners.get(entry.source) !== entry) {
            return;
        }

        // letGo() asked already - else asked for even when the SDK says it is off (a clone stopped while being turned on)
        const asked = entry.goingOff ?? sdkDisable(entry.source);
        entry.goingOff = null;
        await asked;
        owners.delete(entry.source);
    });

    const published = new Map();

    const watchTrack = (entry) => {
        const { track } = entry;
        published.set(track, entry);
        // The page stopped its own track (unplugged, the browser took it): the clone goes too
        entry.onEnded = () => letGo(entry);
        track.addEventListener?.('ended', entry.onEnded);
        // camera.js is about to open a camera: the clone lets the lens go first
        entry.offRelease = onTrackRelease(track, () => {
            letGo(entry);

            return turnOff(entry);
        });
    };

    // Nothing of the track stays: published again, it starts from nothing
    const forget = (entry) => {
        if (published.get(entry.track) === entry) {
            published.delete(entry.track);
        }

        entry.track.removeEventListener?.('ended', entry.onEnded);
        entry.offRelease?.();
        letGo(entry);
    };

    const localPublication = (track, source) => {
        // `off`: the page wants it silent (mute) or gone - `muted` is what the page is told
        const entry = { track, source, clone: null, goingOff: null, muted: false, off: false, onEnded: null, offRelease: null, ready: null };

        entry.publication = {
            kind: track.kind,
            source,
            trackSid: `local|${source}`,
            track: { mediaStreamTrack: track, kind: track.kind },
            get isMuted() {
                return entry.muted;
            },
            async mute() {
                entry.off = true;
                entry.muted = true;
                letGo(entry);
                await turnOff(entry);
            },
            async unmute() {
                if (!entry.muted) {
                    return;
                }

                entry.off = false;
                entry.track.enabled = true;

                try {
                    await turnOn(entry);
                } catch (e) {
                    // Muted again while it was turning on: what was asked for
                    if (!entry.off) {
                        throw e;
                    }
                }

                // Muted again meanwhile: it stays muted
                if (!entry.off) {
                    entry.muted = false;
                }
            },
        };

        return entry;
    };

    const publish = (track, { source = track.kind === 'audio' ? SOURCE_MICROPHONE : SOURCE_CAMERA } = {}) => {
        if (published.has(track)) {
            return published.get(track).ready;
        }

        const entry = localPublication(track, source);
        watchTrack(entry);

        // Given silent (the console's push-to-talk): published and muted, the SDK hears of it with the first unmute() -
        // it refuses a silent track, and asked again it opens it
        if (source === SOURCE_MICROPHONE && track.enabled === false && !left && track.readyState !== 'ended') {
            entry.off = true;
            entry.muted = true;
            entry.ready = Promise.resolve(entry.publication);

            return entry.ready;
        }

        entry.ready = turnOn(entry).then(() => entry.publication, (e) => {
            forget(entry);

            throw e;
        });

        return entry.ready;
    };

    const unpublish = async (track) => {
        const entry = published.get(track);

        if (entry === undefined) {
            return;
        }

        entry.off = true;
        forget(entry);
        await turnOff(entry);
    };

    /**
     * Out of the room. The SDK's leave() turns the sources off itself and is refused ("Unsupported concurrent calls")
     * while we are still doing that - nothing was sent then, and the old connection stayed counted in the room for as long
     * as the page lived (measured 2026-12-19). So: our changes first, then the goodbye, refused = once more.
     */
    const sayGoodbye = async (pending = []) => {
        const pause = (ms) => new Promise((resolve) => {
            (win ?? globalThis).setTimeout(resolve, ms);
        });

        const waitsFor = [...pending, ...changes.values()];

        if (waitsFor.length > 0) {
            await Promise.race([Promise.allSettled(waitsFor), pause(LEAVE_WAITS_FOR_TRACKS_MS)]);
        }

        try {
            await meeting.leave?.();
        } catch (first) {
            await pause(LEAVE_AGAIN_MS);

            try {
                await meeting.leave?.();
            } catch (e) {
                // The room keeps counting this connection until the page goes - said, not an error of the page
                console.info('Live video: the room could not be left', e);
            }
        }
    };

    // The page goes: nothing can be awaited. Our clones stopped first - the SDK then has nothing to turn off, and its
    // goodbye goes out before the page is gone
    const onPageHide = () => {
        [...published.values()].forEach((entry) => dropClone(entry));

        try {
            meeting.leave?.()?.catch?.(() => {});
        } catch (e) {
            // Gone with the page
        }
    };

    win?.addEventListener?.('pagehide', onPageHide);

    const roomFacade = {
        on(event, listener) {
            if (!roomListeners.has(event)) {
                roomListeners.set(event, new Set());
            }

            roomListeners.get(event).add(listener);
        },
        off(event, listener) {
            roomListeners.get(event)?.delete(listener);
        },
        localParticipant: {
            get identity() {
                return ownIdentity ?? meeting.self?.customParticipantId ?? null;
            },
            // Read off what RealtimeKit tells (connection_quality.js) - `unknown` before it said anything
            get connectionQuality() {
                return quality.value();
            },
        },
        get canPlaybackAudio() {
            return canPlaybackAudio;
        },
        async startAudio() {
            canPlaybackAudio = true;

            for (const [key, elements] of attached) {
                if (key.endsWith('|audio')) {
                    elements.forEach((element) => play(element));
                }
            }

            emitRoom('audioPlaybackChanged', canPlaybackAudio);
        },
        // Everybody the page can see, itself included - hidden viewers are not counted (RealtimeKit hides them)
        get numParticipants() {
            return [...peersByIdentity(peersNow()).keys()].filter((identity) => !isHidden(identity)).length + 1;
        },
        get remoteParticipants() {
            return new Map(peersNow().map((peer) => [peer.id, peer]));
        },
        meeting,
    };

    try {
        await meeting.join();

        if (publishTrack !== null) {
            await publish(publishTrack, { source: SOURCE_CAMERA });
        }
    } catch (e) {
        sdkOffs.splice(0).forEach((off) => off());

        if (pollTimer !== null) {
            (win ?? globalThis).clearInterval(pollTimer);
        }

        win?.removeEventListener?.('pagehide', onPageHide);
        // Not waited for, not repeated: the link tries again only once it has this answer
        meeting.leave?.()?.catch?.(() => {});

        throw e;
    }

    peersChanged();

    // At once - RealtimeKit keeps delivering a voice for seconds after an unsubscribe
    const silenceTheUnheard = () => {
        for (const key of attached.keys()) {
            const [identity, kind] = key.split('|');

            if (kind === 'audio' && !mayHear(identity)) {
                silence(identity, kind);
            }
        }
    };

    return {
        room: roomFacade,
        provider: 'realtimekit',
        get identity() {
            return roomFacade.localParticipant.identity;
        },

        setVoices(list) {
            voices = Array.isArray(list) ? [...list] : [];
            silenceTheUnheard();
            peersChanged();
        },

        // The camera's clone at most this size ({width, height}), null: the page's own size again (the header)
        limitCamera(size) {
            const next = size !== null && typeof size === 'object' && Number.isFinite(size.width) && Number.isFinite(size.height)
                ? { width: size.width, height: size.height }
                : null;

            if (JSON.stringify(next) === JSON.stringify(cameraLimit)) {
                return Promise.resolve();
            }

            cameraLimit = next;
            const entry = owners.get(SOURCE_CAMERA);

            return entry === undefined ? Promise.resolve() : limitClone(entry).then(() => sizeLayers(entry));
        },

        // Whose camera may be seen (the lounge's `seen` and Puzzle wall) - null: everybody (every other page)
        setCameras(list) {
            cameras = Array.isArray(list) ? [...list] : null;
            peersChanged();
        },

        // isKnown() answers differently now
        peopleChanged() {
            silenceTheUnheard();
            peersChanged();
        },

        onParticipants(fn) {
            participantListeners.add(fn);
            fn(entries());

            return () => participantListeners.delete(fn);
        },

        onConnectionState(fn) {
            connectionListeners.add(fn);

            return () => connectionListeners.delete(fn);
        },

        ownConnection: () => ownConnection,

        attach(publication, element) {
            if (!publication || typeof publication.trackSid !== 'string' || publication.trackSid.startsWith('local|')) {
                return () => {};
            }

            const [identity, kind] = publication.trackSid.split('|');
            attachElement(identity, kind, element);

            return () => detachElement(identity, kind, element);
        },

        publish,
        unpublish,

        /**
         * The page opened its camera again: RealtimeKit ignores a second enableVideo(), so off and on with a clone of
         * the new track - watchers keep their subscription (2 ms, venue.md §2.1)
         */
        async replaceTrack(oldTrack, newTrack) {
            const entry = published.get(oldTrack);

            if (entry === undefined) {
                return publish(newTrack);
            }

            forget(entry);
            entry.track = newTrack;
            entry.publication.track = { mediaStreamTrack: newTrack, kind: newTrack.kind };
            watchTrack(entry);

            if (!entry.off) {
                try {
                    await turnOn(entry);
                } catch (e) {
                    // The page's next try publishes the new track from nothing
                    forget(entry);

                    throw e;
                }
            }

            return entry.publication;
        },

        async leave() {
            if (left) {
                return;
            }

            left = true;
            clearGiveUp();
            (win ?? globalThis).clearTimeout(qualityTimer);

            if (pollTimer !== null) {
                (win ?? globalThis).clearInterval(pollTimer);
            }

            const going = [...published.values()];
            going.forEach((entry) => {
                entry.off = true;
                forget(entry);
            });
            [...voiceNodes.keys()].forEach((key) => dropVoice(key));

            sizes.clear();
            sizedPeers.forEach((peerId) => forgetPeer(peerId));
            participantListeners.clear();

            await sayGoodbye(going.map((entry) => entry.goingOff));
            // Until here: a page closed meanwhile still says goodbye
            win?.removeEventListener?.('pagehide', onPageHide);
            // `roomLeft: left` was reported by the SDK before this - nothing listens any more
            connectionListeners.clear();
            sdkOffs.splice(0).forEach((off) => off());
        },
    };
}
