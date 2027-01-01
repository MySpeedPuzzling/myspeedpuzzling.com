/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { createClock, fetchServerTime } from '../online/clock_sync.js';
import { settingOn } from '../online/round_settings.js';
import {
    adoptRoundClock,
    adoptState,
    countdownDigit,
    deriveView,
    formatClock,
    HEARTBEAT_TIMEOUT_MS,
    heartbeatEveryMs,
    isLiveClock,
    needsNewerState,
    needsStateFetch,
    nextStateCheckAt,
    pushAction,
    readClock,
    resultSeconds,
    sameTopics,
    waitsForStart,
} from '../online/round_state.js';
import { paintPuzzleCard, puzzleCard, puzzleCardLines, revealClock } from '../online/round_puzzle.js';
import { StateCatchUp } from '../online/state_catch_up.js';
import { createBeforeUnloadHandler, openEventOutbox, uuidv7 } from '../online/event_outbox.js';
import { openMediaOutbox } from '../online/media_outbox.js';
import { TimelapseCapture, timelapseCapturing } from '../online/timelapse.js';
import { BURST_CONTENT_TYPE, createFrameBuffer } from '../online/frame_buffer.js';
import { Camera } from '../online/camera.js';
import { ScreenWakeLock } from '../online/wake_lock.js';
import { Beeps } from '../online/beeps.js';
import { PuzzlerAway } from '../online/puzzler_away.js';
import { HearHelp } from '../online/hear_help.js';
import { createVoiceContext, unlockVoiceContext } from '../online/page_voice.js';
import { ReadyTodos, todoPlan } from '../online/ready_todos.js';
import { TestSound } from '../online/sound_check.js';
import { CallsConsent, CallsLine } from '../online/calls_consent.js';
import { TimelapseConsent } from '../online/timelapse_consent.js';
import { FrameGrabber } from '../online/frame_grabber.js';
import { countsForConnection, createCompeteApi, isDeadLink } from '../online/compete_api.js';
import {
    answerReach,
    asksReadyOf,
    autoConfirmOf,
    autoReadyStep,
    browserStorage,
    buildEvent,
    CAMERA_NONE,
    cameraModeOf,
    cameraWatchers,
    cameraWanted,
    checklistRows,
    CONNECTION_FAILURES_SHOWN,
    connectionStatus,
    clockText,
    countdownText,
    lobbyCountdownText,
    plannedStartText,
    deviceIdFrom,
    fill,
    finishCaption,
    filmsBeforeReady,
    followsTeam,
    GO_ON_WAITS_AT_MOST_MS,
    GO_SHOWN_MS,
    goesOnByItself,
    goneSince,
    isInTheMiddle,
    isTeamRound,
    loadConsent,
    loadConsentBroadcast,
    consentData,
    loadIntroSeen,
    loadProgress,
    markAlive,
    memoryStorage,
    nextDisplayChangeAt,
    nextPeriodicPhotoAt,
    photosAgreed,
    PRACTICE_MINUTES,
    practiceAllowed,
    practiceEndsNow,
    practiceStartAt,
    practiceState,
    practiceUndone,
    readiness,
    readPieces,
    recordingAllowed,
    LATE_MAX_MS,
    LATE_WATCH_MS,
    RELOAD_DECIDE_WITHIN_MS,
    reportKnown,
    resultReport,
    reloadReported,
    runKeyOf,
    saysTheSame,
    saveConsent,
    saveIntroSeen,
    saveProgress,
    screenFor,
    shortClock,
    startBanner,
    startsInText,
    TAKEOVER_GRACE_MS,
    FinishTap,
    TapHold,
    takeoverVerdict,
    undoAccepted,
    undoGuardLeftMs,
    undoLeftMs,
    wakeTapNeeded,
    waitsFor,
    waitsForHost,
    wakeTapText,
    pageNames,
    cameraMissing,
    codePartners,
    CONFIRM_POLL_MS,
    confirmationPollMs,
    mergeFinishTaps,
    ownTapMoment,
    resultRemoved,
    resultSettled,
    deskPollMs,
    personDecision,
    controlsOffer,
    deviceLook,
    devicePlan,
    nextDeviceMode,
    evidenceWanted,
    loadDeviceMode,
    openedFromPairing,
    PAIRED_BUFFER_MAX_BYTES,
    PAIRED_BUFFER_SECONDS,
    PAIRED_POLL_MS,
    pageFinish,
    localPiecesStand,
    pageStop,
    stopAccepted,
    stopBack,
    pairingLive,
    pairingPollMs,
    pairingsOf,
    pairKey,
    PARTNER_SILENT_MS,
    partnerSilenceMs,
    readyBlocker,
    readyRoles,
    rolesStale,
    saveDeviceMode,
    takenByPartner,
    unpairedElsewhere,
    waitReason,
    withoutEndedPairs,
} from '../online/compete_flow.js';
import { DEFAULT_SECONDS as BUFFER_SECONDS } from '../online/frame_buffer.js';
import { hallOn, LOAD_RETRY_MS as VIDEO_RETRY_MS, loadSecondScreen, saveSecondScreen } from '../online/compete_video_basics.js';
import { LeftStudios } from '../online/studio_left.js';
import {
    detectionLoadWanted,
    detectionMode,
    LOAD_RETRY_MS as DETECTION_RETRY_MS,
    MODE_OFF,
    MODE_ON,
    reloadForDetection,
} from '../online/compete_detection_basics.js';
import { OfficialResultsEvents } from '../official_results_events.js';
import { chooseTranslation } from '../translation_choice.js';
import { createPanelHost, PANEL_ATTRIBUTE, panelTexts, readPanelTexts } from '../online/panels.js';
import { CAMERAS_SILENCE_MS } from '../online/paced_reader.js';
import { PEOPLE_MESSAGE, PeopleDirectory, VENUE_MESSAGE } from '../online/people.js';
import { startBeepsHere } from '../online/round_settings.js';

/**
 * The participant's page of an online round (templates/compete/page.html.twig, docs/features/online-competitions/
 * README.md §5.2-§5.6, §5.10) - a thin shell over the plain modules in assets/online/:
 *
 * - clock: the server's time (clock_sync.js) from `/-/time` and every API answer; synced at load, on every return to
 *   the page, when a start is learned and right after it;
 * - state: the first one from the page, then the Mercure stream of the event's rounds (official_results_events.js; another
 *   round's clock = the state is fetched, round_state.js pushAction()) and fetches - on
 *   (re)connect, on return, 2 s before / 1 s after the start, whenever a heartbeat's hashes (the round clock's, the
 *   online timing settings') or round differ, and within a second of the organiser saving the settings (the
 *   `online.settings` push - round_state.js needsStateFetch()) and of a reveal of the round's puzzle (the
 *   `online.puzzle` push, a state check at the known reveal moment - the puzzle at GO, round_puzzle.js); the newest
 *   wins by asOfMs (round_state.js adoptState / adoptRoundClock). New settings apply as the state changes: live video, see each other and the studio at once
 *   (compete_video_page.js plans by the state), time's up asks by the newest measure, finish detection switches between
 *   `shadow` and `on` before GO (the organiser can't change it after) and `off` stops the detector - a page without the
 *   detection parts offers a reload instead (compete_detection_basics.js reloadForDetection());
 * - heartbeat (round_state.js heartbeatEveryMs()): device, camera, clock quality, visibility, outbox counts, the start
 *   the page holds; `takenOverBy` = another device - this one gives way once its own claim is older (compete_flow.js
 *   takeoverVerdict()). Every 3 s while a start may come - its answer carries the round's clock, so a phone whose live
 *   stream delivers nothing still counts down (start-precision.md) -, then every 15 s, every 5 s while the round runs
 *   and the Mercure stream is not live: "End now" then reaches the phone that way;
 * - events through the event outbox and photos through the media outbox (stored on the phone first, sent until
 *   acknowledged) - nothing is recorded before the participant agreed to the photos, nothing at all in an organiser's
 *   preview;
 * - the screens (compete_flow.js screenFor()), the stopwatch on requestAnimationFrame, the Finished button with its
 *   10-second undo, time's up with the pieces question, a 1-minute practice that sends nothing;
 * - live video, when the page has its video parts (a media server, `data-compete-video-value`) and the round's video is
 *   on (contract phase-1b.md stream VP): compete_video_page.js (a chunk of its own, loaded then) decides on every frame
 *   drawn with compete_video.js, joins the hall through compete_video_runtime.js with the very camera track the frame
 *   grabber reads, plays the host's voice, shows the others, takes the phone into the studio and back; a second screen
 *   watches. Video never touches the clock, the screens or what is recorded - a failure there leaves the page competing
 *   as without it;
 * - finish detection, when the page has its detection parts (the round's detection was not `off` when it loaded -
 *   `data-compete-detection-value`, Phase 2 stream P2I): compete_detection_page.js (a chunk of its own, loaded from the
 *   checklist on) runs the detector worker on the frame grabber's frames - the set-up test, then the round's finish
 *   machine; a candidate is recorded like a Finished tap (`finish.candidate` + its photo + its burst), shown in `on`
 *   mode - only while the running screen is up (never after the participant's own Finished tap). The Finished button
 *   stays; a failure there is button-only, never a blocked page - said, and recorded as `detector.changed`.
 *
 * - two devices (docs/features/online-competitions/venue.md §4): this device's mode (compete_flow.js DEVICE_MODES -
 *   `both` alone, `camera` or `controls` in a pairing, kept on the device; `#paired` from /pair makes it the Done
 *   button), told to the server with every `device.ready` (readyRoles()). The finish shown is of whichever device
 *   (pageFinish() over the state's `runTaps` and this device's own taps); the entry's signal (`online.entry`, a private
 *   topic) and a poll every 15 s while a paired round runs bring the other device's Done, undo and roles. A camera device
 *   with a partner keeps 60 s of frames and takes the photo and the burst of the other device's Done from them. Sound on
 *   one device only. "Use a second device" shows a pairing code with its QR code. Finished is on every device
 *   (deviceLook(): smaller on the one that films while the other answers); a device not heard of for 45 s is said to be
 *   gone, with the way to film here; "Use only this device" ends the pairing (`device.unpaired`) - the other one says so.
 *
 * - panels (venue-parts.md §0): every assets/online/*_panel.js registers itself (panels.js register()) and is in this
 *   chunk; the page only mounts them into templates/compete/_panels.html.twig on the screens they allow and passes the
 *   state on (panelsTick()) - a panel's error never reaches the clock or Finished. Nothing here knows a panel by name.
 *
 * One document for the whole session: no Turbo visit, no history change (iOS mutes the camera on them, README §5.5).
 */

const RENDER_EVERY_MS = 50;
// Not entered / no round yet: the state is looked at this often
const SLOW_POLL_MS = 60000;
// The state fetch of a page held on a round's open end (state `round.heldForEnd`, OnlineAccess::roundWithOpenEnd())
const HELD_POLL_MS = 5000;
// A phone that only follows its pair/team, without a live stream: the team's round that runs is read this often
const FOLLOW_POLL_MS = 30000;
// The next round's state is here and waits (waitsToGoOn()): read again this often, at once when a beat says something new
const WAITING_READ_MS = 15000;
// The longest single wait of the state-check timer (it re-plans itself)
const MAX_TIMER_MS = 10 * 60 * 1000;
// iOS mutes the camera for a moment on many occasions - logged as lost only when it lasts
const MUTE_GRACE_MS = 1000;
const REOPEN_DELAY_MS = 600;
// A return after this long in the background is said out loud
const HIDDEN_WARNING_MS = 3000;
// The start photo is taken only when the page was there at GO
const START_PHOTO_WITHIN_MS = 3000;
// A still asked for during Switch camera waits this long for the other camera's first picture (stillOf())
const STILL_AFTER_SWITCH_MS = 3000;
// ...and takes the ring's frame of the moment from this far (a switch takes 1-3 s; the frame keeps its own time)
const RING_STILL_WITHIN_MS = 5000;
// A push without asOfMs (an older payload) - the state is fetched, spread over this much time
const REFRESH_JITTER_MS = 2000;
// The organiser saved the online timing settings: every open page fetches its state - spread over this much time
const PUSH_REFRESH_JITTER_MS = 1000;
const NOTICE_MS = 7000;
// The heartbeat's timer, and the spread of the beat after a start was learned
const HEARTBEAT_TICK_MS = 250;
const START_BEAT_JITTER_MS = 1000;
// The clock samples after a start was learned: spread over this long
const START_SYNC_SPREAD_MS = 4000;
// The API answers that are clock samples besides /-/time
const CLOCK_SAMPLE_REQUESTS = ['heartbeat', 'state'];
const CLOCK_SCREENS = ['waiting', 'countdown', 'running', 'finished', 'timeup'];
const COMPETING_SCREENS = ['countdown', 'running', 'finished'];
// A page that comes to a round with extra time later than this after the limit does not beep for it (extra-time.md)
const LIMIT_BEEP_WITHIN_MS = 10000;

/**
 * The panels of the page (venue-parts.md §0): every assets/online/<name>_panel.js, imported once with this chunk - each
 * calls panels.js register(). A module that throws while it loads is left out, the page goes on without it.
 */
function loadPanelModules() {
    const modules = require.context('../online', false, /_panel\.js$/);

    for (const key of modules.keys()) {
        try {
            modules(key);
        } catch (e) {
            console.error(`Compete panel module ${key} failed to load`, e);
        }
    }
}

loadPanelModules();

export default class extends Controller {
    static targets = ['initialState', 'video', 'cameraBox', 'notice', 'consentBox', 'consentButton', 'readyButton', 'piecesInput', 'piecesError', 'pairingQr', 'filmConsentBox', 'filmConsentButton', 'filmConsent'];

    static values = {
        participantId: String,
        urls: Object,
        connect: Object,
        texts: Object,
        inApp: Boolean,
        // The consent card carries the Broadcast's line (venue-parts.md §3 "As built: B") - fixed at the page's load
        broadcastLine: Boolean,
        // Live video's endpoints - only on a page with its video parts (a media server configured)
        video: Object,
        // Finish detection's assets (OnlineDetectorAssets) - only on a page with its detection parts
        detection: Object,
    };

    connect() {
        this.disableTurboDrive();
        this.collectElements();

        this.preview = this.connectValue?.status === 'organiser_confirm_required';
        const deviceStorage = browserStorage();
        // An organiser's preview keeps nothing - it is not the participant
        this.storage = this.preview || deviceStorage === null ? memoryStorage() : deviceStorage;
        // The device's own switches (round_settings.js: "Beeps before the start"…) - the ones its panels keep
        this.deviceStorage = deviceStorage;
        this.deviceId = deviceIdFrom(this.preview ? memoryStorage() : this.storage, () => uuidv7());
        this.participantId = this.participantIdValue;
        // What this device is for (venue.md §4) - a device opened from /pair is the Done button of the pair
        this.deviceMode = loadDeviceMode(this.storage, this.participantId);

        if (!this.preview && openedFromPairing(window.location.hash)) {
            this.deviceMode = 'controls';
            saveDeviceMode(this.storage, this.participantId, this.deviceMode);

            try {
                window.history.replaceState(window.history.state, '', window.location.pathname + window.location.search);
            } catch (e) {
                // `#paired` stays in the address bar - a reload makes it the Done button again, harmless
            }
        }

        // The device holding the entry the last heartbeat named, and the pairing code on screen
        this.lastHolder = null;
        this.pairing = null;
        // Pairs this device ended ("Use only this device"), until the server's state no longer lists them
        this.endedPairs = new Set();
        // Another device ended the pairing: this one says so and records nothing until it is chosen again
        this.unpaired = false;
        // "Film with this device" / "Use only this device" waits for the photos to be agreed to: 'film' | 'alone' | 'claim'
        this.filmAsk = null;
        // No answer for a while, then one again - what it says about the other device is old for a moment
        this.reachableSince = null;
        // "Tap here once" goes, but its place stays until this tap is over
        this.wakeHold = new TapHold();
        // The Finished button's touch, until its click makes it a finish (a scroll never does)
        this.finishTap = new FinishTap();
        // "I have not finished" in the extra time counts a completed tap the same way (extra-time.md)
        this.stopTap = new FinishTap();
        this.state = this.readInitialState();
        this.roundId = this.state?.round?.id ?? null;
        // The run = the start of the round clock: the Finished taps and the pieces are kept per run (compete_flow.js)
        this.runKey = runKeyOf(this.state);
        this.consent = loadConsent(this.storage, this.participantId);
        this.consentBroadcast = loadConsentBroadcast(this.storage, this.participantId);
        // The simple timer's welcome was read (join-link.md §3.1) - its own mark, never the photo consent
        this.introSeen = loadIntroSeen(this.storage, this.participantId);
        this.progress = loadProgress(this.storage, this.participantId, this.roundId, this.runKey);
        // Loaded again on a device that was ready: `page.reloaded` once the clock says the round ran then (noteReload())
        // - how long the page before it was gone is read before this one marks itself alive
        this.reloadCheck = this.progress.ready && !this.preview
            ? { atPerf: performance.now(), goneMs: goneSince(this.storage, this.participantId, this.roundId, Date.now()) }
            : null;
        this.connectStatus = this.connectValue?.status ?? 'anonymous';
        this.connectFailed = false;

        this.linkDead = false;
        // The team's other phone took over before this page was loaded again: no camera and no Finished until the first
        // heartbeat answers. Only in a pair/team - one person's own device is trusted until it is told otherwise - and never
        // on a device connected by code since: its Finished button is there always
        this.takenOver = this.progress.ready && this.progress.takenOver && isTeamRound(this.state)
            && (codePartners(this.state, this.deviceId) ?? []).length === 0;
        this.takenOverRemembered = this.takenOver;
        this.otherDeviceActive = false;
        // This page's last claim of the link ("I'm ready", "Use this device instead") - takeoverVerdict()
        this.claim = null;
        this.recheckAfterClaim = false;
        this.recheckTimer = null;
        this.practice = null;
        this.lastOkAt = null;
        // Requests in a row without an answer / answered with an error (connectionStatus())
        this.noAnswers = 0;
        this.failedAnswers = 0;
        this.lastPeriodicMs = null;
        this.periodicBusy = false;
        // The start (startedAtMs) whose running clock this page showed - time's up is live only after it
        this.sawRunning = null;
        this.hiddenAt = null;
        this.offlineSince = null;
        this.screen = null;
        this.shownScreen = null;
        this.view = deriveView(this.state, Date.now());
        this.painted = new Map();
        this.renderWanted = true;
        this.lastRenderAt = 0;
        // When the clock on screen changes next (compete_flow.js nextDisplayChangeAt()) - rendered in that frame
        this.nextChangeAt = null;
        this.cameraLostRecorded = false;
        this.eventsOutbox = null;
        this.mediaOutbox = null;
        this.stateFetch = null;
        // When the state was read last (performance.now()), and the next round's while the page holds it back
        this.stateReadAt = performance.now();
        this.heldBack = null;
        this.streamsStarted = 0;
        // The other rounds of the event whose last push said that they count down or run
        this.otherLiveRounds = new Set();
        this.catchUp = new StateCatchUp({ refresh: () => this.refreshState(), state: () => this.state });
        this.closed = false;
        // A tap on this page since it loaded - the sound and Safari's screen lock wait for one (wakeTapNeeded())
        this.touched = false;
        this.setUpVideo();
        this.setUpDetection();

        this.clock = createClock({
            fetchTime: () => fetchServerTime(this.urlsValue.time),
            onJump: ({ deltaMs }) => this.afterClockJump(deltaMs),
            onChange: () => this.requestRender(),
        });
        this.api = createCompeteApi({
            urls: {
                ...this.urlsValue,
                connect: this.connectValue?.url ?? null,
                videoToken: this.videoConfig?.urls?.token ?? null,
                // Names for live video and the live board (people.js) - the page has the address with or without video
                people: this.videoConfig?.urls?.people ?? this.urlsValue?.people ?? null,
                studioAnswer: this.urlsValue?.studioAnswer ?? null,
            },
            // The light requests only (Redis, a few reads): events and photos write to the database and come in bursts -
            // their slow answers would push the precise samples out of the clock's window (only the newest WINDOW_SIZE count)
            onSample: (sample, name) => {
                if (CLOCK_SAMPLE_REQUESTS.includes(name)) {
                    this.clock.observe(sample);
                }
            },
            onAnswer: (name, answer) => this.noteAnswer(name, answer),
        });
        this.clock.sync();
        // "Leave the studio" a page before this one could not tell: now - with or without live video
        this.leftStudios = new LeftStudios({ api: this.api, storage: this.storage, participantId: this.participantId });

        this.frameBuffer = createFrameBuffer({ now: () => this.clock.toServerMs(performance.now()) });
        // The panels' mount elements (templates/compete/_panels.html.twig) - mounted from the first render on
        this.panels = createPanelHost({
            element: (name) => this.element.querySelector(`[${PANEL_ATTRIBUTE}="${name}"]`),
            context: (name, element) => this.panelContext(element),
        });
        this.camera = new Camera({
            storage: deviceStorage,
            onChange: () => this.cameraChanged(),
            onTrackEvent: (event) => this.cameraTrackEvent(event),
        });
        this.element.dataset.facing = this.camera.facing;
        // Switch camera on the round's screens is under way (switchCameraInRound()); resolves when it is over
        this.cameraSwitching = false;
        this.cameraSwitched = null;
        // The switch whose end a ready waits for to be told again (announceReady()) - one telling per switch
        this.announceAfterSwitch = null;
        this.grabber = new FrameGrabber({ video: this.videoTarget, toServerMs: (perf) => this.clock.toServerMs(perf) });
        // The time-lapse (venue.md §5) - its own consent, behind all evidence in the outbox
        this.timelapse = new TimelapseCapture({ grab: () => this.grabber.timelapse(), enqueue: (item) => this.enqueueMedia(item) });
        this.wakeLock = new ScreenWakeLock({ onChange: () => this.requestRender() }).attach();
        this.beeps = new Beeps();
        // The page in the background: away at once, microphones stopped, camera and sound back (puzzler_away.js)
        this.away = new PuzzlerAway({ host: this });

        // Loaded again after "I'm ready" (a reload, a discarded tab): the screen lock at once where a browser grants it
        // without a tap (Chrome); Safari waits for the first tap, the sound everywhere - "Tap here once" asks for it
        if (this.progress.ready && !this.preview) {
            this.wakeLock.request();
        }

        this.timelapseConsent = new TimelapseConsent({
            api: this.api,
            storage: this.storage,
            participantId: this.participantId,
            preview: this.preview,
            refresh: () => this.refreshState(),
        });
        // Whether others may see the camera while people puzzle (call-while-puzzling.md): the question and the line afterwards
        this.calls = new CallsConsent({
            api: this.api,
            storage: this.storage,
            participantId: this.participantId,
            deviceId: this.deviceId,
            video: this.videoConfig !== null,
            preview: this.preview,
            people: () => this.peopleDirectory(),
            stamp: () => this.clock.stamp(),
            changed: () => this.requestRender(),
        });
        this.callsLine = new CallsLine({ root: this.element, calls: this.calls, changed: () => this.requestRender() });
        this.readyTodos = new ReadyTodos({
            root: this.element,
            sound: this.testSound(() => this.readyTodos.played()),
            timelapse: this.timelapseConsent,
            calls: this.calls,
            saveHeard: (heard) => this.saveHeard(heard),
            takePhoto: () => this.takeEmptyMat(),
            changed: () => this.requestRender(),
        });
        this.hearHelp = new HearHelp({
            root: this.element,
            sound: this.testSound(() => this.hearHelp.played()),
            saveHeard: (heard) => this.saveHeard(heard),
        });

        this.openOutboxes();
        this.startStream();
        this.listen();

        this.lastBeatAt = performance.now();
        // Ticks four times a second; beats when heartbeatEveryMs() says one is due
        this.heartbeatTimer = window.setInterval(() => this.heartbeatTick(), HEARTBEAT_TICK_MS);
        this.firstBeatTimer = window.setTimeout(() => this.beat(), 800 + Math.random() * 1200);
        this.scheduleStateCheck();
        this.ensureConsentRecorded();

        if (this.connectStatus === 'auto') {
            this.connectProfile(false);
        }

        this.boundLoop = () => this.loop();
        this.frame = window.requestAnimationFrame(this.boundLoop);
        this.render();
    }

    disconnect() {
        this.closed = true;
        this.panels?.close();
        window.cancelAnimationFrame(this.frame);
        window.clearInterval(this.heartbeatTimer);
        window.clearTimeout(this.firstBeatTimer);
        window.clearTimeout(this.startBeatTimer);
        window.clearTimeout(this.startSyncTimer);
        window.clearTimeout(this.stateCheckTimer);
        window.clearTimeout(this.noticeTimer);
        window.clearTimeout(this.muteTimer);
        window.clearTimeout(this.refreshTimer);
        this.stopWaitingToGoOn();
        this.catchUp?.close();
        window.clearTimeout(this.recheckTimer);
        this.unlisten();
        this.stream?.close();
        window.clearTimeout(this.videoLoadTimer);
        this.leftStudios?.close();
        this.videoPage?.close().catch(() => {});
        this.videoPage = null;
        window.clearTimeout(this.detectionLoadTimer);

        try {
            this.detectionPage?.close();
        } catch (e) {
            // Gone already
        }

        this.detectionPage = null;

        try {
            this.voiceContext?.close?.()?.catch?.(() => {});
        } catch (e) {
            // Closed already
        }

        this.readyTodos.close();
        this.calls.close();
        this.callsLine.close();
        this.hearHelp.close();
        this.timelapse.close();
        this.grabber.stop();
        this.camera.stop();
        this.frameBuffer.cancelAll();
        this.wakeLock.release();
        this.wakeLock.detach();
        this.beeps.close();
        this.away.close();
        this.clock.close();
        this.eventsOutbox?.close();
        this.mediaOutbox?.close();
    }

    // ---- actions

    // The welcome's button comes disabled from the server: a tap before this controller is there would send the form
    // as a plain GET (a reload, nothing recorded). Once it is connected it takes the tap - a box, where there is one,
    // still decides
    consentButtonTargetConnected(button) {
        button.disabled = this.hasConsentBoxTarget && !this.consentBoxTarget.checked;
    }

    consentChanged() {
        if (this.hasConsentBoxTarget && this.hasConsentButtonTarget) {
            this.consentButtonTarget.disabled = !this.consentBoxTarget.checked;
        }
    }

    giveConsent(event) {
        event?.preventDefault();

        // The welcome's button is the confirmation itself since 2026-12-21 (no box); a page with the box still asks it
        if (this.hasConsentBoxTarget && !this.consentBoxTarget.checked) {
            return;
        }

        this.acceptPhotos();
        this.ensureConsentRecorded();
        this.unlockFromWelcome();
        this.render();
    }

    /**
     * The welcome's tap unlocks the beeps and the host's voice too (browsers grant them only from a tap): a page that gets
     * ready by itself later (ready-step.md) has had no other tap
     */
    unlockFromWelcome() {
        this.beeps.unlock();
        this.voiceUnlock();
    }

    acceptPhotos() {
        // What this card said: with the Broadcast's line only when the page carried it (consentData())
        const broadcast = this.hasBroadcastLineValue && this.broadcastLineValue === true;
        this.consent = true;
        this.consentBroadcast = broadcast;

        if (!this.preview) {
            saveConsent(this.storage, this.participantId, Date.now(), broadcast);
        }

        if (isTeamRound(this.state)) {
            this.progress.teamConsent = this.state.team.id;

            if (broadcast) {
                this.progress.teamConsentBroadcast = true;
            } else {
                delete this.progress.teamConsentBroadcast;
            }

            // Recorded for this pair/team, whatever was agreed to for another one
            this.progress.consentSent = false;
            this.saveProgress();
        }

        this.clearConsentBox();
    }

    /**
     * Another round asks again for a pair/team - with a box nobody ticked for it yet
     */
    clearConsentBox() {
        if (this.hasConsentBoxTarget && this.hasConsentButtonTarget) {
            this.consentBoxTarget.checked = false;
            this.consentButtonTarget.disabled = true;
        }

        if (this.hasFilmConsentBoxTarget && this.hasFilmConsentButtonTarget) {
            this.filmConsentBoxTarget.checked = false;
            this.filmConsentButtonTarget.disabled = true;
        }
    }

    /**
     * The simple timer's "Continue" (join-link.md §3.1): no photos, so nothing to agree to and nothing recorded - the
     * welcome only said what happens
     */
    continueIntro(event) {
        event?.preventDefault();
        this.introSeen = true;

        if (!this.preview) {
            saveIntroSeen(this.storage, this.participantId, Date.now());
        }

        this.unlockFromWelcome();
        this.render();
    }

    ready() {
        // The tap unlocks the beeps, the host's voice and the wake lock (browsers grant them only from a tap)
        this.touched = true;
        this.beeps.unlock();
        this.voiceUnlock();
        this.wakeLock.request();

        if (!this.mayBeReady(this.clock.quality())) {
            return;
        }

        this.becomeReady();
        this.render();
    }

    /**
     * Ready - by the person's tap ("I'm ready", "Use this device instead" in a round without the step), or by the page
     * itself (`automatic`, ready-step.md: at the countdown of a page that never tapped, in the lobby of a round that does
     * not ask). The same `device.ready`, marked `auto`, which never takes the entry from another device that holds it -
     * the page makes no claim for it either, so a heartbeat naming another holder is believed at once (takeoverVerdict()).
     */
    becomeReady({ automatic = false, takeover = false } = {}) {
        this.progress.ready = true;
        // The lobby counts this device itself until a read surely holds it - only after this tap, never after a reload
        this.readyTappedAt = automatic ? null : Date.now();
        this.saveProgress();

        if (automatic) {
            const event = this.recordDeviceReady(false, { automatic: true });

            // Once it is stored, a heartbeat at once: two phones of a pair ready by themselves at the same moment - the one
            // the server did not keep hears it within a second, not with the next beat (noteAutoReady())
            if (event !== null) {
                this.eventsReady.then(() => {
                    this.autoReadyEventId = event.id;
                    this.noteAutoReady();
                });
            }
            // Chrome keeps the screen on without a tap; where the sound or the lock still needs one, "Tap here once" asks
            this.wakeLock.request();

            if (!this.beeps.isUnlocked()) {
                this.touched = false;
            }
        } else {
            this.finishClaim(this.startClaim(), this.recordDeviceReady(takeover));
        }

        this.beat();
    }

    /**
     * The ready this page sent by itself left the outbox (the server stored it): a heartbeat now, which says who holds
     * the entry
     */
    noteAutoReady() {
        const id = this.autoReadyEventId ?? null;

        if (id === null || !this.eventsOutbox || this.eventsOutbox.isPending(id)) {
            return;
        }

        this.autoReadyEventId = null;
        this.beatAgain();
    }

    /**
     * Ready by itself (compete_flow.js autoReadyStep(), ready-step.md) - asked on every frame, before the screen is chosen
     */
    autoReady(view) {
        const starting = view?.screen === 'countdown' || view?.screen === 'running' || view?.inExtraTime === true;

        if (!starting || this.autoReadyWaitSince === undefined) {
            this.autoReadyWaitSince = null;
        }

        const step = autoReadyStep({
            asksReady: this.asksReady(),
            view,
            ready: this.progress.ready === true,
            welcomeDone: this.welcomeDone(),
            hasEntry: this.state?.entry !== null && typeof this.state?.entry === 'object',
            preview: this.preview,
            linkDead: this.linkDead,
            secondScreen: this.secondScreen,
            holderKnown: this.holderKnown === true,
            heldElsewhere: this.heldElsewhere(),
            controls: this.isControls(),
            cameraMissing: this.isCameraMissing(),
            clockSynced: this.clock.quality().synced === true,
            withCamera: this.withCamera() && !this.isControls(),
            cameraLive: this.camera.status === 'live',
            waitedMs: this.autoReadyWaitSince === null ? 0 : performance.now() - this.autoReadyWaitSince,
        });

        if (step === 'wait' && starting && this.autoReadyWaitSince === null) {
            this.autoReadyWaitSince = performance.now();
        }

        if (step === 'now') {
            this.becomeReady({ automatic: true });
        }
    }

    asksReady() {
        return asksReadyOf(this.state);
    }

    /**
     * Pieces sent after a stop that another device took back went with it on the server (extra-time.md): this device
     * forgets them too, so a new stop or the extra time's end asks again
     */
    dropTakenBackPieces(view) {
        if (this.progress.pieces && !localPiecesStand(this.state, this.progress, view)) {
            this.progress.pieces = null;
            this.saveProgress();
        }
    }

    /**
     * The last heartbeat named another device as the one holding the entry (applyTakeover())
     */
    heldElsewhere() {
        return this.holderKnown === true && typeof this.lastHolder === 'string' && this.lastHolder !== this.deviceId;
    }

    /**
     * The checklist's verdict - and for the Done button of a pairing: another device of the entry films
     */
    mayBeReady(quality) {
        return readiness(this.camera, quality, this.cameraMode()).canBeReady && !this.detectionBlocksReady() && !this.isCameraMissing();
    }

    async takeOver() {
        this.touched = true;
        this.beeps.unlock();
        this.voiceUnlock();
        this.wakeLock.request();
        this.otherDeviceActive = false;
        this.unpaired = false;
        // Claimed from this tap on: no answer until the server stored it makes this device give way again
        const claim = this.startClaim();
        // The camera first (it reports with device.ready), then the screen
        const opening = this.ensureCamera({ force: true });
        this.render();
        await opening;
        this.finishClaim(claim, this.recordDeviceReady(true));
        this.beat();
    }

    restartCamera() {
        this.beeps.unlock();
        this.ensureCamera({ force: true });
    }

    /**
     * "Tap here once" (wakeTapNeeded()) - the tap itself did it (anyTap()); a keyboard's activation comes here only.
     */
    wakeUp() {
        this.touched = true;
        this.beeps.unlock();
        this.voiceUnlock();

        if (this.wakeLock.state !== 'active') {
            this.wakeLock.request();
        }

        this.render();
    }

    // ---- live video's actions (templates/compete/_video_*.html.twig, compete_video_page.js)

    /**
     * "Join" on the invitation: the answer goes out; once joined the phone leaves the hall and joins the studio
     * (the runtime asks for the studio token right before it joins).
     */
    studioJoin() {
        this.touched = true;
        this.voiceUnlock();
        this.videoPage?.join();
    }

    studioDecline() {
        this.videoPage?.decline();
    }

    /** "Go back to the studio" after a reload on air: nothing goes out before this tap */
    studioBack() {
        this.touched = true;
        this.voiceUnlock();
        this.videoPage?.back();
    }

    studioLeave() {
        this.videoPage?.leave();
    }

    studioLostClose() {
        this.videoPage?.closeLost();
    }

    /** "Sound off" in the hosts' row (hosts_voice.js): the beeps, GO, the alarm and the messages stay */
    silenceHosts() {
        this.videoPage?.silenceHosts();
    }

    /** "Sound on" and the simple timer's "Hear the hosts": the tap also lets the browser play */
    hearHosts() {
        this.wakeUp();
        this.videoPage?.hearHosts();
    }

    studioMute() {
        this.videoPage?.mute();
    }

    toggleStrip() {
        this.videoPage?.toggleStrip();
    }

    retryVideo() {
        this.videoPage?.retryVideo();
    }

    useAsSecondScreen() {
        this.touched = true;
        this.voiceUnlock();
        this.secondScreen = true;
        saveSecondScreen(this.storage, this.participantId, true);
        this.render();
    }

    leaveSecondScreen() {
        this.secondScreen = false;
        saveSecondScreen(this.storage, this.participantId, false);
        this.render();
    }

    // ---- finish detection's actions (templates/compete/_detection_*.html.twig, compete_detection_page.js)

    /**
     * "Test" / "Test again" on the checklist: raise both hands for a second.
     */
    detectionTest() {
        this.detectionPage?.startTest();
        this.requestRender();
    }

    /**
     * "Skip - use the Finished button": this device competes button-only.
     */
    detectionSkip() {
        this.detectionPage?.skip();
        this.requestRender();
    }

    detectionRetry() {
        this.detectionPage?.retry();
        this.requestRender();
    }

    /**
     * Time's up after a detected finish (`on` mode): "My puzzle is complete" - nothing left to report.
     */
    timeupComplete() {
        if (this.progress.pieces !== null) {
            return;
        }

        this.reportPieces({ measure: 'left', pieces: 0 }, { complete: true });
    }

    /**
     * "Switch camera" on the camera picture of the waiting and running screens (a paired camera device too): the same
     * switch as on Get ready, while the round goes on - the clock, the frames kept so far and the photo schedule stay,
     * nothing is recorded as the camera lost, live video keeps its publication and sends the new camera
     * (compete_video_runtime.js `holdCamera`), and a camera that does not open gives back the one it had.
     */
    async switchCameraInRound() {
        if (!this.mayPutSwitchInRound(this.screen)) {
            return;
        }

        const before = this.camera.facing;
        this.cameraSwitching = true;
        this.requestRender();
        let switched = () => {};
        // A still asked for meanwhile (GO, time's up) waits for the other camera when the ring has no frame of its moment
        this.cameraSwitched = new Promise((resolve) => { switched = resolve; });

        try {
            const status = await this.camera.switchFacing();

            // Refused, not there, failed: the camera it had, again (blocked = blocked for every camera)
            if (['unavailable', 'busy', 'error'].includes(status) && !this.closed && this.cameraIsWanted()) {
                await this.camera.open({ facing: before });
            }
        } finally {
            this.cameraSwitching = false;
            this.cameraSwitched = null;
            switched();
            this.requestRender();
        }
    }

    /**
     * The switch on the camera picture: on the round's screens, while this device films and its camera is live - and
     * while it switches (disabled then, so nothing blinks); a tap counts only when it is usable. Only where there is
     * another camera to go to (camera.js offersCameraSwitch(): a phone or tablet, or two cameras listed)
     */
    showsSwitchInRound(screen) {
        return ['waiting', 'running'].includes(screen)
            && this.cameraWantedNow === true
            && this.withCamera()
            && this.practice === null
            && this.camera.offersSwitch()
            && (this.cameraSwitching || this.camera.status === 'live');
    }

    mayPutSwitchInRound(screen) {
        return this.showsSwitchInRound(screen) && !this.cameraSwitching && this.camera.status === 'live';
    }

    switchCamera() {
        // A second tap while the other camera opens: nothing (camera.js switchFacing() ignores it too)
        if (this.camera.status === 'opening') {
            return;
        }

        this.frameBuffer.cancelAll();
        this.camera.switchFacing();
    }

    /** @returns {boolean} the photo was taken - a new one replaces the one before (the check takes the latest) */
    takeEmptyMat() {
        if (!this.mayRecord() || !this.grabber.hasFrames()) {
            return false;
        }

        this.progress.emptyMat = true;
        this.saveProgress();
        this.takeStill('empty_mat');
        this.requestRender();

        return true;
    }

    /**
     * The Finished button's touch: only its moment is kept (FinishTap) - the finish is the click
     */
    pressFinish(event) {
        this.finishTap.press(event);
    }

    /**
     * The browser took the touch for a scroll: no click comes, nothing is a finish
     */
    cancelFinish() {
        this.finishTap.cancel();
    }

    /**
     * The Finished button - on its click (a tap completed on the button, a keyboard, a screen reader's activation), at
     * the moment of the touch (FinishTap)
     */
    finish(event) {
        const perf = this.finishTap.click(event);

        if (this.practice !== null) {
            this.practiceFinish(perf);

            return;
        }

        // On every device of a pairing, whatever it is for (venue.md §4): two taps of one finish are one finish
        if (this.screen !== 'running') {
            return;
        }

        const stamp = this.clock.stamp(perf);
        const eventId = uuidv7(stamp.clientMs);
        this.progress.finishes.push({ eventId, momentMs: stamp.clientMs, undone: false, continued: false });
        this.saveProgress();
        // The moment first - the evidence must never delay it
        this.record('finish.button', {}, { stamp, id: eventId });
        this.beeps.tap();
        this.captureFinishEvidence(eventId, stamp.clientMs);
        this.render();
        // ... and whether it was confirmed by itself is asked after its turn (confirmationPollMs())
        this.scheduleStateCheck();
    }

    undoFinish() {
        const finish = this.shownFinish();

        // Within the window (of the finish's last tap - another device's may be part of it) - and never the second tap of
        // a double tap, which lands here when this button appears under the finger (compete_flow.js UNDO_GUARD_MS)
        if (finish === null || !this.competesHere() || !undoAccepted({ momentMs: finish.lastMomentMs }, this.clock.serverNow())) {
            return;
        }

        const at = this.clock.stamp();
        this.takeBack(finish, 'undone', at.clientMs);
        this.record('finish.button.undone', { eventId: finish.eventId }, { stamp: at });
        this.render();
    }

    keepPuzzling() {
        const finish = this.shownFinish();

        if (finish !== null && this.competesHere()) {
            const at = this.clock.stamp();
            this.takeBack(finish, 'continued', at.clientMs);
            // The server learns it too: the tap stays as evidence, but it is not the finish - an automatic result gives way
            // to the next tap or to the pieces at time-up, and a round that ends now still asks this page its end
            this.record('finish.button.continued', { eventId: finish.eventId }, { stamp: at });
            this.render();
        }
    }

    /**
     * "I have not finished" in the extra time (docs/features/online-competitions/extra-time.md): its touch keeps only its
     * moment, as Finished's does - the stop is the click
     */
    pressStop(event) {
        this.stopTap.press(event);
    }

    cancelStop() {
        this.stopTap.cancel();
    }

    /**
     * The stop: sent at once with the moment of its touch (the server decides from it what it counts as - the phone never
     * says), then the pieces question. Never while a stop stands (one of the entry's devices made it), never in the first
     * moment after the limit (stopAccepted())
     */
    stopPuzzling(event) {
        const perf = this.stopTap.click(event);
        const stamp = this.clock.stamp(perf);

        if (this.screen !== 'running' || !this.competesHere() || !stopAccepted(this.view, stamp.clientMs) || pageStop(this.state, this.progress) !== null) {
            return;
        }

        const eventId = uuidv7(stamp.clientMs);
        this.progress.stops = [...(this.progress.stops ?? []), { eventId, momentMs: stamp.clientMs, undone: false, undoneAtMs: null }];
        this.saveProgress();
        this.record('timeup.stopped', {}, { stamp, id: eventId });
        this.beeps.tap();
        this.render();
    }

    /**
     * "Back, I'm still going": the stop that stands is taken back - this device's or another's of the entry - and the
     * pieces sent from it with it (the server clears them too); the round's screen again, Finished in its place
     */
    undoStop() {
        const stop = pageStop(this.state, this.progress);
        const serverNow = this.clock.serverNow();
        const back = stopBack(stop, this.progress.pieces, serverNow);

        if (stop === null || !this.competesHere() || this.view?.inExtraTime !== true || !back.shown || back.guardLeftMs > 0) {
            return;
        }

        const at = this.clock.stamp();
        const own = (this.progress.stops ?? []).find((one) => one.eventId === stop.eventId);

        if (own) {
            own.undone = true;
            own.undoneAtMs = at.clientMs;
        } else {
            this.progress.takenBack = { ...this.progress.takenBack, [stop.eventId]: { how: 'undone', atMs: at.clientMs } };
        }

        if (Number.isFinite(this.progress.pieces?.momentMs) && this.progress.pieces.momentMs >= stop.momentMs) {
            this.progress.pieces = null;
        }

        this.saveProgress();
        this.record('timeup.stopped.undone', { eventId: stop.eventId }, { stamp: at });
        this.render();
    }

    /**
     * An undo or "Keep puzzling" of the finish shown - this device's own tap, or another device's (kept apart until the
     * state knows it; the server takes back every tap of that finish, venue.md §4) - at `atMs` (the event's own moment):
     * a tap after it is a finish of its own
     */
    takeBack(finish, how, atMs) {
        const own = this.progress.finishes.find((tap) => tap.eventId === finish.eventId);
        const takenBackAtMs = Number.isFinite(atMs) ? Math.round(atMs) : null;

        if (own) {
            own[how] = true;
            own.takenBackAtMs = own.takenBackAtMs ?? takenBackAtMs;
        } else {
            this.progress.takenBack = { ...(this.progress.takenBack ?? {}), [finish.eventId]: { how, atMs: takenBackAtMs } };
        }

        this.saveProgress();
    }

    // ---- two devices (venue.md §4)

    /**
     * Where this device stands in a pairing (compete_flow.js devicePlan())
     */
    devices() {
        return devicePlan({ mode: this.deviceMode, state: this.state, deviceId: this.deviceId });
    }

    /**
     * The finish this page stands on - of whichever device of the entry (compete_flow.js pageFinish())
     */
    shownFinish() {
        return pageFinish(this.state, this.progress, this.deviceId);
    }

    /**
     * This phone only follows the one that competes for its pair/team (compete_flow.js followsTeam())
     */
    followsTeam() {
        return followsTeam({
            state: this.state,
            ready: this.progress.ready === true,
            takenOver: this.takenOver === true,
            secondScreen: this.secondScreen === true,
        });
    }

    competesHere() {
        return this.progress.ready === true && !this.followsTeam();
    }

    /**
     * What this device shows as one of a pairing (compete_flow.js deviceLook())
     */
    look() {
        // The other device's silence is judged by the server's answers - so never while this page has none, or only just
        // got them back
        const heard = navigator.onLine !== false && this.noAnswers < CONNECTION_FAILURES_SHOWN
            && (this.reachableSince === null || performance.now() - this.reachableSince > PARTNER_SILENT_MS);

        return deviceLook({ mode: this.deviceMode, state: this.state, deviceId: this.deviceId, heard });
    }

    /**
     * Does it play the sound? One device of a pairing does - this one too once that one stopped answering
     */
    soundsHere() {
        return this.devices().sound || this.look().partnerGone;
    }

    setDeviceMode(mode) {
        if (this.deviceMode === mode) {
            return false;
        }

        this.deviceMode = mode;

        if (!this.preview) {
            saveDeviceMode(this.storage, this.participantId, mode);
        }

        return true;
    }

    /**
     * "Use this device as the Done button": no camera here - the other device films. Told to the server at once when
     * the device is ready (else with its "I'm ready"). A device that was never paired types the other one's code first.
     */
    useAsControls() {
        // Never paired with the other device: the code first (venue.md §4) - the page comes back as the Done button
        if ((codePartners(this.state, this.deviceId) ?? []).length === 0) {
            if (!this.preview && typeof this.urlsValue.pairPage === 'string') {
                window.location.assign(this.urlsValue.pairPage);
            }

            return;
        }

        this.touched = true;
        this.beeps.unlock();
        this.setDeviceMode('controls');
        this.takenOver = false;
        this.rememberTakeover();
        this.otherDeviceActive = false;
        this.filmChosen = false;
        this.filmAsk = null;

        if (this.progress.ready) {
            this.recordDeviceReady(false);
        }

        this.render();
    }

    /**
     * "Film with this device" (the camera device died, or the roles are swapped): this device takes the camera, as "Use
     * this device instead" always did - and keeps its Finished button; the other one becomes the Done button.
     */
    useAsCamera() {
        this.askToFilm('film');
    }

    /**
     * "Use only this device": the pairing ends - the other device says so and records nothing more.
     */
    useOnlyThisDevice() {
        this.askToFilm('alone');
    }

    /**
     * "Use this device instead" on the "opened on another device" screen
     */
    claimHere() {
        this.askToFilm('claim');
    }

    /**
     * A device that was only the Done button never agreed to the photos: it is asked in a panel under the screen it is on
     * (its Finished button stays where it is), and only then films. Everybody else goes on at once.
     */
    askToFilm(what) {
        if (cameraModeOf(this.state) !== CAMERA_NONE && !this.photosAgreed()) {
            this.filmAsk = what;
            this.render();

            if (this.hasFilmConsentTarget) {
                this.filmConsentTarget.scrollIntoView({ block: 'nearest' });
                this.filmConsentBoxTarget.focus({ preventScroll: true });
            }

            return;
        }

        this.filmHere(what);
    }

    filmConsentChanged() {
        this.filmConsentButtonTarget.disabled = !this.filmConsentBoxTarget.checked;
    }

    agreeToFilm(event) {
        event.preventDefault();

        if (!this.filmConsentBoxTarget.checked || this.filmAsk === null) {
            return;
        }

        const what = this.filmAsk;
        this.filmAsk = null;
        this.acceptPhotos();
        this.filmHere(what);
        this.ensureConsentRecorded();
        this.render();
    }

    cancelFilm() {
        this.filmAsk = null;
        this.render();
    }

    filmHere(what) {
        // Told first, as the device it still is - the server then knows this device alone
        if (what === 'alone') {
            this.endPairing();
        }

        this.setDeviceMode('both');
        this.filmChosen = true;
        this.otherDeviceActive = false;
        this.filmAsk = null;

        if (!this.progress.ready && what === 'claim' && !this.asksReady()) {
            // "Use this device instead" in a round without the "I'm ready" step (ready-step.md): the person's choice -
            // ready here, taking the entry as the tap always did; the camera first, as takeOver() does (it reports with
            // the ready - one that failed to open is held for a host, `no_camera`)
            this.progress.ready = true;
            this.readyTappedAt = Date.now();
            this.saveProgress();

            if (this.withCamera()) {
                this.takeOver();
            } else {
                this.touched = true;
                this.beeps.unlock();
                this.voiceUnlock();
                this.wakeLock.request();
                this.finishClaim(this.startClaim(), this.recordDeviceReady(true));
                this.beat();
                this.render();
            }
        } else if (!this.progress.ready) {
            this.render();
        } else if (what === 'claim' || (this.withCamera() && this.camera.status !== 'live')) {
            this.takeOver();
        } else {
            // It films already (or there is nothing to film): the camera goes on, only the link is claimed
            this.finishClaim(this.startClaim(), this.recordDeviceReady(true));
            this.beat();
            this.render();
        }
    }

    /**
     * The pairs of this device and everything linked to it are over - here at once, on the server with the event
     */
    endPairing() {
        const group = [this.deviceId, ...(codePartners(this.state, this.deviceId) ?? [])];
        const ended = (this.state?.entry?.pairs ?? []).filter((pair) => group.includes(pair[0]));

        if (ended.length === 0 || this.record('device.unpaired', {}) === null) {
            return;
        }

        for (const pair of ended) {
            this.endedPairs.add(pairKey(pair));
        }

        this.state = withoutEndedPairs(this.state, this.endedPairs);
    }

    /**
     * The sound (countdown, GO, time's up) on this device - one device of a pairing has it (the server takes it from the
     * other)
     */
    soundHere() {
        this.touched = true;
        this.beeps.unlock();
        this.soundOverride = !this.devices().sound;

        if (this.progress.ready) {
            this.announceReady();
        }

        this.refreshSoon(PUSH_REFRESH_JITTER_MS);
        this.render();
    }

    /**
     * "Use a second device": a pairing code with its QR code (ApiPairingCodeController) - valid ten minutes and once; the
     * page looks every few seconds whether the other device came, until the code has run out (dropExpiredPairing()).
     */
    async showPairingCode() {
        this.touched = true;

        if (this.preview) {
            return;
        }

        this.pairingFailed = false;
        this.pairingExpired = false;
        // Pairing the same two again must not look ended
        this.endedPairs.clear();
        const answer = await this.api.pairingCode({ deviceId: this.deviceId });

        if (answer.kind !== 'ok' || typeof answer.data?.code !== 'string') {
            this.pairingFailed = true;
            this.render();

            return;
        }

        this.pairing = {
            code: answer.data.code,
            expiresAtMs: answer.data.expiresAtMs,
            pairUrl: answer.data.pairUrl,
            pairings: pairingsOf(this.state, this.deviceId),
        };

        if (this.hasPairingQrTarget) {
            // Our own server's QR code - an <svg> of the /pair address with the code after `#`
            this.pairingQrTarget.innerHTML = typeof answer.data.qrSvg === 'string' ? answer.data.qrSvg : '';
        }

        this.scheduleStateCheck();
        this.render();
    }

    hidePairingCode() {
        this.pairing = null;

        if (this.hasPairingQrTarget) {
            this.pairingQrTarget.replaceChildren();
        }

        this.render();
    }

    /**
     * The code on screen has run out: gone, with a line that says so - and no more looking for the other device
     */
    dropExpiredPairing() {
        if (this.pairing !== null && !pairingLive(this.pairing, this.clock.serverNow())) {
            this.pairingExpired = true;
            this.hidePairingCode();
        }
    }

    /**
     * After a state: the device whose code the other device typed films from now on; a device whose camera
     * another device of the pair took becomes the Done button; the camera device takes the photo and the burst of the
     * other device's Done; the pairing code goes once the other device came.
     */
    followDevices(previous = null) {
        if (this.preview) {
            return;
        }

        // "Use only this device" on the other one: said on a page of its own, nothing is recorded here any more
        if (unpairedElsewhere(previous, this.state, this.deviceId)) {
            this.hidePairingCode();
            this.setDeviceMode('both');
            this.filmAsk = null;
            this.filmChosen = false;

            if (this.progress.ready) {
                this.unpaired = true;
                this.takenOver = true;
            } else {
                this.notify(this.t('devices_unpaired'), 'info');
            }

            return;
        }

        const partnerCame = this.pairing !== null && pairingsOf(this.state, this.deviceId) > this.pairing.pairings;

        if (partnerCame) {
            this.hidePairingCode();
            this.notify(this.t('devices_paired'), 'success');
        }

        this.applyNextMode(partnerCame);
        this.announceRoles();
        this.collectPartnerEvidence();
    }

    /**
     * The mode the page switches to by itself (compete_flow.js nextDeviceMode()) - told to the server when it changed what
     * the device says it is (its effective mode), and the device is ready
     */
    applyNextMode(partnerCame = false) {
        const before = this.devices().mode;
        const next = nextDeviceMode({
            mode: this.deviceMode,
            state: this.state,
            deviceId: this.deviceId,
            partnerCame,
            otherDeviceActive: this.otherDeviceActive,
            takenOver: this.takenOver,
            holder: this.lastHolder,
            filmChosen: this.filmChosen === true,
        });

        if (next === 'controls' && this.deviceMode !== 'controls') {
            this.useAsControls();

            return;
        }

        this.setDeviceMode(next);

        if (this.devices().mode !== before && this.progress.ready && this.mayRecord()) {
            this.announceReady();
        }
    }

    /**
     * A ready device tells the server again what it is (its mode, its sound): a device that films and wants its camera
     * opens it first - the ready says `camera.ok`, and one without it does not film (`no_camera`, ready-step.md)
     */
    announceReady() {
        // "Switch camera" in the round is turning to the other camera: tell once it is there (never open one over it) -
        // one telling however often it was asked meanwhile
        if (this.cameraSwitched) {
            if (this.announceAfterSwitch !== this.cameraSwitched) {
                const switching = this.cameraSwitched;
                this.announceAfterSwitch = switching;
                switching.then(() => {
                    if (this.announceAfterSwitch === switching) {
                        this.announceAfterSwitch = null;
                    }

                    this.announceReady();
                });
            }

            return;
        }

        if (this.withCamera() && !this.isControls() && this.camera.status !== 'live' && this.cameraIsWanted()) {
            this.ensureCamera({ force: true }).catch(() => {}).finally(() => {
                if (this.progress.ready && this.mayRecord()) {
                    this.recordDeviceReady(false);
                }
            });

            return;
        }

        this.recordDeviceReady(false);
    }

    /**
     * A ready device the server does not list as it is now (it was ready before it was paired, its Done button went to
     * the other device - compete_flow.js rolesStale()) says so - once for each thing it is, never in a loop
     */
    announceRoles() {
        if (!this.progress.ready || this.takenOver || !this.mayRecord() || !rolesStale({ mode: this.deviceMode, state: this.state, deviceId: this.deviceId })) {
            return;
        }

        const announced = JSON.stringify([this.roundId, this.runKey, this.devices().mode, pairingsOf(this.state, this.deviceId)]);

        if (this.announcedRoles !== announced) {
            this.announcedRoles = announced;
            this.announceReady();
        }
    }

    /**
     * Paired with another device by a code (the server's record)
     */
    isLinked() {
        return (codePartners(this.state, this.deviceId) ?? []).length > 0;
    }

    /**
     * This device is the Done button of a pairing (as it counts now - never a device the server does not know as paired)
     */
    isControls() {
        return this.devices().mode === 'controls';
    }

    /**
     * ... and nobody films for it (compete_flow.js cameraMissing())
     */
    isCameraMissing() {
        return cameraMissing({ mode: this.deviceMode, state: this.state, deviceId: this.deviceId });
    }

    /**
     * The photo and the burst of a Done made on the other device, from this camera device's buffer (venue.md §4)
     */
    collectPartnerEvidence() {
        const plan = this.devices();

        if (!plan.paired || !plan.films || !this.withCamera() || !this.mayRecord()) {
            return;
        }

        const wanted = evidenceWanted(this.state, this.progress, this.deviceId, this.clock.serverNow(), this.frameBuffer.windowSeconds() * 1000);

        if (wanted.length === 0) {
            return;
        }

        const roundId = this.state.round.id;
        this.progress.evidence = [...(this.progress.evidence ?? []), ...wanted.map((tap) => tap.eventId)];
        this.saveProgress();

        for (const tap of wanted) {
            const photo = this.frameBuffer.frameNear(tap.momentMs);

            if (photo !== null) {
                this.enqueueMedia({ kind: 'button', blob: photo.blob, takenMs: photo.captureMs, eventId: tap.eventId, roundId });
            }

            if (this.frameBuffer.size() > 0 || this.grabber.isRunning()) {
                this.frameBuffer.burst(tap.momentMs).then((burst) => {
                    if (burst.manifest.length > 0) {
                        this.enqueueMedia({
                            kind: 'burst',
                            blob: burst.blob,
                            takenMs: tap.momentMs,
                            eventId: tap.eventId,
                            manifest: burst.manifest,
                            contentType: BURST_CONTENT_TYPE,
                            roundId,
                        });
                    }
                }).catch(() => {});
            }
        }
    }

    /**
     * The frame buffer keeps 60 s on a camera device with a partner (its Done reaches this device late), 5 s otherwise
     */
    sizeFrameBuffer() {
        const plan = this.devices();
        const seconds = plan.paired && plan.films && this.withCamera() ? PAIRED_BUFFER_SECONDS : BUFFER_SECONDS;

        if (this.frameBuffer.windowSeconds() !== seconds) {
            this.frameBuffer.setWindow({ seconds, maxBytes: seconds === PAIRED_BUFFER_SECONDS ? PAIRED_BUFFER_MAX_BYTES : null });
        }
    }

    sendPieces(event) {
        event.preventDefault();
        const total = this.state?.round?.piecesTotal ?? null;
        const result = readPieces(this.piecesInputTarget.value, total);

        if (!result.ok) {
            this.piecesErrorTarget.textContent = this.t(`pieces_invalid_${result.reason}`, { total });
            this.piecesErrorTarget.hidden = false;
            this.piecesInputTarget.focus();

            return;
        }

        this.piecesErrorTarget.hidden = true;
        const measure = this.measure();
        this.reportPieces({ measure, pieces: result.pieces });
    }

    /**
     * The answer at time-up - kept with its event, so the page knows when it reached the server (resultReport())
     */
    reportPieces(reported, more = {}) {
        const stamp = this.clock.stamp();
        const eventId = uuidv7(stamp.clientMs);
        this.progress.pieces = { ...reported, eventId, momentMs: stamp.clientMs };
        this.saveProgress();
        this.record('timeup.pieces', { ...reported, ...more }, { stamp, id: eventId });
        this.render();
    }

    /**
     * The server settled the result shown here (compete_flow.js resultSettled())
     */
    isSettled() {
        return resultSettled(this.state, mergeFinishTaps(this.state, this.progress, this.deviceId));
    }

    /**
     * The result waits for the organiser: it reached the server too late to be recorded by itself (compete_flow.js
     * waitsForHost(), venue.md §4)
     */
    isWaitingForHost(serverNow) {
        return waitsForHost({
            state: this.state,
            finish: this.shownFinish(),
            progress: this.progress,
            isPending: (eventId) => this.eventsOutbox?.isPending(eventId) ?? false,
            arrivedLate: this.arrivedReport?.late === true ? this.arrivedReport.eventId : null,
            serverNowMs: serverNow,
        });
    }

    /**
     * A Done (or the pieces) that left this device long after its moment: the state says how the server took it - until it
     * does, one that was too late waits for the organiser
     */
    watchLateReport() {
        const report = resultReport(this.shownFinish(), this.progress);

        if (report !== null && this.eventsOutbox?.isPending(report.eventId) === true) {
            this.pendingReport = report;

            return;
        }

        const left = this.pendingReport ?? null;

        if (left === null || this.eventsOutbox?.isPending(left.eventId) !== false) {
            return;
        }

        this.pendingReport = null;
        const age = this.clock.serverNow() - left.momentMs;

        if (age > LATE_WATCH_MS) {
            this.arrivedReport = { eventId: left.eventId, late: age > LATE_MAX_MS };
            this.askAboutReport();
        }
    }

    /**
     * Fetches the state until it knows the report - a fetch already on its way may have been answered before the server
     * stored it
     */
    askAboutReport(tries = 5) {
        this.refreshState().finally(() => {
            if (!this.closed && (this.arrivedReport ?? null) !== null && tries > 1) {
                window.setTimeout(() => this.askAboutReport(tries - 1), 2000);
            }
        });
    }

    startPractice() {
        if (!practiceAllowed(this.view)) {
            return;
        }

        this.beeps.unlock();
        this.practice = { startedAtMs: practiceStartAt(this.clock.serverNow()), finishMs: null, alarmed: false };
        this.render();
    }

    endPractice() {
        this.practice = null;
        this.beeps.cancelCountdown();
        this.render();
    }

    /**
     * The practice's "I tapped by mistake" (practice_panel.js, venue-parts.md §2 "Practice" step 3): the page's practice
     * object only - nothing is sent or kept (compete_flow.js practiceUndone())
     */
    undoPractice() {
        if (this.practice === null) {
            return;
        }

        this.practice = practiceUndone(this.practice, this.clock.serverNow());
        this.render();
    }

    confirmConnect() {
        this.connectProfile(true);
    }

    // ---- set-up

    disableTurboDrive() {
        // Nothing on this page may become a Turbo visit (the links carry data-turbo="false" as well)
        try {
            if (window.Turbo?.session) {
                window.Turbo.session.drive = false;
            }
        } catch (e) {
            // No Turbo - nothing to stop
        }
    }

    collectElements() {
        this.fields = new Map();
        this.shows = new Map();
        this.screens = new Map();
        this.checks = new Map();

        for (const element of this.element.querySelectorAll('[data-compete-field]')) {
            const name = element.dataset.competeField;
            this.fields.set(name, [...(this.fields.get(name) ?? []), element]);
        }

        for (const element of this.element.querySelectorAll('[data-compete-show]')) {
            const name = element.dataset.competeShow;
            this.shows.set(name, [...(this.shows.get(name) ?? []), element]);
        }

        for (const element of this.element.querySelectorAll('[data-compete-screen]')) {
            this.screens.set(element.dataset.competeScreen, element);
        }

        // A row on the Get ready screen and its copy in the lobby of a round without the step (_lobby_setup.html.twig)
        for (const element of this.element.querySelectorAll('[data-compete-check]')) {
            const name = element.dataset.competeCheck;
            this.checks.set(name, [...(this.checks.get(name) ?? []), {
                row: element,
                detail: element.querySelector('[data-compete-check-detail]'),
            }]);
        }

        // Live video's containers and buttons (templates/compete/_video_*.html.twig) - none without its parts
        this.videoParts = new Map();

        for (const element of this.element.querySelectorAll('[data-compete-video]')) {
            this.videoParts.set(element.dataset.competeVideo, element);
        }

        // Finish detection's elements (templates/compete/_detection_*.html.twig) - none without its parts
        this.detectionParts = new Map();

        for (const element of this.element.querySelectorAll('[data-compete-detection]')) {
            this.detectionParts.set(element.dataset.competeDetection, element);
        }
    }

    readInitialState() {
        try {
            const state = JSON.parse(this.initialStateTarget.textContent);

            return state !== null && typeof state === 'object' ? state : null;
        } catch (e) {
            return null;
        }
    }

    openOutboxes() {
        if (this.preview) {
            this.eventsReady = Promise.resolve(null);
            this.mediaReady = Promise.resolve(null);

            return;
        }

        this.eventsReady = openEventOutbox({
            scope: this.participantId,
            send: (events) => this.api.events({ deviceId: this.deviceId, events }),
            onChange: () => {
                this.noteClaim();
                this.noteAutoReady();
                this.watchLateReport();
                this.requestRender();
            },
        }).then((outbox) => {
            this.eventsOutbox = outbox;
            this.watchLateReport();

            return outbox;
        }).catch(() => null);

        this.mediaReady = openMediaOutbox({
            scope: this.participantId,
            presign: (request) => this.api.media({
                deviceId: this.deviceId,
                roundId: request.roundId,
                kind: request.kind,
                takenMs: request.takenMs,
                bytes: request.bytes,
                contentType: request.contentType,
                relatedEventId: request.eventId,
                previousFailure: request.previousFailure,
                ...(request.runStartedAtMs === null || request.runStartedAtMs === undefined ? {} : { runStartedAtMs: request.runStartedAtMs }),
            }),
            reportUploaded: (report) => this.reportUploaded(report),
            onChange: () => this.requestRender(),
            // A chunk refused because the time-lapse is over for this person: the state now (venue.md §5) - its
            // participant.timelapse false stops the capture and drops the waiting chunks
            onTimelapseRefused: () => this.refreshState(),
        }).then((outbox) => {
            this.mediaOutbox = outbox;

            return outbox;
        }).catch(() => null);
    }

    listen() {
        this.onVisibility = () => this.visibilityChanged();
        this.onOffline = () => this.wentOffline();
        this.onOnline = () => this.cameOnline();
        this.onFirstTap = () => this.anyTap();
        this.onTapOver = (event) => this.tapOver(event?.type === 'pointerup');
        this.onPageHide = () => {
            markAlive(this.storage, this.participantId, this.roundId, Date.now());
            this.away.hidden();
        };
        this.onBeforeUnload = createBeforeUnloadHandler(() => this.hasUnsent()
            || (this.competesHere() && !this.preview && COMPETING_SCREENS.includes(this.screen)));

        document.addEventListener('visibilitychange', this.onVisibility);
        window.addEventListener('offline', this.onOffline);
        window.addEventListener('online', this.onOnline);
        window.addEventListener('beforeunload', this.onBeforeUnload);
        window.addEventListener('pagehide', this.onPageHide);
        this.element.addEventListener('pointerdown', this.onFirstTap, { capture: true, passive: true });
        // Wherever the finger is lifted; a scroll cancels the tap
        window.addEventListener('pointerup', this.onTapOver, { capture: true, passive: true });
        window.addEventListener('pointercancel', this.onTapOver, { capture: true, passive: true });
    }

    unlisten() {
        document.removeEventListener('visibilitychange', this.onVisibility);
        window.removeEventListener('offline', this.onOffline);
        window.removeEventListener('online', this.onOnline);
        window.removeEventListener('beforeunload', this.onBeforeUnload);
        window.removeEventListener('pagehide', this.onPageHide);
        this.element.removeEventListener('pointerdown', this.onFirstTap, { capture: true });
        window.removeEventListener('pointerup', this.onTapOver, { capture: true });
        window.removeEventListener('pointercancel', this.onTapOver, { capture: true });
    }

    // ---- the state

    /**
     * The stopwatch topics of the event's rounds, with the token the state carries - one stream for the session: another
     * round shown keeps it, only other topics (online timing turned on for one more round) open a new one.
     */
    startStream() {
        this.stream?.close();
        this.stream = null;
        this.streamSubscription = null;

        if (!this.state?.round || this.linkDead || !this.state.mercure) {
            return;
        }

        this.streamSubscription = this.state.mercure;
        this.stream = new OfficialResultsEvents({
            subscription: this.state.mercure,
            refresh: () => this.refreshState(),
            // The stream open again after a drop: the panels' signals sent meanwhile never come
            onOpenAgain: (sinceMs) => this.backFrom(sinceMs),
            onMessage: (data) => this.received(data),
            // A start pushed between the page's render and this stream. Once only: during a deploy the two releases may
            // list other topics, and a fetch with every new stream would go round in circles
            refreshOnFirstOpen: this.streamsStarted === 0,
        });
        this.streamsStarted += 1;
        this.stream.start();
    }

    /**
     * The page is back - shown again, awake, online, its stream open again - and may have heard nothing since `sinceMs` (its
     * epoch ms, null: unknown). The panels' signals sent meanwhile never come again - they read again (panels.js
     * resumed()), the people too (another round may have started: who solves it leaves the strip). After more than AWAY_MS
     * (paced_reader.js) cameras of whoever may be solving are gone at once, until that answer. `atOnce`: only this page is
     * back, its reads need no spread.
     */
    backFrom(sinceMs, { atOnce = false } = {}) {
        this.panels?.resumed({ sinceMs, atOnce });
        this.people?.away(sinceMs, { atOnce });
    }

    followStream() {
        if (this.state?.round && !this.state.mercure) {
            // The server could make no token this time: the stream there is goes on
            return;
        }

        if (this.stream !== null && this.state?.round && sameTopics(this.streamSubscription, this.state.mercure)) {
            this.stream.update(this.state.mercure);
        } else {
            this.startStream();
        }
    }

    received(data) {
        if (this.closed) {
            return;
        }

        // The entry's signal (venue.md §4): the other device's Done, undo or roles - the state says what
        if (data?.type === 'online.entry') {
            this.refreshSoon(PUSH_REFRESH_JITTER_MS);

            return;
        }

        // Somebody's name changed, a block, a private profile: the page's one directory reads again (people.js)
        // A round's clock moved somewhere in the event (LoungeSignal::clockChanged()) - also of a round added since this page
        // was opened, whose own topic it does not follow: who solves there now is not on the strip
        if (data?.type === PEOPLE_MESSAGE || (data?.type === VENUE_MESSAGE && data.clock === true)) {
            this.people?.changed();
        }

        this.videoPage?.received(data);
        // The panels' signals (`online.board`, `online.venue`…) - they read again themselves (panels.js received())
        this.panels.received(data);
        const action = pushAction(this.state, data);

        // The organiser saved the online timing settings, or the round's puzzle came out - the push carries no puzzle
        if (action === 'fetch') {
            this.refreshSoon(PUSH_REFRESH_JITTER_MS);
        }

        // Somebody was invited to the studio: the heartbeat's answer says whether it is this participant - on the device that
        // films, the only one that can go there
        if (action === 'beat' && this.videoConfig !== null && !this.secondScreen && !this.isControls()) {
            this.beatSoon();
        }

        // Another round of the event started, was scheduled, called off or ended: the page may be about it now
        if (action === 'fetch_newer') {
            // The hosts did something with the round that is next: whatever it was, the page follows without waiting
            if (data.roundId === this.state?.nextRound?.id) {
                this.calledOn = data.roundId;
            }

            this.otherLiveRounds[isLiveClock(data) ? 'add' : 'delete'](data.roundId);
            this.catchUp.want(data.asOfMs);
            // Who solves another round now is not on the strip (`people`'s `strip`, OnlinePeople::stripPeopleOf())
            this.people?.changed();
        }

        if (action !== 'adopt') {
            return;
        }

        const previous = this.state;
        const next = adoptRoundClock(previous, data);

        if (next !== previous) {
            this.state = next;
            this.afterStateChange(previous);

            // Reset, called off, or over while another round is live: the page may be about that one now
            const others = [...this.otherLiveRounds].some((id) => id !== next.round.id);

            if (needsNewerState(next, data, others)) {
                this.catchUp.want(data.asOfMs);
            }

            return;
        }

        // An older payload without asOfMs can not be ordered - the state says what it meant
        if (!Number.isFinite(data?.asOfMs)) {
            this.refreshSoon();
        }
    }

    /**
     * The round clock a heartbeat's answer carries, when it is newer than the one held
     */
    adoptClock(clock) {
        const previous = this.state;
        const next = adoptRoundClock(previous, clock);

        if (next !== previous) {
            this.state = next;

            if (JSON.stringify(readClock(next)) !== JSON.stringify(readClock(previous))) {
                this.afterStateChange(previous);
            }
        }
    }

    refreshSoon(jitterMs = REFRESH_JITTER_MS) {
        if (this.refreshTimer) {
            return;
        }

        this.refreshTimer = window.setTimeout(() => {
            this.refreshTimer = null;
            this.refreshState();
        }, Math.random() * jitterMs);
    }

    /**
     * The state again - one request at a time. Resolves to the answer's kind (OfficialResultsEvents' refresh contract).
     */
    refreshState() {
        if (this.linkDead) {
            return Promise.resolve('forbidden');
        }

        if (this.stateFetch !== null) {
            return this.stateFetch;
        }

        this.stateFetch = this.api.state().then((answer) => {
            if (answer.kind === 'ok' && answer.data !== null && typeof answer.data === 'object') {
                this.stateReadAt = performance.now();

                if (Object.prototype.hasOwnProperty.call(answer.data, 'studio')) {
                    this.videoHint('stateStudio', answer.data.studio);
                }

                this.adopt(answer.data);

                return 'ok';
            }

            return isDeadLink(answer) ? 'forbidden' : answer.kind;
        }).finally(() => {
            this.stateFetch = null;
        });

        return this.stateFetch;
    }

    adopt(incoming) {
        const previous = this.state;
        const next = withoutEndedPairs(adoptState(previous, incoming), this.endedPairs);

        if (next === previous) {
            // Not newer - its subscription may still be the fresher token
            if (incoming?.mercure && incoming?.round?.id === previous?.round?.id) {
                this.stream?.update(incoming.mercure);
            }

            return;
        }

        if (this.waitsToGoOn(previous, next)) {
            return;
        }

        this.state = next;

        // The server's word about the late report from here on - once it has it
        if (reportKnown(next, this.arrivedReport?.eventId ?? null)) {
            this.arrivedReport = null;
        }

        this.afterStateChange(previous);
    }

    /**
     * It is time to get ready for the next round, and somebody is in the middle of something: the page goes on once they
     * are through, at most GO_ON_WAITS_AT_MOST_MS later (README §5.4 "After a round", compete_flow.js goesOnByItself())
     */
    waitsToGoOn(previous, next) {
        const waits = goesOnByItself(previous, next, { serverNowMs: this.clock.serverNow(), called: this.calledOn === next.round?.id })
            && isInTheMiddle(this.element);

        if (!waits) {
            this.stopWaitingToGoOn();

            return false;
        }

        this.goOnWaitsSince ??= performance.now();
        this.heldBack = next;

        if (performance.now() - this.goOnWaitsSince >= GO_ON_WAITS_AT_MOST_MS) {
            this.stopWaitingToGoOn();

            return false;
        }

        this.goOnTimer ??= window.setInterval(() => {
            if (!isInTheMiddle(this.element) || performance.now() - this.goOnWaitsSince >= GO_ON_WAITS_AT_MOST_MS) {
                window.clearInterval(this.goOnTimer);
                this.goOnTimer = null;
                this.refreshState();
            }
        }, 1000);

        return true;
    }

    stopWaitingToGoOn() {
        window.clearInterval(this.goOnTimer);
        this.goOnTimer = null;
        this.goOnWaitsSince = null;
        this.heldBack = null;
    }

    afterStateChange(previous) {
        const roundId = this.state?.round?.id ?? null;

        if (roundId !== (previous?.round?.id ?? null)) {
            if (roundId !== null && previous?.nextRound?.id === roundId) {
                this.wentOn();
            }

            this.roundChanged();
        } else {
            this.followStream();

            if (runKeyOf(this.state) !== this.runKey) {
                this.runChanged();
            }
        }

        const before = readClock(previous);
        const after = readClock(this.state);

        // A start learned (or moved): the clock is checked now, not at the next heartbeat
        if (after?.startedAtMs !== null && after?.startedAtMs !== undefined && after.startedAtMs !== before?.startedAtMs) {
            this.syncForStart(after.startedAtMs);
            this.beatSoon();
        }

        this.followDevices(previous);
        this.scheduleStateCheck();
        this.requestRender();
    }

    /**
     * From the result of a round that is over to the next one: the hosts hear at once that this page is there, and who did not
     * tap themselves is told what happened - a countdown says it better
     */
    wentOn() {
        this.beatSoon();

        if (this.state.round.status === 'waiting' && this.tappedOn !== true) {
            this.notify(this.t('went_on', { round: this.state.round.name }));
        }

        this.tappedOn = false;
    }

    roundChanged() {
        this.roundId = this.state?.round?.id ?? null;
        // Called to the round left behind - a later one waits for whoever is in the middle of something again
        this.calledOn = null;
        this.runKey = runKeyOf(this.state);
        this.progress = loadProgress(this.storage, this.participantId, this.roundId, this.runKey);
        this.lastPeriodicMs = null;
        this.sawRunning = null;
        this.practice = null;
        this.takenOver = false;
        this.unpaired = false;
        this.filmAsk = null;
        this.frameBuffer.cancelAll();
        this.beeps.cancelCountdown();
        this.followStream();
        this.clearConsentBox();
        this.ensureConsentRecorded();
        this.clearPieces();
    }

    /**
     * The pieces answer belongs to one run of one round - never prefilled for the next.
     */
    clearPieces() {
        if (this.hasPiecesInputTarget) {
            this.piecesInputTarget.value = '';
        }

        if (this.hasPiecesErrorTarget) {
            this.piecesErrorTarget.hidden = true;
        }
    }

    /**
     * Another run of the same round (a Reset, a new start, a countdown called off or moved): its own Finished taps and
     * pieces - none of the run that was; the set-up (consent, ready, the empty mat) stays.
     */
    runChanged() {
        this.runKey = runKeyOf(this.state);
        const run = loadProgress(this.storage, this.participantId, this.roundId, this.runKey);
        this.progress.finishes = run.finishes;
        this.progress.detections = run.detections;
        this.progress.pieces = run.pieces;
        this.clearPieces();
    }

    /**
     * In how long the page asks about its result: its own one being recorded, or a host's word on it - null: nothing to ask
     */
    resultCheckMs(serverNowMs) {
        const report = resultReport(this.shownFinish(), this.progress);
        const decided = personDecision(this.state) !== null;

        const asks = [
            confirmationPollMs({ state: this.state, report, settled: this.isSettled() || resultRemoved(this.state, this.shownFinish()), serverNowMs, decided }),
            deskPollMs({ decided, report, view: this.view, serverNowMs, boardRead: settingOn(this.storage, 'liveResults') }),
        ].filter((ms) => ms !== null);

        return asks.length === 0 ? null : Math.min(...asks);
    }

    /**
     * The next planned state fetch: 2 s before the start, 1 s after it and after the time limit; every 5 s while held
     * on a round's open end; every minute while the page has no round or is not entered.
     */
    scheduleStateCheck() {
        window.clearTimeout(this.stateCheckTimer);

        if (this.closed || this.linkDead) {
            return;
        }

        const serverNow = this.clock.serverNow();
        const at = nextStateCheckAt(this.state, serverNow);
        let delay;
        this.dropExpiredPairing();
        // Two devices (venue.md §4): the pairing code on screen looks for the other device; a paired round that runs
        // hears of the other device's Done by the push, else by this poll
        const plan = this.devices();
        const every = pairingPollMs({
            pairing: this.pairing,
            serverNowMs: serverNow,
            paired: plan.paired,
            // The extra time is still the round (extra-time.md): the other device's stop comes by this poll too
            running: this.view?.screen === 'running' || this.view?.inExtraTime === true,
            waiting: this.progress.ready && this.view?.screen !== 'running' && this.view?.screen !== 'ended',
            partnerSilence: partnerSilenceMs({ mode: plan.mode, state: this.state, deviceId: this.deviceId }),
            waitsForCamera: this.isCameraMissing(),
            waitsForHost: this.isWaitingForHost(serverNow),
            confirmIn: !this.progress.ready || this.isWaitingForHost(serverNow) ? null : this.resultCheckMs(serverNow),
        });
        // A hall that reports its pieces at once asks spread over two seconds
        const poll = every !== null && every >= CONFIRM_POLL_MS ? every + Math.random() * 2000 : every;

        if (at !== null) {
            delay = poll === null ? at - serverNow : Math.min(at - serverNow, poll);
        } else if (poll !== null) {
            delay = poll;
        } else if (this.state?.round?.heldForEnd === true) {
            // Held on the end of a round that is over (the time's up question still open) while another round is next:
            // asked again often, so the page moves on once the end is answered or the countdown of their next round begins
            delay = HELD_POLL_MS;
        } else if (!this.state?.round || !this.state?.entry) {
            delay = SLOW_POLL_MS;
        } else {
            return;
        }

        this.stateCheckTimer = window.setTimeout(() => {
            const now = this.clock.serverNow();

            const planned = at !== null && at <= now + 100;

            if (at === null || planned || poll !== null) {
                this.refreshState();

                // Around the start and the end only - never with each poll of a pairing
                if (planned) {
                    this.clock.sync({ samples: 4 });
                }
            }

            this.scheduleStateCheck();
        }, Math.max(0, Math.min(delay, MAX_TIMER_MS)));
    }

    afterClockJump(deltaMs) {
        // The phone slept (or its clock was changed): whatever happened meanwhile
        this.backFrom(Date.now() - Math.abs(deltaMs), { atOnce: true });
        this.refreshState();
        this.beat();
        this.scheduleStateCheck();
        this.requestRender();
    }

    // ---- presence

    /**
     * The heartbeat timer's tick: a beat when one is due - every 3 s while a start may come, then every 15 s, every 5 s
     * while the round runs without a live stream (heartbeatEveryMs()). On the monotonic clock: a device whose clock is
     * set back must not stop beating.
     */
    heartbeatTick() {
        if (performance.now() - this.lastBeatAt >= heartbeatEveryMs(this.state, this.view, this.stream?.isLive() === true)) {
            this.beat();
        }
    }

    /**
     * The clock checked again before the start that was just learned - spread over a few seconds: the push reaches a whole
     * hall at the same moment, and one address has a limited number of requests a second. A start that is close: at once.
     */
    syncForStart(startedAtMs) {
        window.clearTimeout(this.startSyncTimer);

        if (startedAtMs - this.clock.serverNow() < START_SYNC_SPREAD_MS + 3000) {
            this.clock.sync();

            return;
        }

        this.startSyncTimer = window.setTimeout(() => this.clock.sync({ samples: 4 }), Math.random() * START_SYNC_SPREAD_MS);
    }

    /**
     * A start learned or moved: the control room hears within a second that this phone has it (spread over it - every
     * phone learns at the same moment)
     */
    beatSoon() {
        window.clearTimeout(this.startBeatTimer);
        this.startBeatTimer = window.setTimeout(() => {
            if (this.beating) {
                // The beat on its way left before - the next tick sends another
                this.lastBeatAt = -Infinity;
            } else {
                this.beat();
            }
        }, Math.random() * START_BEAT_JITTER_MS);
    }

    /**
     * This page's camera goes out into the video hall (again): told at once, not with the next beat - the others see a lounge
     * camera only by the id the server has (LoungeCameraDevices::connectionsOf()). A beat under way was sent before it, so
     * another one follows
     */
    beatAgain() {
        if (this.beating) {
            this.beatsAgain = true;

            return;
        }

        this.beat();
    }

    // A beat's keys (pinned exactly) - also puzzler_away.js's away beat; null: no beat. Not entered in the round shown:
    // beats too - the start of their own round comes with the answer
    heartbeatBody() {
        if (this.closed || this.preview || this.linkDead || !this.state?.round) {
            return null;
        }

        const quality = this.clock.quality();
        const settings = this.camera.settings();

        return {
            deviceId: this.deviceId,
            roundId: this.state.round.id,
            visible: document.visibilityState !== 'hidden',
            camera: {
                ok: this.camera.status === 'live',
                w: settings.width ?? null,
                h: settings.height ?? null,
                fps: settings.frameRate ?? null,
                facing: this.camera.facing,
            },
            detector: this.detectorTelemetry(),
            clock: { offsetMs: quality.offsetMs, rttMs: quality.rttMs },
            outbox: { events: this.eventsOutbox?.pendingCount() ?? 0, media: this.mediaOutbox?.pendingCount() ?? 0 },
            // The start this page counts down to (or runs from) - "have the start" in the control room
            startedAtMs: readClock(this.state)?.startedAtMs ?? null,
            ready: this.progress.ready === true,
            screen: this.screen,
            // Whether this device hears the hosts: on | silenced | waiting (for a tap) - null: not its matter
            hosts: this.videoPage?.hearing?.() ?? null,
            // {id, sinceMs}, null while this page sends no camera into the video hall - a simple timer's talking camera just
            // closed says so once (`cameraOff`: presence forgets the connection, compete_video_page.js takeCameraOff())
            ...(this.videoPage?.takeCameraOff?.() === true ? { connection: null, cameraOff: true } : { connection: this.videoPage?.ownConnection?.() ?? null }),
        };
    }

    async beat() {
        const body = this.heartbeatBody();

        if (body === null || this.beating) {
            return;
        }

        // One beat at a time - but before a start a slow one is not waited for longer than HEARTBEAT_TIMEOUT_MS: the next
        // goes, and the slow one's answer still counts (a phone whose answers take 4 s must hear of its start too)
        const beat = Symbol('beat');
        this.beating = beat;
        this.lastBeatAt = performance.now();
        const release = waitsForStart(this.state, this.view)
            ? window.setTimeout(() => {
                if (this.beating === beat) {
                    this.beating = null;
                }
            }, HEARTBEAT_TIMEOUT_MS)
            : null;
        markAlive(this.storage, this.participantId, this.roundId, Date.now());

        try {
            const sentAt = Date.now();
            const sentServerMs = this.clock.serverNow();
            const answer = await this.api.heartbeat(body);

            if (this.closed || answer.kind !== 'ok' || answer.data === null || typeof answer.data !== 'object') {
                return;
            }

            const data = answer.data;

            // The round's clock itself - the push of a start may never have come
            this.adoptClock(data.clock);

            // Overtaken by a later beat: its clock counts when it is the newest, the rest is the later one's to say
            if (this.beating !== beat) {
                return;
            }

            // Another round, round clock or online timing settings than the state held
            if (needsStateFetch(this.state, data) ? !this.holdsTheSame(data) : this.missedByTheStream()) {
                this.refreshState();
            }

            this.applyTakeover(data.takenOverBy, sentAt);

            // With a media server: the open invitation to the studio - a missed data message costs nothing
            if (Object.prototype.hasOwnProperty.call(data, 'studioInviteId')) {
                this.videoHint('heartbeat', data, sentServerMs);
            }
        } finally {
            window.clearTimeout(release);

            if (this.beating === beat) {
                this.beating = null;
            }

            if (this.beatsAgain && !this.beating) {
                this.beatsAgain = false;
                this.beat();
            }
        }
    }

    /**
     * The next round is here and waits for somebody in the middle of something: a beat that says nothing else of it has the
     * state read only now and then - a countdown, a start or the hosts' call is something else
     */
    holdsTheSame(beat) {
        return this.goOnTimer !== null && this.goOnTimer !== undefined
            && saysTheSame(this.heldBack, beat)
            && performance.now() - this.stateReadAt < WAITING_READ_MS;
    }

    /**
     * The team's phone recorded something and this one, which only follows it, could not be told (OnlineEntryLiveSignal)
     */
    missedByTheStream() {
        return this.followsTeam()
            && (this.view?.screen === 'running' || this.view?.inExtraTime === true)
            && this.stream?.isLive() !== true
            && performance.now() - this.stateReadAt >= FOLLOW_POLL_MS;
    }

    /**
     * The heartbeat's `takenOverBy` (sent at `beatSentAt`): another device holds the link - the checklist says so, a
     * ready device gives way once its own claim is older than the answer (takeoverVerdict()); never back by itself.
     */
    applyTakeover(activeDevice, beatSentAt) {
        this.noteClaim();
        this.lastHolder = typeof activeDevice === 'string' ? activeDevice : null;
        // Who holds the entry is known from now on - a page gets ready by itself only then (autoReady())
        if (this.holderKnown !== true) {
            this.holderKnown = true;
            this.requestRender();
        }

        // What the page before this one knew is over: nobody else holds the link any more
        if (this.takenOverRemembered) {
            this.takenOverRemembered = false;

            if (this.lastHolder === null || this.lastHolder === this.deviceId) {
                this.takenOver = false;
                this.rememberTakeover();
                this.requestRender();
            }
        }

        // This device chose to film and now holds the entry: its claim is through
        if (this.lastHolder === null || this.lastHolder === this.deviceId) {
            this.filmChosen = false;
        }

        // The Done button of a pairing never holds the entry - and is never taken over (venue.md §4)
        if (this.isControls()) {
            this.otherDeviceActive = this.lastHolder !== null && this.lastHolder !== this.deviceId;
            this.takenOver = false;
            this.rememberTakeover();

            return;
        }

        const verdict = takeoverVerdict({
            activeDevice,
            deviceId: this.deviceId,
            ready: this.progress.ready === true,
            takenOver: this.takenOver,
            claim: this.claim,
            beatSentAt,
        });
        this.otherDeviceActive = verdict.otherDeviceActive;

        if (verdict.takenOver !== this.takenOver) {
            this.takenOver = verdict.takenOver;
            this.rememberTakeover();
            this.requestRender();

            // The other device of this pairing took the camera: this one becomes its Done button - the state names the
            // pairing's devices (fetched when it does not know the holder yet)
            if (this.takenOver) {
                if (takenByPartner(this.state, this.deviceId, this.lastHolder)) {
                    this.applyNextMode();
                } else if (this.devices().paired) {
                    this.refreshState();
                }
            }
        }

        if (verdict.recheckAt !== null) {
            this.scheduleRecheck(verdict.recheckAt);
        } else if (verdict.otherDeviceActive && this.claim?.pending) {
            this.recheckAfterClaim = true;
        }
    }

    /**
     * For the page after a reload (connect())
     */
    rememberTakeover() {
        this.takenOverRemembered = false;

        if (this.progress.takenOver !== this.takenOver) {
            this.progress.takenOver = this.takenOver;
            this.saveProgress();
        }
    }

    noteAnswer(name, answer) {
        // The server has a Done, an undo… of this page: what it answers this person may have changed (panels.js saved())
        if (name === 'events' && answer?.kind === 'ok') {
            this.panels?.saved();
        }

        // Nothing to do with the round: its state is fine while the names of the cameras, the live board or the messages
        // are not (compete_api.js countsForConnection())
        if (!countsForConnection(name, answer)) {
            return;
        }

        const reach = answerReach(answer);

        if (reach === 'ok') {
            if (this.noAnswers >= CONNECTION_FAILURES_SHOWN) {
                this.reachableSince = performance.now();
            }

            this.lastOkAt = Date.now();
            this.noAnswers = 0;
            this.failedAnswers = 0;
        } else if (reach === 'none') {
            this.noAnswers += 1;
            this.failedAnswers = 0;
        } else {
            this.failedAnswers += 1;
            this.noAnswers = 0;
        }

        if (isDeadLink(answer)) {
            this.markLinkDead();
        } else if (answer.kind === 'client' && answer.data?.error === 'round_not_online') {
            this.refreshSoon();
        }

        this.requestRender();
    }

    markLinkDead() {
        if (this.linkDead) {
            return;
        }

        this.linkDead = true;
        this.stream?.close();
        this.stream = null;
        this.render();
    }

    // ---- recording

    /**
     * Events and photos are recorded only for a participant who agreed, is entered in the round and is not an
     * organiser's preview (`ofTakenPhoto`: the report of an uploaded photo, with the round the photo is of).
     * With the simple timer (join-link.md §3.1) there are no photos to agree to - its read intro opens the way.
     */
    mayRecord(ofTakenPhoto = false) {
        return recordingAllowed({
            preview: this.preview,
            linkDead: this.linkDead,
            welcomeDone: this.welcomeDone(),
            secondScreen: this.secondScreen,
            state: this.state,
            ofTakenPhoto,
        });
    }

    /**
     * This device takes the link: until its device.ready is stored (and TAKEOVER_GRACE_MS after), no heartbeat answer
     * naming another device makes it give way (takeoverVerdict()).
     */
    startClaim() {
        const claim = { eventId: null, pending: true, ackedAt: null };
        this.claim = claim;
        this.takenOver = false;
        this.rememberTakeover();

        return claim;
    }

    finishClaim(claim, event) {
        if (event === null) {
            // Nothing recorded (an organiser's preview) - nothing to wait for
            claim.pending = false;
            claim.ackedAt = Date.now();

            return;
        }

        // After record() handed the event to the outbox (an earlier callback of the same promise)
        this.eventsReady.then(() => {
            claim.eventId = event.id;
            this.noteClaim();
        });
    }

    /**
     * The claim's device.ready left the outbox - the server stored it (or refused it): from TAKEOVER_GRACE_MS on, an
     * answer naming another device is believed. An answer set aside meanwhile is asked again then.
     */
    noteClaim() {
        const claim = this.claim;

        if (claim === null || !claim.pending || claim.eventId === null || this.eventsOutbox?.isPending(claim.eventId)) {
            return;
        }

        claim.pending = false;
        claim.ackedAt = Date.now();

        if (this.recheckAfterClaim) {
            this.recheckAfterClaim = false;
            this.scheduleRecheck(claim.ackedAt + TAKEOVER_GRACE_MS);
        }
    }

    scheduleRecheck(at) {
        window.clearTimeout(this.recheckTimer);
        this.recheckTimer = window.setTimeout(() => {
            this.recheckTimer = null;
            this.beat();
        }, Math.max(0, at - Date.now()) + 50);
    }

    record(type, data = {}, { stamp = null, id = null } = {}) {
        if (!this.mayRecord()) {
            return null;
        }

        const at = stamp ?? this.clock.stamp();
        const event = buildEvent(type, at, { id: id ?? uuidv7(at.clientMs), roundId: this.state.round.id, data });
        this.eventsReady.then((outbox) => outbox?.enqueue(event)).catch(() => {});

        return event;
    }

    ensureConsentRecorded() {
        if (this.photosAgreed() && this.withCamera() && !this.progress.consentSent && this.mayRecord()) {
            this.record('consent.given', consentData(this.state, this.consentBroadcast, this.progress));
            this.progress.consentSent = true;
            this.saveProgress();
        }
    }

    recordDeviceReady(takeover, { automatic = false } = {}) {
        const quality = this.clock.quality();
        const settings = this.camera.settings();

        return this.record('device.ready', {
            takeover,
            // Sent by the page itself (ready-step.md) - it never takes the entry from a device that holds it
            ...(automatic ? { auto: true } : {}),
            userAgent: navigator.userAgent,
            platform: navigator.userAgentData?.platform ?? navigator.platform ?? null,
            standalone: window.matchMedia?.('(display-mode: standalone)')?.matches === true || navigator.standalone === true,
            inApp: this.inAppValue,
            screen: { width: window.screen?.width ?? null, height: window.screen?.height ?? null, pixelRatio: window.devicePixelRatio ?? null },
            camera: {
                ok: this.camera.status === 'live',
                facing: this.camera.facing,
                pick: this.camera.pick,
                // Which way the open camera looks as the browser says (null: it does not) - `facing` is what was asked
                lens: settings.facingMode ?? null,
                w: settings.width ?? null,
                h: settings.height ?? null,
                fps: settings.frameRate ?? null,
            },
            clock: { offsetMs: quality.offsetMs, rttMs: quality.rttMs, errorMs: quality.errorMs },
            wakeLock: this.wakeLock.state,
            ...(this.detectionConfig === null ? {} : { detector: this.detectorReadyDetails() }),
            // Two devices (venue.md §4): what this device is for
            ...this.deviceRoles(),
        });
    }

    /**
     * The `paired` and `roles` of this device's `device.ready` (compete_flow.js readyRoles())
     */
    deviceRoles() {
        const plan = this.devices();
        const sound = this.soundOverride ?? plan.sound;
        this.soundOverride = undefined;

        return readyRoles({ mode: plan.mode, paired: plan.paired, sound });
    }

    /**
     * The media outbox's report of an upload - resolves once the `media.uploaded` event is stored on the phone.
     */
    async reportUploaded(report) {
        if (!this.mayRecord(true)) {
            return;
        }

        const at = this.clock.stamp();
        const data = { mediaId: report.mediaId, bytes: report.bytes, kind: report.kind };

        if (Array.isArray(report.manifest) && report.manifest.length > 0) {
            data.manifest = report.manifest;
        }

        const event = buildEvent('media.uploaded', at, {
            id: uuidv7(at.clientMs),
            roundId: report.roundId ?? this.state?.round?.id ?? null,
            data,
        });
        const outbox = await this.eventsReady;

        if (outbox !== null) {
            await outbox.enqueue(event);
        }
    }

    async enqueueMedia(item) {
        const outbox = await this.mediaReady;

        if (outbox === null) {
            return;
        }

        try {
            await outbox.enqueue(item);
        } catch (e) {
            // A blob the browser could not give (the camera went away meanwhile) - nothing to keep
        }
    }

    /**
     * A photo of a moment (GO, time's up, the empty mat). `momentMs` (server clock): a moment that must not be lost
     * while Switch camera has no picture (stillOf()).
     */
    async takeStill(kind, { eventId = null, momentMs = null } = {}) {
        if (!this.withCamera() || !this.mayRecord()) {
            return;
        }

        const roundId = this.state.round.id;
        const shot = momentMs === null
            ? (this.grabber.hasFrames() ? await this.grabber.still() : null)
            : await this.stillOf(momentMs);

        if (shot !== null) {
            await this.enqueueMedia({ kind, blob: shot.blob, takenMs: shot.captureMs, eventId, roundId });
        }
    }

    /**
     * The photo of a moment: the camera's full-resolution still - or, while Switch camera has no picture (the other
     * camera takes 1-3 s to open), the ring's frame nearest to the moment (as a Done made on the other device,
     * collectPartnerEvidence()), and with none there the new camera's first still once it is there.
     *
     * @returns {Promise<{blob: Blob, captureMs: number}|null>}
     */
    async stillOf(momentMs) {
        const shot = this.grabber.hasFrames() ? await this.grabber.still().catch(() => null) : null;

        if (shot !== null) {
            return shot;
        }

        const kept = this.frameBuffer.frameNear(momentMs, RING_STILL_WITHIN_MS);

        if (kept !== null || this.cameraSwitched === null) {
            return kept;
        }

        await this.cameraSwitched;

        for (let waited = 0; !this.grabber.hasFrames() && waited < STILL_AFTER_SWITCH_MS; waited += 100) {
            await new Promise((resolve) => { window.setTimeout(resolve, 100); });
        }

        return this.grabber.hasFrames() ? this.grabber.still().catch(() => null) : null;
    }

    async takePeriodic(serverNow) {
        this.periodicBusy = true;
        this.lastPeriodicMs = serverNow;
        const roundId = this.state.round.id;

        try {
            const shot = await this.grabber.small();

            if (shot !== null) {
                await this.enqueueMedia({ kind: 'periodic', blob: shot.blob, takenMs: shot.captureMs, roundId });
            }
        } finally {
            this.periodicBusy = false;
        }
    }

    /**
     * A Finished tap's evidence: a full-resolution photo at once, and the frames from 5 s before to 5 s after the tap.
     */
    captureFinishEvidence(eventId, momentMs) {
        if (!this.withCamera() || !this.mayRecord()) {
            return;
        }

        const roundId = this.state.round.id;

        // Also during Switch camera (stillOf(): the ring's frame of the tap - Finished stays usable while it switches)
        this.stillOf(momentMs).then((shot) => {
            if (shot !== null) {
                this.enqueueMedia({ kind: 'button', blob: shot.blob, takenMs: shot.captureMs, eventId, roundId });
            }
        }).catch(() => {});

        if (this.frameBuffer.size() > 0 || this.grabber.isRunning()) {
            this.frameBuffer.burst(momentMs).then((burst) => {
                if (burst.manifest.length > 0) {
                    this.enqueueMedia({
                        kind: 'burst',
                        blob: burst.blob,
                        takenMs: momentMs,
                        eventId,
                        manifest: burst.manifest,
                        contentType: BURST_CONTENT_TYPE,
                        roundId,
                    });
                }
            }).catch(() => {});
        }
    }

    hasUnsent() {
        return (this.eventsOutbox?.hasUnsent() ?? false) || (this.mediaOutbox?.hasUnsent() ?? false);
    }

    saveProgress() {
        saveProgress(this.storage, this.participantId, this.roundId, this.progress, this.runKey);
    }

    /**
     * The round's camera mode (join-link.md §3.1, compete_flow.js cameraModeOf()) - `none`: the simple timer, no camera
     * anywhere on the page (no checklist row, no preview, no photos, no bursts, no detector, no video)
     */
    cameraMode() {
        // The Done button of a pairing has no camera: it is a simple timer (venue.md §4)
        return this.isControls() ? CAMERA_NONE : cameraModeOf(this.state);
    }

    withCamera() {
        return this.cameraMode() !== CAMERA_NONE;
    }

    /**
     * The welcome is done: the photo consent with the camera, the intro's "Continue" with the simple timer
     */
    welcomeDone() {
        // The Done button of a pairing films nothing - the welcome was the camera device's
        if (this.isControls()) {
            return true;
        }

        return this.withCamera() ? this.photosAgreed() : this.introSeen;
    }

    photosAgreed() {
        return photosAgreed(this.state, this.consent, this.progress);
    }

    measure() {
        return this.state?.round?.settings?.unfinishedMeasure === 'placed' ? 'placed' : 'left';
    }

    // ---- the camera

    /**
     * Opens the camera where the screen needs it: by itself when it is off or ended; after a refusal only from a tap
     * (`force` - Try again), never in a loop of prompts.
     */
    async ensureCamera({ force = false } = {}) {
        if (this.closed || this.cameraOpening) {
            return;
        }

        if (!force && !this.cameraIsWanted()) {
            return;
        }

        const status = this.camera.status;

        if (!force && !['idle', 'ended'].includes(status)) {
            return;
        }

        // Hidden, or back after a long while away (iOS would ask again without a tap): a tap opens it
        if (!force && (document.visibilityState === 'hidden' || this.away?.camerasByItself() === false)) {
            return;
        }

        this.cameraOpening = true;

        try {
            await this.camera.open();
        } finally {
            this.cameraOpening = false;
        }

        // Turned off while it was opening (the camera moved to the other device) - and wanted again before it was through
        if (this.camera.status === 'idle') {
            this.ensureCamera();
        }

        this.requestRender();
    }

    cameraChanged() {
        const stream = this.camera.stream;

        if (this.videoTarget.srcObject !== stream) {
            // Switched during the round: the frames kept so far stay (a burst waiting for frames, a paired camera
            // device's 60 s for the other device's Done) - the new camera's follow them
            if (!this.cameraSwitching) {
                this.frameBuffer.cancelAll();
            }

            this.videoTarget.srcObject = stream;

            if (stream) {
                this.videoTarget.play()?.catch?.(() => {});
                // Whether Switch camera has another camera to go to (the browser lists them once it is allowed)
                this.camera.countCameras().then(() => this.requestRender()).catch(() => {});
            }
        }

        this.element.dataset.facing = this.camera.facing;
        this.away?.cameraChanged(this.camera.status);

        if (this.camera.status === 'live' && this.cameraLostRecorded) {
            this.cameraLostRecorded = false;
            this.record('camera.back', {});
        }

        this.requestRender();
    }

    cameraTrackEvent({ type }) {
        if (type === 'ended') {
            this.cameraLost('ended', this.clock.stamp());
            window.setTimeout(() => this.ensureCamera(), REOPEN_DELAY_MS);
        } else if (type === 'mute') {
            const stamp = this.clock.stamp();
            window.clearTimeout(this.muteTimer);
            this.muteTimer = window.setTimeout(() => {
                if (this.camera.status === 'muted') {
                    this.cameraLost('muted', stamp);
                }
            }, MUTE_GRACE_MS);
        } else if (type === 'unmute') {
            window.clearTimeout(this.muteTimer);
        }
    }

    cameraLost(reason, stamp) {
        // Only while competing - the review flags gaps in the round, not in the set-up
        if (this.cameraLostRecorded || !this.progress.ready || (this.view?.screen === 'ended' && this.view?.inExtraTime !== true)) {
            return;
        }

        if (this.record('camera.lost', { reason }, { stamp }) !== null) {
            this.cameraLostRecorded = true;
        }
    }

    // ---- page and network

    anyTap() {
        // Its place stays until this tap is over: the page must not move under the finger (the tap does its own thing too)
        if (!this.touched && this.shownWakeTap === true) {
            this.wakeHold.down();
        }

        this.touched = true;
        this.requestRender();

        // Every tap may unlock what needs one: the sound, the wake lock (Safari), a camera that stopped
        this.unlockSound();

        if (this.progress.ready && this.wakeLock.state !== 'active') {
            this.wakeLock.request();
        }
    }

    /**
     * In a tap, at its start and at its end: a browser lets a mouse start sound when the button goes down, a finger only
     * when it is lifted (the HTML standard's activation triggering input events)
     */
    unlockSound() {
        if (this.progress.ready || this.practice !== null) {
            this.beeps.unlock();
        }

        // The host's voice held back by the browser (a reload, iOS interrupted the audio) - only then: the Finished
        // tap passes here first
        if (this.videoPage?.audioBlocked() || (this.voiceContext !== null && this.voiceContext.state !== 'running')) {
            this.voiceUnlock();
        }
    }

    /**
     * The tap that took "Tap here once" away is over: its click (if any) comes right after. `lifted` = really lifted, not
     * a scroll the browser took over
     */
    tapOver(lifted = false) {
        this.wakeHold.up(performance.now());

        if (lifted) {
            this.unlockSound();
        }
    }

    visibilityChanged() {
        if (document.visibilityState === 'hidden') {
            this.hiddenAt = Date.now();
            this.onPageHide();

            if (this.progress.ready) {
                this.record('page.hidden', { screen: this.screen });
            }

            return;
        }

        const hiddenSinceMs = this.hiddenAt;
        const hiddenMs = hiddenSinceMs === null ? 0 : Date.now() - hiddenSinceMs;
        this.hiddenAt = null;
        this.backFrom(hiddenSinceMs, { atOnce: true });
        this.clock.check();
        this.clock.sync();
        this.refreshState();
        this.beat();
        this.eventsOutbox?.flush();
        this.mediaOutbox?.flush();
        if (this.progress.ready) {
            this.record('page.visible', { hiddenMs });
        }

        if (hiddenMs > HIDDEN_WARNING_MS && this.competesHere() && CLOCK_SCREENS.includes(this.screen)) {
            this.notify(this.t('hidden_warning', { time: formatClock(hiddenMs) }), 'warning');
        }

        // iOS unmutes the camera by itself; an ended one is opened again - one still muted later, the sound (puzzler_away.js)
        this.away.shown(hiddenMs);
        window.setTimeout(() => this.ensureCamera(), REOPEN_DELAY_MS);
        this.requestRender();
    }

    wentOffline() {
        this.offlineSince ??= Date.now();

        if (this.progress.ready) {
            this.record('network.offline', {});
        }

        this.requestRender();
    }

    cameOnline() {
        if (this.progress.ready) {
            this.record('network.online', {});
        }

        this.reachableSince = performance.now();
        this.eventsOutbox?.online();
        this.mediaOutbox?.online();
        this.leftStudios.networkIsBack();
        this.videoPage?.networkIsBack();
        this.clock.sync();
        this.refreshState();
        this.beat();
        this.backFrom(this.offlineSince);
        this.offlineSince = null;
        this.requestRender();
    }

    // ---- connect to the profile (README §5.4)

    async connectProfile(confirm) {
        if (!this.connectValue?.url) {
            return;
        }

        this.connectStatus = confirm ? this.connectStatus : 'connecting';
        this.connectFailed = false;
        this.paintConnect();
        const answer = await this.api.connect({ csrfToken: this.connectValue.csrfToken ?? '', confirm });
        const status = answer.kind === 'ok' ? answer.data?.status : null;

        if (status === 'connected' && confirm) {
            // The organiser's preview becomes the participant's own page - a fresh start, nothing recorded so far
            window.location.reload();

            return;
        }

        if (status === 'connected') {
            this.connectStatus = 'already_connected';
            this.notify(this.t('connect_connected'), 'success');
        } else if (['already_connected', 'belongs_to_other', 'is_other_participant', 'guest_registration', 'organiser_confirm_required'].includes(status)) {
            this.connectStatus = status;
        } else {
            this.connectStatus = confirm ? this.connectStatus : 'auto';
            this.connectFailed = true;
        }

        this.paintConnect();
    }

    // ---- practice

    practiceFinish(perf) {
        if (this.practice === null || this.practice.finishMs !== null) {
            return;
        }

        const view = deriveView(practiceState(this.practice), this.clock.serverNow());

        if (view.screen !== 'running') {
            return;
        }

        this.practice.finishMs = this.clock.toServerMs(perf);
        this.beeps.tap();
        this.render();
    }

    // ---- rendering

    requestRender() {
        this.renderWanted = true;
    }

    loop() {
        if (this.closed) {
            return;
        }

        this.frame = window.requestAnimationFrame(this.boundLoop);
        const now = performance.now();
        // The clock on screen changes now (GO, the next second) - drawn in this very frame, not up to 50 ms later
        const changeDue = this.nextChangeAt !== null && this.clock.serverNow() >= this.nextChangeAt;

        if (!this.renderWanted && !changeDue && now - this.lastRenderAt < RENDER_EVERY_MS) {
            return;
        }

        this.render();
    }

    render() {
        this.renderWanted = false;
        this.lastRenderAt = performance.now();

        try {
            const serverNow = this.clock.serverNow();
            const view = deriveView(this.state, serverNow);
            this.view = view;
            // Ready by itself before the screen is chosen (ready-step.md): the countdown, never the Get ready screen
            this.autoReady(view);
            this.dropTakenBackPieces(view);
            const screen = screenFor({
                state: this.state,
                view,
                consent: this.welcomeDone(),
                progress: this.progress,
                takenOver: this.takenOver,
                linkDead: this.linkDead,
                secondScreen: this.secondScreen,
                // Of whichever device of the entry, once the state names the run's taps (venue.md §4)
                finish: Array.isArray(this.state?.entry?.runTaps) ? this.shownFinish() : undefined,
                asksReady: this.asksReady(),
                heldElsewhere: this.heldElsewhere() && !this.isControls(),
            });

            // The real round comes first: a countdown or a running round ends a practice, whatever step it is on
            if (practiceEndsNow(this.practice, view)) {
                this.practice = null;
                this.beeps.cancelCountdown();
            }

            this.screen = screen;
            // The page's camera parts or the simple timer's (compete.scss hides by it)
            this.setData('cameraMode', this.cameraMode());
            this.sizeFrameBuffer();
            // Live video's place in the hall - before the screen, which turns the camera on or off by it
            this.planVideo(screen, view, serverNow);
            this.planDetection(screen, view, serverNow);
            this.nextChangeAt = nextDisplayChangeAt(this.practice !== null ? deriveView(practiceState(this.practice), serverNow) : view, serverNow);
            this.showScreen(this.practice !== null ? 'practice' : screen);
            this.applyCameraWanted();
            this.effects(screen, view, serverNow);
            this.noteReload();
            this.paint(screen, view, serverNow);
        } catch (e) {
            // The loop must go on - a broken frame is drawn again on the next one
            console.error(e);
        }

        // Live video, the detection and the panels on their own: nothing they do may stop the frame above
        this.videoTick();
        this.detectionTick();
        this.panelsTick();
    }

    showScreen(shown) {
        if (shown === this.shownScreen) {
            return;
        }

        this.shownScreen = shown;
        this.element.dataset.screen = shown;

        for (const [name, section] of this.screens) {
            section.hidden = name !== shown;
        }

        this.applyCameraWanted(true);

        if (shown === 'timeup') {
            window.setTimeout(() => this.piecesInputTarget.focus({ preventScroll: true }), 300);
        }
    }

    /**
     * The camera runs on the round's screens (compete_flow.js cameraWanted()) - and where live video holds it: on air in
     * the studio, the after screen while the hall still gets it (compete_video.js videoHoldsCamera()).
     */
    cameraIsWanted() {
        if (!this.withCamera()) {
            return false;
        }

        // A phone that only follows its pair's/team's other one films nothing - getting ready (and a practice) still does,
        // also in the lobby of a round without the "I'm ready" step (filmsBeforeReady(), ready-step.md)
        const follows = this.followsTeam() && this.practice === null && !filmsBeforeReady({
            screen: this.screen,
            ready: this.progress.ready === true,
            asksReady: this.asksReady(),
            holderKnown: this.holderKnown === true,
            heldElsewhere: this.heldElsewhere(),
        });

        return (!follows && cameraWanted(this.screen, this.practice !== null)) || this.videoHolds === true;
    }

    /**
     * Turns the camera (and its preview) on or off as cameraIsWanted() says - at every screen change, otherwise only when
     * it changed.
     */
    applyCameraWanted(screenChanged = false) {
        const wanted = this.cameraIsWanted();

        if (!screenChanged && wanted === this.cameraWantedNow) {
            return;
        }

        this.cameraWantedNow = wanted;
        this.cameraBoxTarget.hidden = !wanted;

        if (wanted) {
            this.ensureCamera();
        } else {
            this.grabber.stop();
            this.camera.stop();
        }
    }

    /**
     * What happens once per start: the countdown seen, GO (photo, vibration), time's up (alarm, end photo); the
     * periodic photos; the ring buffer's frames while the round runs.
     */
    effects(screen, view, serverNow) {
        const startKey = view.startedAtMs;

        if (this.practice !== null) {
            this.practiceEffects(serverNow);
        } else if (view.screen === 'countdown' && screen === 'countdown') {
            // One device of a pairing has the sound (venue.md §4) - and its "Beeps before the start" is on (round_settings.js)
            if (startBeepsHere(this.deviceStorage, this.soundsHere())) {
                this.away.countdown(view.startedAtMs, serverNow);
            } else {
                this.away.cancelCountdown();
            }

            this.once(`countdown:${startKey}`, () => this.record('countdown.seen', {
                countdownMs: Math.round(view.countdownMs),
                startedAtMs: view.startedAtMs,
            }));
        } else if (view.screen === 'waiting' || view.screen === 'scheduled') {
            this.away.cancelCountdown();
        }

        if (view.screen === 'running' && COMPETING_SCREENS.includes(screen) && !this.followsTeam()) {
            this.sawRunning = startKey;
            this.once(`start:${startKey}`, () => {
                this.record('start.seen', { lateMs: Math.round(view.elapsedMs), startedAtMs: view.startedAtMs });

                // Only at GO itself: the unwrapped package, the pieces not touched yet
                if (view.elapsedMs < START_PHOTO_WITHIN_MS) {
                    this.beeps.goVibration();
                    this.takeStill('start', { momentMs: view.startedAtMs });
                }
            });
        }

        // The extra time (docs/features/online-competitions/extra-time.md) is still the run: a page (re)opened in it sounds
        // its end too
        if (view.inExtraTime === true && COMPETING_SCREENS.includes(screen) && !this.followsTeam()) {
            this.sawRunning = startKey;
        }

        if (view.screen === 'ended' && Number.isFinite(view.extraEndsAtMs) && this.sawRunning !== null && this.sawRunning === startKey) {
            this.extraTimeEffects(screen, view, serverNow, startKey);
        } else if (view.screen === 'ended' && this.sawRunning !== null && this.sawRunning === startKey) {
            this.once(`end:${startKey}`, () => {
                if (screen === 'timeup' && this.soundsHere()) {
                    this.away.alarm();
                }

                if (screen === 'timeup') {
                    this.takeStill('end', { momentMs: Number.isFinite(view.endedAtMs) ? view.endedAtMs : this.clock.serverNow() });
                }
            });
        }

        // The ring buffer for the finish bursts: while a Finished tap is possible, and for the frames after one
        const grabbing = ['running', 'finished'].includes(screen) && this.camera.status === 'live' && this.practice === null;

        if (grabbing && !this.grabber.isRunning()) {
            this.grabber.start({
                wants: (captureMs) => this.frameBuffer.wants(captureMs),
                onFrame: (blob, captureMs) => this.frameBuffer.push(blob, captureMs),
            });
        } else if (!grabbing && this.grabber.isRunning()) {
            this.grabber.stop();
        }

        if (
            this.practice === null
            && this.withCamera()
            && !this.periodicBusy
            && ['waiting', 'countdown', 'running', 'finished'].includes(screen)
            && this.camera.status === 'live'
            && this.mayRecord()
        ) {
            const due = nextPeriodicPhotoAt(view, serverNow, this.lastPeriodicMs);

            if (due !== null && due <= serverNow && this.grabber.hasFrames()) {
                this.takePeriodic(serverNow);
            }
        }

        this.timelapse.update({
            capturing: timelapseCapturing({
                wanted: this.state?.participant?.timelapse === true,
                withCamera: this.withCamera(),
                cameraLive: this.camera.status === 'live',
                mayRecord: this.mayRecord(),
                practice: this.practice !== null,
                screen,
            }),
            consent: this.state?.participant?.timelapse === true,
            roundId: this.state?.round?.id ?? null,
            runStartedAtMs: view.startedAtMs,
        });

        // The time-lapse off for this person (switched off, consent withdrawn, not offered): its chunks leave the device
        if (this.state?.participant?.timelapse === false) {
            this.mediaOutbox?.dropTimelapse().catch(() => {});
        }
    }

    /**
     * A round with extra time (extra-time.md): at the limit a beep - on the device with the sound while its Beeps are on,
     * through the silent switch (puzzler_away.js) - and the end photo for whoever is still puzzling, the screen stays;
     * at the end of the extra time today's time's up: the alarm and the end photo where the pieces are asked for.
     */
    extraTimeEffects(screen, view, serverNow, startKey) {
        this.once(`end:${startKey}`, () => {
            if (screen !== 'running') {
                return;
            }

            // A page opened long after the limit neither beeps for it nor takes its photo (a frame of now is no picture of
            // the limit)
            if (serverNow - view.endsAtMs >= LIMIT_BEEP_WITHIN_MS) {
                return;
            }

            // Today's time's-up rule: the device with the sound, through the silent switch - the 2-minute grace needs it
            if (this.soundsHere()) {
                this.away.alarm();
            }

            this.takeStill('end', { momentMs: Number.isFinite(view.endedAtMs) ? view.endedAtMs : serverNow });
        });

        if (view.inExtraTime === true) {
            return;
        }

        this.once(`extraEnd:${startKey}`, () => {
            // Already on the pieces question by their own "I have not finished": no alarm to stop them
            if (screen === 'timeup' && this.soundsHere() && pageStop(this.state, this.progress) === null) {
                this.away.alarm();
            }

            if (screen === 'timeup') {
                this.takeStill('end', { momentMs: view.extraEndsAtMs });
            }
        });
    }

    /**
     * Once per mark per round on this device (kept with the progress, so a reload does not repeat it). What the action
     * records is up to record() / takeStill() - the sounds belong to the screen.
     */
    once(mark, action) {
        if (this.progress.seen[mark]) {
            return;
        }

        this.progress.seen[mark] = true;
        this.saveProgress();
        action();
    }

    /**
     * `page.reloaded` (compete_flow.js reloadReported()) once the clock can tell whether the round ran when this page
     * loaded - synced, or after RELOAD_DECIDE_WITHIN_MS by the phone's own clock; stamped with the load's moment.
     */
    noteReload() {
        const check = this.reloadCheck;

        if (check === null || (!this.clock.quality().synced && performance.now() - check.atPerf < RELOAD_DECIDE_WITHIN_MS)) {
            return;
        }

        this.reloadCheck = null;
        const stamp = this.clock.stamp(check.atPerf);

        if (reloadReported({
            ready: this.progress.ready,
            view: deriveView(this.state, stamp.clientMs),
            preview: this.preview,
            secondScreen: this.secondScreen,
            practice: this.practice !== null,
        })) {
            this.record('page.reloaded', { goneMs: check.goneMs, screen: this.screen }, { stamp });
        }
    }

    practiceEffects(serverNow) {
        const practice = this.practice;
        const view = deriveView(practiceState(practice), serverNow);

        if (view.screen === 'countdown') {
            // The practice sounds as the real start will: "Beeps before the start" (round_settings.js)
            if (startBeepsHere(this.deviceStorage, true)) {
                this.away.countdown(practice.startedAtMs, serverNow);
            } else {
                this.away.cancelCountdown();
            }
        } else if (view.screen === 'ended' && practice.finishMs === null && !practice.alarmed) {
            practice.alarmed = true;
            this.away.alarm();
        }
    }

    paint(screen, view, serverNow) {
        const round = this.state?.round ?? null;
        const limitMs = view.limitMs;
        const digit = countdownDigit(view.countdownMs);

        this.setData('clock', shortClock(this.practice !== null ? PRACTICE_MINUTES * 60000 : limitMs) ? 'short' : 'long');
        // The extra time (extra-time.md): the clock runs on as the total time, "Time is up · up to 12:48 more" under it
        const extraTime = view.inExtraTime === true;
        this.setField('elapsed', clockText(Number.isFinite(view.totalMs) ? view.totalMs : view.elapsedMs, { limitMs }));
        this.setField('remaining', extraTime
            ? this.t('extra_left', { time: clockText(view.extraLeftMs, { limitMs, ceil: true }) })
            : (view.remainingMs === null ? '' : this.t('left', { time: clockText(view.remainingMs, { limitMs, ceil: true }) })));
        this.setField('waitingLine', Number.isFinite(view.countdownMs) && view.countdownMs > 0
            ? this.t('starts_in', { time: countdownText(view.countdownMs) })
            : this.t('waiting'));
        // The lobby (waiting screen): the time to the start is the big number, its words under it - text only
        const lobbyStartsIn = Number.isFinite(view.countdownMs) && view.countdownMs > 0;
        this.setShown('lobbyCountdown', lobbyStartsIn);
        this.setField('lobbyCountdown', lobbyStartsIn ? lobbyCountdownText(view.countdownMs) : '');
        this.setField('lobbyLine', this.t(lobbyStartsIn ? 'until_start' : 'waiting_host'));
        // No start scheduled yet: the round's planned time as a small line, in the viewer's own zone (_your_round.html.twig)
        for (const planned of this.element.querySelectorAll('[data-compete-planned-at]')) {
            const at = plannedStartText(Number(planned.dataset.competePlannedAt), serverNow, document.documentElement.lang || undefined);
            planned.textContent = at === '' ? '' : this.t('planned_start', { time: at });
            planned.hidden = lobbyStartsIn || at === '';
        }
        this.setField('startsIn', startsInText(view.countdownMs, this.t('starts_in_seconds')));
        this.setField('countdown', digit === 0 ? this.t('go') : String(digit));
        this.setField('timeLimit', Number.isFinite(round?.minutesLimit) ? this.tc('time_limit', round.minutesLimit) : '');

        if (this.practice === null) {
            this.setData('go', view.startedAtMs !== null && digit === 0 ? '1' : '0');
        }

        this.paintNames(view);
        this.paintPuzzle(view);
        this.paintFinish(screen, view, serverNow);
        this.paintExtraTime(screen, view, serverNow);
        this.paintBanners(screen, view);
        this.paintStatus();
        this.paintConnect();

        // The lobby of a round without the "I'm ready" step holds the checks as information (ready-step.md)
        const lobbySetup = screen === 'waiting' && !this.asksReady() && !this.isControls();
        this.setShown('lobbyChecks', lobbySetup);

        if ((screen === 'checklist' || lobbySetup) && this.practice === null) {
            this.paintChecklist();
        }

        this.paintTodos();

        if (screen === 'timeup' || screen === 'after') {
            this.paintTimeUp(round);
        }

        if (this.practice !== null) {
            this.paintPractice(serverNow);
        }

        // A round that is over: no "before the round" - and no set-up at all for who was not in it
        this.setShown('practiceButton', this.practice === null && practiceAllowed(view) && !(screen === 'not_entered' && view.screen === 'ended'));
        this.setShown('practiceHint', view.screen !== 'ended');
    }

    /**
     * The organiser's "Start timer" and the watch page follow the round; the results link is the loaded round's only.
     */
    paintRoundLinks(roundId) {
        if (roundId === null || this.painted.get('roundLinks') === roundId) {
            return;
        }

        this.painted.set('roundLinks', roundId);

        for (const link of this.element.querySelectorAll('[data-compete-round-link]')) {
            link.setAttribute('href', link.getAttribute('href').replace(link.dataset.competeRoundLink, roundId));
            link.dataset.competeRoundLink = roundId;
        }

        for (const part of this.element.querySelectorAll('[data-compete-only-round]')) {
            part.hidden = part.dataset.competeOnlyRound !== roundId;
        }
    }

    paintNames(view) {
        const { round, person, team } = pageNames(this.state);

        this.setField('roundName', round);
        this.setShown('round', round !== '');
        this.setField('notEntered', this.t('not_entered', { name: person, round }));
        // They checked in and are not in the round yet (OnlineAccess, venue-parts.md §9)
        this.setField('notConfirmed', this.t('not_confirmed', { round }));
        const waits = waitsFor(this.state, view);
        this.setShown('notEntered', waits === 'not_entered');
        this.setShown('notEnteredClock', waits === 'not_entered' && round !== '');
        this.setShown('notConfirmed', waits === 'not_confirmed');
        this.setField('noPartnerOver', this.t('no_partner_over', { round }));
        this.setShown('noPartnerOver', waits === 'nobody_over');
        this.setShown('checkedIn', ['nobody', 'nobody_late', 'host', 'host_late'].includes(waits));
        this.setShown('roundTimes', ['nobody', 'host'].includes(waits));
        this.setShown('awaitsHost', waits === 'host');
        // Their round runs without them until a host says who they play with: what is going on, and the round's clock
        this.setShown('awaitsHostLate', waits === 'host_late');
        this.setShown('lateClock', ['nobody_late', 'host_late'].includes(waits));
        this.setShown('awaitsPartner', ['nobody', 'nobody_late'].includes(waits));
        this.setShown('team', team !== null);
        this.setShown('alone', team === null);
        this.paintRoundLinks(this.state?.round?.id ?? null);

        if (team === null) {
            return;
        }

        this.setField('teamName', team.name);
        this.setField('yourTeam', this.t('your_team', { name: team.name }));
        this.setField('teamHint', this.t(team.everyoneHasLink ? 'team_one_phone' : (team.severalLinks === true ? 'team_one_phone_some_links' : 'team_one_phone_only_link')));

        const members = JSON.stringify(team.members);

        if (this.painted.get('teamMembers') !== members) {
            this.painted.set('teamMembers', members);

            for (const list of this.element.querySelectorAll('[data-compete-team-members]')) {
                list.replaceChildren(...team.members.map((name) => {
                    const item = document.createElement('li');
                    item.textContent = name;

                    return item;
                }));
                list.hidden = team.members.length === 0;
            }
        }
    }

    /**
     * The extra time (docs/features/online-competitions/extra-time.md) - nothing of it in a round without: the calm shift
     * (`data-extra`, compete.scss), "I have not finished" under Finished, and after it the pieces question with
     * "Back, I'm still going" - until the pieces are sent and a few seconds after (compete_flow.js stopBack())
     */
    paintExtraTime(screen, view, serverNow) {
        const extraTime = view.inExtraTime === true;

        if (!Number.isFinite(view.extraEndsAtMs) && this.painted.get('d:extra') === undefined) {
            return;
        }

        const competes = this.competesHere() && this.practice === null;
        const standing = Number.isFinite(view.extraEndsAtMs) ? pageStop(this.state, this.progress) : null;
        const stop = extraTime ? standing : null;
        const back = stopBack(stop, this.progress.pieces, serverNow);
        this.setData('extra', extraTime && ['running', 'finished'].includes(screen) ? 'on' : 'off');
        this.setShown('extraTime', extraTime);
        this.setShown('notFinished', extraTime && screen === 'running' && competes);
        // "Stop puzzling." never to someone who stopped by themselves, also once the extra time is over
        this.setShown('timeupStop', !(screen === 'timeup' && (extraTime || standing !== null)));
        this.setShown('stillGoing', extraTime && screen === 'timeup' && competes && back.shown);
        this.setDisabled('stillGoing', back.guardLeftMs > 0);
        this.setShown('stillGoingAfter', extraTime && screen === 'after' && this.stillGoingAfterShown(screen, view, serverNow));
        this.setField('stillGoingLabel', back.leftMs === null ? '' : this.t('still_going_seconds', { seconds: Math.ceil(back.leftMs / 1000) }));
    }

    /**
     * "Back, I'm still going" under the pieces sent (the screen after) - its few seconds still running. The one rule for
     * the button and for the line under it, which says "saved" only once the way back has closed (paintFinish())
     */
    stillGoingAfterShown(screen, view, serverNow) {
        if (screen !== 'after' || view.inExtraTime !== true || !Number.isFinite(view.extraEndsAtMs) || !this.competesHere() || this.practice !== null) {
            return false;
        }

        const back = stopBack(pageStop(this.state, this.progress), this.progress.pieces, serverNow);

        return back.shown && back.leftMs !== null;
    }

    paintFinish(screen, view, serverNow) {
        const finish = this.shownFinish();
        const startedAtMs = view.startedAtMs;
        // `on` mode: a detected finish is the time shown after the round when no Finished tap stands
        const detectedMs = finish === null ? this.detectionMoment() : null;
        const momentMs = finish !== null ? finish.momentMs : detectedMs;
        // A person decided (the state's word - OnlineReviewAssessment::decidedByPerson()): their result is the one shown,
        // final - no undo, no "Keep puzzling", nothing "saved"; a tap that still came changes nothing of it
        const decision = personDecision(this.state);
        const decided = decision !== null;
        // The undo window of the finish's last tap (another device's may be part of it) - on every device of a pairing
        const undoLeft = finish === null || decided ? 0 : undoLeftMs({ momentMs: finish.lastMomentMs }, serverNow);
        // A host removed the result (resultRemoved()): no time as a result, only that their tap is saved
        const removed = resultRemoved(this.state, finish);
        const noResult = removed && (screen !== 'finished' || undoLeft <= 0);
        const ownSeconds = momentMs !== null ? resultSeconds(momentMs, startedAtMs) : null;
        const seconds = decided ? (Number.isFinite(decision.seconds) ? decision.seconds : null) : (noResult ? null : ownSeconds);

        this.setField('finishTime', seconds === null ? '' : clockText(seconds * 1000, { limitMs: view.limitMs }));
        this.setShown('afterTime', screen === 'after' && seconds !== null);
        this.setField('decidedPieces', decided && Number.isFinite(decision.piecesPlaced) ? this.t('pieces_reported_placed', { count: decision.piecesPlaced }) : '');
        this.setShown('finishDecidedTime', decided && seconds !== null);
        this.setShown('finishDecidedResult', decided && seconds === null);
        this.setShown('afterDecidedTime', decided && seconds !== null);
        this.setShown('finishDecidedPieces', decided && Number.isFinite(decision.piecesPlaced));
        this.setShown('finishDecidedDidNotStart', decided && decision.didNotStart === true);
        this.setShown('afterDecidedResult', decided && seconds === null);
        this.setShown('afterDecidedPieces', decided && Number.isFinite(decision.piecesPlaced));
        this.setShown('afterDecidedDidNotStart', decided && decision.didNotStart === true);

        // A phone that only follows its pair/team reads the result - what becomes of it is for the phone that competes
        const competes = this.competesHere();
        this.setShown('undo', screen === 'finished' && competes && undoLeft > 0);
        // The Finished tap's own click must not undo it (UNDO_GUARD_MS): until then the button says so - disabled
        const undoGuard = finish === null || decided ? 0 : undoGuardLeftMs({ momentMs: finish.lastMomentMs }, serverNow);
        this.setDisabled('undo', undoGuard > 0);
        this.setShown('keepPuzzling', screen === 'finished' && competes && !decided && undoLeft <= 0 && (view.screen === 'running' || view.inExtraTime === true));
        // On a phone that only follows, the tap was a teammate's - not one of a device of their own
        const tappedElsewhere = screen === 'finished' && !decided && finish !== null && !finish.own && !noResult;
        this.setShown('finishElsewhere', tappedElsewhere && competes);
        this.setShown('finishByTeam', tappedElsewhere && !competes);
        this.setField('undoLabel', this.t('undo', { seconds: Math.ceil(undoLeft / 1000) }));

        // Automatic confirmation (join-link.md §3.2, venue.md §4): "Your time is recorded" once the server recorded it -
        // until then it is saved, and the pictures of a camera round are being checked
        this.watchLateReport();
        const report = resultReport(finish, this.progress);
        const result = {
            decided,
            removed,
            autoConfirm: autoConfirmOf(this.state),
            waiting: this.isWaitingForHost(serverNow),
            settled: this.isSettled(),
            ageMs: report === null ? Infinity : serverNow - report.momentMs,
        };
        const caption = finishCaption({ ...result, undoLeft });
        this.setShown('finishVerifying', caption === 'verifying');
        const forPictures = result.waiting && waitReason(this.state) === 'pictures';
        const afterRemoval = result.waiting && waitReason(this.state) === 'removal';
        // The round's camera, not this device's: the Done button of a pairing waits for the same pictures
        const pictures = cameraModeOf(this.state) !== CAMERA_NONE;
        this.setShown('finishSaved', caption === 'saved' && !pictures);
        this.setShown('finishSavedPictures', caption === 'saved' && pictures);
        this.setShown('finishWaiting', caption === 'waiting' && !forPictures && !afterRemoval);
        this.setShown('finishWaitingRemoval', caption === 'waiting' && afterRemoval);
        this.setShown('finishWaitingPictures', caption === 'waiting' && forPictures);
        // "Your time is recorded" once the server recorded it - a person's decision of a time too, so publishing the
        // results changes nothing at the top; over a person's pieces or "did not start" no title (they say it under it)
        const titleRecorded = caption === 'recorded' || (caption === 'decided' && seconds !== null);
        this.setShown('finishTitleCheck', !noResult);
        this.setShown('finishTitleTap', !titleRecorded && caption !== 'decided' && !noResult);
        this.setShown('finishTitleRecorded', titleRecorded);
        const noResultTap = noResult && finish !== null && ownSeconds !== null;
        this.setField('noResultTap', noResultTap ? this.t('no_result_tap', { time: clockText(ownSeconds * 1000, { limitMs: view.limitMs }) }) : '');
        for (const at of ['finish', 'after']) {
            this.setShown(`${at}NoResult`, noResult);
            this.setShown(`${at}NoResultTap`, noResultTap);
            this.setShown(`${at}DecidedHelp`, decided || noResult);
        }
        const after = finishCaption(result);
        this.setShown('afterVerifying', after === 'verifying');
        this.setShown('afterRecorded', after === 'recorded');
        this.setShown('afterWaiting', after === 'waiting' && !forPictures && !afterRemoval);
        this.setShown('afterWaitingRemoval', after === 'waiting' && afterRemoval);
        this.setShown('afterWaitingPictures', after === 'waiting' && forPictures);
        this.setShown('afterSaved', after === 'saved' && finish !== null && !pictures);
        this.setShown('afterSavedPictures', after === 'saved' && finish !== null && pictures);
        const backOpen = after === 'saved' && finish === null && this.stillGoingAfterShown(screen, view, serverNow);
        this.setShown('afterSavedPieces', after === 'saved' && finish === null && !backOpen);
        this.setShown('afterSavedPiecesBack', backOpen);

        // The window after Done (result_panel.js) says exactly this - never a rule of its own (venue-parts.md §2)
        this.resultFacts = ['finished', 'after'].includes(screen) && seconds !== null
            ? Object.freeze({
                seconds,
                limitMs: view.limitMs,
                undoLeftMs: screen === 'finished' && competes ? undoLeft : 0,
                undoGuardLeftMs: screen === 'finished' && competes ? undoGuard : 0,
                caption: screen === 'finished' ? caption : after,
                forPictures,
                afterRemoval,
                pictures,
                decided,
            })
            : null;
    }

    paintBanners(screen, view) {
        const ready = this.competesHere();
        const competing = ready && CLOCK_SCREENS.includes(screen) && this.practice === null;
        const live = view.screen === 'running' || view.screen === 'countdown' || view.inExtraTime === true;

        this.setShown('preview', this.preview);
        this.setShown('offline', navigator.onLine === false);
        const cameraBack = this.away.cameraBanner(this.camera.status);
        this.setShown('cameraAlert', cameraBack !== 'wait' && competing && this.withCamera() && screen !== 'timeup' && !this.cameraSwitching && !['live', 'opening'].includes(this.camera.status));
        this.setShown('cameraAlertBack', cameraBack === 'back');
        this.setShown('cameraAlertOff', cameraBack !== 'back');
        this.setShown('cameraSwitchInRound', this.showsSwitchInRound(screen));
        this.setDisabled('cameraSwitchInRound', this.cameraSwitching);
        // Ready by itself before its clock synced (ready-step.md) - until the sync that keeps going comes
        this.setShown('clockAlert', competing && live && this.clock.quality().synced !== true);
        const startBannerShown = startBanner(screen, view);
        this.setShown('liveBanner', startBannerShown === 'live');
        this.setShown('countdownBanner', startBannerShown === 'countdown');
        const plan = this.devices();
        // A device of the same pairing is no surprise - the devices panel names it
        this.setShown('otherDevice', screen === 'checklist' && this.otherDeviceActive && plan.mode !== 'controls' && !this.isLinked());
        // Get ready: who can watch the camera - by the state of the round shown, never a surprise later
        // - unless the page asks about it there (paintTodos())
        const watchers = cameraWatchers(this.state);
        this.setShown('othersWatch', watchers !== null && !this.calls.offered());
        this.setField('othersWatch', watchers === null ? '' : this.t(`video_watched_${watchers}`));
        this.setShown('takenOverElsewhere', !this.unpaired);
        this.setShown('takenOverText', !this.unpaired && !isTeamRound(this.state));
        this.setShown('takenOverTeam', !this.unpaired && isTeamRound(this.state));
        this.setShown('takenOverUnpaired', this.unpaired);
        // ... but a Done tapped here counts all the same (a tap made offline, after it was let go)
        // Never "saved" for a tap once a person decided the result - their result stands
        const tappedHere = this.unpaired && personDecision(this.state) === null ? ownTapMoment(mergeFinishTaps(this.state, this.progress, this.deviceId), this.deviceId) : null;
        this.setShown('unpairedNothing', tappedHere === null);
        this.setShown('unpairedTapped', tappedHere !== null);
        this.setField('unpairedTapped', tappedHere === null || !Number.isFinite(view.startedAtMs)
            ? ''
            : this.t('unpaired_tapped', { time: clockText(resultSeconds(tappedHere, view.startedAtMs) * 1000, { limitMs: view.limitMs }) }));
        this.paintDevices(screen);
        this.setShown('keepOpen', competing && live);
        this.setShown('afterPending', screen === 'after' && this.hasUnsent());
        this.paintDetectionReload(screen, view);
        // Its text follows the round: the start before GO, time's up while it runs - never after the end
        const wakeFor = wakeTapText(view);
        this.setShown('wakeTapStart', wakeFor === 'start');
        this.setShown('wakeTapTimeUp', wakeFor === 'timeup');
        const wakeTap = !this.preview && wakeFor !== null && wakeTapNeeded({
            ready,
            screen,
            practice: this.practice !== null,
            touched: this.touched,
            soundLocked: !this.beeps.isUnlocked(),
            wakeLock: this.wakeLock.state,
        });

        this.shownWakeTap = wakeTap;
        // Tapped: nothing to ask any more, but its place stays until that tap is over
        const held = this.wakeHold.held(performance.now());
        this.setShown('wakeTap', wakeTap || held);
        this.setData('wakeTapped', !wakeTap && held ? '1' : '0');
    }

    /**
     * Two devices (venue.md §4): the device's mode on the root (compete.scss: the camera device's calm picture, the Done
     * button's simple timer), the devices panel and the pairing code
     */
    paintDevices(screen) {
        const plan = this.devices();
        const panelScreens = ['checklist', 'waiting', 'countdown', 'running', 'finished', 'timeup', 'taken_over'];
        const pairing = this.pairing;

        const look = this.look();
        const timer = cameraModeOf(this.state) === CAMERA_NONE;
        const linked = this.isLinked();

        this.setData('deviceMode', look.look);
        this.setData('finish', look.finish);
        this.setData('paired', plan.paired ? '1' : '0');
        // "Opened on another device" has its own "Connect the two devices"
        this.setShown('devices', !this.preview && panelScreens.includes(screen) && (screen !== 'taken_over' || linked));
        this.setShown('devicesPairing', pairing !== null);
        // Paired is paired from the moment the code was typed - also while the other device is not ready yet
        this.setShown('devicesTitle', linked);
        this.setShown('devicesTitlePair', !linked);
        this.setShown('devicesPairIntro', pairing === null && !linked && !timer);
        this.setShown('devicesPairIntroTimer', pairing === null && !linked && timer);
        this.setShown('devicesPairButton', pairing === null && !linked);
        this.setShown('devicesPartner', linked && look.partner !== 'silent');
        this.setShown('devicesPartnerGone', linked && look.partner === 'silent');
        this.setField('devicesPartnerSilent', look.silentSinceMs === null ? '' : this.t('devices_partner_silent', { time: this.revealTime(look.silentSinceMs) }));
        this.setShown('devicesPairExpired', this.pairingExpired === true && pairing === null);
        this.setShown('devicesPairFailed', this.pairingFailed === true && pairing === null);
        this.setShown('devicesSoundHere', plan.paired && (plan.sound || look.partnerGone));
        this.setShown('devicesSoundElsewhere', plan.paired && !plan.sound && !look.partnerGone);
        // One button, one thing: take the camera - be the Done button - end the pairing
        const offer = controlsOffer({
            mode: this.deviceMode,
            state: this.state,
            deviceId: this.deviceId,
            otherDeviceActive: this.otherDeviceActive,
        });
        this.setShown('devicesUseControls', offer === 'yes');
        this.setShown('devicesConnect', offer === 'pair');
        this.setShown('devicesUseAlone', linked);
        this.setField('devicesMode', plan.paired && !timer ? this.t(`devices_mode_${plan.mode}`) : '');

        const onRound = !this.preview && this.practice === null && ['waiting', 'countdown', 'running'].includes(screen);
        // The Done button of a camera round nobody films for: said wherever it stands until somebody does (the checklist
        // says it under "I'm ready")
        const cameraMissing = this.isCameraMissing();
        this.setShown('cameraMissing', onRound && cameraMissing && this.filmAsk === null);
        // The other device stopped answering: the one warning that fits this device (deviceLook() - the panel says the same)
        const partnerGoneCamera = onRound && look.gone === 'camera' && !cameraMissing && this.filmAsk === null;
        this.setShown('partnerGoneCamera', partnerGoneCamera);
        this.setShown('partnerGoneFinish', onRound && look.gone === 'finish');
        // "Film with this device" stands in the warning while there is one - in the panel otherwise
        this.setShown('devicesUseCamera', plan.paired && !plan.films && !timer && !partnerGoneCamera && !(onRound && cameraMissing && this.filmAsk === null));
        this.setShown('filmConsent', !this.preview && this.filmAsk !== null && (onRound || ['checklist', 'finished', 'taken_over'].includes(screen)));

        if (pairing !== null) {
            const left = Math.max(0, pairing.expiresAtMs - this.clock.serverNow());
            this.setField('devicesCode', `${pairing.code.slice(0, 3)} ${pairing.code.slice(3)}`);
            this.setField('devicesPairUrl', String(pairing.pairUrl ?? '').replace(/^https?:\/\//, ''));
            this.setField('devicesCodeExpires', this.t('devices_code_expires', { time: countdownText(left) }));
        }
    }

    /**
     * A page without the detection parts whose round turned detection on: "reload to use it" before the start - built
     * only then (the page of a round without detection carries no trace of it), never a reload by itself.
     */
    paintDetectionReload(screen, view) {
        const wanted = reloadForDetection({
            hasParts: this.detectionConfig !== null,
            state: this.state,
            screen,
            view,
            practice: this.practice !== null,
            preview: this.preview,
            secondScreen: this.secondScreen,
            linkDead: this.linkDead,
        });

        if (wanted && !this.reloadBanner) {
            const banner = document.createElement('div');
            banner.className = 'compete-banner compete-banner--reload';
            banner.setAttribute('role', 'status');
            banner.dataset.competeReload = 'detection';
            const text = document.createElement('span');
            text.textContent = this.t('detection_turned_on');
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'btn btn-sm btn-light';
            button.textContent = this.t('detection_turned_on_reload');
            button.addEventListener('click', () => window.location.reload());
            banner.append(text, button);
            this.noticeTarget.before(banner);
            this.reloadBanner = banner;
        }

        if (this.reloadBanner && this.reloadBanner.hidden === wanted) {
            this.reloadBanner.hidden = !wanted;
        }
    }

    paintStatus() {
        const pending = (this.eventsOutbox?.pendingCount() ?? 0) + (this.mediaOutbox?.pendingCount() ?? 0);
        // "Offline" only when the network is down - a server error or a refusal says the connection has a problem
        const connection = connectionStatus({ online: navigator.onLine !== false, noAnswers: this.noAnswers, failedAnswers: this.failedAnswers });

        // The simple timer has no camera to report
        this.setField('statusCamera', !this.withCamera() ? '' : (this.camera.status === 'live' ? this.t('status_camera_ok') : this.t('status_camera_off')));
        this.setField('statusConnection', this.t(`status_${connection}`));
        this.setShown('statusPending', pending > 0);
        this.setField('statusPending', pending > 0 ? this.tc('status_pending', pending) : '');
        this.setField('statusPendingCount', pending > 0 ? String(pending) : '');
        this.setData('camera', this.camera.status);
        this.setData('connection', connection);
    }

    paintChecklist() {
        const quality = this.clock.quality();
        const settings = this.camera.settings();
        const rows = checklistRows({
            camera: { status: this.camera.status },
            clock: quality,
            clockSyncing: this.clock.syncing !== null,
            wakeLock: this.wakeLock.state,
            connection: {
                online: navigator.onLine !== false && this.noAnswers < CONNECTION_FAILURES_SHOWN,
                lastOkAgoMs: this.lastOkAt === null ? null : Date.now() - this.lastOkAt,
                failing: this.failedAnswers >= CONNECTION_FAILURES_SHOWN,
            },
            uploads: this.mediaOutbox?.status() ?? null,
            emptyMat: this.progress.emptyMat,
        });
        const params = {
            width: settings.width ?? '?',
            height: settings.height ?? '?',
            ms: Number.isFinite(quality.errorMs) ? Math.max(1, Math.round(quality.errorMs)) : '?',
        };

        for (const [name, row] of Object.entries(rows)) {
            const key = `check_${name}_${row.code}`;
            const entry = this.textsValue?.[key];
            // Plural texts come as {message, locale} (browser_translation())
            const text = entry !== null && typeof entry === 'object' ? this.tc(key, row.count ?? 0) : this.t(key, params);

            for (const check of this.checks.get(name) ?? []) {
                if (check.row.dataset.level !== row.level) {
                    check.row.dataset.level = row.level;
                }

                if (check.detail && check.detail.textContent !== text) {
                    check.detail.textContent = text;
                }
            }
        }

        const canBeReady = this.mayBeReady(quality);

        if (this.readyButtonTarget.disabled === canBeReady) {
            this.readyButtonTarget.disabled = !canBeReady;
        }

        this.setShown('readyHint', !canBeReady);
        const blocker = canBeReady ? null : readyBlocker({
            camera: this.camera,
            clock: quality,
            mode: this.cameraMode(),
            detectionBlocks: this.detectionBlocksReady(),
            cameraMissing: this.isCameraMissing(),
        });

        for (const reason of ['camera_clock', 'camera', 'clock', 'detection', 'partner']) {
            this.setShown(`ready_${reason}`, blocker === reason);
        }

        this.setShown('readyFilm', blocker === 'partner' && this.filmAsk === null);
        this.setShown('cameraRetry', ['denied', 'unavailable', 'busy', 'error', 'ended', 'idle'].includes(this.camera.status) || this.away.cameraBanner(this.camera.status) === 'back');
        this.setShown('cameraSwitch', this.camera.status === 'live' && this.camera.offersSwitch());
    }

    /**
     * The short things of Get ready and the lobby (ready_todos.js): the sound, the mat's photo, the time-lapse - none of
     * them holds "I'm ready". Every render, so leaving the screen stops a test sound
     */
    paintTodos() {
        this.timelapseConsent.update(this.state);
        this.calls.update(this.state);
        const screen = this.shownScreen;
        const plan = todoPlan({
            screen,
            camera: this.withCamera(),
            asksReady: this.asksReady(),
            hearsHosts: this.videoConfig !== null && this.hallWanted() && this.soundsHere() && this.look().look !== 'camera',
            detection: this.detectionConfig !== null,
            timelapse: this.timelapseConsent.offered(),
            calls: this.calls.offered(),
        });

        // The lobby's card: what is still open there (compete.scss)
        this.setShown('lobbySetup', screen === 'waiting' && (Object.values(plan).includes(true) || !this.asksReady()));
        this.readyTodos.update({
            screen,
            plan,
            heard: this.progress.heard,
            emptyMat: this.progress.emptyMat,
            mayPhoto: this.camera.status === 'live' && this.mayRecord(),
        });
        this.callsLine.update({ screen, team: isTeamRound(this.state), asked: this.readyTodos.shows('calls') });
    }

    /** The person's answer to the test sound - the only proof there is: no website can see silent mode or the volume */
    saveHeard(heard) {
        this.progress.heard = heard;
        this.saveProgress();
        this.requestRender();
    }

    /** A sound as a host's voice plays: through the voice context, inside the tap (sound_check.js) */
    testSound(done) {
        return new TestSound({
            context: () => {
                this.voiceContext ??= createVoiceContext(window);
                unlockVoiceContext(this.voiceContext);

                return this.voiceContext;
            },
            done,
        });
    }

    paintTimeUp(round) {
        const measure = this.measure();
        const total = round?.piecesTotal ?? null;
        const reported = this.progress.pieces;

        this.setField('piecesQuestion', this.t(measure === 'placed' ? 'pieces_question_placed' : 'pieces_question_left'));
        this.setField('piecesOf', Number.isFinite(total) ? this.t('pieces_of', { total }) : '');
        this.setField('piecesReported', reported === null
            ? ''
            : this.t(reported.measure === 'placed' ? 'pieces_reported_placed' : 'pieces_reported_left', { count: reported.pieces }));
        // "My puzzle is complete" after a detected finish: the time says it, not "0 pieces left"
        // A person's decision says the result instead (paintFinish())
        this.setShown('afterPieces', reported !== null && personDecision(this.state) === null && !(reported.pieces === 0 && this.detectionMoment() !== null));
    }

    paintPractice(serverNow) {
        const practice = this.practice;
        const view = deriveView(practiceState(practice), serverNow);
        const finished = practice.finishMs !== null;
        const counting = view.screen === 'countdown' || (view.screen === 'running' && view.elapsedMs < GO_SHOWN_MS && !finished);

        const digit = countdownDigit(view.countdownMs);
        const limitMs = view.limitMs;

        this.setShown('practiceCountdown', counting);
        this.setShown('practiceRunning', !counting && view.screen === 'running' && !finished);
        this.setShown('practiceResult', finished);
        this.setShown('practiceTimeUp', !finished && view.screen === 'ended');
        this.setData('go', counting && digit === 0 ? '1' : '0');
        this.setField('practiceCountdown', digit === 0 ? this.t('go') : String(digit));
        this.setField('practiceElapsed', clockText(view.elapsedMs, { limitMs }));
        this.setField('practiceRemaining', view.remainingMs === null ? '' : this.t('left', { time: clockText(view.remainingMs, { limitMs, ceil: true }) }));

        const seconds = finished ? resultSeconds(practice.finishMs, practice.startedAtMs) : null;
        this.setField('practiceResult', seconds === null ? '' : clockText(seconds * 1000, { limitMs }));

        // The yellow bar: when the real round starts - "Round 1 starts in 12 minutes" (venue-parts.md §2 "Practice")
        const real = this.view;
        const { round } = pageNames(this.state);
        const startsInMs = real?.screen === 'scheduled' && Number.isFinite(real.countdownMs) && round !== '' ? real.countdownMs : null;
        this.setField('practiceStartsIn', startsInMs === null ? '' : this.tc('practice_starts_in', Math.max(1, Math.ceil(startsInMs / 60000)), { round }));
    }

    paintConnect() {
        const status = this.connectStatus;
        const name = this.connectValue?.playerName ?? null;
        let line = '';

        if (this.connectFailed) {
            line = this.t('connect_failed');
        } else if (status === 'connecting') {
            line = this.t('connect_connecting');
        } else if (status === 'already_connected') {
            line = name ? this.t('connect_connected_as', { name }) : this.t('connect_connected');
        } else if (['belongs_to_other', 'is_other_participant', 'guest_registration'].includes(status)) {
            line = this.t(`connect_${status}`);
        }

        this.setField('connectLine', line);
        this.setShown('connectLine', line !== '');
        this.setShown('signIn', status === 'anonymous');
        this.setShown('thisIsMe', this.preview && Boolean(this.connectValue?.url));
    }

    /**
     * The puzzle at GO (join-link.md §3.5, templates/compete/_round_puzzle.html.twig): the card on the waiting screen,
     * the row above the clock while it runs - from the state only (round_puzzle.js puzzleCard()), texts as text.
     */
    paintPuzzle(view) {
        const card = puzzleCard(this.state);
        const shown = card.kind !== 'none';

        this.setData('puzzle', shown ? '1' : '0');
        const lines = shown ? puzzleCardLines(card, { t: (key, params) => this.t(key, params), time: (atMs) => this.revealTime(atMs), startedAtMs: view.startedAtMs }) : null;
        this.element.querySelectorAll('[data-puzzle-card="card"]').forEach((root) => paintPuzzleCard(root, lines));
    }

    revealTime(atMs) {
        return revealClock(atMs, document.documentElement.lang);
    }

    setField(name, text) {
        if (this.painted.get(`f:${name}`) === text) {
            return;
        }

        this.painted.set(`f:${name}`, text);

        for (const element of this.fields.get(name) ?? []) {
            element.textContent = text;
        }
    }

    setData(name, value) {
        if (this.painted.get(`d:${name}`) === value) {
            return;
        }

        this.painted.set(`d:${name}`, value);
        this.element.dataset[name] = value;
    }

    setShown(name, visible) {
        if (this.painted.get(`s:${name}`) === visible) {
            return;
        }

        this.painted.set(`s:${name}`, visible);

        for (const element of this.shows.get(name) ?? []) {
            element.hidden = !visible;
        }
    }

    // A button shown by `data-compete-show` made not yet usable (the undo's guard): disabled, so it says so
    setDisabled(name, disabled) {
        if (this.painted.get(`x:${name}`) === disabled) {
            return;
        }

        this.painted.set(`x:${name}`, disabled);

        for (const element of this.shows.get(name) ?? []) {
            element.disabled = disabled;
        }
    }

    notify(text, level = 'info') {
        if (!this.hasNoticeTarget) {
            return;
        }

        this.noticeTarget.textContent = text;
        this.noticeTarget.dataset.level = level;
        this.noticeTarget.hidden = false;
        window.clearTimeout(this.noticeTimer);
        this.noticeTimer = window.setTimeout(() => {
            this.noticeTarget.hidden = true;
        }, NOTICE_MS);
    }

    // ---- live video (contract phase-1b.md stream VP): compete_video_page.js in a chunk of its own - only rounds with
    // live video load it

    setUpVideo() {
        const config = this.hasVideoValue ? this.videoValue : null;
        // Only a page with its video parts (a media server configured) - otherwise nothing below ever runs
        this.videoConfig = config !== null && typeof config === 'object' && typeof config.urls?.token === 'string' ? config : null;
        this.videoPage = null;
        this.videoLoading = false;
        this.videoLoadFailures = 0;
        this.videoLoadRetryAt = 0;
        this.videoLoadTimer = null;
        this.videoHolds = false;
        // Hints of an invitation that came before the chunk (replayed when it is there)
        this.videoHints = [];
        this.voiceContext = null;
        this.secondScreen = this.videoConfig !== null && !this.preview && loadSecondScreen(this.storage, this.participantId);
    }

    /**
     * The video chunk is wanted (compete_video_basics.js hallOn()): the round's puzzle cameras stream, or a simple timer's
     * hall (venue-parts.md §3 "As built: A4") - beside cameraIsWanted(), which stays the puzzle camera's alone: a simple
     * timer's talking camera is the video chunk's own, never camera.js
     */
    hallWanted() {
        return hallOn(this.state);
    }

    /** The host's voice plays through this page's own AudioContext - created and resumed inside a tap (page_voice.js) */
    voiceUnlock() {
        if (this.videoConfig === null || !this.hallWanted()) {
            return;
        }

        this.voiceContext ??= createVoiceContext(window);
        unlockVoiceContext(this.voiceContext);

        try {
            this.videoPage?.unlockAudio();
        } catch (e) {
            // Asked again with the next tap
        }
    }

    /**
     * Before the screen is shown (it turns the camera on or off by it): live video's place in the hall and whether it
     * holds the camera - by compete_video_page.js once loaded (loaded as soon as the round's video is on).
     */
    planVideo(screen, view, serverNow) {
        this.videoHolds = false;

        if (this.videoConfig === null) {
            return;
        }

        const input = {
            state: this.state,
            screen,
            view,
            serverNowMs: serverNow,
            ready: this.progress.ready === true,
            claimPending: this.claim?.pending === true,
            takenOver: this.takenOver,
            preview: this.preview,
            linkDead: this.linkDead,
            // The Done button of a pairing watches and never publishes the puzzle camera (venue.md §9: it asks for a
            // video key as `screen`)
            secondScreen: this.secondScreen || this.isControls(),
            cameraStatus: this.camera.status,
            cameraTrack: this.camera.track,
            // The publication waits for the other camera instead of going (switchCameraInRound())
            cameraSwitching: this.cameraSwitching,
            practice: this.practice !== null,
            otherDeviceActive: this.otherDeviceActive,
            // The hosts' row (hosts_voice.js): one device of a pairing plays them; the line when nothing comes through
            soundHere: this.soundsHere(),
            online: navigator.onLine !== false && this.noAnswers < CONNECTION_FAILURES_SHOWN,
        };

        if (this.videoPage === null) {
            if (this.hallWanted()) {
                this.loadVideo();
            }

            return;
        }

        try {
            this.videoHolds = this.videoPage.plan(input) === true;
        } catch (e) {
            console.error(e);
        }
    }

    /**
     * After the frame: the rooms brought to the plan, the video parts painted. Never throws.
     */
    videoTick() {
        try {
            this.videoPage?.tick({ wakeTapShown: this.painted.get('s:wakeTap') === true });
        } catch (e) {
            console.error(e);
        }

        // "Can't hear?" beside "… is speaking", and its help closed with every change of the screen (hear_help.js)
        this.hearHelp.update(this.shownScreen, this.painted.get('s:videoSpeaking') === true);
    }

    loadVideo() {
        if (this.videoLoading || this.closed || Date.now() < this.videoLoadRetryAt) {
            return;
        }

        this.videoLoading = true;
        import(/* webpackChunkName: "compete-video" */ '../online/compete_video_page.js').then(({ CompeteVideoPage }) => {
            this.videoLoading = false;

            if (this.closed || this.videoPage !== null) {
                return;
            }

            // After a reload: created now, held until the first tap ("Tap here once")
            this.voiceContext ??= createVoiceContext(window);

            this.videoPage = new CompeteVideoPage({
                api: this.api,
                people: this.peopleDirectory(),
                deviceId: this.deviceId,
                storage: this.storage,
                parts: this.videoParts,
                audioContext: this.voiceContext,
                paint: {
                    field: (name, text) => this.setField(name, text),
                    shown: (name, visible) => this.setShown(name, visible),
                    data: (name, value) => this.setData(name, value),
                    t: (key, params) => this.t(key, params),
                    tc: (key, count, params) => this.tc(key, count, params),
                    notify: (text, level) => this.notify(text, level),
                },
                serverNow: () => this.clock.serverNow(),
                requestRender: () => this.requestRender(),
                onOwnConnection: () => this.beatAgain(),
                voicesFirst: this.videoConfig.voicesFirst === true,
            });

            this.videoPage.of(this.leftStudios);

            for (const [kind, ...args] of this.videoHints.splice(0)) {
                this.videoPage[kind](...args);
            }

            this.requestRender();
        }).catch(() => {
            // The chunk did not load (offline, a deploy in between): tried again later - the page competes meanwhile
            this.videoLoading = false;
            this.videoLoadFailures += 1;
            const wait = VIDEO_RETRY_MS[Math.min(this.videoLoadFailures - 1, VIDEO_RETRY_MS.length - 1)];
            this.videoLoadRetryAt = Date.now() + wait;
            window.clearTimeout(this.videoLoadTimer);
            this.videoLoadTimer = window.setTimeout(() => this.requestRender(), wait + 50);
        });
    }

    /**
     * An invitation's hint (the heartbeat's `studioInviteId`, the state's `studio`) - kept until the chunk is there.
     */
    videoHint(kind, ...args) {
        if (this.videoConfig === null) {
            return;
        }

        if (this.videoPage !== null) {
            this.videoPage[kind](...args);
        } else {
            this.videoHints = [...this.videoHints.slice(-7), [kind, ...args]];
        }
    }

    // ---- finish detection (Phase 2, stream P2I): compete_detection_page.js in a chunk of its own - only a page with the
    // detection parts loads it, from the checklist on (README §5.7 "Downloads": ~18 MB of models during the preparation)

    setUpDetection() {
        const config = this.hasDetectionValue ? this.detectionValue : null;
        // Only a page with its detection parts (the round's detection was on when the page loaded) - otherwise nothing
        // below ever runs
        this.detectionConfig = config !== null && typeof config === 'object' && typeof config.assets?.tasksVisionUrl === 'string' ? config : null;
        this.detectionPage = null;
        this.detectionLoading = false;
        this.detectionLoadFailures = 0;
        this.detectionLoadRetryAt = 0;
        this.detectionLoadTimer = null;
        // The chunk itself would not load (offline, a deploy in between) for this long: button-only, said so
        this.detectionUnavailable = false;
        // "Reload to use it" - built once the round turns detection on while this page has no detection parts
        this.reloadBanner = null;
    }

    /**
     * Before the screen is drawn: the detection chunk loaded when wanted, then told what the page knows.
     */
    planDetection(screen, view, serverNow) {
        // The Done button of a pairing has no camera to watch (venue.md §4)
        if (this.detectionConfig === null || this.isControls()) {
            return;
        }

        // The checklist's detection row goes with the mode - the organiser may switch detection off before GO
        const row = this.detectionParts.get('check');
        const rowHidden = detectionMode(this.state) === MODE_OFF;

        if (row && row.hidden !== rowHidden) {
            row.hidden = rowHidden;
        }

        if (this.detectionPage === null) {
            if (detectionLoadWanted({
                hasParts: true,
                state: this.state,
                consent: this.photosAgreed(),
                preview: this.preview,
                secondScreen: this.secondScreen,
                linkDead: this.linkDead,
                screen,
            })) {
                this.loadDetection();
            }

            return;
        }

        try {
            this.detectionPage.plan({
                mode: detectionMode(this.state),
                screen,
                ready: this.progress.ready === true,
                visible: document.visibilityState !== 'hidden',
                cameraLive: this.camera.status === 'live',
                practice: this.practice !== null,
                preview: this.preview,
                secondScreen: this.secondScreen,
                takenOver: this.takenOver,
                linkDead: this.linkDead,
                entryConfirmed: this.state?.entry?.review === 'confirmed',
                runKey: this.runKey,
                roundView: view,
                startedAtMs: view.startedAtMs,
                limitMs: view.limitMs,
                detections: this.progress.detections ?? [],
                serverNowMs: serverNow,
            });
        } catch (e) {
            console.error(e);
        }
    }

    detectionTick() {
        try {
            if (this.detectionPage !== null) {
                this.detectionPage.tick();
            } else if (this.detectionConfig !== null) {
                // The detection's chunk is not there (yet, or it would not load): nothing watches - `on` says so
                this.setShown('detectionButtonOnly', this.screen === 'running' && detectionMode(this.state) === MODE_ON);
            }
        } catch (e) {
            console.error(e);
        }
    }

    loadDetection() {
        if (this.detectionLoading || this.closed || Date.now() < this.detectionLoadRetryAt) {
            return;
        }

        this.detectionLoading = true;
        import(/* webpackChunkName: "compete-detection" */ '../online/compete_detection_page.js').then(({ CompeteDetectionPage }) => {
            this.detectionLoading = false;

            if (this.closed || this.detectionPage !== null) {
                return;
            }

            this.detectionUnavailable = false;
            this.detectionPage = new CompeteDetectionPage({
                assets: this.detectionConfig.assets,
                grabber: this.grabber,
                clock: this.clock,
                storage: this.preview ? memoryStorage() : this.storage,
                participantId: this.participantId,
                parts: this.detectionParts,
                paint: {
                    field: (name, text) => this.setField(name, text),
                    shown: (name, visible) => this.setShown(name, visible),
                    data: (name, value) => this.setData(name, value),
                    t: (key, params) => this.t(key, params),
                    tc: (key, count, params) => this.tc(key, count, params),
                },
                recordCandidate: (data, perfMoment) => this.recordCandidate(data, perfMoment),
                captureBurst: (eventId, momentMs) => this.captureBurst(eventId, momentMs),
                capturePhoto: (eventId, still) => this.captureCandidatePhoto(eventId, still),
                onDetection: (detection) => {
                    this.progress.detections = [...(this.progress.detections ?? []), detection];
                    this.saveProgress();
                },
                recordDetector: (usage) => this.record('detector.changed', usage),
                beeps: this.beeps,
                serverNow: () => this.clock.serverNow(),
                requestRender: () => this.requestRender(),
            });
            this.requestRender();
        }).catch(() => {
            // The chunk did not load: tried again later - the page competes with the Finished button meanwhile
            this.detectionLoading = false;
            this.detectionLoadFailures += 1;
            this.detectionUnavailable = this.detectionLoadFailures >= 2;
            const wait = DETECTION_RETRY_MS[Math.min(this.detectionLoadFailures - 1, DETECTION_RETRY_MS.length - 1)];
            this.detectionLoadRetryAt = Date.now() + wait;
            window.clearTimeout(this.detectionLoadTimer);
            this.detectionLoadTimer = window.setTimeout(() => this.requestRender(), wait + 50);
        });
    }

    /**
     * "I'm ready" waits while the detector loads - the chunk itself too, until it failed to load twice. Only in `on`
     * mode: `shadow` loads in the background and never holds anybody up.
     */
    detectionBlocksReady() {
        if (this.detectionConfig === null || detectionMode(this.state) !== MODE_ON || this.preview || this.isControls()) {
            return false;
        }

        if (this.detectionPage === null) {
            return !this.detectionUnavailable;
        }

        return this.detectionPage.blocksReady() === true;
    }

    /**
     * The heartbeat's detector - Phase 1's shape on a page without detection (`state: off` once the organiser turned it
     * on: this page is button-only until reloaded - the control room's "Button only").
     */
    detectorTelemetry() {
        const mode = this.state?.round?.settings?.detection ?? 'off';

        if (this.detectionConfig === null) {
            // Detection turned on after this page loaded: button-only until it is reloaded - the control room says so
            return mode === MODE_OFF ? { ok: false, fps: null, mode } : { ok: false, fps: null, mode, state: 'off', inferenceMs: null, view: null };
        }

        if (this.detectionPage === null) {
            const state = mode === MODE_OFF ? 'off' : (this.detectionUnavailable ? 'error' : 'loading');

            return { ok: false, fps: null, mode, state, inferenceMs: null, view: null };
        }

        return this.detectionPage.telemetry();
    }

    detectorReadyDetails() {
        if (this.detectionPage === null) {
            return { state: detectionMode(this.state) === MODE_OFF ? 'off' : (this.detectionUnavailable ? 'error' : 'loading'), view: null, setupTest: null, loadMs: null };
        }

        return this.detectionPage.readyDetails();
    }

    /**
     * `on` mode: the latest detected finish of the run (server ms) - null otherwise.
     */
    detectionMoment() {
        try {
            return this.detectionPage?.detectedMoment() ?? null;
        } catch (e) {
            return null;
        }
    }

    /**
     * A finish candidate as an event - its moment the first raised frame's capture time (on performance.now()'s clock,
     * stamped on the synced one). Only while a Finished tap would count (README §5.7: the candidate is a finish) - and
     * never after the participant's own tap (the `finished` screen: the detector does not look there).
     */
    recordCandidate(data, perfMoment) {
        if (this.screen !== 'running') {
            return null;
        }

        const stamp = this.clock.stamp(perfMoment);

        return this.record('finish.candidate', data, { stamp, id: uuidv7(stamp.clientMs) });
    }

    /**
     * The ±5 s burst around a moment (a candidate's - a Finished tap's goes with captureFinishEvidence()).
     */
    captureBurst(eventId, momentMs) {
        if (!this.mayRecord() || !(this.frameBuffer.size() > 0 || this.grabber.isRunning())) {
            return;
        }

        const roundId = this.state.round.id;

        this.frameBuffer.burst(momentMs).then((burst) => {
            if (burst.manifest.length > 0) {
                this.enqueueMedia({
                    kind: 'burst',
                    blob: burst.blob,
                    takenMs: momentMs,
                    eventId,
                    manifest: burst.manifest,
                    contentType: BURST_CONTENT_TYPE,
                    roundId,
                });
            }
        }).catch(() => {});
    }

    captureCandidatePhoto(eventId, still) {
        if (!this.mayRecord() || !still?.blob) {
            return;
        }

        this.enqueueMedia({ kind: 'candidate', blob: still.blob, takenMs: still.captureMs, eventId, roundId: this.state.round.id });
    }

    // ---- panels (assets/online/panels.js, venue-parts.md §0)

    /**
     * What a panel's mount() gets. `video()` = the page's live video (compete_video_page.js, which holds the hall room of
     * live_session.js) once its chunk is there, else null - a panel never joins a room of its own. `t` / `tc` read the
     * panel's own texts (its mount element's, templates/compete/panels/_<name>_texts.html.twig) before the page's.
     */
    panelContext(element) {
        const texts = panelTexts(readPanelTexts(element), () => this.textsValue, { fill, choose: chooseTranslation });

        return Object.freeze({
            api: this.api,
            clock: this.clock,
            video: () => this.videoPage,
            t: texts.t,
            tc: texts.tc,
            notify: (text, level) => this.notify(text, level),
            participantId: this.participantId,
            preview: this.preview,
            // Ask for the state now (a panel changed something the state carries - the time-lapse switch)
            refresh: () => this.refreshState(),
            // "Get ready for …" was tapped (next_round_panel.js): the state takes the page there, and nothing holds it
            goOn: () => {
                this.calledOn = this.state?.nextRound?.id ?? null;
                this.tappedOn = true;

                return this.refreshState();
            },
            // Who is who (people.js): the page's one directory, live video's too - read only while somebody listens
            people: () => this.peopleDirectory(),
            // Whether the live stream is up - without it a panel asks by itself (the board every 20 s)
            streamLive: () => this.stream?.isLive() === true,
            // The same for who may be seen (the lounge's cameras): gone after a shorter silence, and until when it was heard
            camerasStream: () => this.camerasStream(),
            // The window after Done (result_panel.js): the page's own result as the finished screen says it (paintFinish()
            // - the finish of whichever device, offline too; finishCaption(), waitsForHost(), personDecision()) or null,
            // and its undo (undoFinish(), with the guard against the Finished tap's own click)
            result: () => this.resultFacts ?? null,
            // What of the studio is on screen: 'on' = its controls, 'offer' = the invitation or "Go back", null - the
            // window after Done never covers it
            studio: () => this.videoPage?.studioOnScreen ?? null,
            undo: () => this.undoFinish(),
            // Inside a tap that is about to bring sound ("Join the talk", result_panel.js): the host's and the lounge's
            // voices may play from now on (voiceUnlock() - iOS plays nothing a tap did not start)
            unlockSound: () => this.voiceUnlock(),
            // What this device is in a pairing (compete_flow.js deviceLook()), whether it has the sound, and its id (the
            // lounge's camera control is the camera device's only - the server checks it)
            device: () => ({ id: this.deviceId, look: this.look().look, sound: this.soundsHere() }),
            // The practice (practice_panel.js): the page's own practice and its two taps - nothing of it is sent
            practice: () => (this.practice === null ? null : { startedAtMs: this.practice.startedAtMs, finishMs: this.practice.finishMs }),
            undoPractice: () => this.undoPractice(),
            endPractice: () => this.endPractice(),
            // When "I'm ready" was tapped on this page (Date.now()), null when it was ready before (a reload) - the
            // lobby's own +1 (lobby_panel.js)
            readyTappedAt: () => this.readyTappedAt ?? null,
            // The answer to "A time-lapse of your puzzle?" - one for the to-do and the lobby's switch (timelapse_consent.js)
            timelapse: () => this.timelapseConsent,
        });
    }

    /**
     * The page's one PeopleDirectory (people.js), made on first use - live video and the panels share it, so one read
     * names both
     */
    peopleDirectory() {
        this.people ??= new PeopleDirectory({
            load: () => this.api.people(),
            serverNow: () => this.clock.serverNow(),
            stream: () => this.camerasStream(),
        });

        return this.people;
    }

    /**
     * The live stream for who may be seen (the strip, the lounge): silent for CAMERAS_SILENCE_MS, or offline, it is gone
     */
    camerasStream() {
        const stream = this.stream?.facts(CAMERAS_SILENCE_MS) ?? { live: false, silentAtMs: null, heardUntilMs: null };

        // Offline: nothing arrives, whatever the open stream still looks like
        return this.offlineSince === null
            ? stream
            : { live: false, silentAtMs: null, heardUntilMs: Math.min(this.offlineSince, stream.heardUntilMs ?? this.offlineSince) };
    }

    /**
     * After the frame: the panels the shown screen allows are mounted, the others unmounted, the mounted ones get the
     * state when it or the screen changed (panels.js createPanelHost() - it acts on a change only). Never throws.
     */
    panelsTick() {
        try {
            this.panels.sync(this.shownScreen, this.state);
        } catch (e) {
            console.error(e);
        }
    }

    // ---- texts (templates/compete/_texts.html.twig)

    t(key, params = {}) {
        const text = this.textsValue?.[key];

        return typeof text === 'string' ? fill(text, params) : key;
    }

    tc(key, count, params = {}) {
        const text = this.textsValue?.[key];
        const chosen = text !== null && typeof text === 'object' ? chooseTranslation(text.message, count, text.locale) : null;

        return fill(chosen ?? String(count), params);
    }
}
