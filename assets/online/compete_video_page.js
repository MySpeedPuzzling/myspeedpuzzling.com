/**
 * The participant page's live video as the page shows it (contract phase-1b.md stream VP) - the part of
 * assets/controllers/compete_controller.js that only a round with live video needs, so it lives in a chunk of its own
 * (with compete_video.js and compete_video_runtime.js; the video SDK is yet another chunk, loaded when a room is
 * joined). The controller hands it what the page knows on every frame it draws; this decides with compete_video.js,
 * drives the rooms through compete_video_runtime.js and paints the video parts (templates/compete/_video_*.html.twig,
 * _screen_second.html.twig) through the controller's own painters.
 *
 * - plan(input) before the screen is shown: the phone's place in the hall and whether video holds the camera
 *   (compete_video.js hallPlan(), videoHoldsCamera()) - the screen turns the camera on or off by it;
 * - tick() after the frame: the runtime brought to the plan, the video parts painted;
 * - heartbeat() / stateStudio() / the runtime's data message: the invitation to the studio, from any of the three;
 * - join(), decline(), back() (after a reload on air), leave() (told to the server until it has it), mute(), toggleStrip(), retryVideo(): the participant's taps.
 *
 * Nothing here may stop the page competing: the controller calls every method inside its own try.
 */

import {
    formatSecondsLeft,
    hallPlan,
    loadStripHidden,
    GUEST_GONE_MS,
    loadStudioLost,
    loadStudioMuted,
    saveStripHidden,
    saveStudioLost,
    saveStudioMuted,
    secondScreenOffered,
    stripPlan,
    studioHoldsPhone,
    studioReducer,
    studioView,
    studioWanted,
    hallOn,
    onlyListens,
    talkingCameraAllowed,
    talkingHall,
    videoHoldsCamera,
    videoOn,
    videoStatus,
    voiceVolume,
} from './compete_video.js';
import { MICROPHONE_CONSTRAINTS, ParticipantVideo } from './compete_video_runtime.js';
import { TalkingCamera } from './talking_camera.js';
import { HostsVoice, SCREENS as HOSTS_SCREENS, SOLVING } from './hosts_voice.js';
import { audioSession } from './puzzler_away.js';
import { LeftStudios } from './studio_left.js';
import { clockText, countdownText, isTeamRound } from './compete_flow.js';
import { PEOPLE_MESSAGE, PeopleDirectory } from './people.js';

// Marks this chunk (the bundle check looks for it)
export const VIDEO_CHUNK_NAME = 'msp-compete-video-runtime';
// A simple timer's talking camera nothing holds closes after this long, never on one look (releaseTalkingCamera())
export const TALKING_RELEASE_MS = 8_000;

export class CompeteVideoPage {
    /**
     * @param {object} options
     * @param {object} options.api                 compete_api.js: videoToken(), people(), studioAnswer()
     * @param {PeopleDirectory|null} [options.people]  the page's one directory (the controller's, shared with the panels -
     *                                              it reads again on `online.people` itself); null = one of its own
     * @param {string} options.deviceId
     * @param {Storage|null} options.storage
     * @param {Map<string, Element>} options.parts  the [data-compete-video] elements
     * @param {AudioContext|null} [options.audioContext]
     * @param {object} options.paint               the controller's {field, shown, data, t, tc, notify}
     * @param {function(): number} options.serverNow
     * @param {function(): void} options.requestRender
     * @param {function(object): object} [options.createVideo]   new ParticipantVideo(options) - replaced in tests
     * @param {function(): void} [options.onOwnConnection]  ownConnection() is another one now: worth a heartbeat at once
     * @param {object} [options.timers]            {set, clear}
     * @param {boolean} [options.voicesFirst]      compete_video_runtime.js
     */
    constructor({ api, people = null, deviceId, storage, parts, audioContext = null, paint, serverNow, requestRender, onOwnConnection = () => {}, createVideo = (options) => new ParticipantVideo(options), timers = { set: (task, ms) => setTimeout(task, ms), clear: (timer) => clearTimeout(timer) }, talkingCamera = null, voicesFirst = false }) {
        this.api = api;
        this.deviceId = deviceId;
        this.storage = storage;
        this.parts = parts ?? new Map();
        this.paint = paint;
        this.serverNow = serverNow;
        this.requestRender = requestRender;

        // The invitation to the studio and every one that came to an end here (never offered again)
        this.studio = null;
        this.handled = new Set();
        this.closed = false;
        // "Leave the studio" until the server has it (studio_left.js) - the controller hands over its own, of()
        this.leftStudios = new LeftStudios({ api, timers });
        // What of the studio is on screen: 'on' (its controls), 'offer' (the invitation, "Go back") or null
        this.studioOnScreen = null;
        // The invitation the page has shown (its end is said only then - never in the middle of a solve)
        this.shownId = null;
        // The last heartbeat answered, and when one came after a silence the server counts as gone
        this.heardAt = null;
        this.backAt = null;
        // "Your connection to the studio was lost": the invitation whose line is open - it stays until it is closed or
        // something new happens (a new invitation, the next round)
        this.lost = { inviteId: null, shown: false };
        this.stripHidden = loadStripHidden(storage);
        this.input = null;
        this.hall = { room: null, publish: false };
        // The lounge (F2, lounge()): it shows the cameras now - the strip steps aside -, and it wants this device's camera
        // running (the server shows it to the lounge)
        this.loungeOwnsCameras = false;
        this.loungeHoldsCamera = false;
        // The Lounge panel's last plan, and whether the runtime gets nothing of it now (forwardLounge())
        this.loungePlan = null;
        this.loungeMuted = false;
        // ... and the stage's, while this person stands on it (stage())
        this.stageHoldsCamera = false;
        // The cameras the stage shows on this page (stage())
        this.stageCameras = [];
        // ... and whether this person stands on it (standsOnStage(), onStageStanding())
        this.stageStanding = false;
        this.stageStandingListeners = new Set();
        // "Watch the stage here" was tapped on this page (watchStage())
        this.stageWatch = false;
        // A simple timer's hall (venue-parts.md §3 "As built: A4", compete_video.js talkingHallPlan()): the stage is live on
        // this page (its panel draws it), its voices play while solving, and the talking camera - opened only
        // by the person's tap (talking_camera.js)
        this.stageLive = false;
        this.stageHeard = false;
        // Live, and not for this page to see (a draft's, for its team alone): the row offers the voices (paintHosts())
        this.stageUnseen = false;
        // The hosts' voices as the person steers them - "Sound off", "Hear the hosts" (hosts_voice.js) - and whether the
        // server says the hosts are live (stage(), stageAir())
        this.hosts = new HostsVoice({ storage, now: () => Date.now() });
        this.hostsLive = false;
        // on | silenced | waiting | null - what the heartbeat says (hosts_voice.js sound())
        this.hostsSound = null;
        this.hostsListeners = new Set();
        this.talking = talkingCamera ?? new TalkingCamera({ onChange: () => this.requestRender() });
        this.talkingUnheldSinceMs = null;
        this.timers = timers;
        // A beat at once (compete_controller.js): the connection changed, or the talking camera closed (takeCameraOff())
        this.onOwnConnection = onOwnConnection;
        this.cameraOffOwed = false;

        // Names and countries of the cameras and voices (people.js) - whom the player may see, as our server says
        this.ownsPeople = people === null;
        this.people = people ?? new PeopleDirectory({ load: () => this.api.people(), serverNow });
        this.video = createVideo({
            people: this.people,
            // A table of the lounge (F3) is its own room, asked for with its own key
            requestToken: (room, role, tableId = null) => (room === 'table'
                ? this.api.tableVideoToken({ deviceId: this.deviceId, tableId, role })
                : this.api.videoToken({ deviceId: this.deviceId, room, role })),
            audioContext,
            // Said before it is asked for: iOS refuses a microphone while the page's sound goes through silent mode
            getMicrophone: () => {
                audioSession.microphoneOpen(true);

                return globalThis.navigator.mediaDevices.getUserMedia({ audio: MICROPHONE_CONSTRAINTS, video: false });
            },
            containers: {
                audio: this.parts.get('audio') ?? null,
                strip: this.parts.get('strip') ?? null,
                host: this.parts.get('host') ?? null,
                studio: this.parts.get('studio') ?? null,
            },
            onChange: () => this.requestRender(),
            onStudio: (event) => this.dispatch(event),
            onOwnConnection,
            serverNow,
            voicesFirst,
        });
    }

    /**
     * A push of the round's topic: somebody's name changed, a block, a private profile
     */
    received(data) {
        if (data?.type === PEOPLE_MESSAGE && this.ownsPeople) {
            this.people.changed();
        }
    }

    /**
     * Before the screen is shown: the phone's place in the hall. Returns whether live video holds the camera.
     *
     * @param {object} input   {state, screen, view, serverNowMs, ready, claimPending, takenOver, preview, linkDead,
     *                         secondScreen, cameraStatus, cameraTrack, cameraSwitching, practice, otherDeviceActive}
     */
    plan(input) {
        this.input = input;
        this.hosts.round(input.state?.round?.id ?? null);
        this.dispatch({ type: 'tick' });

        // The phone can not be in the studio any more
        if (studioHoldsPhone(this.studio)) {
            if (!videoOn(input.state)) {
                this.dispatch({ type: 'stop', outcome: 'unavailable' });
            } else if (input.takenOver || input.linkDead || input.secondScreen || input.preview) {
                this.dispatch({ type: 'stop', outcome: 'left' });
            }
        }

        const inStudio = studioHoldsPhone(this.studio);
        const talking = talkingHall(input.state);
        // The camera is for the photos, Live video is off: this phone hears and sees the Stage, and sends nothing
        const listens = onlyListens(input.state);

        this.releaseTalkingCamera(input, talking && !listens);

        this.hall = hallPlan({
            available: true,
            state: input.state,
            screen: input.screen,
            view: input.view,
            serverNowMs: input.serverNowMs,
            // A fresh "I'm ready" counts once the server stored it: the token is for the device holding the entry
            ready: input.ready === true && input.claimPending !== true,
            takenOver: input.takenOver,
            preview: input.preview,
            linkDead: input.linkDead,
            secondScreen: input.secondScreen,
            inStudio,
            // iOS mutes the camera for a moment on many occasions - still the same track
            cameraLive: ['live', 'muted'].includes(input.cameraStatus),
            // A simple timer's hall: only for what the page has now (compete_video.js talkingHallPlan())
            wants: talking ? {
                stage: this.stageLive,
                // The video is planned before the panels hear of the new screen: in that frame the lobby's Stage still stands
                // here, and the voices go on without it (voicesJustNow()) - leaving would cut off the host counting down
                hear: this.stageHeard || (this.stageLive && SOLVING.includes(input.screen) && this.hosts.wish(true) === 'hear'),
                // "Hear the hosts" or "Watch the stage here" tapped in this round, and not silenced since
                hosts: this.hosts.wish(true) === 'hear',
                lounge: this.loungeOwnsCameras,
                speaks: this.loungeTapped === true,
                camera: this.talking.isLive() || this.stageHoldsCamera === true,
                // "Watch the stage here" tapped in the lobby (stage_panel.js; it ends with the panel at the countdown)
                watch: this.stageWatch === true,
            } : null,
        });

        // Watching the Stage alone: the runtime gets nothing of the Lounge (and all of it again once that ends)
        if ((this.hall.stageOnly === true) !== (this.loungeMuted === true)) {
            this.loungeMuted = this.hall.stageOnly === true;
            this.forwardLounge();
        }

        // "Watch the stage here" (stage_panel.js, a pair's phone that only follows the one that competes): in the hall as a
        // screen, for the stage alone - only after the tap, never by itself
        if (this.hall.room === null && this.stageWatch === true && this.stageWatchable(input)) {
            this.hall = { room: 'screen', publish: false, stageOnly: true, ...(listens ? { listen: true } : {}) };
        }

        if (talking) {
            // Standing on the Stage after a reload: the camera they went on air with comes back (their Join was the tap)
            if (!listens && this.stageHoldsCamera === true && this.hall.room === 'camera' && !this.talking.isLive() && this.talking.error === null && talkingCameraAllowed(input.screen)) {
                this.talking.open();
            }

            // Nothing of the puzzle camera: the talking camera goes out by the lounge's and the stage's rules (the runtime)
            return false;
        }

        // The lounge's camera (F2) keeps it running past the round's window - published only by the runtime's own rule
        return videoHoldsCamera({ hall: this.hall, inStudio, screen: input.screen, view: input.view, serverNowMs: input.serverNowMs })
            || ((this.loungeHoldsCamera || this.stageHoldsCamera === true) && this.hall.room === 'camera');
    }

    /**
     * After the frame: the runtime brought to the plan (cheap when nothing changed), the video parts painted.
     *
     * @param {{wakeTapShown?: boolean}} [page]   "Tap here once" is up - its tap lets the voice go too
     */
    tick({ wakeTapShown = false } = {}) {
        const input = this.input;

        if (input === null) {
            return;
        }

        const hall = this.hall;
        const inStudio = studioHoldsPhone(this.studio);
        // In the lounge (F2) its tiles show the cameras, by the server's lists - never the strip beside them. A phone
        // watching the stage only ("Watch the stage here") never gets the participants' strip either
        const strip = this.loungeOwnsCameras || hall.stageOnly === true
            ? { shown: false, tiles: false }
            : stripPlan({ state: input.state, hall, screen: input.screen, view: input.view, practice: input.practice, inStudio, hidden: this.stripHidden });

        this.video.apply({
            hall: hall.room,
            publish: hall.publish,
            // A key that sends nothing: another room for the runtime than the same role's with one that does
            listen: hall.listen === true,
            // The very track the frame grabber reads (camera.js) - a simple timer's talking camera instead (talking_camera.js),
            // none at all where the phone only listens
            camera: hall.listen === true ? null : (hall.talking === true ? this.talking.track : (input.cameraTrack ?? null)),
            // Switch camera during the round: the publication waits for the other camera (replaceTrack), never goes
            holdCamera: input.cameraSwitching === true,
            strip: strip.tiles,
            // A second screen shows the hosts' cameras; a phone watching the stage only (watchStage()) shows the stage alone
            hostVideo: hall.room === 'screen' && hall.stageOnly !== true,
            studio: studioWanted(this.studio),
            voiceVolume: voiceVolume(input.view, input.serverNowMs),
            hostsSilenced: this.hosts.silenced,
        });
        // A microphone open: the audio session records too (puzzler_away.js)
        audioSession.microphoneOpen(this.video.microphoneOpen?.() === true);

        this.render(input, hall, strip, wakeTapShown);
    }

    // ---- the invitation's sources and the participant's taps

    /**
     * A heartbeat's answer - its `studioInviteId` (absent without a media server); `sentAtMs` = the server's time when
     * it was sent.
     */
    heartbeat(data, sentAtMs) {
        if (data === null || typeof data !== 'object' || !Object.prototype.hasOwnProperty.call(data, 'studioInviteId')) {
            return;
        }

        const now = this.serverNow();
        this.backAt = this.heardAt !== null && now - this.heardAt > GUEST_GONE_MS ? now : this.backAt;
        this.heardAt = now;

        if (typeof data.studioInviteId === 'string' && data.studioInviteId !== '') {
            this.dispatch({ type: 'learned', inviteId: data.studioInviteId, source: 'heartbeat' });
        } else {
            this.dispatch({ type: 'cleared', sentAtMs });
        }
    }

    /**
     * The state's `studio` ({inviteId, status} | null).
     */
    stateStudio(studio) {
        if (studio !== null && typeof studio === 'object' && typeof studio.inviteId === 'string') {
            this.dispatch({
                type: 'learned',
                inviteId: studio.inviteId,
                status: studio.status,
                connectionLostAtMs: studio.connectionLostAtMs,
                told: loadStudioLost(this.storage) === studio.inviteId,
                source: 'state',
            });
        }
    }

    async join() {
        await this.answer('join');
    }

    async decline() {
        await this.answer('decline');
    }

    async answer(answer) {
        const studio = this.studio;

        if (studio?.phase !== 'invited') {
            return;
        }

        if (answer === 'join') {
            this.video.startStudioMuted?.(false);
        }

        this.dispatch({ type: answer });
        const reply = await this.api.studioAnswer({ inviteId: studio.inviteId, answer });

        if (reply.kind === 'ok') {
            this.dispatch({ type: 'answered', status: reply.data?.studio?.status ?? null });
        } else if (reply.kind === 'client' || reply.kind === 'forbidden') {
            this.dispatch({ type: 'refused', code: reply.data?.error ?? 'failed' });
        } else {
            this.dispatch({ type: 'refused', code: reply.kind === 'offline' ? 'offline' : 'failed' });
        }
    }

    /** "Go back to the studio" after a reload on air - the microphone as it was */
    back() {
        if (this.studio?.phase !== 'away') {
            return;
        }

        this.video.startStudioMuted?.(loadStudioMuted(this.storage, this.studio.inviteId));
        this.dispatch({ type: 'return' });
    }

    /** Stored on the server: a reload does not come back, the hosts see it and may invite again */
    leave() {
        const studio = this.studio;

        if (!['joining', 'on_air', 'away'].includes(studio?.phase)) {
            return;
        }

        this.dispatch({ type: 'leave' });
        this.leftStudios.left(studio.inviteId);
    }

    /**
     * What this link's person left, kept on the device: never offered as "Go back to the studio" - so called before any
     * invitation is heard of
     *
     * @param {LeftStudios} leftStudios
     */
    of(leftStudios) {
        this.leftStudios = leftStudios;
        leftStudios.ids().forEach((inviteId) => this.handled.add(inviteId));
    }

    mute() {
        const muted = this.video.toggleMicrophone();

        if (this.studio !== null) {
            saveStudioMuted(this.storage, this.studio.inviteId, muted === true);
        }

        this.requestRender();
    }

    /**
     * The stage (venue-parts.md §3, stage_panel.js): which hosts' cameras and screen it shows in `container`, whether
     * its hosts are heard (compete_video_runtime.js stage()); the Live scene's puzzle cameras in `puzzleContainer`
     */
    stage({ cameras = [], screen = null, live = false, container = null, puzzles = [], puzzleContainer = null, voices = null, standing = false, standingAsOfMs = null, muted = false, unseen = false } = {}) {
        // Standing on the stage keeps the camera running, as the lounge's camera does (plan()) - published by the runtime's rule
        this.stageHoldsCamera = standing === true && container !== null;
        // An answer about the Stage; a panel that only leaves says nothing (its successor asks at once)
        if (container !== null || live === true || Array.isArray(voices)) {
            this.hostsLive = live === true;
        }

        // A simple timer's hall (plan()): the stage drawn live here, or its voices played alone (while solving)
        this.stageLive = live === true && container !== null;
        this.stageHeard = live === true && container === null;
        this.stageUnseen = unseen === true;
        // Who the stage shows here (the lounge's tiles leave them out, loungeCameras())
        this.stageCameras = container === null || !Array.isArray(cameras) ? [] : cameras.filter((identity) => typeof identity === 'string');
        // Their own microphone off on the stage: the camera alone goes out (the runtime's speaksNow())
        this.video.stage?.({ cameras, screen, live, container, puzzles, puzzleContainer, voices, standing, standingAsOfMs, muted: standing === true && muted === true });
        const wasStanding = this.stageStanding === true;
        this.stageStanding = standing === true;

        if (wasStanding !== this.stageStanding) {
            for (const listener of [...this.stageStandingListeners]) {
                try {
                    listener(this.stageStanding);
                } catch (e) {
                    // A panel's listener never breaks the stage
                }
            }
        }

        this.requestRender();
    }

    /** The Stage's voices of a moment ago (compete_video_runtime.js voicesJustNow()), null = none known */
    voicesJustNow() {
        return this.video.voicesJustNow?.() ?? null;
    }

    /** Whether the hosts are live, from a page that does not play them (lounge_talk_panel.js: "Hear the hosts" waits) */
    stageAir(live) {
        if (this.hostsLive !== (live === true)) {
            this.hostsLive = live === true;
            this.requestRender();
        }
    }

    /** Whether this device hears the hosts, as of the last frame - for the heartbeat */
    hearing() {
        return this.hostsSound;
    }

    /** What the solving page does about the Stage's voices: 'hear' | 'ask' | 'none' (hosts_voice.js wish()) */
    hostsWish() {
        return this.hosts.wish(this.input !== null && talkingHall(this.input.state));
    }

    /** Told when hostsWish() may have changed by a tap; returns the function that stops it */
    onHosts(listener) {
        this.hostsListeners.add(listener);

        return () => this.hostsListeners.delete(listener);
    }

    /** "Sound off": the hosts, their calls and their guests are silent on this device for this round */
    silenceHosts() {
        this.hosts.silence();
        this.hostsChanged();
    }

    /** "Sound on", "Hear the hosts" */
    hearHosts() {
        // A pair's phone that only follows joins as for a Stage it sees; an own phone by what was heard in this round
        if (this.hearOffered() && !this.stageWatchInLobby()) {
            this.watchStage(true);
        }

        this.hosts.hear();
        this.hostsChanged();
    }

    /** Whether the row offers the voices of a Stage this page may not see: exactly where "Watch the stage here" would be */
    hearOffered() {
        return this.stageUnseen && this.input !== null && this.input.soundHere !== false && this.stageWatchOffered();
    }

    hostsChanged() {
        for (const listener of [...this.hostsListeners]) {
            try {
                listener();
            } catch (e) {
                // A panel's listener never stops the tap
            }
        }

        this.requestRender();
    }

    /**
     * Whether this device can hear the hosts at all: it is in the hall, or it is the simple timer's own phone that joins
     * once asked - and it is the one device of a pairing with the sound
     */
    mayHearHosts(input, hall) {
        if (input.soundHere === false || studioHoldsPhone(this.studio)) {
            return false;
        }

        return hall.room !== null || (talkingHall(input.state) && input.ready === true && input.claimPending !== true
            && !input.takenOver && !input.secondScreen && !input.preview && !input.linkDead && !input.practice);
    }

    /**
     * Whether this person stands on the stage by the stage panel's last read (stage_panel.js) - the lounge panel then steps
     * its own microphone, camera and Raise hand aside: the stage's guest line is the one place to mute
     */
    standsOnStage() {
        return this.stageStanding === true;
    }

    /** Told when standsOnStage() changes; returns the function that stops it */
    onStageStanding(listener) {
        this.stageStandingListeners.add(listener);

        return () => this.stageStandingListeners.delete(listener);
    }

    /** Told whose voice is loud now (compete_video_runtime.js onVoices()); returns the function that ends it */
    onVoices(listener, options = {}) {
        return this.video.onVoices?.(listener, options) ?? (() => {});
    }

    /**
     * "Watch the stage here" (§4.1, a pair's partner phone): this page joins the hall as a screen for the stage only -
     * after the tap, until the stage panel goes (false). Nothing of the page's own role changes. A simple timer's own
     * phone in the lobby (A4, lobbyWatchable()) joins with its camera role, publishing nothing, for the Stage alone
     * (talkingHallPlan() `stageOnly`) - the panel goes at the countdown, the hosts' voices go on (hosts_voice.js).
     */
    watchStage(on) {
        if (this.stageWatch === (on === true)) {
            return;
        }

        this.stageWatch = on === true;

        // They hear the hosts from here on, also once the picture goes at the countdown
        if (this.stageWatch) {
            this.hosts.hear();
        }

        this.requestRender();
    }

    /**
     * Whether this device would go on air standing on the stage: the hall gives it the camera role (hallPlan() - "I'm ready"
     * tapped here, not taken over, a screen that publishes). Read from the plan, never from the hall's join, so the stage
     * panel's prompt does not change while the video connects. Null before the first plan.
     */
    canStand() {
        if (this.input === null) {
            return null;
        }

        // A simple timer's hall: only with the talking camera open - the one camera that could go on air (A4)
        return this.hall.room === 'camera' && (this.hall.talking !== true || this.talking.isLive());
    }

    /**
     * A simple timer's talking camera (venue-parts.md §3 "As built: A4", talking_camera.js) for the Lounge's Camera:
     * `needed` = the round has no puzzle camera (the Lounge opens this one first, by the person's tap), `live`, `error`
     * ('denied' | 'none' | 'failed' | null - the last open)
     */
    talkingCamera() {
        return {
            needed: this.input !== null && talkingHall(this.input.state) && !onlyListens(this.input.state),
            live: this.talking.isLive(),
            error: this.talking.error,
        };
    }

    /**
     * The Lounge's Camera tapped after its line: the browser asks for the camera now (never before). Resolves 'ok' or why
     * not; never throws. Closed again within OPENED_GRACE_MS unless the Lounge shows it or the person stands on the Stage.
     */
    async openTalkingCamera() {
        if (this.input === null || !talkingHall(this.input.state) || onlyListens(this.input.state) || !talkingCameraAllowed(this.input.screen)) {
            return 'failed';
        }

        const outcome = await this.talking.open();
        this.requestRender();

        return outcome;
    }

    /**
     * A simple timer's talking camera closes at once on a screen of the solve (the countdown on), in a preview, a dead
     * link or a takeover; else only once nothing has held it for TALKING_RELEASE_MS - the Lounge does not show it, the
     * person does not stand on the Stage, no tap a moment ago (talking_camera.js). Never on one look: the Lounge mounted
     * again on the next screen, a read that failed or a stream that came back say nothing for a moment
     */
    releaseTalkingCamera(input, talking) {
        if (!talking || !talkingCameraAllowed(input.screen) || input.preview || input.linkDead || input.takenOver) {
            this.closeTalkingCamera();
            this.talkingUnheldSinceMs = null;

            return;
        }

        if (this.loungeHoldsCamera || this.stageHoldsCamera === true || this.talking.justOpened() || !this.talking.isLive()) {
            this.talkingUnheldSinceMs = null;

            return;
        }

        const nowMs = this.serverNow();

        if (this.talkingUnheldSinceMs === null || this.talkingUnheldSinceMs === undefined) {
            this.talkingUnheldSinceMs = nowMs;
            // Looked at again even if nothing else draws the page meanwhile
            this.timers.set(() => this.requestRender(), TALKING_RELEASE_MS + 100);
        } else if (nowMs - this.talkingUnheldSinceMs >= TALKING_RELEASE_MS) {
            this.closeTalkingCamera();
            this.talkingUnheldSinceMs = null;
        }
    }

    /**
     * Closes the talking camera; one that was open is told to the server at once (`cameraOff` on a heartbeat right away,
     * takeCameraOff()): presence forgets its hall connection, so Bring to the stage is refused from that beat on and the
     * others' Lounge drops the tile - not only once the last report is GONE_AFTER_MS old (StageGuestRules)
     */
    closeTalkingCamera() {
        const wasOpen = this.talking.isLive();
        this.talking.stop();

        if (wasOpen) {
            this.cameraOffOwed = true;
            this.onOwnConnection();
        }
    }

    /** The heartbeat's `cameraOff` (compete_controller.js heartbeatBody()): true once after the talking camera closed */
    takeCameraOff() {
        const owed = this.cameraOffOwed === true;
        this.cameraOffOwed = false;

        return owed;
    }

    /** The Lounge's Camera turned off: the lens goes off at once, not after the server's answer */
    stopTalkingCamera() {
        if (this.stageHoldsCamera !== true) {
            this.closeTalkingCamera();
            this.requestRender();
        }
    }

    /** Whether "Watch the stage here" is on (the stage panel asks) */
    watchesStage() {
        return this.stageWatch === true;
    }

    /**
     * Whether "Watch the stage here" is for this page: a pair's/team's phone outside the hall (it only follows the one that
     * competes) - never a person's own phone before its "I'm ready", never without an entry (the key would refuse it)
     */
    stageWatchOffered() {
        return this.hall.room === null && this.input !== null && (this.stageWatchable(this.input) || this.lobbyWatchable(this.input));
    }

    /**
     * A simple timer's own phone in the lobby (A4): out of the hall unless asked, so a live Stage there is watched by the
     * same one tap - the device holding the entry ("I'm ready" here), before the countdown. After Done the simple timer's
     * Lounge brings the Stage; a phone that only listens has no such Lounge and is asked there too
     */
    lobbyWatchable(input) {
        const outside = onlyListens(input.state) ? talkingCameraAllowed(input.screen) : input.screen === 'waiting';

        return talkingHall(input.state) && outside && input.ready === true && input.claimPending !== true
            && !input.takenOver && !input.secondScreen && !input.preview && !input.linkDead;
    }

    /** Which "Watch the stage here" it is: the lobby's needs no line about a partner's phone */
    stageWatchInLobby() {
        return this.input !== null && this.lobbyWatchable(this.input);
    }

    stageWatchable(input) {
        return hallOn(input.state) && Boolean(input.state?.entry) && isTeamRound(input.state) && !input.preview && !input.linkDead;
    }

    retryVideo() {
        this.video.retryNow();
        this.requestRender();
    }

    /** `online`: back into the hall or the studio at once */
    networkIsBack() {
        this.video.networkIsBack?.();
        this.leftStudios.networkIsBack();
    }

    toggleStrip() {
        this.stripHidden = !this.stripHidden;
        saveStripHidden(this.storage, this.stripHidden);
        this.requestRender();
    }

    unlockAudio() {
        this.video.unlockAudio();
    }

    /**
     * The lounge (venue-parts.md §4, lounge_panel.js): the server's voices of the hall, "Hear the talk", and whether the
     * server opened this person's microphone (as of a venue read started at `speakAsOfMs`) - the video brings itself there
     * (compete_video_runtime.js lounge(); `onHallJoined`: the hall was joined, read the venue again)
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
        owns = false,
        table = null,
        onTableRefused = null,
    } = {}) {
        this.loungeOwnsCameras = owns === true;
        this.loungeHoldsCamera = showCamera === true;
        // Their own tap in the Lounge: the Microphone the server let speak, or a table they sat down at
        this.loungeTapped = owns === true && (speak === true || table !== null);
        this.loungePlan = { voices, hear, speak, speakAsOfMs, onHallJoined, cameras, cameraConnections, camerasAsOfMs, showCamera, cameraAsOfMs, tiles, table, onTableRefused };
        this.forwardLounge();
        this.requestRender();
    }

    /**
     * The Lounge's plan to the runtime - while the phone watches the Stage alone ("Watch the stage here" in the lobby,
     * `stageOnly`) what the Lounge panel says on its way out: no voices, no tiles, nothing said
     */
    forwardLounge() {
        const plan = this.loungePlan ?? null;

        if (plan === null) {
            return;
        }

        this.video.lounge?.(this.loungeMuted === true
            ? { voices: null, hear: false, speak: false, speakAsOfMs: plan.speakAsOfMs, onHallJoined: null, cameras: null, cameraConnections: null, camerasAsOfMs: plan.camerasAsOfMs, showCamera: false, cameraAsOfMs: plan.cameraAsOfMs, tiles: [], table: null, onTableRefused: null }
            : plan);
    }

    /**
     * The cameras the lounge may draw (F2) - compete_video_runtime.js loungeCameras(). Somebody the stage shows on this
     * page is left out: they are above, never twice (the runtime keeps their camera for the stage's tile, isOnStage())
     */
    loungeCameras() {
        const cameras = this.video.loungeCameras?.() ?? [];

        return this.stageCameras.length === 0 ? cameras : cameras.filter((camera) => !this.stageCameras.includes(camera?.identity));
    }

    /** As what this page's camera is in the hall, for the heartbeat - compete_video_runtime.js ownConnection() */
    ownConnection() {
        return this.video.ownConnection?.() ?? null;
    }

    /** The listed cameras that wait for a venue read - compete_video_runtime.js camerasWaiting() */
    camerasWaiting() {
        return this.video.camerasWaiting?.() ?? [];
    }

    /**
     * The person's own camera as the lounge shows it to the others now (F2; a simple timer's talking camera, A4):
     * `{track, mirrored}` - null while none goes out for it. Mirrored unless the camera says it faces away (a puzzle
     * camera on the back); a laptop's camera says nothing and is a mirror. Only for a preview on this page: the SDK
     * never gets this track (track_copies.js)
     */
    ownLoungePicture() {
        if (this.input === null || this.video.loungeStatus?.()?.cameraShown !== true) {
            return null;
        }

        const track = this.hall.talking === true ? this.talking.track : (this.input.cameraTrack ?? null);

        if (track === null || track === undefined || track.readyState !== 'live') {
            return null;
        }

        let facing = null;

        try {
            facing = track.getSettings?.()?.facingMode ?? null;
        } catch (e) {
            facing = null;
        }

        return { track, mirrored: facing !== 'environment' };
    }

    loungeStatus() {
        const status = this.video.loungeStatus?.() ?? { inHall: false, unreachable: false, micOn: false, micError: null, hearing: 0, audioBlocked: false, publishing: false, cameraShown: false };

        // A simple timer's phone joins the hall only once there is something to see (talkingHallPlan()): until it is in,
        // nothing is down - the Stage shows its logo, never "Video can't be reached" for the second of the join
        if (this.hall.talking === true && status.inHall !== true && status.unreachable !== true) {
            return { ...status, videoRole: false };
        }

        return status;
    }

    retryLoungeMicrophone() {
        this.video.retryLoungeMicrophone?.();
    }

    /** The lounge's Microphone tapped while it is held after a long while away (compete_video_runtime.js pageAway()) */
    resumeLoungeMicrophone() {
        this.video.resumeLoungeMicrophone?.();
        this.requestRender();
    }

    /** The page hidden / shown again after `awayMs` (puzzler_away.js): on a phone its microphones stop and come back */
    pageAway(hidden, awayMs, options = {}) {
        this.video.pageAway?.(hidden, awayMs, options);
        this.requestRender();
    }

    audioBlocked() {
        return this.video.audioBlocked();
    }

    close() {
        this.closed = true;
        this.leftStudios.close();
        this.talking.stop();

        return this.video.close();
    }

    /**
     * This page was out of reach for so long that the server counts its guest as gone - it still is, or came back just now
     */
    wasGone() {
        const now = this.serverNow();

        return (this.heardAt !== null && now - this.heardAt > GUEST_GONE_MS) || (this.backAt !== null && now - this.backAt <= GUEST_GONE_MS);
    }

    /**
     * The invitation moves on (compete_video.js studioReducer()); an end is said once - when the page had shown it.
     */
    dispatch(event) {
        const before = this.studio;
        const after = studioReducer(before, { ...event, atMs: this.serverNow(), wasGone: this.wasGone() }, this.handled);

        if (after === before) {
            return;
        }

        this.studio = after;

        const ended = after?.phase === 'over' && before?.phase !== 'over' && after.outcome;

        if (ended && after.outcome === 'lost') {
            // Also on a page that never showed the invitation: they come back to a studio that is closed to them
            this.lost = { inviteId: after.inviteId, shown: false };
        } else if (this.lost.inviteId !== null && after !== null && after.inviteId !== this.lost.inviteId) {
            this.closeLost();
        }

        if (ended && after.outcome !== 'lost' && this.shownId === after.inviteId) {
            this.paint.notify(this.paint.t(`video_outcome_${after.outcome}`), ['thanks', 'left'].includes(after.outcome) ? 'success' : 'info');
        }

        this.requestRender();
    }

    /**
     * The line of the lost connection was read - not said again, also after a reload
     */
    closeLost() {
        if (this.lost.inviteId !== null) {
            saveStudioLost(this.storage, this.lost.inviteId);
            this.lost = { inviteId: null, shown: false };
            this.requestRender();
        }
    }

    /**
     * On every screen of the guest's own device but a solver's clock; the next round's start ends a line they had before
     * their eyes. A practice only hides it
     */
    lostShown({ screen, preview, takenOver, linkDead, secondScreen, practice }) {
        const solving = ['countdown', 'running'].includes(screen);
        const notHere = preview || takenOver || linkDead || secondScreen || practice;

        if (this.lost.shown && solving) {
            this.closeLost();
        }

        const shown = this.lost.inviteId !== null && !solving && !notHere;
        this.lost.shown ||= shown;

        return shown;
    }

    // ---- painting (the controller's painters skip what did not change)

    render(input, hall, strip, wakeTapShown = false) {
        const { field, shown, data, t, tc } = this.paint;
        const snapshot = this.video.snapshot();
        const inStudio = studioHoldsPhone(this.studio);
        const invite = studioView(this.studio, { cameraDevice: hall.room === 'camera' || inStudio, screen: input.screen, serverNowMs: input.serverNowMs });

        this.studioOnScreen = invite.panel !== null ? 'on' : (invite.prompt || invite.back ? 'offer' : null);

        if (invite.prompt || invite.back || invite.panel !== null) {
            this.shownId = this.studio?.inviteId ?? null;
        }

        // The quiet line: the studio's connection while in it, the hall's otherwise - nothing loud, nothing blocking
        const link = inStudio ? snapshot.studio : (hall.room === null ? 'off' : snapshot.hall);
        const status = videoStatus({ link, quality: inStudio ? snapshot.studioQuality : snapshot.quality });
        // "Video on" would read as their own camera's: nobody gets it where the phone only listens - only trouble is said
        field('videoStatus', status === '' || (status === 'live' && hall.listen === true) ? '' : t(`video_status_${status}`));
        data('video', status);
        shown('videoRetry', status === 'unreachable');

        // The host's voice - "speaking" only while the hall is there (not while it reconnects); "tap to hear the host"
        // only when "Tap here once" is not up already
        const speaking = hall.room !== null && !inStudio && snapshot.hall === 'connected' && !this.hosts.silenced ? snapshot.speaking : [];
        audioSession.hostTalks(speaking.length > 0);
        shown('videoSpeaking', speaking.length > 0);
        field('videoSpeaking', speaking.length > 0 && speaking[0] !== '' ? t('video_host_speaking_name', { name: speaking[0] }) : t('video_host_speaking'));
        // The hosts' row asks for its own voices. Where it does not (silenced; a simple timer that never asked for them) only
        // for a voice of the Lounge held back - nobody solving hears one
        const rowAsks = this.hosts.asksForTap({ screen: input.practice ? '' : input.screen, may: this.mayHearHosts(input, hall), byTap: talkingHall(input.state) });
        const heldBack = !HOSTS_SCREENS.includes(input.screen) || (!SOLVING.includes(input.screen) && snapshot.loungeVoices > 0);
        shown('videoAudioTap', snapshot.audioBlocked === true && !wakeTapShown && !rowAsks && heldBack);
        this.paintHosts(input, hall, snapshot, status, wakeTapShown);

        // The others - the strip only once it has a camera to show (2026-12-21): "0 other participants · No other cameras
        // yet" was one more box saying "nothing here", against the ready count above it. What is sent stays the plan's
        shown('videoStrip', strip.shown && snapshot.cameras > 0);
        shown('videoStripTiles', strip.tiles);
        // Their cards show names now: why, once, in the place of their number
        const isAway = strip.tiles && snapshot.picturesAway === true;
        shown('videoStripAway', isAway);
        shown('videoStripTitle', !isAway);
        // A round without the box picture that is not over: once this person has finished, why nobody is there yet - then
        // that alone, never "No other cameras yet" beside it
        const afterRound = strip.shown && this.people.camerasAfterRound === true && ['finished', 'after'].includes(input.screen);
        shown('videoStripAfterRound', afterRound);
        shown('videoStripEmpty', strip.tiles && snapshot.cameras === 0 && !snapshot.namesLoading && !afterRound);
        field('videoStripTitle', snapshot.namesLoading ? t('video_names_loading') : tc('video_strip_title', snapshot.cameras));
        // Never let them think that the others see them
        const hostsOnly = hall.room === 'camera' && hall.listen !== true && !inStudio ? this.people.cameraHostsOnly : null;
        shown('videoHostsOnly', hostsOnly !== null);
        field('videoHostsOnly', hostsOnly === null ? '' : t('video_hosts_only', { round: hostsOnly }));
        field('videoStripToggle', t(this.stripHidden ? 'video_strip_show' : 'video_strip_hide'));

        // The invitation
        shown('videoInvite', invite.prompt);
        field('videoInviteLeft', invite.prompt ? t('video_invite_left', { time: formatSecondsLeft(invite.secondsLeft) }) : '');
        field('videoInviteError', invite.error ? t(`video_invite_error_${invite.error}`) : '');
        this.disabled('inviteJoin', invite.busy);
        this.disabled('inviteDecline', invite.busy);
        shown('videoInviteElsewhere', invite.elsewhere);
        shown('videoStudioBack', invite.back);
        shown('videoStudioLost', this.lostShown(input));

        // On air
        const names = snapshot.studioNames
            .map((person) => (person.host && person.name !== '' ? t('video_studio_host', { name: person.name }) : person.name))
            .filter((name) => name !== '');
        shown('videoStudio', invite.panel !== null);
        data('studio', invite.panel ?? '');
        field('videoStudioTitle', invite.panel === null ? '' : t(`video_studio_${invite.panel}`));
        field('videoStudioPeople', invite.panel !== 'on_air' ? '' : (names.length > 0 ? t('video_studio_people', { names: names.join(', ') }) : t('video_studio_alone')));
        shown('videoStudioMic', invite.panel === 'on_air' && snapshot.micError === null && (snapshot.micOn || snapshot.micMuted));
        shown('videoStudioMicOn', !snapshot.micMuted);
        shown('videoStudioMicOff', snapshot.micMuted === true);
        field('videoStudioMic', t(snapshot.micMuted ? 'video_studio_unmute' : 'video_studio_mute'));
        field('videoStudioMicError', invite.panel === 'on_air' && snapshot.micError ? t('video_studio_mic_blocked') : '');

        // The second screen
        shown('videoSecondOffer', secondScreenOffered({
            available: true,
            state: input.state,
            screen: input.screen,
            otherDeviceActive: input.otherDeviceActive,
            preview: input.preview,
        }));

        if (input.screen === 'second_screen') {
            field('videoSecondLine', secondScreenLine(input.view, t));
            shown('videoSecondNoHost', snapshot.hostTiles === 0);
            shown('videoSecondAway', snapshot.hostTiles > 0 && snapshot.picturesAway === true && !strip.tiles);
            shown('videoWatchLink', input.state?.round?.settings?.studio === true);
        }
    }

    /** The hosts' row (templates/compete/_hosts_row.html.twig): one state at a time (hosts_voice.js view()) */
    paintHosts(input, hall, snapshot, status, wakeTapShown) {
        const { field, shown, data, t } = this.paint;
        const connected = snapshot.hall === 'connected';
        const facts = {
            screen: input.practice ? '' : input.screen,
            may: this.mayHearHosts(input, hall),
            byTap: talkingHall(input.state),
            blocked: snapshot.audioBlocked === true,
        };
        this.hostsSound = this.hosts.sound(facts);
        const row = this.hosts.view({
            ...facts,
            live: this.hostsLive,
            talking: connected ? (snapshot.talking ?? []) : [],
            calling: connected && snapshot.calling === true,
            listed: connected ? (snapshot.listed ?? null) : null,
            lost: connected ? (snapshot.hostLost ?? null) : null,
            present: connected && snapshot.hostHere === true,
            offline: input.online === false || ['retrying', 'unreachable'].includes(status),
            tapAsked: wakeTapShown,
            offered: this.hearOffered(),
        });
        const solving = SOLVING.includes(input.screen);

        data('hosts', row.state);
        // Silenced with a host live: the row must stay, it has the only "Sound on" (compete.scss, a round still to solve)
        data('hostsLive', this.hostsLive || (connected && snapshot.calling === true) ? '1' : '0');
        shown('hostsVoice', ['talking', 'quiet', 'not_live'].includes(row.state));
        shown('hostsSilenced', row.state === 'silenced');
        shown('hostsTap', row.state === 'tap');
        shown('hostsHear', row.state === 'hear');
        shown('hostsNote', row.state === 'lost' || row.state === 'offline');

        // The words of a state that is gone stay in its hidden part
        if (row.state === 'talking') {
            field('hostsLine', row.name === '' ? t('video_hosts_talking') : t('video_hosts_talking_name', { name: row.name }));
        } else if (row.state === 'quiet') {
            field('hostsLine', t('video_hosts_quiet'));
        } else if (row.state === 'not_live') {
            field('hostsLine', t('video_hosts_not_live'));
        } else if (row.state === 'offline') {
            field('hostsNoteTitle', t('video_hosts_offline'));
            field('hostsNoteText', t('video_hosts_offline_help'));
        } else if (row.state === 'lost') {
            field('hostsNoteTitle', row.name === '' ? t('video_hosts_lost') : t('video_hosts_lost_name', { name: row.name }));
            field('hostsNoteText', solving ? t('video_hosts_lost_solving') : t('video_hosts_lost_waiting'));
        }
    }

    disabled(part, value) {
        const element = this.parts.get(part);

        if (element && element.disabled !== value) {
            element.disabled = value;
        }
    }
}

/**
 * The second screen's line under the clock: waiting, the time to the start, the time left, the end.
 */
export function secondScreenLine(view, t) {
    switch (view?.screen) {
        case 'scheduled':
        case 'countdown':
            return t('starts_in', { time: countdownText(view.countdownMs) });
        case 'running':
            return view.remainingMs === null ? '' : t('left', { time: clockText(view.remainingMs, { limitMs: view.limitMs, ceil: true }) });
        case 'ended':
            return t('video_second_ended');
        default:
            return t('waiting');
    }
}
