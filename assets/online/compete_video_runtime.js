/**
 * The participant page's live video at work (docs/features/online-competitions/README.md §5.12, contract phase-1b.md
 * stream VP) - what assets/online/compete_video.js decides, done in a live video room through live_session.js. Driven by
 * compete_video_page.js, in its chunk - loaded only when the round's video is on (the video SDK is another chunk
 * again, loaded when a room is joined).
 *
 * - The hall (`compete_api_video_token`, room `hall`): the camera device publishes its puzzle camera - the very
 *   MediaStreamTrack camera.js opened and the frame grabber reads; publishing never stops, reopens or reconfigures it
 *   (another lens or a reopened camera is the same publication with the new track). A second screen joins watching only.
 *   Nothing is received by itself (`autoSubscribe: false`): the moderators' microphones always (the host's voice), the
 *   other participants' cameras at the 180p layer while the strip shows them, the moderators' cameras on a second
 *   screen.
 * - The studio (room `studio`, a joined invitation - its token lives two minutes, so it is asked for right before the
 *   join): the hall is left first, then the studio is joined with the same camera and a microphone asked for at that
 *   moment; everything there is received. "Thank you" closes the connection (PARTICIPANT_REMOVED) - the page goes back
 *   to the hall.
 * - A connection that fails or drops is tried again with a growing wait (compete_video.js retryDelayMs()), never by a
 *   reload; a refusal of the server (video off, another device holds the link, the studio moved on) is not tried again
 *   until the page asks for something else. Nothing here can stop the page competing: every failure ends here.
 * - The host's voice plays through the page's own AudioContext (`roomOptions.webAudioMix`): unlocked by the "I'm ready"
 *   tap and the "Tap here once" banner like the beeps, and lowered around the beeps (compete_video.js voiceVolume()).
 *
 * No DOM at import: live_session.js joinRoom(), the token requests, the microphone, the elements, the timers and the
 * clock are injected - pinned by tests/online-compete-video-harness.mjs.
 */

import { joinRoom, keyOptions, SOURCE_CAMERA, SOURCE_MICROPHONE } from './live_session.js';
import { hostPerson, hostVoices, isCall, mayBeHeardIn, speakingHosts } from './host_voices.js';
import { isUnreachable } from './video_reach.js';
import { BACK_BY_ITSELF_MS } from './puzzler_away.js';
import { isMobileDevice } from './mobile_device.js';
import { streamAnalysers } from './lounge_sound.js';
import { flagOf } from './people.js';
import { pictureCounter, SLEPT_MS, StandingPicture } from './standing_picture.js';
import { VoiceActivity } from './voice_activity.js';
import { lostBetween, VoicesFirst } from './voices_first.js';
import { joinPublicRoom } from './stage_public_room.js';
import {
    CLIENT_INITIATED,
    hallPeople,
    PARTICIPANT_REMOVED,
    retryDelayMs,
    STABLE_MS,
    LOUNGE_NEW_TILES_PER_STEP,
    LOUNGE_TILE_STEP_MS,
    SPOTLIGHT_LAYER,
    STRIP_LAYER,
    STRIP_MAX,
} from './compete_video.js';

export const MICROPHONE_CONSTRAINTS = { echoCancellation: true, noiseSuppression: true, autoGainControl: true };

// A camera publication that failed is tried again after this long (not on every frame)
export const PUBLISH_RETRY_MS = 5000;
// A camera that goes out for the lounge only (F2, not the round's puzzle camera) is held to this size - 150 people's
// tiles, the server's top layer of a lounge camera needs no more (session.limitCamera(), RealtimeKit)
export const LOUNGE_CAMERA_SIZE = Object.freeze({ width: 640, height: 360 });
// Leaving a room is waited for this long at most before the next one is joined
export const LEAVE_WAIT_MS = 3000;
// The page shown again: its voice context resumes by itself within this (puzzler_away.js) - not "held back" meanwhile
export const AUDIO_RESUME_GRACE_MS = 1500;
// Nobody speaks yet and the voice context stands still for this long: the page asks for the tap now, not at the first word
export const AUDIO_STOPPED_MS = 1500;
// The stage's voices of an answer this old still play until the next one (voicesJustNow())
export const LAST_VOICES_MS = 45_000;
// A host of the live Stage missing from the video this long lost the connection (stageHosts()) - longer than a reload of theirs
export const HOST_LOST_MS = 6000;

// The lounge's tiles without a picture (watchPictures()): looked at this often, subscribed to again after this long without
// a frame - 6, 9 and 13.5 s, 20 s after the last try the name stands alone; a picture that lasted starts the count over
export const PICTURE_CHECK_MS = 1000;
export const NO_PICTURE_MS = 6000;
export const NO_PICTURE_GROWTH = 1.5;
export const NO_PICTURE_TRIES = 3;
export const PICTURE_LASTS_MS = 30_000;
// The large tile keeps its own order (standing_picture.js); its name stands alone after the same time in all
export const LARGE_NO_PICTURE_MS = Array.from({ length: NO_PICTURE_TRIES + 1 }, (_, i) => NO_PICTURE_MS * NO_PICTURE_GROWTH ** i).reduce((sum, ms) => sum + ms, 0);

const countedFrames = (element) => element?.getVideoPlaybackQuality?.()?.totalVideoFrames ?? 0;

/**
 * How many frames an element has shown - a number that moves while the picture does. Without the browser's count (or where
 * it stays 0 under a picture that is there) its clock
 */
export function framesOf(element) {
    const frames = countedFrames(element);

    return frames > 0 || !(element?.videoWidth > 0) ? frames : element.currentTime ?? 0;
}

// A browser sends a video without a box (a part of the page that is not shown) no new picture: nothing says that it stands still
const isDrawn = (element) => typeof element.getClientRects !== 'function' || element.getClientRects().length > 0;

// The events this module listens to on the room itself
const CONNECTION_QUALITY_CHANGED = 'connectionQualityChanged';
const AUDIO_PLAYBACK_CHANGED = 'audioPlaybackChanged';
// A lounge voice among the voices measured (followVoices()) - never mistaken for one of the stage
const LOUNGE_VOICE = 'lounge ';
// The line is looked at this often while pictures of others are wanted (voices_first.js)
export const LINE_CHECK_MS = 1000;

/**
 * A device's connection to one room of the round: the token of `compete_api_video_token`, joinRoom(), tried again
 * with a growing wait when it fails or drops. Never again by itself after a refusal of the server (`client` /
 * `forbidden` answers: video off, not the active device, the studio moved on, a dead link) or when the server removed
 * it (PARTICIPANT_REMOVED - "Thank you" in the studio).
 *
 * Statuses: connecting | connected | reconnecting (the SDK resuming by itself) | retrying (waiting for the next try) |
 * unreachable (retrying after UNREACHABLE_AFTER failures in a row, video_reach.js) | refused | ended | closed.
 */
export class RoomLink {
    /**
     * @param {object} options
     * @param {function(): Promise<object>} options.requestToken    compete_api.js videoToken() for this room and role
     * @param {function(object): Promise<object>} options.join      live_session.js joinRoom
     * @param {function(): object} options.joinOptions               joinRoom()'s options besides the key
     * @param {function(object): void} options.onSession
     * @param {function(object): void} [options.onLost]              the session is gone (before anything else)
     * @param {function(string): void} [options.onStatus]
     * @param {function(string): void} [options.onRefused]           the server's refusal code
     * @param {function(number): void} [options.onEnded]             removed by the server (the DisconnectReason)
     * @param {string[]} [options.retryOn]                           refusal codes tried again anyway (a claim on its way)
     * @param {boolean} [options.rejoinAfterRemoval]                 the hall: removed by a host = asked again (the key
     *                                                               endpoint decides - a ban is refused there); the studio
     *                                                               never ("Thank you" ends it)
     * @param {object} [options.timers]                              {set, clear}
     * @param {function(): number} [options.now]
     * @param {function(): number} [options.random]
     */
    constructor({
        requestToken,
        join,
        joinOptions = () => ({}),
        onSession,
        onLost = () => {},
        onStatus = () => {},
        onRefused = () => {},
        onEnded = () => {},
        retryOn = [],
        rejoinAfterRemoval = false,
        timers = { set: (task, ms) => setTimeout(task, ms), clear: (timer) => clearTimeout(timer) },
        now = () => Date.now(),
        random = Math.random,
    }) {
        this.requestToken = requestToken;
        this.join = join;
        this.joinOptions = joinOptions;
        this.onSession = onSession;
        this.onLost = onLost;
        this.onStatus = onStatus;
        this.onRefused = onRefused;
        this.onEnded = onEnded;
        this.retryOn = retryOn;
        this.rejoinAfterRemoval = rejoinAfterRemoval;
        this.timers = timers;
        this.now = now;
        this.random = random;

        this.status = 'connecting';
        this.session = null;
        this.connecting = false;
        this.closed = false;
        this.failures = 0;
        // Joins that failed since the last one that connected (the video server not reachable) - video_reach.js
        this.joinFailures = 0;
        this.timer = null;
        this.connectedAt = null;
        this.offs = [];
        this.deciding = false;
        this.disconnectReason = null;
    }

    setStatus(status) {
        if (this.status === status) {
            return;
        }

        this.status = status;

        try {
            this.onStatus(status);
        } catch (e) {
            // The page's listener must never break the link
        }
    }

    start() {
        this.connect();

        return this;
    }

    /**
     * "Try again" while the video server cannot be reached: at once (the failures stay - one more keeps it unreachable)
     */
    retryNow() {
        if (this.closed || this.connecting || this.session !== null) {
            return;
        }

        this.timers.clear(this.timer);
        this.timer = null;
        this.connect();
    }

    /** The browser says the network is back: a link waiting for its next try does not wait for it (up to half a minute) */
    networkIsBack() {
        if (this.timer !== null) {
            this.retryNow();
        }
    }

    async connect() {
        if (this.closed || this.connecting || this.session !== null) {
            return;
        }

        this.connecting = true;
        this.timers.clear(this.timer);
        this.timer = null;
        this.setStatus(this.failures === 0 ? 'connecting' : this.waitingStatus());

        let answer;

        try {
            answer = await this.requestToken();
        } catch (e) {
            answer = { kind: 'offline' };
        }

        if (this.closed) {
            this.connecting = false;

            return;
        }

        const key = answer?.kind === 'ok' ? keyOptions(answer.data) : null;

        if (key === null) {
            this.connecting = false;

            const code = typeof answer?.data?.error === 'string' ? answer.data.error : answer?.kind;

            if ((answer?.kind === 'client' || answer?.kind === 'forbidden') && !this.retryOn.includes(code)) {
                this.setStatus('refused');
                this.onRefused(code);
            } else {
                this.retry();
            }

            return;
        }

        let session;

        try {
            session = await this.join({ ...this.joinOptions(), ...key });
        } catch (e) {
            this.connecting = false;
            this.joinFailures += 1;

            if (!this.closed) {
                this.retry();
            }

            return;
        }

        this.connecting = false;

        if (this.closed) {
            session.leave().catch(() => {});

            return;
        }

        this.session = session;
        this.joinFailures = 0;
        this.connectedAt = this.now();
        this.offs.push(session.onConnectionState(({ state, reason }) => this.connectionChanged(state, reason)));
        this.setStatus('connected');

        try {
            this.onSession(session);
        } catch (e) {
            // The page's own part failed - the connection stays
        }
    }

    waitingStatus() {
        return isUnreachable(this.joinFailures) ? 'unreachable' : 'retrying';
    }

    retry() {
        this.failures += 1;
        this.setStatus(this.waitingStatus());
        this.timers.clear(this.timer);
        this.timer = this.timers.set(() => {
            this.timer = null;
            this.connect();
        }, retryDelayMs(this.failures, this.random));
    }

    connectionChanged(state, reason) {
        if (this.closed || this.session === null) {
            return;
        }

        if (state === 'reconnecting' || state === 'signalReconnecting') {
            this.setStatus('reconnecting');

            return;
        }

        if (state === 'connected') {
            this.setStatus('connected');

            return;
        }

        if (state !== 'disconnected') {
            return;
        }

        if (reason !== null && reason !== undefined) {
            this.disconnectReason = reason;
        }

        if (this.deciding) {
            return;
        }

        // The state and the reason may come one right after the other - decided once both are in
        this.deciding = true;
        Promise.resolve().then(() => {
            const why = this.disconnectReason;
            this.deciding = false;
            this.disconnectReason = null;

            if (this.closed || this.session === null) {
                return;
            }

            const heldMs = this.connectedAt === null ? 0 : this.now() - this.connectedAt;
            this.drop();

            if (why === PARTICIPANT_REMOVED) {
                this.setStatus('ended');
                this.onEnded(why);

                // The lounge's "Only take out" (venue-parts.md §4): back with a fresh key at once - the microphone waits
                // for a venue read after the join (ParticipantVideo speaksNow()); a ban is refused by the key endpoint
                if (this.rejoinAfterRemoval) {
                    this.retry();
                }
            } else if (why !== CLIENT_INITIATED) {
                if (heldMs >= STABLE_MS) {
                    this.failures = 0;
                }

                this.retry();
            }
        });
    }

    drop() {
        const session = this.session;

        if (session === null) {
            return;
        }

        this.offs.splice(0).forEach((off) => off());
        this.session = null;

        try {
            this.onLost(session);
        } catch (e) {
            // Let go anyway
        }

        session.leave().catch(() => {});
    }

    /**
     * Leaves the room for good - resolves once the room is left.
     */
    async close() {
        if (this.closed) {
            return;
        }

        this.closed = true;
        this.timers.clear(this.timer);
        this.timer = null;
        const session = this.session;
        this.offs.splice(0).forEach((off) => off());
        this.session = null;

        if (session !== null) {
            try {
                this.onLost(session);
            } catch (e) {
                // Let go anyway
            }

            // A dead network can hold the SDK's goodbye - the next room does not wait for it longer than this
            await Promise.race([
                session.leave().catch(() => {}),
                new Promise((resolve) => {
                    this.timers.set(resolve, LEAVE_WAIT_MS);
                }),
            ]);
        }

        this.setStatus('closed');
    }
}

function isLive(track) {
    return track !== null && track !== undefined && track.readyState !== 'ended';
}

/**
 * The page's video: one call of apply() with the plan of the moment (compete_controller.js asks compete_video.js),
 * and whatever it takes to get there happens here, in order, at most one change at a time per room.
 */
export class ParticipantVideo {
    /**
     * @param {object} options
     * @param {function(string, string): Promise<object>} options.requestToken  (room, role) → compete_api.js answer
     * @param {PeopleDirectory} options.people    who is who (people.js), for joinRoom()
     * @param {function(object): Promise<object>} [options.join]                 live_session.js joinRoom
     * @param {AudioContext|null} [options.audioContext]   the page's voice context (unlocked by its taps)
     * @param {function(): Promise<MediaStream>} [options.getMicrophone]
     * @param {{audio?: Element, strip?: Element, host?: Element, studio?: Element}} [options.containers]
     * @param {function(string): Element} [options.createElement]
     * @param {object} [options.timers]
     * @param {function(): number} [options.now]
     * @param {function(): number} [options.random]
     * @param {function(function()): *} [options.nextDraw]  calls when the browser draws the page next
     * @param {function(): void} [options.onChange]         something the page shows changed
     * @param {function(): void} [options.onOwnConnection]  this device's camera goes out into the hall: ownConnection() says as what
     * @param {function(): number} [options.serverNow]      the server's time, as the page knows it
     * @param {function(): boolean} [options.isPhone]       mobile_device.js - a page made hidden on a phone starts away
     * @param {function(object): void} [options.onStudio]   {type: connected | refused_studio {code} | left {reason}}
     */
    constructor({
        requestToken,
        people = null,
        join = joinRoom,
        audioContext = null,
        getMicrophone = () => globalThis.navigator.mediaDevices.getUserMedia({ audio: MICROPHONE_CONSTRAINTS, video: false }),
        containers = {},
        createElement = (tag) => globalThis.document.createElement(tag),
        timers = { set: (task, ms) => setTimeout(task, ms), clear: (timer) => clearTimeout(timer) },
        now = () => Date.now(),
        random = Math.random,
        isVisible = () => globalThis.document?.visibilityState !== 'hidden',
        nextDraw = (fn) => globalThis.requestAnimationFrame?.(fn),
        onChange = () => {},
        onStudio = () => {},
        onOwnConnection = () => {},
        serverNow = now,
        isPhone = () => isMobileDevice(),
        // Voices before pictures on a line that is too thin (voices_first.js, feature_flags.md "ONLINE_VOICES_FIRST")
        voicesFirst = false,
        // Who of the stage's hosts speaks (voice_activity.js) - measured in the page's own voice context, read at every
        // measure: the one a tap unlocked later (iOS) is the one measured in
        createVoiceActivity = (onSpeaking) => new VoiceActivity({
            createAnalysers: () => streamAnalysers({ context: () => this.audioContext }),
            timers: { set: timers.set, clear: timers.clear, now },
            onChange: onSpeaking,
        }),
    }) {
        this.requestToken = requestToken;
        this.createVoiceActivity = createVoiceActivity;
        this.voiceActivity = null;
        // The names behind the voices followed, and who was told to be speaking last (followStageVoices(), markSpeaking())
        this.voiceNames = new Map();
        this.toldSpeaking = '';
        // Who is told whose voice is loud (onVoices()); the lounge's voices are measured only while somebody asks for them
        this.voiceListeners = new Set();
        this.stageTalkers = new Set();
        this.loungeTalkers = [];
        this.toldTalkers = '';
        this.voicesFollowed = [[], [], []];
        // The stage's voices of the last answer (voicesJustNow()), and the hosts met here (stageHosts())
        this.lastVoices = null;
        this.hostNames = new Map();
        this.hostsMissingSinceMs = null;
        this.people = people;
        this.join = join;
        this.audioContext = audioContext;
        this.getMicrophone = getMicrophone;
        this.containers = containers;
        this.createElement = createElement;
        this.timers = timers;
        this.now = now;
        this.random = random;
        this.isVisible = isVisible;
        this.nextDraw = nextDraw;
        this.drawnAtMs = -Infinity;
        // One list for every large tile: closing and opening does not get around the limit (StandingPicture)
        this.subscribedAgainAt = [];
        this.onChange = onChange;
        this.studioStartsMuted = false;
        this.onStudio = onStudio;
        this.onOwnConnection = onOwnConnection;
        this.serverNow = serverNow;
        // Of the whole page, not of one connection: what the line did not carry twice is not asked for again by a reconnect
        this.voicesFirst = voicesFirst ? new VoicesFirst() : null;
        // The page hidden on a phone (pageAway()): every microphone stopped; the lounge's held after a long while away
        // until a tap. Made while the page is hidden (the video's chunk came late): away from the start
        this.away = !this.isVisible() && isPhone();
        this.loungeMicHeld = false;
        // Shown again: the voice context resumes by itself a moment later - no "Tap to hear" for that moment
        this.audioGraceUntilMs = 0;
        // Since when the voice context stands still (audioBlocked()), null = it runs
        this.audioStoppedAtMs = null;

        this.closed = false;
        this.plan = {
            hall: null,
            publish: false,
            // The key of the hall sends nothing (compete_video.js listeningPlan()): no camera, no microphone, whatever else the
            // plan says
            listen: false,
            camera: null,
            strip: false,
            hostVideo: false,
            studio: false,
            voiceVolume: 1,
            // "Sound off" (hosts_voice.js): the hosts, their calls and the guests of the stage are silent. While the stage's
            // picture shows here they are still received, at volume 0; without a picture not at all (receivesHosts())
            hostsSilenced: false,
            // The stage (venue-parts.md §3, stage_panel.js stage()): `{cameras, screen, live}` - hall identities, and whether its
            // hosts are heard (host_voices.js) - null = no stage
            stage: null,
            // The lounge (venue-parts.md §4, lounge()): the server's voices of the hall (null = not asked), whether this
            // page plays them ("Hear the talk") and whether the server opened this person's microphone
            voices: null,
            hear: false,
            speak: false,
            // When the venue read that said `speak` started (ms, the page's clock) - a microphone is published only for a
            // read that started after the hall was joined (speaksNow())
            speakAsOfMs: null,
            // The lounge's cameras (F2, lounge()): whose camera the session may report (null = not filtered - every page
            // but the lounge), whether the server shows this person's camera to the lounge (as of a venue read started at
            // cameraAsOfMs - published for it only after the hall's join, showsCameraNow()), and the tiles the lounge
            // shows now: [{key, identity, element, high}] - only these cameras are received, at the small layer, `high`
            // (the spotlight) at the top one
            cameras: null,
            // Which connection of each person is their lounge camera: identity → its id, null = not known (connectionOf())
            cameraConnections: null,
            // As of when `cameras` is true (the server built it then, at the latest) - the list speaks only for cameras that
            // were here by then (vouches())
            camerasAsOfMs: null,
            showCamera: false,
            cameraAsOfMs: null,
            loungeTiles: [],
        };
        // Where the stage's tiles stand (stage_panel.js) - its own element, never one of the page's containers
        this.stageContainer = null;
        // ... and the Live scene's puzzle cameras (null = none shown)
        this.stagePuzzleContainer = null;
        // The lounge panel's "the hall was joined" (lounge() onHallJoined): it reads the venue again
        this.loungeJoined = null;
        this.hall = this.emptyRoom(null);
        // The last room being left: the next one is joined after it (one video encoder per phone)
        this.leaving = Promise.resolve();
        this.studio = null;
    }

    emptyRoom(role) {
        return {
            role,
            listen: false,
            link: null,
            session: null,
            status: 'off',
            quality: 'unknown',
            published: null,
            // Since when a camera goes out without a gap (the server's time) - ownConnection()
            publishedSinceMs: null,
            busy: false,
            dirty: false,
            publishFailedAt: null,
            strip: false,
            volume: null,
            people: { moderators: [], cameras: [], allCameras: [], voices: [], unvouched: [] },
            tiles: new Map(),
            audio: new Map(),
            offs: [],
            // The lounge: the voices list sent to the session, the microphones subscribed for it, this page's own microphone
            voices: null,
            loungeMics: new Map(),
            mic: null,
            // The browser was asked for the microphone and has not answered yet; it is being unpublished and still captures
            micAsking: false,
            micClosing: false,
            micPublished: false,
            micBusy: false,
            micError: null,
            // When this room's session joined (this.now()) - a speak decided before it never publishes (speaksNow())
            joinedAtMs: null,
            // The lounge's cameras (F2): the list sent to setCameras(), the tiles attached (key → {element, publication,
            // detach}), the camera publications received for them (identity → publication), a staggered next step
            cameras: null,
            // The `camerasAsOfMs` the session was last asked about, and whether `people` was told of cameras that wait
            vouchedAsOfMs: null,
            toldWaiting: false,
            // The size limit sent to session.limitCamera() (LOUNGE_CAMERA_SIZE or null)
            cameraLimit: null,
            loungeTiles: new Map(),
            loungeCams: new Map(),
            // Voices first: whose camera may be received now (pictures()), the next look at the line, what was counted last
            pictures: null,
            madeSmall: new Set(),
            lineTimer: null,
            lineCounts: null,
            tileStepTimer: null,
            // The next look at the tiles' pictures (watchPictures())
            pictureTimer: null,
            // The current step of new lounge subscriptions: when it began, how many it took (a time window - every
            // subscription that lands re-runs the sync, so a count per call would let the next 4 in at once)
            tileStepAtMs: null,
            tileStepAdded: 0,
        };
    }

    changed() {
        if (this.closed) {
            return;
        }

        try {
            this.onChange();
        } catch (e) {
            // The page's listener must never break the video
        }
    }

    roomOptions() {
        return this.audioContext ? { webAudioMix: { audioContext: this.audioContext } } : {};
    }

    /**
     * The plan of the moment:
     * {hall: 'camera'|'screen'|null, publish, listen, camera: MediaStreamTrack|null, strip, hostVideo, studio,
     * voiceVolume} - cheap when nothing changed (the page calls it on every frame it draws).
     */
    apply(plan) {
        if (this.closed) {
            return;
        }

        const previous = this.plan;
        this.plan = { ...previous, ...plan };
        const next = this.plan;

        if (
            previous.hall === next.hall
            && previous.publish === next.publish
            && previous.listen === next.listen
            && previous.camera === next.camera
            && previous.holdCamera === next.holdCamera
            && previous.strip === next.strip
            && previous.hostVideo === next.hostVideo
            && previous.studio === next.studio
            && previous.voiceVolume === next.voiceVolume
            && previous.hostsSilenced === next.hostsSilenced
            && sameStage(previous.stage, next.stage)
            && sameList(previous.voices, next.voices)
            && previous.hear === next.hear
            && previous.speak === next.speak
            && previous.speakAsOfMs === next.speakAsOfMs
            && sameList(previous.cameras, next.cameras)
            && sameMap(previous.cameraConnections, next.cameraConnections)
            && previous.camerasAsOfMs === next.camerasAsOfMs
            && previous.showCamera === next.showCamera
            && previous.cameraAsOfMs === next.cameraAsOfMs
            && previous.loungeTiles === next.loungeTiles
            && previous.table === next.table
            && !this.publishRetryDue()
        ) {
            return;
        }

        if (next.studio && this.studio === null) {
            this.startStudio();
        } else if (!next.studio && this.studio !== null) {
            this.stopStudio();
        }

        const role = next.studio ? null : next.hall;

        // A table of the lounge (F3) takes the hall's place: the same role at another room is a room of its own. So is the hall
        // with another kind of key - Live video turned on or off, or the next round's other setting: a participant keeps what
        // it was made for, so the phone leaves and asks anew
        if (role !== this.hall.role || (role !== null && ((this.hall.table ?? null) !== tableOf(next) || this.hall.listen !== (next.listen === true)))) {
            this.closeHall();

            if (role !== null) {
                this.openHall(role);
            }
        }

        this.syncHall();
        this.syncStudio();
    }

    publishRetryDue() {
        const failedAt = this.hall.publishFailedAt ?? this.studio?.room.publishFailedAt ?? null;

        return failedAt !== null && this.now() - failedAt >= PUBLISH_RETRY_MS;
    }

    // ---- the hall

    openHall(role) {
        const hall = this.emptyRoom(role);
        // A lounge table (F3, plan.table) instead of the day's hall: its own key (only while the person sits there), never
        // asked again after a refusal or a removal - `not_at_table` is the end of it: the page goes back to the hall
        const table = tableOf(this.plan);
        hall.table = table;
        hall.listen = this.plan.listen === true;
        this.hall = hall;
        hall.status = 'connecting';
        hall.link = new RoomLink({
            requestToken: () => (table === null ? this.requestToken('hall', role) : this.requestToken('table', role, table)),
            // Right after "I'm ready" the server may not have stored the claim yet - asked again shortly
            retryOn: table === null ? ['not_active_device'] : [],
            rejoinAfterRemoval: table === null,
            onRefused: (code) => {
                if (table !== null && this.hall === hall) {
                    this.tableRefused?.(table, code);
                }
            },
            onEnded: () => {
                if (table !== null && this.hall === hall) {
                    this.tableRefused?.(table, 'ended');
                }
            },
            join: this.join,
            joinOptions: () => ({
                people: this.people,
                // Not for the lounge (F2): on RealtimeKit's day hall every camera of somebody still solving another round is
                // unknown to this viewer, and "soon" for each would mean quick reads from every lounge page. The lounge asks for
                // the cameras the server lists itself (lounge_panel.js people.missedId(), within 10-15 s)
                showsCameras: () => this.plan.strip && hall.people.cameras.length < STRIP_MAX,
                connectOptions: { autoSubscribe: false },
                // A camera that came since the answers the page holds were read is not shown by them (RealtimeKit)
                vouches: (camera) => this.vouches(camera),
                connectionOf: (identity) => this.connectionOf(identity),
                now: this.now,
                // The studio below sends a guest's camera with a host's bitrate: it may be broadcast
                puzzleCamera: true,
                roomOptions: this.roomOptions(),
            }),
            onSession: (session) => this.hallJoined(hall, session),
            onLost: () => this.hallLost(hall),
            onStatus: (status) => {
                hall.status = status;
                this.changed();
            },
            timers: this.timers,
            now: this.now,
            random: this.random,
        });
        this.leaving.then(() => {
            if (this.hall === hall && !this.closed) {
                hall.link.start();
            }
        });
    }

    closeHall() {
        const hall = this.hall;

        if (hall.role === null) {
            return;
        }

        this.hall = this.emptyRoom(null);
        // The lounge's microphone never outlives its room
        hall.mic?.stop?.();
        hall.mic = null;
        this.leaveRoom(hall.link);
        this.changed();
    }

    leaveRoom(link) {
        if (link === null) {
            return this.leaving;
        }

        const closing = link.close();
        this.leaving = Promise.all([this.leaving, closing]).then(() => undefined);

        return closing;
    }

    hallJoined(hall, session) {
        if (this.hall !== hall) {
            return;
        }

        hall.session = session;
        hall.joinedAtMs = this.now();
        hall.voices = null;
        hall.cameras = null;
        hall.cameraConnections = null;
        hall.vouchedAsOfMs = null;
        hall.cameraLimit = null;
        hall.offs.push(session.onParticipants((list) => {
            hall.people = hallPeople(list);
            this.syncHallSubscriptions(hall);
            this.changed();
        }));
        this.watchRoom(hall, session);
        // The public stage meeting beside the hall (stage_public_room.js, S's): nothing joins it yet
        const publicRoom = joinPublicRoom({ role: 'guest', hall: session });

        if (publicRoom !== null) {
            hall.offs.push(() => publicRoom.leave());
        }

        this.syncHall();
        this.changed();

        // The lounge reads the venue again: its microphone waits for that answer (speaksNow())
        try {
            this.loungeJoined?.();
        } catch (e) {
            // The panel's listener must never break the hall
        }
    }

    hallLost(hall) {
        this.letGo(hall);
        this.changed();
    }

    /**
     * Connection quality and the audio's playback - read off the room itself
     */
    watchRoom(room, session) {
        const lkRoom = session.room;

        if (!lkRoom || typeof lkRoom.on !== 'function') {
            return;
        }

        room.quality = lkRoom.localParticipant?.connectionQuality ?? 'unknown';
        const onQuality = (quality, participant) => {
            if (participant === lkRoom.localParticipant || participant?.identity === lkRoom.localParticipant?.identity) {
                room.quality = quality;
                this.changed();
            }
        };
        const onPlayback = () => this.changed();
        lkRoom.on(CONNECTION_QUALITY_CHANGED, onQuality);
        lkRoom.on(AUDIO_PLAYBACK_CHANGED, onPlayback);
        room.offs.push(() => {
            lkRoom.off?.(CONNECTION_QUALITY_CHANGED, onQuality);
            lkRoom.off?.(AUDIO_PLAYBACK_CHANGED, onPlayback);
        });
    }

    /**
     * The session went: its tiles, sounds and publications with it (the tracks stay the page's)
     */
    letGo(room) {
        room.offs.splice(0).forEach((off) => off());

        for (const tile of room.tiles.values()) {
            this.removeTile(tile);
        }

        for (const tile of room.audio.values()) {
            this.removeTile(tile);
        }

        room.tiles.clear();
        room.audio.clear();

        for (const tile of room.loungeTiles?.values?.() ?? []) {
            this.detachLoungeTile(tile);
        }

        room.loungeTiles?.clear?.();
        room.loungeCams?.clear?.();

        if (room.tileStepTimer !== null && room.tileStepTimer !== undefined) {
            this.timers.clear(room.tileStepTimer);
            room.tileStepTimer = null;
        }

        if (room.pictureTimer !== null && room.pictureTimer !== undefined) {
            this.timers.clear(room.pictureTimer);
            room.pictureTimer = null;
        }

        room.tileStepAtMs = null;
        room.tileStepAdded = 0;
        room.cameras = null;
        room.vouchedAsOfMs = null;
        room.toldWaiting = false;
        room.cameraLimit = null;
        room.session = null;
        room.published = null;
        room.publishedSinceMs = null;
        room.busy = false;
        room.dirty = false;
        room.volume = null;
        room.people = { moderators: [], cameras: [], allCameras: [], voices: [], unvouched: [] };
        room.voices = null;
        room.loungeMics.clear();
        room.mic?.stop?.();
        room.mic = null;
        room.micPublished = false;
        room.micBusy = false;
        room.joinedAtMs = null;
    }

    syncHall() {
        const hall = this.hall;
        const session = hall.session;

        if (session === null) {
            return;
        }

        // Who may be heard - the server's decision (LiveVideoVoices), handed to the session: it reports no microphone of
        // anybody else (realtimekit_session.js voiceAllowed())
        // ... and the stage's voices with them: a guest standing there is heard on every page that has the stage, with the
        // Lounge closed or never read (its list alone, or every host's like the key's - `h:*`)
        const stageVoices = this.stageVoices();
        const voices = Array.isArray(stageVoices) && (stageVoices.length > 0 || hall.voices !== null || Array.isArray(this.plan.voices))
            ? union(this.plan.voices ?? ['h:*'], stageVoices)
            : this.plan.voices;

        if (Array.isArray(voices) && !sameList(hall.voices, voices) && typeof session.setVoices === 'function') {
            hall.voices = [...voices];
            session.setVoices(hall.voices);
        }

        this.syncLoungeMicrophone(hall);

        // Whose camera may be seen (F2) - the lounge's list, with the stage's cameras (a guest the Lounge does not show any
        // more stands on the stage); null on every other page (not filtered)
        const cameras = Array.isArray(this.plan.cameras) ? union(this.plan.cameras, this.stageContainer === null ? [] : (this.plan.stage?.cameras ?? [])) : null;

        if (!sameList(hall.cameras, cameras) && typeof session.setCameras === 'function') {
            hall.cameras = cameras === null ? null : [...cameras];
            session.setCameras(hall.cameras);
        }

        // Another connection is somebody's camera now
        if (!sameMap(hall.cameraConnections, this.plan.cameraConnections)) {
            hall.cameraConnections = this.plan.cameraConnections;
            session.peopleChanged?.();
        }

        // A newer answer: what it speaks for may be shown now
        if (hall.vouchedAsOfMs !== this.plan.camerasAsOfMs) {
            hall.vouchedAsOfMs = this.plan.camerasAsOfMs;

            if (hall.people.unvouched.length > 0) {
                session.peopleChanged?.();
            }
        }

        // The strip opened: cameras nobody could see until now
        if (hall.strip !== this.plan.strip) {
            hall.strip = this.plan.strip;

            if (hall.strip) {
                session.lookAgain?.();
            }
        }

        // The round's puzzle camera (plan.publish), or the lounge's (F2: the server shows it, as of a read after the join)
        const camera = this.mayPublish(hall) && (this.plan.publish || this.showsCameraNow(hall)) && isLive(this.plan.camera) ? this.plan.camera : null;
        // Out for the lounge only: at most LOUNGE_CAMERA_SIZE; the round's own camera keeps its size
        const limit = camera !== null && !this.plan.publish ? LOUNGE_CAMERA_SIZE : null;

        if (hall.cameraLimit !== limit && typeof session.limitCamera === 'function') {
            hall.cameraLimit = limit;
            Promise.resolve(session.limitCamera(limit)).catch(() => {});
        }

        // Switch camera during the round (compete_controller.js switchCameraInRound()): while the other camera opens the
        // publication stays - its copy already let the old camera go (track_copies.js) - and the new track replaces the
        // old one in it (replaceTrack): the hosts' tile stays, the picture comes back with the new camera
        if (!(camera === null && this.plan.holdCamera === true && hall.published !== null)) {
            this.syncPublication(hall, camera);
        }

        this.syncHallSubscriptions(hall);
        this.syncVolume(hall);
    }

    /**
     * Brings the room's camera publication to `camera` (null: none): publish, the same publication with another
     * track, or unpublish - one change at a time, never stopping a track.
     */
    async syncPublication(room, camera) {
        const session = room.session;

        if (session === null) {
            return;
        }

        if (room.busy) {
            room.dirty = true;

            return;
        }

        if (camera === room.published) {
            room.publishFailedAt = null;

            return;
        }

        if (room.publishFailedAt !== null && this.now() - room.publishFailedAt < PUBLISH_RETRY_MS) {
            return;
        }

        room.busy = true;
        const before = room.published;

        try {
            if (camera === null) {
                await session.unpublish(before);
            } else if (before === null) {
                await session.publish(camera, { source: SOURCE_CAMERA });
            } else {
                await session.replaceTrack(before, camera);
            }

            if (room.session === session) {
                room.published = camera;
                room.publishFailedAt = null;
                room.publishedSinceMs = camera === null ? null : (before === null ? Math.round(this.serverNow()) : room.publishedSinceMs);

                if (room === this.hall && before === null && this.ownConnection() !== null) {
                    this.onOwnConnection();
                }
            }
        } catch (e) {
            // Refused, or the connection went meanwhile: again in a while (or with the next session)
            if (room.session === session) {
                room.publishFailedAt = this.now();
            }
        } finally {
            room.busy = false;
        }

        this.changed();

        // The plan may have moved on meanwhile (another lens, the end of the after window): brought there now
        if (room.dirty && room.session === session) {
            room.dirty = false;

            if (room === this.hall) {
                this.syncHall();
            } else if (room === this.studio?.room) {
                this.syncStudio();
            }
        }
    }

    /**
     * What the hall receives: the hosts' microphones this person hears (host_voices.js), their cameras on a second screen, the other
     * participants' cameras at the 180p layer while the strip shows them - nothing else.
     */
    syncHallSubscriptions(hall) {
        const session = hall.session;

        if (session === null) {
            return;
        }

        const wanted = new Set();
        // The lounge's tiles (F2): identity → tile - their cameras are never unsubscribed by the strip's rules below
        const loungeWanted = new Map((this.plan.loungeTiles ?? []).map((tile) => [tile.identity, tile]));

        hall.pictures = this.pictures(hall);

        const stage = this.plan.stage;
        const receives = this.receivesHosts();
        const voices = receives ? hostVoices(hall.people.moderators, this.stageVoices()) : new Map();

        for (const moderator of hall.people.moderators) {
            if (moderator.microphone && !voices.has(moderator)) {
                unsubscribe(moderator.microphone);
            } else if (moderator.microphone) {
                subscribe(moderator.microphone);
                const key = `${moderator.identity}:microphone`;
                wanted.add(key);
                this.ensureAudio(hall, key, moderator.microphone, session);
            }

            // On the stage: the host's camera and shared screen in the stage's own element
            if (moderator.camera && this.isOnStage(moderator.identity)) {
                subscribe(moderator.camera);
                sized(moderator.camera, SPOTLIGHT_LAYER);
                const key = `${moderator.identity}:stage-camera`;
                wanted.add(key);
                this.ensureTile(hall, key, moderator, moderator.camera, session, this.stageContainer);
            } else if (moderator.camera) {
                if (this.plan.hostVideo) {
                    const key = `${moderator.identity}:camera`;
                    const tile = hall.tiles.get(key);
                    const isMadeSmall = tile?.publication === moderator.camera && tile.picture?.standing?.size === 'small';
                    // Said every time: the session remembers the size of a person, also the small one of a tile that is gone
                    const layer = isMadeSmall ? STRIP_LAYER : SPOTLIGHT_LAYER;
                    this.receivePicture(hall, moderator.identity, moderator.camera, loungeWanted.has(moderator.identity) ? null : layer);
                    wanted.add(key);
                    this.ensureTile(hall, key, moderator, moderator.camera, session, this.containers.host);
                    this.watchHostPicture(hall.tiles.get(key), moderator.identity);
                } else if (!loungeWanted.has(moderator.identity)) {
                    unsubscribe(moderator.camera);
                }
            }

            if (moderator.screen && this.stageContainer !== null && stage?.screen === moderator.identity) {
                subscribe(moderator.screen);
                const key = `${moderator.identity}:stage-screen`;
                wanted.add(key);
                this.ensureTile(hall, key, moderator, moderator.screen, session, this.stageContainer);
            } else if (moderator.screen) {
                unsubscribe(moderator.screen);
            }
        }

        // People on the stage (venue-parts.md §3 "People on the stage"): a guest's camera in the stage's own element, as a
        // host's - only cameras the stage's answer lists (the server shows nobody solving, so a page that solves has no
        // stage and receives none of them)
        for (const person of hall.people.allCameras ?? []) {
            if (this.isOnStage(person.identity)) {
                subscribe(person.camera);
                sized(person.camera, SPOTLIGHT_LAYER);
                const key = `${person.identity}:stage-camera`;
                wanted.add(key);
                this.ensureTile(hall, key, person, person.camera, session, this.stageContainer);
            }
        }

        this.orderStageTiles(hall);

        // The strip: `people` speaks for a camera that came back only once read since (the lounge reads its venue itself)
        const waiting = this.plan.strip && this.plan.cameras === null ? hall.people.unvouched : [];

        if (waiting.length > 0 || hall.toldWaiting) {
            hall.toldWaiting = waiting.length > 0;
            this.people?.camerasBack?.(waiting);
        }

        for (const person of hall.people.cameras) {
            if (this.plan.strip) {
                this.receivePicture(hall, person.identity, person.camera, STRIP_LAYER);

                const key = `${person.identity}:camera`;
                wanted.add(key);
                this.ensureTile(hall, key, person, person.camera, session, this.containers.strip);
            } else if (!loungeWanted.has(person.identity) && !this.isStagePuzzle(person.identity) && !this.isOnStage(person.identity)) {
                unsubscribe(person.camera);
            }
        }

        // Off the strip while their camera still goes out (they solve another round now, people.js onStrip()): let go, not
        // only hidden
        for (const person of hall.people.allCameras ?? []) {
            if (!hall.people.cameras.includes(person) && !loungeWanted.has(person.identity) && !this.isStagePuzzle(person.identity) && !this.isOnStage(person.identity)) {
                unsubscribe(person.camera);
            }
        }

        this.syncLoungeTiles(hall, session, loungeWanted);
        this.syncStagePuzzles(hall, session, wanted, loungeWanted);

        // The lounge's voices (venue-parts.md §4): only while "Hear the talk" is on and the server lists them - the
        // session reports the microphone of nobody else
        const heard = new Set();
        const guests = [];
        const talkers = [];

        for (const person of hall.people.voices ?? []) {
            // A guest on the stage is heard with the stage, as its hosts - by the stage's own list (while solving too: no
            // picture needed), never by the lounge's switch. A server of before: on the stage on air
            const onAir = receives && this.isStageVoice(person.identity);
            const inLounge = this.plan.hear && Array.isArray(this.plan.voices) && mayBeHeardIn(person.identity, this.plan.voices);

            if (!onAir && !inLounge) {
                continue;
            }

            const key = `${person.identity}:microphone`;
            subscribe(person.microphone);
            wanted.add(key);
            heard.add(key);

            (onAir ? guests : talkers).push(person);
            hall.loungeMics.set(key, person.microphone);
            this.ensureAudio(hall, key, person.microphone, session);
        }

        // A voice taken off the list (or "Hear the talk" off): not received any more
        for (const [key, publication] of hall.loungeMics) {
            if (!heard.has(key)) {
                unsubscribe(publication);
                hall.loungeMics.delete(key);
            }
        }

        this.dropUnwanted(hall, wanted);

        for (const [key, tile] of hall.tiles) {
            tile.element.classList?.toggle('is-without-picture', hall.pictures.away.has(key.replace(/:camera$/, '')));
        }

        this.watchLine(hall);
        this.watchPictures(hall);
        this.followVoices(voices, guests, talkers);
        this.syncVolume(hall, true);
    }

    /**
     * The stage's cameras in the stage's order (stage_layout.js: the speaker first, a pair by their ids) - by CSS order,
     * never by moving a playing video: a tile made later (a camera off and on) takes its place, not the end
     */
    orderStageTiles(hall) {
        const order = this.plan.stage?.cameras ?? [];

        for (const [key, tile] of hall.tiles) {
            if (key.endsWith(':stage-camera') && tile.element?.style) {
                const at = order.indexOf(key.slice(0, -':stage-camera'.length));
                tile.element.style.order = at < 0 ? '' : String(at);
            }
        }
    }

    /**
     * Who of the hosts and guests heard speaks now (voice_activity.js, by the level of the voices this page receives
     * anyway): their tile's ring on the stage and the words "Ida is talking" (snapshot().talking). A host heard by their
     * call is marked on their stage tile (host_voices.js hostPerson()); the second of one host's two microphones or a muted
     * one is nobody speaking. Whether the person silenced them is another matter: the level is of the voice as it came, not
     * as it plays. Nothing is measured while nobody is received.
     *
     * `talkers` = the lounge's voices heard here: never a word of the stage's ("Ida is talking"), only for a listener that
     * asked for them (onVoices() `lounge`) - nobody measures them during a solve.
     */
    followVoices(voices, guests = [], talkers = []) {
        this.voicesFollowed = [voices, guests, talkers];
        const list = [];
        this.voiceNames = new Map();

        const add = (key, entry) => {
            const track = entry.microphone?.track?.mediaStreamTrack ?? null;

            if (track && entry.microphone.isMuted !== true) {
                list.push({ key, track });
                this.voiceNames.set(key, entry.name || '');
                this.hostNames.set(key, entry.name || '');
            }
        };

        for (const [entry, { silent }] of voices) {
            if (!silent) {
                add(hostPerson(entry.identity), entry);
            }
        }

        for (const guest of guests) {
            add(guest.identity, guest);
        }

        if ([...this.voiceListeners].some(({ lounge }) => lounge)) {
            for (const { identity, microphone } of talkers) {
                const track = microphone?.track?.mediaStreamTrack ?? null;

                if (track && microphone.isMuted !== true) {
                    list.push({ key: `${LOUNGE_VOICE}${identity}`, track });
                }
            }
        }

        if (list.length === 0 && this.voiceActivity === null) {
            return;
        }

        this.voiceActivity ??= this.createVoiceActivity(() => this.markSpeaking());
        this.voiceActivity.follow(list);
        this.markSpeaking();
    }

    markSpeaking() {
        const loud = [...(this.voiceActivity?.speaking() ?? [])];
        const speaking = new Set(loud.filter((key) => !key.startsWith(LOUNGE_VOICE)));

        for (const [key, tile] of this.hall.tiles) {
            if (key.endsWith(':stage-camera')) {
                tile.element?.classList?.toggle?.('is-speaking', speaking.has(key.slice(0, -':stage-camera'.length)));
            }
        }

        const now = [...speaking].sort().join(' ');
        const talkers = this.voicesFollowed[2].filter(({ identity }) => loud.includes(`${LOUNGE_VOICE}${identity}`));
        const all = JSON.stringify([now, talkers.map(({ identity }) => identity)]);

        if (all !== this.toldTalkers) {
            this.toldTalkers = all;
            this.stageTalkers = speaking;
            this.loungeTalkers = talkers.map(({ identity, id, name }) => ({ identity, id: id ?? null, name: name || '' }));
            this.voiceListeners.forEach((one) => this.tellVoices(one));
        }

        // The page's words follow (snapshot().talking)
        if (now !== this.toldSpeaking) {
            this.toldSpeaking = now;
            this.onChange();
        }
    }

    /**
     * Told at once and with every change whose voice is loud: `{stage: Set of video ids, lounge: [{identity, id, name}]}` -
     * the pills of the Stage's heard guests, the lounge's "Speaking:" line. `lounge: true` = the lounge's voices are
     * measured too while this listener is there. Returns the function that ends it.
     */
    onVoices(listener, { lounge = false } = {}) {
        const one = { listener, lounge };
        this.voiceListeners.add(one);
        this.tellVoices(one);

        if (lounge) {
            this.followVoices(...this.voicesFollowed);
        }

        return () => {
            if (this.voiceListeners.delete(one) && lounge && !this.closed) {
                this.followVoices(...this.voicesFollowed);
            }
        };
    }

    tellVoices({ listener }) {
        try {
            listener({ stage: this.stageTalkers, lounge: this.loungeTalkers });
        } catch (e) {
            // A panel's listener never breaks the video
        }
    }

    /**
     * Voices first: whose camera the strip, a second screen and the lounge would show, and who of them is let go while the
     * line is too thin. The stage is not among them: nobody on it is ever let go here
     *
     * @returns {{wanted: {large: boolean, small: number}, isLarge: 'none'|'small'|'large', large: Set<string>, away: Set<string>}}
     */
    pictures(hall) {
        const onStage = (identity) => this.isOnStage(identity) || this.isStagePuzzle(identity);
        const sending = new Set([...(hall.people.allCameras ?? []), ...hall.people.moderators].filter((entry) => entry.camera).map((entry) => entry.identity));
        const lounge = (this.plan.loungeTiles ?? []).filter((tile) => sending.has(tile.identity) && !onStage(tile.identity));
        const large = new Set([
            ...(this.plan.hostVideo ? hall.people.moderators.filter((entry) => entry.camera && !onStage(entry.identity)).map((entry) => entry.identity) : []),
            ...lounge.filter((tile) => tile.high).map((tile) => tile.identity),
        ]);
        // The lounge first: the person opened it
        const small = [...new Set([
            ...lounge.map((tile) => tile.identity),
            ...(this.plan.strip ? hall.people.cameras.map((person) => person.identity).filter((identity) => !onStage(identity)) : []),
        ])].filter((identity) => !large.has(identity));
        const wanted = { large: large.size > 0, small: small.length };
        const view = this.voicesFirst?.view(wanted) ?? { large: 'large', small: Infinity };

        return { wanted, isLarge: view.large, large, away: new Set([...(view.large === 'none' ? large : []), ...small.slice(view.small)]) };
    }

    /**
     * A camera for a tile, unless it is let go for the voices: then it stops coming at once, its tile shows the name
     *
     * @param {{width: number, height: number}|null} layer  null = no size said, as long as the line is good
     */
    receivePicture(hall, identity, publication, layer) {
        if (hall.pictures.away.has(identity)) {
            unsubscribe(publication, { atOnce: true });

            return;
        }

        subscribe(publication);

        if (hall.pictures.large.has(identity) && hall.pictures.isLarge === 'small') {
            sized(publication, STRIP_LAYER);
            hall.madeSmall.add(identity);
        } else if (layer !== null || hall.madeSmall.delete(identity)) {
            sized(publication, layer ?? SPOTLIGHT_LAYER);
        }
    }

    /**
     * Every second while pictures are wanted: do the voices still arrive whole (voices_first.js)
     */
    watchLine(hall) {
        const isWanted = () => hall.pictures.wanted.large || hall.pictures.wanted.small > 0;

        if (this.voicesFirst === null || hall.lineTimer !== null || !isWanted() || typeof hall.session?.received !== 'function') {
            return;
        }

        hall.lineTimer = this.timers.set(async () => {
            const isHere = () => this.hall === hall && hall.session !== null && !this.closed;
            const counts = isHere() && this.isVisible() && hall.status === 'connected' ? await hall.session.received().catch(() => null) : null;
            hall.lineTimer = null;

            if (!isHere()) {
                return;
            }

            const lost = counts === null || hall.lineCounts === null ? null : lostBetween(hall.lineCounts, counts);
            hall.lineCounts = counts;

            if (this.voicesFirst.second(lost, hall.pictures.wanted, this.now())) {
                this.syncHallSubscriptions(hall);
                this.changed();
            }

            this.watchLine(hall);
        }, LINE_CHECK_MS);
    }

    /**
     * The lounge's tiles (F2, venue-parts.md §4 "As built: F2"): exactly the cameras of the tiles the lounge shows now are
     * received - each at the small layer (STRIP_LAYER, 320 × 180, ≤ 150 kbit/s), the spotlight (`high`) at the top one -
     * and played in the tile's own element; every other camera received for the lounge before is let go at once. A page
     * turn subscribes at most LOUNGE_NEW_TILES_PER_STEP new cameras, the rest LOUNGE_TILE_STEP_MS later:
     * 16 at once would be a burst (venue.md §2.1 "Layers").
     */
    syncLoungeTiles(hall, session, loungeWanted) {
        const available = new Map();

        for (const entry of [...(hall.people.allCameras ?? []), ...hall.people.moderators]) {
            if (entry.camera) {
                available.set(entry.identity, entry.camera);
            }
        }

        const nowMs = this.now();

        if (hall.tileStepAtMs === null || nowMs - hall.tileStepAtMs >= LOUNGE_TILE_STEP_MS) {
            hall.tileStepAtMs = nowMs;
            hall.tileStepAdded = 0;
        }

        let waiting = false;
        const keep = new Set();

        for (const [identity, tile] of loungeWanted) {
            const publication = available.get(identity) ?? null;

            if (publication === null) {
                continue;
            }

            if (!hall.loungeCams.has(identity)) {
                if (hall.tileStepAdded >= LOUNGE_NEW_TILES_PER_STEP) {
                    waiting = true;

                    continue;
                }

                hall.tileStepAdded++;
            }

            this.receivePicture(hall, identity, publication, this.loungeLayer(hall, tile, publication));

            hall.loungeCams.set(identity, publication);
            keep.add(tile.key);
            this.ensureLoungeTile(hall, tile, publication, session);
        }

        for (const [key, attached] of hall.loungeTiles) {
            if (!keep.has(key)) {
                this.detachLoungeTile(attached);
                hall.loungeTiles.delete(key);
            }
        }

        for (const [identity, publication] of hall.loungeCams) {
            if (!loungeWanted.has(identity) || available.get(identity) !== publication) {
                hall.loungeCams.delete(identity);

                // Not the strip's, the stage's or a second screen's either - nobody here receives it any more
                if (!this.plan.strip && !this.isOnStage(identity) && !this.isStagePuzzle(identity) && !(this.plan.hostVideo && hall.people.moderators.some((moderator) => moderator.identity === identity))) {
                    unsubscribe(publication);
                }
            }
        }

        this.watchPictures(hall);

        if (waiting && hall.tileStepTimer === null) {
            // The rest when this step's window is over
            const waitMs = Math.max(0, hall.tileStepAtMs + LOUNGE_TILE_STEP_MS - nowMs);
            hall.tileStepTimer = this.timers.set(() => {
                hall.tileStepTimer = null;

                if (this.hall === hall && hall.session !== null) {
                    this.syncHallSubscriptions(hall);
                    this.changed();
                }
            }, waitMs);
        }
    }

    /** One camera, one layer: a host on the stage stays large, however small their tile here is */
    loungeLayer(hall, tile, publication) {
        if (this.isOnStage(tile.identity)) {
            return SPOTLIGHT_LAYER;
        }

        const attached = hall.loungeTiles.get(tile.key);
        const isMadeSmall = attached?.publication === publication && attached.standing?.size === 'small';

        return tile.high && !isMadeSmall ? SPOTLIGHT_LAYER : STRIP_LAYER;
    }

    /** The large tile's picture is watched apart - not the Stage's, and only where the browser tells every new picture */
    watchLargeTile(attached, tile, options = {}) {
        if (!tile.high || this.isOnStage(tile.identity) || attached.drawn === null) {
            attached.standing = null;
        } else if (attached.standing === null) {
            attached.standing = new StandingPicture(this.subscribedAgainAt, options);
            // Opened just now: the page is drawn
            this.drawnAtMs = this.now();
        }
    }

    ensureLoungeTile(hall, tile, publication, session) {
        const existing = hall.loungeTiles.get(tile.key);

        if (existing !== undefined && existing.publication === publication && existing.element === tile.element) {
            this.watchLargeTile(existing, tile);

            return;
        }

        if (existing !== undefined) {
            this.detachLoungeTile(existing);
        }

        let detach = () => {};

        try {
            detach = session.attach(publication, tile.element) ?? detach;
        } catch (e) {
            // Attached again with the next change
        }

        const attached = { ...this.countedPicture(tile.identity, tile.element, publication), detach };
        this.watchLargeTile(attached, tile);
        hall.loungeTiles.set(tile.key, attached);
    }

    /** A camera in its element, as watchPictures() looks at it */
    countedPicture(identity, element, publication) {
        return {
            identity,
            element,
            publication,
            // watchPictures(): the frames counted last, since when nothing moved, since when it moves, how often it was
            // subscribed to again, whether the page shows the name instead
            frames: framesOf(element),
            drawn: pictureCounter(element),
            drawnBefore: 0,
            stillSinceMs: this.now(),
            movingSinceMs: null,
            again: 0,
            withoutPicture: false,
            // watchLargeTile(): the pictures counted for it, by either count
            standing: null,
            shown: 0,
            counted: countedFrames(element),
        };
    }

    /**
     * A host's picture on a second screen: one that stands still is asked for again as the lounge's large tile is
     * (checkLargePicture()), silently - the tile stays as it is. The same picture on all of them (`onManyPages`): each asks
     * at a moment of its own, and goes on asking now and then - nobody may be there to open it anew
     */
    watchHostPicture(tile, identity) {
        if (tile !== undefined && tile.picture === undefined) {
            tile.picture = this.countedPicture(identity, tile.video, tile.publication);
            this.watchLargeTile(tile.picture, { identity, high: true }, { onManyPages: true, random: this.random });
        }
    }

    /**
     * A tile whose camera goes out but whose picture does not come (the walk of #1053: 6 of ~200 tiles stayed empty for
     * 36-261 s while others got the same person): subscribed to again after NO_PICTURE_MS without a frame, at most
     * NO_PICTURE_TRIES times with a growing wait, then the panel shows the name without a picture (loungeStatus()
     * `withoutPicture`) - until a frame comes. Nothing is counted while nobody could see one: the page hidden, the tile in a
     * part of the page that is not shown, the hall reconnecting, the camera paused by its person.
     */
    watchPictures(hall) {
        // Of the hosts only where the browser tells every new picture: without that nothing says that it stands still
        const hosts = () => [...hall.tiles.values()].map((tile) => tile.picture).filter((picture) => (picture?.standing ?? null) !== null);

        if (hall.pictureTimer !== null || (hall.loungeTiles.size === 0 && hosts().length === 0)) {
            return;
        }

        hall.pictureTimer = this.timers.set(() => {
            hall.pictureTimer = null;

            if (this.hall !== hall || hall.session === null) {
                return;
            }

            const watching = this.isVisible() && hall.status === 'connected';
            let told = false;

            for (const tile of hall.loungeTiles.values()) {
                told = this.checkPicture(hall, tile, watching && isDrawn(tile.element)) || told;
            }

            hosts().forEach((picture) => this.checkPicture(hall, picture, watching && isDrawn(picture.element)));

            if (hosts().length > 0 || [...hall.loungeTiles.values()].some((tile) => tile.standing !== null)) {
                this.nextDraw(() => {
                    this.drawnAtMs = this.now();
                });
            }

            this.watchPictures(hall);

            if (told) {
                this.changed();
            }
        }, PICTURE_CHECK_MS);
    }

    /** @returns {boolean} whether the panel shows it differently now */
    checkPicture(hall, tile, watching) {
        const nowMs = this.now();
        const frames = framesOf(tile.element);
        const drawn = tile.drawn?.count ?? 0;
        // Either count: WebKit's own one stands while the tile is scrolled out of sight (measured), the other one may stand
        // while a window covers the page
        const moved = (frames !== tile.frames && frames !== 0) || drawn !== tile.drawnBefore;
        const counted = countedFrames(tile.element);
        tile.shown += Math.max(0, drawn - tile.drawnBefore, counted - tile.counted);
        tile.counted = counted;
        tile.frames = frames;
        tile.drawnBefore = drawn;

        if (tile.standing !== null) {
            return this.checkLargePicture(hall, tile, moved, watching);
        }

        if (moved) {
            tile.stillSinceMs = nowMs;
            tile.movingSinceMs ??= nowMs;

            // One frame after every new subscription is no picture: the tries start over only when it lasts
            if (nowMs - tile.movingSinceMs >= PICTURE_LASTS_MS) {
                tile.again = 0;
            }

            const told = tile.withoutPicture;
            tile.withoutPicture = false;

            return told;
        }

        // Let go for the voices: nobody waits for a picture, and asking again would fill the line
        if (!watching || tile.publication.isMuted === true || tile.publication.isDesired === false) {
            tile.stillSinceMs = nowMs;

            return false;
        }

        if (tile.withoutPicture || nowMs - tile.stillSinceMs < NO_PICTURE_MS * NO_PICTURE_GROWTH ** tile.again) {
            return false;
        }

        tile.movingSinceMs = null;

        if (tile.again >= NO_PICTURE_TRIES) {
            tile.withoutPicture = true;

            return true;
        }

        tile.again++;
        tile.stillSinceMs = nowMs;
        this.askPictureAgain(tile);

        return false;
    }

    /**
     * The large tile (standing_picture.js): a picture that stands still is asked for small first - nothing blinks -, then
     * subscribed to again; large again after it moved for a while. The size goes through receivePicture(): the voices first
     *
     * @returns {boolean} whether the panel shows it differently now
     */
    checkLargePicture(hall, tile, moved, watching) {
        const nowMs = this.now();
        const told = tile.withoutPicture;
        const { standsMs, ask } = tile.standing.look({
            count: tile.shown,
            nowMs,
            watching: watching && nowMs - this.drawnAtMs <= SLEPT_MS && tile.publication.isMuted !== true && tile.publication.isDesired !== false,
        });
        // Small again (watchPictures()): counted from there
        tile.stillSinceMs = nowMs;
        tile.movingSinceMs = null;
        tile.again = 0;

        // Not by the name alone: one opened anew by a tap is asked for again. A host's has no tap
        if (ask === 'again' && (tile.standing.onManyPages || standsMs < LARGE_NO_PICTURE_MS)) {
            this.askPictureAgain(tile);
        } else if (ask === 'small' || ask === 'large') {
            this.receivePicture(hall, tile.identity, tile.publication, ask === 'small' ? STRIP_LAYER : SPOTLIGHT_LAYER);
        }

        if (standsMs === null ? moved : standsMs >= LARGE_NO_PICTURE_MS) {
            tile.withoutPicture = standsMs !== null;
        }

        return told !== tile.withoutPicture;
    }

    askPictureAgain(tile) {
        // A phone that saves power may not have started the element at all
        if (tile.element.paused === true) {
            tile.element.play?.()?.catch?.(() => {});
        }

        if (typeof tile.publication.resubscribe === 'function') {
            Promise.resolve(tile.publication.resubscribe()).catch(() => {});
        } else {
            unsubscribe(tile.publication);
            subscribe(tile.publication);
        }
    }

    // The tile's element is the panel's: only the track goes
    detachLoungeTile(attached) {
        attached.drawn?.stop();

        try {
            attached.detach?.();
        } catch (e) {
            // Gone already
        }
    }

    /**
     * Does what the server said speak for this camera (realtimekit_session.js `vouches`)? In the lounge - its tiles, the
     * spotlight, the Puzzle wall - only a venue answer built after the camera came; on the strip `people` read after a
     * camera came **back**. So a camera that went while it was listed and returned as something else (the round's puzzle
     * camera - the same connection, the same producer) is not shown by the old list.
     *
     * `named`: the server says which of their connections it is (connectionOf()), so it does not matter who else of theirs is
     * in the room. The Puzzle wall's cameras are nobody's lounge camera: no connection is named, and while two of one person
     * hold a camera neither is shown (`alone`).
     */
    vouches({ identity, sinceMs, returned, alone, named }) {
        if (this.plan.cameras === null) {
            return !returned || this.people?.vouchesForCamera?.(identity, sinceMs) !== false;
        }

        return (named || alone) && Number.isFinite(this.plan.camerasAsOfMs) && this.plan.camerasAsOfMs >= sinceMs;
    }

    /**
     * Which connection of this person their lounge camera is (realtimekit_session.js `connectionOf`): the one the device it
     * was turned on from reports. Two devices of one person carry one identity, and the other one may still send a camera -
     * also one our server can not reach any more. Outside the lounge `people` says it, for whoever's lounge camera this
     * viewer may see; undefined: it is no lounge camera (the strip's others, the Puzzle wall).
     *
     * `people` saying that none of somebody's connections is a camera (null: a round they solved in advance has not ended,
     * OnlinePeople) counts in the lounge too, the Puzzle wall included: RealtimeKit refuses no subscriber a camera.
     */
    connectionOf(identity) {
        const byPeople = this.people?.cameraConnectionOf?.(identity);

        if (this.plan.cameras === null) {
            return byPeople;
        }

        return this.plan.cameraConnections?.get(identity) ?? (byPeople === null || this.plan.cameraConnections?.has(identity) ? null : undefined);
    }

    /**
     * Under which connection this page's camera is in the hall: {id, sinceMs}, `sinceMs` = since when it goes out, by the
     * server's clock (this device's own may step back over a reload). Null while this page sends none - never the one of a
     * tab whose camera is busy or refused: the others would look for a camera there and show nobody -, while it is in the
     * studio, and when the provider gives no id.
     */
    ownConnection() {
        const id = this.hall.session?.ownConnection?.() ?? null;

        return id === null || this.hall.published === null || this.hall.publishedSinceMs === null ? null : { id, sinceMs: this.hall.publishedSinceMs };
    }

    /** The cameras the lounge lists that wait for an answer of their own: [{identity, sinceMs}] */
    camerasWaiting() {
        return this.hall.session === null || this.plan.cameras === null ? [] : this.hall.people.unvouched;
    }

    /** Whether anything of this device may go out into the hall at all: it holds the camera role, and its key can send */
    mayPublish(hall) {
        return hall.role === 'camera' && hall.listen !== true;
    }

    /**
     * Whether this device publishes its camera for the lounge now (F2): the server shows it (`showCamera`, from the venue
     * answer), this device holds the camera role, and the venue read that said so started after the hall was joined - a
     * rejoin starts without it, whatever the last answer said, until a fresh read (as speaksNow())
     */
    showsCameraNow(hall) {
        return (this.plan.showCamera
            && this.mayPublish(hall)
            && hall.joinedAtMs !== null
            && Number.isFinite(this.plan.cameraAsOfMs)
            && this.plan.cameraAsOfMs >= hall.joinedAtMs)
            // On the stage: out for it, whatever the lounge's switch (closed, or never opened on this page)
            || this.standsNow(hall);
    }

    /**
     * The lounge's own microphone: asked for and published only while the server opened this person's voice
     * (`speak`, from the venue answer) and only on the device that holds the camera role; unpublished and stopped at
     * once when it closes (a host's Mute, Mute everyone, Stop) - nothing of it stays open.
     */
    /**
     * Whether this device publishes the lounge's microphone now: the server opened the voice (`speak`), this device holds
     * the camera role, and the venue read that said so started after the hall was joined - a rejoin (after a take out, a
     * lost connection) starts unpublished, whatever the last answer said, until a fresh read (venue-parts.md §4)
     */
    speaksNow(hall) {
        return (this.plan.speak
            && this.mayPublish(hall)
            && hall.joinedAtMs !== null
            && Number.isFinite(this.plan.speakAsOfMs)
            && this.plan.speakAsOfMs >= hall.joinedAtMs)
            // On the stage: heard whatever the lounge says - unless they turned their own microphone off (muted)
            || (this.standsNow(hall) && this.plan.stage?.muted !== true);
    }

    /** The lounge's microphone open now: the server lets this person speak, the page is shown, not held after a long while away */
    loungeMicWanted(hall) {
        return this.speaksNow(hall) && !this.away && !this.loungeMicHeld;
    }

    async syncLoungeMicrophone(hall) {
        const session = hall.session;

        // The server closed the voice meanwhile: the next Microphone tap asks it again, nothing is held for it
        if (!this.plan.speak) {
            this.loungeMicHeld = false;
        }

        const wanted = this.loungeMicWanted(hall);

        if (session === null || hall.micBusy) {
            return;
        }

        if (!wanted) {
            if (hall.mic !== null) {
                const mic = hall.mic;
                hall.mic = null;
                hall.micBusy = true;
                hall.micClosing = mic.readyState !== 'ended';

                try {
                    if (hall.micPublished) {
                        await session.unpublish(mic);
                    }
                } catch (e) {
                    // The session went meanwhile
                }

                mic.stop?.();
                hall.micClosing = false;
                hall.micPublished = false;
                hall.micBusy = false;
                this.changed();

                // Wanted again while it was being unpublished (hidden and shown again quickly, the voice opened again)
                if (this.hall === hall && this.loungeMicWanted(hall)) {
                    this.syncLoungeMicrophone(hall);
                }
            }

            return;
        }

        if (hall.mic === null) {
            if (hall.micError !== null) {
                return;
            }

            hall.micBusy = true;
            hall.micAsking = true;

            try {
                const stream = await this.getMicrophone();
                const track = stream?.getAudioTracks?.()[0] ?? null;

                if (this.hall !== hall || !this.loungeMicWanted(hall)) {
                    track?.stop?.();
                } else {
                    hall.mic = track;
                }
            } catch (e) {
                hall.micError = typeof e?.name === 'string' ? e.name : 'Error';
            }

            hall.micAsking = false;
            hall.micBusy = false;
        }

        if (hall.mic !== null && !hall.micPublished && hall.session === session) {
            hall.micBusy = true;

            try {
                await session.publish(hall.mic, { source: SOURCE_MICROPHONE });
                hall.micPublished = true;
            } catch (e) {
                hall.micError = hall.micError ?? 'PublishError';
            }

            hall.micBusy = false;
        }

        this.changed();

        // The plan moved on meanwhile (closed again, the page hidden)
        if (this.hall === hall && this.loungeMicWanted(hall) !== (hall.mic !== null)) {
            this.syncLoungeMicrophone(hall);
        }
    }

    /**
     * The page hidden (`hidden`) or shown again after `awayMs` (puzzler_away.js): on a phone (`microphones`; a computer's
     * hidden tab keeps them) every open microphone of this page is stopped at once - the track, not a mute (nothing of
     * the pocket is heard, the phone may let the page sleep). Back
     * within BACK_BY_ITSELF_MS they open again by themselves as they were (the studio's muted stays muted); later -
     * iOS would ask again without a tap - one tap: the lounge's Microphone (resumeLoungeMicrophone()), the studio's
     * Unmute (toggleMicrophone()). What the server decided meanwhile (62 s without the page: the voice closed, the guest
     * ended) wins as ever.
     */
    pageAway(hidden, awayMs = 0, { microphones = true } = {}) {
        if (hidden === true) {
            // A computer's hidden tab keeps its microphone, as hosts' pages and calls do (Jan, 2026-12-22)
            if (this.away || !microphones) {
                return;
            }

            this.away = true;
            const hall = this.hall;

            if (hall.mic !== null) {
                // Stopped in this very task; unpublished by the sync (the page may sleep before an await comes back)
                hall.mic.stop?.();
                this.loungeMicHeld = true;
                this.syncLoungeMicrophone(hall);
            }

            this.stopStudioMicrophone();
            this.changed();

            return;
        }

        // Every platform: the voice context resumes by itself a moment later
        this.audioGraceUntilMs = this.now() + AUDIO_RESUME_GRACE_MS;

        if (!this.away) {
            this.changed();

            return;
        }

        this.away = false;

        if (Number.isFinite(awayMs) && awayMs <= BACK_BY_ITSELF_MS) {
            this.loungeMicHeld = false;

            if (this.studio !== null && this.studio.micHeld) {
                this.studio.micHeld = false;
                this.askStudioMicrophone(this.studio);
            }
        } else if (this.studio?.micHeld === true) {
            // Muted on air until the tap: the hosts see a muted guest, never one who seems to talk
            this.studio.micMuted = true;
        }

        this.syncLoungeMicrophone(this.hall);
        this.changed();
    }

    /** The lounge's Microphone tapped while it is held after a long while away - inside the tap (the browser may ask) */
    resumeLoungeMicrophone() {
        this.loungeMicHeld = false;
        this.hall.micError = null;
        this.syncLoungeMicrophone(this.hall);
    }

    /** A microphone of this page captures now, until its track is stopped, or is being asked for (the audio session, puzzler_away.js) */
    microphoneOpen() {
        return this.hall.mic !== null || this.hall.micAsking || this.hall.micClosing || (this.studio?.mic ?? null) !== null || this.studio?.asking === true;
    }

    /**
     * The lounge's part of the plan (venue-parts.md §4, lounge_panel.js): `voices` the server's list of who may be heard
     * in the hall, `hear` whether this page plays them, `speak` whether the server opened this person's microphone.
     */
    lounge({
        voices = null,
        hear = false,
        speak = false,
        speakAsOfMs = null,
        onHallJoined = null,
        cameras = null,
        cameraConnections = null,
        camerasAsOfMs = null,
        showCamera = false,
        cameraAsOfMs = null,
        tiles = [],
        // F3: the lounge table this person sits at (its id) - the video is there instead of the hall; `onTableRefused` when
        // its key was refused or the room ended them (the page reads the venue and goes back to the hall)
        table = null,
        onTableRefused = null,
    } = {}) {
        this.loungeJoined = typeof onHallJoined === 'function' ? onHallJoined : null;
        this.tableRefused = typeof onTableRefused === 'function' ? onTableRefused : null;
        const loungeTiles = Array.isArray(tiles) ? tiles.filter((tile) => typeof tile?.identity === 'string' && tile.element) : [];
        this.apply({
            voices: Array.isArray(voices) ? [...voices] : null,
            hear: hear === true,
            speak: speak === true,
            speakAsOfMs: speak === true && Number.isFinite(speakAsOfMs) ? speakAsOfMs : null,
            cameras: Array.isArray(cameras) ? [...cameras] : null,
            cameraConnections: cameraConnections instanceof Map ? cameraConnections : null,
            camerasAsOfMs: Array.isArray(cameras) && Number.isFinite(camerasAsOfMs) ? camerasAsOfMs : null,
            showCamera: showCamera === true,
            cameraAsOfMs: showCamera === true && Number.isFinite(cameraAsOfMs) ? cameraAsOfMs : null,
            // The same tiles again keep the same plan (apply() compares by reference)
            loungeTiles: sameTiles(this.plan.loungeTiles, loungeTiles) ? this.plan.loungeTiles : loungeTiles,
            table: typeof table === 'string' && table !== '' ? table : null,
        });
    }

    /**
     * The cameras of the hall the lounge may draw now (F2): the session reports only those the lounge's list lets be seen
     * (setCameras()) and only people our server names - `{identity, kind: 'participant'|'moderator', id, name, country,
     * avatar}`
     */
    loungeCameras() {
        if (this.hall.session === null) {
            return [];
        }

        return [...(this.hall.people.allCameras ?? []), ...this.hall.people.moderators.filter((moderator) => moderator.camera)]
            .map((entry) => ({
                identity: entry.identity,
                kind: entry.kind,
                id: entry.id ?? null,
                name: entry.name ?? '',
                country: entry.country ?? null,
                avatar: entry.avatar ?? null,
            }));
    }

    /** What the lounge panel shows of the video: in the hall, the own microphone, a refused one */
    loungeStatus() {
        return {
            inHall: this.hall.role !== null && this.hall.session !== null,
            // F3: this device has a part in the room (hall or table) - joining it may only take a moment. Without one (a
            // second screen, not ready) the video never comes here: a table is a chat
            videoRole: this.hall.role !== null,
            // video_reach.js: the server could not be reached UNREACHABLE_AFTER times in a row
            unreachable: this.hall.status === 'unreachable',
            micOn: this.hall.micPublished,
            // Stopped while the page was away a long while, the server still lets them speak: one tap opens it again
            micHeld: this.loungeMicHeld && this.plan.speak === true,
            micError: this.hall.micError,
            // F2: the camera goes out now (the round's or the lounge's), this device may show it to the lounge (it holds the
            // camera in the hall), and the lounge's is on
            publishing: this.hall.published !== null,
            canShowCamera: this.mayPublish(this.hall) && this.hall.session !== null,
            // F3: the round's camera goes out (Get ready between rounds): no table room meanwhile - the table is a chat
            roundCamera: this.plan.publish === true,
            // F3: hosts in the table's room now - "A moderator is here" also before the venue says so
            tableModerators: this.hall.table !== null && this.hall.session !== null ? this.hall.people.moderators.length : 0,
            cameraShown: this.showsCameraNow(this.hall) && this.hall.published !== null,
            // Whose picture did not come (watchPictures()): their tiles show the name alone
            // ... and who is let go for the voices (pictures())
            withoutPicture: [...this.hall.loungeTiles.values()].filter((tile) => tile.withoutPicture || this.hall.pictures?.away.has(tile.identity)).map((tile) => tile.identity),
            picturesAway: (this.hall.pictures?.away.size ?? 0) > 0,
            hearing: this.hall.loungeMics.size,
            audioBlocked: this.audioBlocked(),
        };
    }

    /** "Try again" after a refused microphone */
    retryLoungeMicrophone() {
        this.hall.micError = null;
        this.syncLoungeMicrophone(this.hall);
    }

    syncVolume(hall, force = false) {
        const volume = this.plan.hostsSilenced === true ? 0 : this.plan.voiceVolume;

        if (!force && hall.volume === volume) {
            return;
        }

        hall.volume = volume;

        const play = (publication, at) => {
            try {
                publication.track?.setVolume?.(at);
            } catch (e) {
                // Not playing yet - set again when it does
            }
        };

        for (const [moderator, { silent }] of hostVoices(hall.people.moderators, this.stageVoices())) {
            play(moderator.microphone, silent ? 0 : volume);
        }

        // Everybody else heard: a guest on the stage goes with its hosts, a voice of the lounge plays as it is
        for (const person of hall.people.voices ?? []) {
            if (hall.loungeMics.has(`${person.identity}:microphone`)) {
                play(person.microphone, this.isStageVoice(person.identity) ? volume : 1);
            }
        }
    }

    /** Whether the hosts' voices are received here at all: silenced without a picture they would only cost data */
    receivesHosts() {
        return this.plan.hostsSilenced !== true || this.stageContainer !== null;
    }

    /** Whether somebody who is no host is heard with the stage: the server lists them among its voices */
    isStageVoice(identity) {
        const voices = this.stageVoices();

        return Array.isArray(voices) ? voices.includes(identity) : voices === true && this.isOnStage(identity);
    }

    /**
     * The stage's voices a moment ago - the lobby's stage is gone at the countdown and the solve's own read is on its way
     * (lounge_talk_panel.js): the host counting down is not cut off for that second. Null once the server said off air.
     */
    voicesJustNow() {
        return this.lastVoices !== null && this.now() - this.lastVoices.atMs <= LAST_VOICES_MS ? this.lastVoices.voices : null;
    }

    /** The names of whoever may be talking by the server's last answer, and of the hosts calling; null = not live, or no list */
    listedVoices() {
        const voices = this.stageVoices();

        if (!Array.isArray(voices)) {
            return null;
        }

        const calling = this.hall.people.moderators.filter((entry) => isCall(entry.identity)).map((entry) => entry.identity);

        return [...voices, ...calling].map((identity) => this.hostNames.get(hostPerson(identity)) ?? '');
    }

    /** What is known of the Stage's hosts being in this hall: `present` one of them is, `lost` = everybody fell out ('' = no name) */
    stageHosts() {
        const voices = this.stageVoices();
        const wanted = Array.isArray(voices) ? voices.filter((identity) => identity.startsWith('h:')) : [];
        const here = new Map(this.hall.people.moderators.map((entry) => [hostPerson(entry.identity), entry.name || '']));

        for (const [person, name] of here) {
            this.hostNames.set(person, name);
        }

        const present = wanted.some((identity) => here.has(hostPerson(identity)));

        if (wanted.length === 0 || present || this.hall.status !== 'connected') {
            this.hostsMissingSinceMs = null;

            return { present, lost: null };
        }

        this.hostsMissingSinceMs ??= this.now();

        // A reload, a page change of theirs, the hall just joined: back in a moment
        if (this.now() - this.hostsMissingSinceMs < HOST_LOST_MS) {
            return { present, lost: null };
        }

        return { present, lost: this.hostNames.get(hostPerson(wanted[0])) ?? '' };
    }

    // ---- the studio

    /**
     * The stage (venue-parts.md §3, stage_panel.js): the hosts' cameras and the shared screen it shows - hall identities -
     * as tiles in `container` (the tile's `data-tile` says whose), and `live` = the server says it is on air for this person:
     * only then its voices are heard - `voices`, the answer's list of the hosts and guests on it (host_voices.js; a guest's
     * microphone with the Lounge closed too, the session told it). Without a container (solving): the
     * voices alone. `standing` (as of a read started at `standingAsOfMs`): this person stands on it - the camera device
     * publishes camera and microphone for it (standsNow()). Tiles of a container left are dropped. Called with nothing:
     * the stage is gone from this page.
     */
    stage({ cameras = [], screen = null, live = false, container = null, puzzles = [], puzzleContainer = null, voices = null, standing = false, standingAsOfMs = null, muted = false } = {}) {
        // The Live scene's puzzle cameras (venue-parts.md §3 "As built: Live"): only with both boxes - a page without the
        // stage (solving) receives none
        const puzzlesBox = container === null ? null : puzzleContainer;
        const stands = container !== null && standing === true && Number.isFinite(standingAsOfMs);
        const next = container === null && live !== true ? null : {
            cameras: container === null ? [] : cameras.filter((identity) => typeof identity === 'string'),
            screen: container !== null && typeof screen === 'string' ? screen : null,
            live: live === true,
            puzzles: puzzlesBox === null || !Array.isArray(puzzles) ? [] : puzzles.filter((identity) => typeof identity === 'string'),
            // The stage's voices (the answer's `voices`, venue-parts.md §3 "As built: A - Stage"): the only stage
            // microphones played - hosts and guests alike, whatever the lounge says. null = a server of before: every host
            voices: live === true && Array.isArray(voices) ? voices.filter((identity) => typeof identity === 'string') : null,
            // This person stands on the stage (as of a read started at standingAsOfMs): their camera and microphone go
            // out for it, with the Lounge closed too (standsNow())
            standing: stands,
            standingAsOfMs: stands ? standingAsOfMs : null,
            // Standing with their own microphone off (the answer's `me.muted`, StageGuests): the camera alone goes out
            muted: stands && muted === true,
        };

        if (next?.live === true && next.voices !== null) {
            this.lastVoices = { voices: next.voices, atMs: this.now() };
        } else if (container !== null || Array.isArray(voices)) {
            // An answer: off air. A panel that only leaves says nothing about it
            this.lastVoices = null;
        }

        const moved = container !== this.stageContainer;
        const puzzlesMoved = puzzlesBox !== this.stagePuzzleContainer;

        if (moved || puzzlesMoved) {
            for (const [key, tile] of this.hall.tiles) {
                if ((moved && (key.endsWith(':stage-camera') || key.endsWith(':stage-screen'))) || (puzzlesMoved && key.endsWith(':stage-puzzle'))) {
                    this.removeTile(tile);
                    this.hall.tiles.delete(key);
                }
            }

            this.stageContainer = container;
            this.stagePuzzleContainer = puzzlesBox;
        }

        this.apply({ stage: next });

        // A box left or taken: what is received follows at once, even when the plan reads the same (the stage gone)
        if (moved || puzzlesMoved) {
            this.syncHall();
        }
    }

    /**
     * Whose stage microphones are played (host_voices.js): the answer's `voices` while the stage is live, every host for
     * an answer without them (a server of before), nobody off air or before the first answer
     */
    stageVoices() {
        const stage = this.plan.stage;

        if (stage?.live !== true) {
            return false;
        }

        return Array.isArray(stage.voices) ? stage.voices : true;
    }

    /**
     * Whether this device goes out for the stage now: the person stands on it, this device holds the camera role, and the
     * stage read that said so started after the hall was joined (as speaksNow())
     */
    standsNow(hall) {
        return this.plan.stage?.standing === true
            && this.mayPublish(hall)
            && hall.joinedAtMs !== null
            && Number.isFinite(this.plan.stage.standingAsOfMs)
            && this.plan.stage.standingAsOfMs >= hall.joinedAtMs;
    }

    /** Does the stage show this camera now - a host's, or a guest's (People on the stage)? */
    isOnStage(identity) {
        return this.stageContainer !== null && this.plan.stage?.cameras.includes(identity) === true;
    }

    /** Does the stage's Live scene show this puzzle camera now? */
    isStagePuzzle(identity) {
        return this.stagePuzzleContainer !== null && this.plan.stage?.puzzles?.includes(identity) === true;
    }

    /**
     * The Live scene's puzzle cameras: exactly those it shows, at the small layer (STRIP_LAYER - the lounge's spotlight
     * keeps its large one), in the stage's own puzzle box, a few new ones a step like the lounge's tiles (one window shared
     * with them, so the two together never burst)
     */
    syncStagePuzzles(hall, session, wanted, loungeWanted) {
        const identities = this.stagePuzzleContainer === null ? [] : (this.plan.stage?.puzzles ?? []);

        if (identities.length === 0) {
            return;
        }

        const available = new Map((hall.people.allCameras ?? []).filter((person) => person.camera).map((person) => [person.identity, person]));
        const nowMs = this.now();
        let waiting = false;

        if (hall.tileStepAtMs === null || nowMs - hall.tileStepAtMs >= LOUNGE_TILE_STEP_MS) {
            hall.tileStepAtMs = nowMs;
            hall.tileStepAdded = 0;
        }

        for (const identity of identities) {
            const person = available.get(identity) ?? null;

            if (person === null) {
                continue;
            }

            const key = `${identity}:stage-puzzle`;

            if (hall.tiles.get(key)?.publication !== person.camera) {
                if (hall.tileStepAdded >= LOUNGE_NEW_TILES_PER_STEP) {
                    waiting = true;

                    continue;
                }

                hall.tileStepAdded++;
            }

            subscribe(person.camera);
            sized(person.camera, loungeWanted.get(identity)?.high === true ? SPOTLIGHT_LAYER : STRIP_LAYER);
            wanted.add(key);
            this.ensureTile(hall, key, person, person.camera, session, this.stagePuzzleContainer);
        }

        if (waiting && hall.tileStepTimer === null) {
            hall.tileStepTimer = this.timers.set(() => {
                hall.tileStepTimer = null;

                if (this.hall === hall && hall.session !== null) {
                    this.syncHallSubscriptions(hall);
                    this.changed();
                }
            }, Math.max(0, hall.tileStepAtMs + LOUNGE_TILE_STEP_MS - nowMs));
        }
    }

    /** Before the studio is joined: whether the microphone starts off (a reload on air, it was off) */
    startStudioMuted(muted) {
        this.studioStartsMuted = muted === true;
    }

    startStudio() {
        const studio = {
            room: this.emptyRoom('studio'),
            mic: null,
            micPublished: null,
            micMuted: this.studioStartsMuted,
            micError: null,
            // Stopped while the page was hidden (pageAway()): asked again on return, or by the Unmute tap
            micHeld: false,
            asking: false,
            stopped: false,
        };
        this.studio = studio;
        studio.room.status = 'connecting';
        this.changed();

        // One video encoder per phone: the hall is left before the studio is joined
        this.leaving.then(() => {
            if (this.studio !== studio || studio.stopped || this.closed) {
                return;
            }

            studio.room.link = new RoomLink({
                // Its token lives two minutes: asked for right before each try, never ahead
                requestToken: () => this.requestToken('studio', 'camera'),
                join: this.join,
                joinOptions: () => ({ people: this.people, roomOptions: this.roomOptions() }),
                onSession: (session) => this.studioJoined(studio, session),
                onLost: () => this.studioLost(studio),
                onStatus: (status) => {
                    studio.room.status = status;
                    this.changed();
                },
                onRefused: (code) => this.studioEvent({ type: 'refused_studio', code }),
                onEnded: (reason) => this.studioEvent({ type: 'left', reason }),
                timers: this.timers,
                now: this.now,
                random: this.random,
            }).start();
        });
    }

    studioEvent(event) {
        try {
            this.onStudio(event);
        } catch (e) {
            // The page's listener must never break the video
        }
    }

    async studioJoined(studio, session) {
        if (this.studio !== studio) {
            return;
        }

        studio.room.session = session;
        studio.room.offs.push(session.onParticipants((list) => {
            studio.room.people = { ...hallPeople(list), everybody: Array.isArray(list) ? list : [] };
            this.syncStudioTiles(studio);
            this.changed();
        }));
        this.watchRoom(studio.room, session);
        this.studioEvent({ type: 'connected' });
        this.syncStudio();

        // The microphone - asked for now; the camera is the one already open, never asked for again
        await this.askStudioMicrophone(studio);
    }

    /** The studio's microphone asked for - once on joining, again after the page was hidden (pageAway()) */
    async askStudioMicrophone(studio) {
        // Asked while the page is hidden: asked on return instead (the return path asks what is held)
        if (this.away && studio.mic === null && studio.micError === null && !studio.stopped) {
            studio.micHeld = true;
        }

        if (studio.mic === null && !studio.asking && studio.micError === null && !studio.micHeld && !this.away) {
            studio.asking = true;

            try {
                const stream = await this.getMicrophone();
                const track = stream?.getAudioTracks?.()[0] ?? null;

                if (this.studio !== studio || studio.stopped || this.away || studio.micHeld) {
                    track?.stop?.();

                    // Came while the page was hidden: thrown away now, asked for again on return
                    if (this.studio === studio && !studio.stopped) {
                        studio.micHeld = true;
                    }
                } else {
                    studio.mic = track;
                }
            } catch (e) {
                studio.micError = typeof e?.name === 'string' ? e.name : 'Error';
            }

            studio.asking = false;
        }

        this.syncStudio();
        this.changed();
    }

    /** The page hidden: the studio's microphone stopped in this very task and unpublished - asked again on return */
    stopStudioMicrophone() {
        const studio = this.studio;

        if (studio === null || studio.stopped) {
            return;
        }

        // Still being asked for: what comes is thrown away (askStudioMicrophone()) and asked for again on return
        if (studio.mic === null) {
            studio.micHeld = studio.micHeld || studio.asking;

            return;
        }

        const track = studio.mic;
        studio.mic = null;
        studio.micHeld = true;
        track.stop?.();

        if (studio.micPublished !== null) {
            studio.micPublished = null;
            studio.room.session?.unpublish?.(track)?.catch?.(() => {});
        }
    }

    studioLost(studio) {
        studio.micPublished = null;
        this.letGo(studio.room);
        this.changed();
    }

    syncStudio() {
        const studio = this.studio;
        const session = studio?.room.session ?? null;

        if (session === null) {
            return;
        }

        const camera = isLive(this.plan.camera) ? this.plan.camera : null;

        // Switch camera on air: the broadcast keeps the guest's publication and gets the new track (as the hall, syncHall())
        if (!(camera === null && this.plan.holdCamera === true && studio.room.published !== null)) {
            this.syncPublication(studio.room, camera);
        }

        if (studio.mic !== null && studio.micPublished === null && !studio.micPublishing) {
            studio.micPublishing = true;
            // Muted before a rejoin: silent from the first moment, not once the publishing is done - it may be on the stream
            studio.mic.enabled = !studio.micMuted;
            const track = studio.mic;
            session.publish(track, { source: SOURCE_MICROPHONE }).then((publication) => {
                // Stopped meanwhile (the page hidden): the publication of a dead track goes
                if (studio.mic !== track) {
                    session.unpublish?.(track)?.catch?.(() => {});
                } else if (studio.room.session === session) {
                    studio.micPublished = publication;

                    // Pressed while it was being published
                    if ((publication?.isMuted === true) !== studio.micMuted) {
                        (studio.micMuted ? publication?.mute?.() : publication?.unmute?.())?.catch?.(() => {});
                    }
                }
            }).catch(() => {
                studio.micError = studio.micError ?? 'PublishError';
            }).finally(() => {
                studio.micPublishing = false;

                // A new microphone came while the old one was being published (back from the background)
                if (studio.mic !== null && studio.mic !== track && this.studio === studio) {
                    this.syncStudio();
                }

                this.changed();
            });
        }
    }

    /**
     * Everybody else in the studio is received (autoSubscribe): their cameras on the stage, their voices played
     */
    syncStudioTiles(studio) {
        const session = studio.room.session;

        if (session === null) {
            return;
        }

        const wanted = new Set();

        for (const entry of studio.room.people.everybody ?? []) {
            if (entry.camera) {
                const key = `${entry.identity}:camera`;
                wanted.add(key);
                this.ensureTile(studio.room, key, entry, entry.camera, session, this.containers.studio);
            }

            if (entry.microphone) {
                const key = `${entry.identity}:microphone`;
                wanted.add(key);
                this.ensureAudio(studio.room, key, entry.microphone, session);
            }
        }

        this.dropUnwanted(studio.room, wanted);
    }

    stopStudio() {
        const studio = this.studio;

        if (studio === null) {
            return;
        }

        studio.stopped = true;
        this.studio = null;
        studio.mic?.stop?.();
        studio.mic = null;
        // The hall waits for the studio to be left (one encoder)
        const closing = this.leaveRoom(studio.room.link);
        this.letGo(studio.room);
        closing.then(() => this.studioEvent({ type: 'left', reason: CLIENT_INITIATED }));
        this.changed();
    }

    toggleMicrophone() {
        const studio = this.studio;

        if (studio === null) {
            return false;
        }

        // Stopped while the page was away a long while: this tap asks for it again (the browser may ask too) - unmuted
        if (studio.micHeld && studio.mic === null) {
            studio.micHeld = false;
            studio.micMuted = false;
            studio.micError = null;
            this.askStudioMicrophone(studio);

            return false;
        }

        studio.micMuted = !studio.micMuted;
        const publication = studio.micPublished;

        if (studio.mic !== null) {
            studio.mic.enabled = !studio.micMuted;
        }

        if (publication !== null) {
            (studio.micMuted ? publication.mute?.() : publication.unmute?.())?.catch?.(() => {});
        }

        this.changed();

        return studio.micMuted;
    }

    // ---- tiles and sounds

    ensureTile(room, key, entry, publication, session, container) {
        const existing = room.tiles.get(key);
        // Without the picture the name is a card in its place: with the flag, as in the lounge
        const flag = room.pictures?.away.has(entry.identity) === true ? flagOf(entry.country) : '';
        const shownName = `${flag}${flag === '' ? '' : ' '}${entry.name ?? ''}`;

        if (existing !== undefined && existing.publication === publication) {
            if (existing.name.textContent !== shownName) {
                existing.name.textContent = shownName;
            }

            return;
        }

        if (existing !== undefined) {
            this.removeTile(existing);
            room.tiles.delete(key);
        }

        if (!container) {
            return;
        }

        const element = this.createElement('div');
        element.className = 'compete-video-tile';
        // Whose tile it is (`{identity}:{what}`) - the stage's CSS tells a shared screen from a camera by it
        element.setAttribute?.('data-tile', key);
        const video = this.createElement('video');
        video.autoplay = true;
        video.muted = true;
        video.playsInline = true;
        video.setAttribute?.('playsinline', '');
        video.setAttribute?.('disablepictureinpicture', '');
        const name = this.createElement('span');
        name.className = 'compete-video-tile-name';
        name.textContent = shownName;
        element.append(video, name);
        container.append(element);

        let detach = () => {};

        try {
            detach = session.attach(publication, video) ?? detach;
        } catch (e) {
            // Shown empty - the next change attaches it again
        }

        room.tiles.set(key, { element, video, name, publication, detach });
    }

    ensureAudio(room, key, publication, session) {
        const existing = room.audio.get(key);

        if (existing !== undefined && existing.publication === publication) {
            return;
        }

        if (existing !== undefined) {
            this.removeTile(existing);
            room.audio.delete(key);
        }

        const element = this.createElement('audio');
        element.autoplay = true;
        this.containers.audio?.append(element);

        let detach = () => {};

        try {
            detach = session.attach(publication, element) ?? detach;
        } catch (e) {
            // Attached again with the next change
        }

        room.audio.set(key, { element, publication, detach });
    }

    dropUnwanted(room, wanted) {
        for (const map of [room.tiles, room.audio]) {
            for (const [key, tile] of map) {
                if (!wanted.has(key)) {
                    this.removeTile(tile);
                    map.delete(key);
                }
            }
        }
    }

    removeTile(tile) {
        tile.picture?.drawn?.stop();

        try {
            tile.detach?.();
        } catch (e) {
            // Gone already
        }

        tile.element?.remove?.();
    }

    // ---- the page's taps and what it shows

    /**
     * In a tap: the voice's AudioContext resumes and the SDK plays what it held back (browsers play sound only after
     * a tap). Cheap when nothing is held back - the page calls it on every tap only when audioBlocked().
     */
    unlockAudio() {
        try {
            if (this.audioContext && this.audioContext.state !== 'running') {
                this.audioContext.resume?.()?.catch?.(() => {});
            }
        } catch (e) {
            // Tried again on the next tap
        }

        for (const room of [this.hall, this.studio?.room]) {
            const lkRoom = room?.session?.room;

            if (lkRoom && lkRoom.canPlaybackAudio === false) {
                lkRoom.startAudio?.()?.catch?.(() => {});
            }
        }
    }

    /**
     * Sound that the browser holds back (no tap since the page loaded, iOS interrupted the audio) - in the hall also
     * before anybody speaks: whoever waits for the first word must not miss it. Without a voice yet only once the context
     * stood still for AUDIO_STOPPED_MS: right after a tap it is still on its way.
     */
    audioBlocked() {
        const stopped = this.audioContext !== null && this.audioContext.state !== 'running' && this.audioContext.state !== 'closed';
        this.audioStoppedAtMs = stopped ? (this.audioStoppedAtMs ?? this.now()) : null;
        const sounds = this.hall.audio.size + (this.studio?.room.audio.size ?? 0);

        // Shown again a moment ago: the context resumes by itself (puzzler_away.js) - no "Tap to hear" for that moment
        const contextStopped = stopped && this.now() >= this.audioGraceUntilMs;

        if (sounds === 0) {
            return contextStopped && this.hall.role !== null && this.now() - this.audioStoppedAtMs >= AUDIO_STOPPED_MS;
        }

        const roomBlocked = [this.hall, this.studio?.room].some((room) => room?.session?.room?.canPlaybackAudio === false);

        return contextStopped || roomBlocked;
    }

    /**
     * "Try again" on the phone: the rooms waiting for their next try are tried at once
     */
    retryNow() {
        this.hall.link?.retryNow();
        this.studio?.room.link?.retryNow();
    }

    networkIsBack() {
        this.hall.link?.networkIsBack();
        this.studio?.room.link?.networkIsBack();
    }

    snapshot() {
        const studio = this.studio;
        const hosts = this.stageHosts();

        return {
            hall: this.hall.role === null ? 'off' : this.hall.status,
            hallRole: this.hall.role,
            quality: this.hall.quality,
            publishing: this.hall.published !== null,
            speaking: speakingHosts(this.hall.people.moderators, this.stageVoices()),
            // Whose voice is loud now (hosts and guests of the stage), whether a host calls from the control room, and
            // whether the hosts of the stage are here (hosts_voice.js view())
            talking: [...(this.voiceActivity?.speaking() ?? [])].filter((key) => this.voiceNames.has(key)).map((key) => this.voiceNames.get(key)),
            calling: this.hall.people.moderators.some((entry) => isCall(entry.identity) && entry.microphone && entry.microphone.isMuted !== true),
            listed: this.listedVoices(),
            hostHere: hosts.present,
            // Voices of the Lounge received now (the guests of the stage are not among them)
            loungeVoices: [...this.hall.loungeMics.keys()].filter((key) => !this.isStageVoice(key.replace(/:microphone$/, ''))).length,
            hostLost: hosts.lost,
            moderators: this.hall.people.moderators.length,
            cameras: this.hall.people.cameras.length,
            // Somebody's picture is let go so that the voices arrive whole
            picturesAway: (this.hall.pictures?.away.size ?? 0) > 0,
            // No names yet, or the read fails with none known: never "0 other participants" then
            namesLoading: this.people !== null && this.people.state?.() !== 'ready' && this.hall.people.cameras.length === 0,
            strip: [...this.hall.tiles.keys()].filter((key) => !this.hall.people.moderators.some((m) => key.startsWith(`${m.identity}:`))).length,
            hostTiles: [...this.hall.tiles.keys()].filter((key) => this.hall.people.moderators.some((m) => key.startsWith(`${m.identity}:`))).length,
            studio: studio === null ? 'off' : studio.room.status,
            studioQuality: studio?.room.quality ?? 'unknown',
            studioPublishing: studio !== null && studio.room.published !== null,
            // The hosts first, then the other guests
            studioNames: studio === null ? [] : (studio.room.people.everybody ?? [])
                .filter((entry) => entry.kind === 'moderator' || entry.kind === 'participant')
                .map((entry) => ({ name: entry.name ?? '', host: entry.kind === 'moderator' }))
                .sort((a, b) => Number(b.host) - Number(a.host)),
            micOn: studio !== null && studio.micPublished !== null && !studio.micMuted,
            micMuted: studio?.micMuted ?? false,
            micError: studio?.micError ?? null,
            audioBlocked: this.audioBlocked(),
        };
    }

    async close() {
        if (this.closed) {
            return;
        }

        this.stopStudio();
        this.voiceActivity?.stop();
        this.voiceActivity = null;
        const hall = this.hall;
        this.closed = true;
        this.hall = this.emptyRoom(null);
        this.letGo(hall);
        await hall.link?.close();
    }
}

/**
 * F3: the lounge table the video is at by this plan - never while the round's camera goes out (`publish`, Get ready
 * between rounds): the round's plan always wins, the table is a chat meanwhile
 */
function tableOf(plan) {
    return plan.publish !== true && typeof plan.table === 'string' && plan.table !== '' ? plan.table : null;
}

function sameTiles(a, b) {
    if (!Array.isArray(a) || !Array.isArray(b) || a.length !== b.length) {
        return false;
    }

    return a.every((tile, index) => tile.key === b[index].key
        && tile.identity === b[index].identity
        && tile.element === b[index].element
        && tile.high === b[index].high);
}

// The same entries (Map or null)
function sameMap(a, b) {
    return a === b || (a instanceof Map && b instanceof Map && a.size === b.size && [...a].every(([key, value]) => b.has(key) && b.get(key) === value));
}

function sameList(a, b) {
    if (a === b) {
        return true;
    }

    if (!Array.isArray(a) || !Array.isArray(b) || a.length !== b.length) {
        return false;
    }

    return a.every((item, index) => item === b[index]);
}

function sameStage(a, b) {
    if (a === null || b === null) {
        return a === b;
    }

    return sameList(a.cameras, b.cameras) && a.screen === b.screen && a.live === b.live && sameList(a.puzzles ?? [], b.puzzles ?? [])
        && sameList(a.voices ?? null, b.voices ?? null) && a.standing === b.standing && a.standingAsOfMs === b.standingAsOfMs
        && (a.muted === true) === (b.muted === true);
}

/** Both lists in one, each id once - null when neither is a list */
function union(a, b) {
    if (!Array.isArray(a) && !Array.isArray(b)) {
        return null;
    }

    return [...new Set([...(a ?? []), ...(b ?? [])])];
}

function subscribe(publication) {
    try {
        if (publication && publication.isDesired !== true) {
            publication.setSubscribed?.(true);
        }
    } catch (e) {
        // Asked again with the next change
    }
}

// One size a camera, whoever of the page shows it: what is said last holds
function sized(publication, layer) {
    try {
        publication.setVideoDimensions?.(layer);
    } catch (e) {
        // Not subscribed yet - said again with the next change
    }
}

function unsubscribe(publication, options) {
    try {
        if (publication && publication.isDesired === true) {
            publication.setSubscribed?.(false, options);
        }
    } catch (e) {
        // Asked again with the next change
    }
}
