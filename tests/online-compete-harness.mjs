// Runs the participant page's decisions - assets/online/compete_flow.js (screens, the checklist, periodic photos, the
// Finished tap's undo, pieces, practice, what the device remembers) and assets/online/compete_api.js (the participant
// API's requests: clock samples, answers, no cookies) - through their scenarios and prints {scenario: "ok" | error} as
// JSON. tests/OnlineCompeteScriptTest.php asserts every one is "ok".

import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import {
    personDecision,
    answerReach,
    asksReadyOf,
    AUTO_READY_CLOCK_WAIT_MS,
    autoConfirmOf,
    autoReadyStep,
    buildEvent,
    CAMERA_NONE,
    CAMERA_REQUIRED,
    cameraModeOf,
    cameraWatchers,
    cameraWanted,
    CHECK_CODES,
    checklistRows,
    connectionStatus,
    clockText,
    countdownText,
    lobbyCountdownText,
    plannedStartText,
    currentFinish,
    deviceIdFrom,
    DEVICE_KEY,
    DECISION_POLL_MS,
    DECISION_WATCH_MS,
    DESK_POLL_MS,
    deskPollMs,
    emptyProgress,
    pageFinish,
    fill,
    browserStorage,
    CONFIRM_LONG_MS,
    finishCaption,
    LATE_MAX_MS,
    reportKnown,
    resultReport,
    resultRemoved,
    resultSettled,
    waitsForHost,
    GO_SHOWN_MS,
    goneSince,
    loadConsent,
    photosAgreed,
    consentData,
    loadConsentBroadcast,
    recordingAllowed,
    loadIntroSeen,
    loadProgress,
    markAlive,
    memoryStorage,
    nextDisplayChangeAt,
    nextPeriodicPhotoAt,
    pageNames,
    periodicGapMs,
    practiceAllowed,
    practiceBoard,
    practiceEndsNow,
    practiceStartAt,
    practiceState,
    practiceStep,
    practiceUndone,
    readiness,
    readPieces,
    RELOAD_DECIDE_WITHIN_MS,
    RELOAD_GONE_MAX_MS,
    reloadReported,
    runKeyOf,
    saveConsent,
    saveIntroSeen,
    saveProgress,
    SCREENS,
    screenFor,
    startBanner,
    startsInText,
    shortClock,
    TAKEOVER_GRACE_MS,
    takeoverVerdict,
    undoAccepted,
    UNDO_GUARD_MS,
    undoLeftMs,
    UNDO_WINDOW_MS,
    WAKE_SCREENS,
    TapHold,
    FinishTap,
    FINISH_TAP_MS,
    tapMoment,
    WAKE_TAP_HOLD_MS,
    wakeTapNeeded,
    wakeTapText,
    waitsFor,
} from '../assets/online/compete_flow.js';
import { countsForConnection, createCompeteApi, isDeadLink, readCompeteAnswer } from '../assets/online/compete_api.js';
import { AudioSessionHold, BACK_BY_ITSELF_MS, CAMERA_RECHECK_MS, AFTER_MICROPHONE_MS, LOUD_AFTER_MS, LOUD_BEFORE_MS, PuzzlerAway } from '../assets/online/puzzler_away.js';
import { COUNTDOWN_BEEPS_MS } from '../assets/online/beeps.js';
import { adoptRoundClock, CHECK_AFTER_MS, deriveView, needsStateFetch, nextStateCheckAt, PUZZLE_MESSAGE, SETTINGS_MESSAGE } from '../assets/online/round_state.js';
import { paintPuzzleCard, puzzleCard, puzzleCardLines } from '../assets/online/round_puzzle.js';

const ROUND = '018d0050-0000-0000-0000-000000000101';
const PARTICIPANT = '018d0050-0000-0000-0000-000000000202';
const START = 1_792_000_000_000;
const MINUTE = 60_000;

/**
 * A participant state (implementation-plan.md §3.1).
 */
function state({ startedAtMs = null, stoppedAtMs = null, minutesLimit = 60, entry = {}, round = {} } = {}) {
    return {
        serverNowMs: START - 100_000,
        asOfMs: START - 100_000,
        participant: { id: PARTICIPANT, name: 'Arthur Anonymous', connectedPlayer: null },
        competition: { id: 'c', name: 'Online Test Cup' },
        round: {
            id: ROUND,
            name: 'Online Round',
            minutesLimit,
            piecesTotal: 500,
            status: 'waiting',
            startedAtMs,
            stoppedAtMs,
            endsAtMs: null,
            stateHash: 'h',
            settings: { detection: 'off', video: false, seeEachOther: false, studio: false, unfinishedMeasure: 'left' },
            ...round,
        },
        entry: entry === null ? null : { confirmedMomentMs: null, candidates: 0, taps: 0, reportedPieces: null, review: 'pending', ...entry },
        mercure: null,
    };
}

function progress(overrides = {}) {
    return { ...emptyProgress(), ...overrides };
}

function screenAt(roundState, serverNowMs, { consent = true, ready = true, finishes = [], pieces = null, takenOver = false, linkDead = false, heldElsewhere = false } = {}) {
    return screenFor({
        state: roundState,
        view: deriveView(roundState, serverNowMs),
        consent,
        progress: progress({ ready, finishes, pieces }),
        takenOver,
        linkDead,
        asksReady: asksReadyOf(roundState),
        heldElsewhere,
    });
}

/**
 * autoReadyStep() of a page in `roundState` at `serverNowMs` (ready-step.md): a solo device that finished the welcome, a
 * heartbeat answered with nobody else holding the entry, the clock synced - unless the case says otherwise.
 */
function autoReadyAt(roundState, serverNowMs, overrides = {}) {
    return autoReadyStep({
        asksReady: asksReadyOf(roundState),
        view: deriveView(roundState, serverNowMs),
        ready: false,
        welcomeDone: true,
        hasEntry: roundState.entry !== null,
        holderKnown: true,
        heldElsewhere: false,
        clockSynced: true,
        ...overrides,
    });
}

/**
 * A fetch() answer as compete_api.js reads it.
 */
function response(status, body, { type = 'basic', contentType = 'application/json', headers = {} } = {}) {
    const all = { 'content-type': contentType, ...Object.fromEntries(Object.entries(headers).map(([k, v]) => [k.toLowerCase(), v])) };

    return {
        ok: status >= 200 && status < 300,
        status,
        type,
        headers: { get: (name) => all[name.toLowerCase()] ?? null },
        json: async () => (typeof body === 'string' ? JSON.parse(body) : body),
    };
}

const HEARTBEAT_MS = 15_000;

/**
 * Two (or more) devices on one link, heartbeating, claiming it ("I'm ready" / "Use this device instead") - what the
 * page does with takeoverVerdict() (compete_controller.js applyTakeover(), noteClaim(), scheduleRecheck()), on a fake
 * time line in ms. The server holds the device whose claim it stored last; a claim is stored `ackMs` after the tap and
 * the device hears the ack then; a heartbeat is read by the server `rttMs / 2` after it was sent and answered after
 * `rttMs`. Returns every device's state and the moment each one gave way.
 */
function simulateDevices({ devices, claims, untilMs, ackMs = 300, rttMs = 200 }) {
    const state = Object.fromEntries(devices.map(({ id, phaseMs }) => [id, {
        id,
        phaseMs,
        takenOver: false,
        claim: null,
        recheckAfterClaim: false,
        gaveWayAt: [],
    }]));
    const stored = claims.map(({ device, atMs }) => ({ device, storedAt: atMs + ackMs })).sort((a, b) => a.storedAt - b.storedAt);
    const activeAt = (ms) => stored.filter((claim) => claim.storedAt <= ms).at(-1)?.device ?? null;
    const queue = [];
    const push = (atMs, kind, device, extra = {}) => queue.push({ atMs, kind, device, ...extra });

    for (const { id, phaseMs } of devices) {
        for (let at = phaseMs; at <= untilMs; at += HEARTBEAT_MS) {
            push(at, 'beat', id);
        }
    }

    for (const { device, atMs } of claims) {
        push(atMs, 'claim', device);
        push(atMs + ackMs, 'ack', device, { claimAt: atMs });
        // ready() / takeOver() beat right away
        push(atMs, 'beat', device);
    }

    const order = { claim: 0, ack: 1, beat: 2, answer: 3 };

    while (queue.length > 0) {
        queue.sort((a, b) => a.atMs - b.atMs || order[a.kind] - order[b.kind]);
        const step = queue.shift();

        if (step.atMs > untilMs) {
            break;
        }

        const device = state[step.device];

        if (step.kind === 'claim') {
            device.claim = { pending: true, ackedAt: null, claimAt: step.atMs };
            device.takenOver = false;
        } else if (step.kind === 'ack') {
            // noteClaim() - only the latest claim of the device
            if (device.claim !== null && device.claim.claimAt === step.claimAt && device.claim.pending) {
                device.claim = { ...device.claim, pending: false, ackedAt: step.atMs };

                if (device.recheckAfterClaim) {
                    device.recheckAfterClaim = false;
                    push(step.atMs + TAKEOVER_GRACE_MS + 50, 'beat', device.id);
                }
            }
        } else if (step.kind === 'beat') {
            push(step.atMs + rttMs, 'answer', device.id, { sentAt: step.atMs, active: activeAt(step.atMs + rttMs / 2) });
        } else {
            const verdict = takeoverVerdict({
                activeDevice: step.active,
                deviceId: device.id,
                ready: true,
                takenOver: device.takenOver,
                claim: device.claim,
                beatSentAt: step.sentAt,
            });

            if (verdict.takenOver && !device.takenOver) {
                device.gaveWayAt.push(step.atMs);
            }

            device.takenOver = verdict.takenOver;

            if (verdict.recheckAt !== null) {
                push(Math.max(step.atMs, verdict.recheckAt) + 50, 'beat', device.id);
            } else if (verdict.otherDeviceActive && device.claim?.pending) {
                device.recheckAfterClaim = true;
            }
        }
    }

    return state;
}

const scenarios = {
    async 'who is not ready reads that the round starts or runs - on the welcome screen as on the checklist'() {
        const scheduled = state({ startedAtMs: START });

        for (const screen of ['welcome', 'checklist']) {
            assert.equal(startBanner(screen, deriveView(state(), START - 9_000)), null, 'no start yet');
            assert.equal(startBanner(screen, deriveView(scheduled, START - 9_000)), 'countdown');
            assert.equal(startsInText(deriveView(scheduled, START - 7_400).countdownMs, '%seconds% s'), '8 s', 'rounded up: zero is the start');
            assert.equal(startBanner(screen, deriveView(scheduled, START + MINUTE)), 'live');
            assert.equal(startBanner(screen, deriveView(scheduled, START + 61 * MINUTE)), null, 'over');
        }

        for (const screen of ['waiting', 'countdown', 'running', 'after']) {
            assert.equal(startBanner(screen, deriveView(scheduled, START - 9_000)), null, screen);
        }
    },

    async 'the screens of a round: welcome → checklist → waiting → countdown → GO → running → finished → after'() {
        const waiting = state();
        const scheduled = state({ startedAtMs: START });

        assert.equal(screenAt(waiting, START - 3_600_000, { consent: false, ready: false }), 'welcome');
        assert.equal(screenAt(waiting, START - 3_600_000, { ready: false }), 'checklist');
        assert.equal(screenAt(waiting, START - 3_600_000), 'waiting');
        assert.equal(screenAt(scheduled, START - 3_600_000), 'waiting', 'a start an hour away: "Starts in …" on the waiting screen');
        assert.equal(screenAt(scheduled, START - 9_000), 'countdown');
        assert.equal(screenAt(scheduled, START), 'countdown', 'GO itself');
        assert.equal(screenAt(scheduled, START + GO_SHOWN_MS - 1), 'countdown', 'GO stays a moment');
        assert.equal(screenAt(scheduled, START + GO_SHOWN_MS), 'running');

        const tap = { eventId: 'e1', momentMs: START + 47 * MINUTE, undone: false, continued: false };
        assert.equal(screenAt(scheduled, START + 47 * MINUTE + 1000, { finishes: [tap] }), 'finished');
        assert.equal(screenAt(scheduled, START + 61 * MINUTE, { finishes: [tap] }), 'after', 'the round ended after the finish');

        for (const screen of ['welcome', 'checklist', 'waiting', 'countdown', 'running', 'finished', 'timeup', 'after', 'no_round', 'not_entered', 'taken_over', 'dead_link']) {
            assert.ok(SCREENS.includes(screen), screen);
        }
    },

    async 'no round, not entered, a dead link - before anything else'() {
        assert.equal(screenAt({ ...state(), round: null }, START), 'no_round');
        assert.equal(screenAt(null, START), 'no_round');
        assert.equal(screenAt(state({ entry: null }), START, { consent: true, ready: true }), 'not_entered');
        assert.equal(screenAt(state(), START, { linkDead: true }), 'dead_link');
        assert.equal(screenAt({ ...state(), round: null }, START, { linkDead: true }), 'dead_link');
    },

    async 'joined a pair that has finished: the result, never "How it works" and "Continue"'() {
        const at = (extra, options = {}) => screenAt({ ...state({ startedAtMs: START, entry: { taps: 1, ...extra.entry } }), team: extra.team ?? null }, START + MINUTE, { consent: false, ready: false, ...options });
        const team = { id: 'team-1', name: 'Corners', members: [{ name: 'Nora' }, { name: 'Arthur' }], everyoneHasLink: true };

        assert.equal(at({ team }), 'finished');
        assert.equal(at({ team, entry: { taps: 0 } }), 'welcome', 'they still puzzle: how it works comes first');
        assert.equal(at({}), 'welcome', 'a new phone of one person: as ever');
    },

    async 'the phone of a partner whose place the pair\'s other phone took: solving there, then the pair\'s result'() {
        const team = { id: 'team-1', name: 'Corners', members: [{ name: 'Nora' }, { name: 'Arthur' }], everyoneHasLink: true };
        const tap = { eventId: 'e1', deviceId: 'phone-b', momentMs: START + 10 * MINUTE, receivedAtMs: START + 10 * MINUTE, undone: false, continued: false, takenBackAtMs: null };
        const at = ({ taps = [], ended = false, withTeam = true, ...input }) => {
            const own = { ...state({ startedAtMs: START, stoppedAtMs: ended ? START + 20 * MINUTE : null, entry: { runTaps: taps } }), team: withTeam ? team : null };

            return screenFor({
                state: own,
                view: deriveView(own, START + (ended ? 21 : 12) * MINUTE),
                consent: true,
                progress: progress({ ready: true }),
                finish: pageFinish(own, progress({ ready: true }), 'phone-a'),
                ...input,
            });
        };

        for (const replaced of [{ takenOver: true }, { secondScreen: true }, { secondScreen: true, takenOver: true }]) {
            const solving = replaced.secondScreen ? 'second_screen' : 'taken_over';
            assert.equal(at(replaced), solving);
            assert.equal(at({ ...replaced, taps: [tap] }), 'finished');
            assert.equal(at({ ...replaced, taps: [{ ...tap, undone: true }] }), solving, 'taken back');
            assert.equal(at({ ...replaced, taps: [tap], ended: true }), 'after');
            // One person's second device, as ever
            assert.equal(at({ ...replaced, taps: [tap], withTeam: false }), solving);
        }

        assert.equal(at({ secondScreen: true, ended: true }), 'after', 'over without a finish: never the pieces question of the phone that competes');
        assert.equal(at({ secondScreen: true, ended: true, withTeam: false }), 'second_screen');
    },

    async 'not in the round: what somebody who checked in with a partner waits for, and how it ended'() {
        const at = (awaits, nowMs, extra = {}) => {
            const own = state({ entry: null, startedAtMs: START, minutesLimit: 30, ...extra });
            own.round = { ...own.round, ...awaits };

            return waitsFor(own, deriveView(own, nowMs));
        };

        assert.equal(at({}, START + MINUTE), 'not_entered');
        assert.equal(at({ awaits: 'nobody' }, START - MINUTE), 'nobody');
        assert.equal(at({ awaits: 'nobody' }, START + MINUTE), 'nobody_late');
        assert.equal(at({ awaits: 'nobody' }, START + 31 * MINUTE), 'nobody_over');
        assert.equal(at({ awaits: 'to_confirm' }, START - MINUTE), 'host');
        assert.equal(at({ awaits: 'to_confirm' }, START + MINUTE), 'host_late');
        // The time limit passes before the page has read again: never "nothing to do, this page changes by itself"
        assert.equal(at({ awaits: 'to_confirm' }, START + 31 * MINUTE), 'not_confirmed');
        assert.equal(at({ notConfirmed: true }, START + 31 * MINUTE), 'not_confirmed');
        // After a Reset the question is open again
        assert.equal(at({ awaits: 'to_confirm' }, START, { startedAtMs: null }), 'host');
    },

    async 'time\'s up: the pieces question only for a page that took part and neither finished nor reported'() {
        const ended = state({ startedAtMs: START, minutesLimit: 30 });
        const after = START + 31 * MINUTE;

        assert.equal(screenAt(ended, after), 'timeup');
        assert.equal(screenAt(ended, after, { pieces: { measure: 'left', pieces: 12 } }), 'after', 'reported on this device');
        assert.equal(screenAt(state({ startedAtMs: START, minutesLimit: 30, entry: { reportedPieces: 12 } }), after), 'after', 'reported on another device');
        assert.equal(screenAt(ended, after, { ready: false }), 'after', 'never got ready here');
        assert.equal(screenAt(ended, after, { consent: false, ready: false }), 'after', 'opened after the round');

        // "End now" by the organiser ends it as well
        const stopped = state({ startedAtMs: START, stoppedAtMs: START + 10 * MINUTE });
        assert.equal(screenAt(stopped, START + 10 * MINUTE + 1), 'timeup');
    },

    async 'a tap the server knows of counts as finished - unless this device went on puzzling after its own'() {
        const running = state({ startedAtMs: START, entry: { taps: 1 } });

        assert.equal(screenAt(running, START + 20 * MINUTE), 'finished', 'tapped on another device (or this one forgot)');

        const continued = { eventId: 'e1', momentMs: START + 10 * MINUTE, undone: false, continued: true };
        assert.equal(screenAt(running, START + 20 * MINUTE, { finishes: [continued] }), 'running', 'kept puzzling: Finished again');

        const undone = { eventId: 'e2', momentMs: START + 10 * MINUTE, undone: true, continued: false };
        assert.equal(screenAt(state({ startedAtMs: START }), START + 20 * MINUTE, { finishes: [undone] }), 'running', 'an undone tap');
        // A state fetched between the tap and its undo still counts it - this device's own record wins
        assert.equal(screenAt(running, START + 20 * MINUTE, { finishes: [undone] }), 'running', 'undone here, still counted in the state held');
        assert.equal(screenAt(state({ startedAtMs: START, minutesLimit: 30, entry: { taps: 1 } }), START + 31 * MINUTE, { finishes: [undone] }), 'timeup', 'and at the end it asks for the pieces');
    },

    async 'a round held on its open end (state round.heldForEnd): the page asks the pieces of THAT round'() {
        // "End now" while still puzzling, another round next: the server keeps this round on the page (OnlineAccess)
        const held = state({ startedAtMs: START, stoppedAtMs: START + 20 * MINUTE, round: { heldForEnd: true } });
        assert.equal(screenAt(held, START + 20 * MINUTE + 5_000), 'timeup');

        // Kept puzzling after a tap: the server counts the tap, this device's own record says it was not the finish
        const continued = { eventId: 'e1', momentMs: START + 10 * MINUTE, undone: false, continued: true };
        const heldWithTap = state({ startedAtMs: START, stoppedAtMs: START + 20 * MINUTE, entry: { taps: 1 }, round: { heldForEnd: true } });
        assert.equal(screenAt(heldWithTap, START + 20 * MINUTE + 5_000, { finishes: [continued] }), 'timeup');
        assert.equal(screenAt(held, START + 20 * MINUTE + 5_000, { pieces: { measure: 'left', pieces: 3 } }), 'after', 'answered - the next state moves on');
    },

    async 'taken over: only a device that was ready gives way; one still setting up keeps its checklist'() {
        const waiting = state();

        assert.equal(screenAt(waiting, START, { takenOver: true }), 'taken_over');
        assert.equal(screenAt(waiting, START, { takenOver: true, ready: false }), 'checklist');
        assert.equal(screenAt(waiting, START, { takenOver: true, consent: false, ready: false }), 'welcome');
        // The round's end outranks it
        assert.equal(screenAt(state({ startedAtMs: START, minutesLimit: 1 }), START + 2 * MINUTE, { takenOver: true }), 'timeup');
    },

    async 'the Finished tap: the latest one neither undone nor continued; undo for 10 s on the server clock'() {
        const first = { eventId: 'a', momentMs: START + 1000, undone: true, continued: false };
        const second = { eventId: 'b', momentMs: START + 5000, undone: false, continued: true };
        const third = { eventId: 'c', momentMs: START + 9000, undone: false, continued: false };

        assert.equal(currentFinish(progress({ finishes: [first, second, third] })), third);
        assert.equal(currentFinish(progress({ finishes: [first, second] })), null);
        assert.equal(currentFinish(progress()), null);
        assert.equal(currentFinish(null), null);

        assert.equal(undoLeftMs(third, third.momentMs), UNDO_WINDOW_MS);
        assert.equal(undoLeftMs(third, third.momentMs + 7_400), 2_600);
        assert.equal(undoLeftMs(third, third.momentMs + UNDO_WINDOW_MS), 0);
        assert.equal(undoLeftMs(third, third.momentMs + 60_000), 0);
        assert.equal(undoLeftMs(null, START), 0);
    },

    async '"I tapped by mistake" never takes the click of the Finished tap itself - only a later tap, within the window'() {
        const tap = { eventId: 'c', momentMs: START + 9000, undone: false, continued: false };

        // The phone's click of the same tap, delivered to the button that appeared under the finger (rehearsal 2026-10-14:
        // 50-90 ms after the tap on 375 × 667 and 360 × 740 screens) - and a slow phone's, up to the guard
        assert.equal(undoAccepted(tap, tap.momentMs + 50), false, 'the tap\'s own click');
        assert.equal(undoAccepted(tap, tap.momentMs + 90), false);
        assert.equal(undoAccepted(tap, tap.momentMs + UNDO_GUARD_MS - 1), false, 'a slow phone\'s click of the tap');
        // The participant's own tap on the button
        assert.equal(undoAccepted(tap, tap.momentMs + UNDO_GUARD_MS), true);
        assert.equal(undoAccepted(tap, tap.momentMs + 3_000), true);
        assert.equal(undoAccepted(tap, tap.momentMs + UNDO_WINDOW_MS - 1), true);
        // The window still closes
        assert.equal(undoAccepted(tap, tap.momentMs + UNDO_WINDOW_MS), false);
        assert.ok(UNDO_GUARD_MS < UNDO_WINDOW_MS / 2, 'the guard leaves most of the window');
        // The button is offered all the while - only the tap's own click is not taken
        assert.ok(undoLeftMs(tap, tap.momentMs + 50) > 0);
    },

    async 'with the "I\'m ready" step: never tapped, the page gets ready by itself at the countdown - no camera needed, the clock waited for briefly (ready-step.md)'() {
        const waiting = state();
        const counting = state({ startedAtMs: START });
        const countdown = START - 5_000;

        // The step is asked for: a missing key is every round of before
        assert.equal(asksReadyOf(waiting), true);
        assert.equal(asksReadyOf(state({ round: { settings: { asksReady: true } } })), true);
        assert.equal(asksReadyOf(state({ round: { settings: { asksReady: false } } })), false);
        assert.equal(asksReadyOf(null), true);

        // Before the start nothing happens by itself: the Get ready screen informs and asks
        assert.equal(autoReadyAt(waiting, START), null);
        assert.equal(screenAt(waiting, START, { ready: false }), 'checklist');

        // The countdown and the running round: ready now - the GO comes to everybody who never tapped
        assert.equal(autoReadyAt(counting, countdown), 'now');
        assert.equal(autoReadyAt(counting, START + 30_000), 'now');
        // ... and once ready, the countdown and the clock, never the checklist again
        assert.equal(screenAt(counting, countdown, { ready: true }), 'countdown');
        assert.equal(screenAt(counting, START + 30_000, { ready: true }), 'running');

        // A camera round: with the camera on, at once
        assert.equal(autoReadyAt(counting, countdown, { withCamera: true, cameraLive: true }), 'now');
        // No camera at GO (dead, refused, still opening): a few seconds for one that is opening, then ready all the same -
        // the tap needs it, the start never does; the camera bar asks for it on the running screen and the review holds
        // the result for a host (`no_camera`: the ready says it came by itself without a camera)
        assert.equal(readiness({ status: 'denied' }, { synced: true }).canBeReady, false);
        assert.equal(autoReadyAt(counting, countdown, { withCamera: true, cameraLive: false }), 'wait');
        assert.equal(autoReadyAt(counting, countdown, { withCamera: true, cameraLive: false, waitedMs: AUTO_READY_CLOCK_WAIT_MS }), 'now');
        assert.equal(autoReadyAt(counting, START + 30_000, { withCamera: true, cameraLive: false, waitedMs: AUTO_READY_CLOCK_WAIT_MS }), 'now');

        // The clock still syncing: waits a few seconds for it, then goes on without it (the page warns)
        assert.equal(autoReadyAt(counting, countdown, { clockSynced: false }), 'wait');
        assert.equal(autoReadyAt(counting, countdown, { clockSynced: false, waitedMs: AUTO_READY_CLOCK_WAIT_MS - 1 }), 'wait');
        assert.equal(autoReadyAt(counting, countdown, { clockSynced: false, waitedMs: AUTO_READY_CLOCK_WAIT_MS }), 'now');

        // Not by itself: ready already, the welcome not done, no entry, a preview, a dead link, a second screen, the end
        assert.equal(autoReadyAt(counting, countdown, { ready: true }), null);
        assert.equal(autoReadyAt(counting, countdown, { welcomeDone: false }), null);
        assert.equal(autoReadyAt(state({ startedAtMs: START, entry: null }), countdown), null);
        assert.equal(autoReadyAt(counting, countdown, { preview: true }), null);
        assert.equal(autoReadyAt(counting, countdown, { linkDead: true }), null);
        assert.equal(autoReadyAt(counting, countdown, { secondScreen: true }), null);
        assert.equal(autoReadyAt(state({ startedAtMs: START, minutesLimit: 1 }), START + 2 * MINUTE), null);
    },

    async 'without the "I\'m ready" step: from the welcome straight to the lobby, ready by itself once the clock is synced (ready-step.md)'() {
        const settings = { detection: 'off', video: false, seeEachOther: false, studio: false, unfinishedMeasure: 'left', asksReady: false };
        const waiting = state({ round: { settings } });
        const counting = state({ startedAtMs: START, round: { settings } });

        // Never the Get ready screen: the welcome, then the lobby
        assert.equal(screenAt(waiting, START, { consent: false, ready: false }), 'welcome');
        assert.equal(screenAt(waiting, START, { ready: false }), 'waiting');
        assert.equal(screenAt(waiting, START, { ready: true }), 'waiting');

        // Ready in the lobby, as soon as the clock is synced and a heartbeat said who holds the entry
        assert.equal(autoReadyAt(waiting, START), 'now');
        assert.equal(autoReadyAt(waiting, START, { clockSynced: false }), 'wait');
        assert.equal(autoReadyAt(waiting, START, { holderKnown: false }), 'wait');
        assert.equal(autoReadyAt(waiting, START, { welcomeDone: false }), null);
        // A camera round: the lobby starts the camera by itself and waits for it as long as it takes - a ready without
        // it is held for a host; at the start it goes on without it after a few seconds
        assert.equal(autoReadyAt(waiting, START, { withCamera: true, cameraLive: true }), 'now');
        assert.equal(autoReadyAt(waiting, START, { withCamera: true, cameraLive: false, waitedMs: 10 * MINUTE }), 'wait');
        assert.equal(autoReadyAt(counting, START - 5_000, { withCamera: true, cameraLive: false, waitedMs: AUTO_READY_CLOCK_WAIT_MS }), 'now');

        // A start that came before the page was ready: GO, never a Finished button of a page that is not ready
        assert.equal(screenAt(counting, START + 30_000, { ready: false }), 'countdown');
        assert.equal(screenAt(counting, START - 5_000, { ready: false }), 'countdown');
        assert.equal(autoReadyAt(counting, START + 30_000, { clockSynced: false, waitedMs: AUTO_READY_CLOCK_WAIT_MS }), 'now');
    },

    async 'ready by itself never takes the entry from the phone that competes: a pair\'s other phone gives way, the person chooses (ready-step.md)'() {
        const off = { detection: 'off', video: false, seeEachOther: false, studio: false, unfinishedMeasure: 'left', asksReady: false };

        for (const settings of [undefined, off]) {
            const round = settings === undefined ? {} : { settings };
            const waiting = state({ round });
            const counting = state({ startedAtMs: START, round });

            // Another device holds the entry (the partner's phone, the person's other device): not by itself, at no point
            assert.equal(autoReadyAt(waiting, START, { heldElsewhere: true }), null);
            assert.equal(autoReadyAt(counting, START - 5_000, { heldElsewhere: true }), null);
            assert.equal(autoReadyAt(counting, START + 30_000, { heldElsewhere: true }), null);
            // Nobody answered yet who holds it: wait - in the lobby as long as it takes, once the round starts the same 4 s
            // as for the clock, then on (heartbeats failing at GO never keep a puzzler from starting; the server keeps
            // such a ready from a held entry)
            assert.equal(autoReadyAt(waiting, START, { holderKnown: false, waitedMs: 10 * MINUTE }), settings === undefined ? null : 'wait');
            assert.equal(autoReadyAt(counting, START - 5_000, { holderKnown: false }), 'wait');
            assert.equal(autoReadyAt(counting, START - 5_000, { holderKnown: false, waitedMs: AUTO_READY_CLOCK_WAIT_MS }), 'now');
            assert.equal(autoReadyAt(counting, START + 30_000, { holderKnown: false, waitedMs: AUTO_READY_CLOCK_WAIT_MS }), 'now');
        }

        // Without the step the phone that does not hold it says so - "Use this device instead" stays the person's choice;
        // with the step it keeps the Get ready screen with its "in use on another device", as before
        const offWaiting = state({ round: { settings: off } });
        assert.equal(screenAt(offWaiting, START, { ready: false, heldElsewhere: true }), 'taken_over');
        assert.equal(screenAt(state({ startedAtMs: START, round: { settings: off } }), START + 30_000, { ready: false, heldElsewhere: true }), 'taken_over');
        assert.equal(screenAt(state(), START, { ready: false, heldElsewhere: true }), 'checklist');

        // Two phones ready by themselves at the same moment: neither made a claim, so the one the server did not keep
        // believes the first answer naming the other and gives way at once - only one competes
        assert.deepEqual(takeoverVerdict({ activeDevice: 'phone-a', deviceId: 'phone-b', ready: true, takenOver: false, claim: null, beatSentAt: START }), { otherDeviceActive: true, takenOver: true, recheckAt: null });
        assert.deepEqual(takeoverVerdict({ activeDevice: 'phone-a', deviceId: 'phone-a', ready: true, takenOver: false, claim: null, beatSentAt: START }), { otherDeviceActive: false, takenOver: false, recheckAt: null });

        // The Done button of a pairing never takes the entry: it goes on while the filming device holds it, waits for
        // one to film before the start, and goes on at the start (the review holds what nobody filmed)
        const counting = state({ startedAtMs: START });
        assert.equal(autoReadyAt(offWaiting, START, { controls: true, heldElsewhere: true }), 'now');
        assert.equal(autoReadyAt(offWaiting, START, { controls: true, cameraMissing: true }), 'wait');
        assert.equal(autoReadyAt(counting, START - 5_000, { controls: true, cameraMissing: true }), 'now');
    },

    async '"I\'m ready" needs the camera on and the clock synced'() {
        assert.deepEqual(readiness({ status: 'live' }, { synced: true }), { cameraOk: true, clockOk: true, canBeReady: true });
        assert.equal(readiness({ status: 'live' }, { synced: false }).canBeReady, false);
        assert.equal(readiness({ status: 'muted' }, { synced: true }).canBeReady, false);
        assert.equal(readiness({ status: 'opening' }, { synced: true }).canBeReady, false);
        assert.equal(readiness(null, null).canBeReady, false);
    },

    async 'the checklist rows: a level and a code each, every code one of CHECK_CODES'() {
        const base = {
            camera: { status: 'live' },
            clock: { synced: true, samples: 8, errorMs: 12, rttMs: 24 },
            clockSyncing: false,
            wakeLock: 'active',
            connection: { online: true, lastOkAgoMs: 2000, failing: false },
            uploads: { pending: 0, refused: 0, uploaded: 1, offline: false, blocked: null },
            emptyMat: true,
        };

        assert.deepEqual(checklistRows(base), {
            camera: { level: 'ok', code: 'live' },
            clock: { level: 'ok', code: 'synced' },
            wake: { level: 'ok', code: 'active' },
            connection: { level: 'ok', code: 'ok' },
            uploads: { level: 'ok', code: 'ok' },
            emptyMat: { level: 'ok', code: 'taken' },
        });

        const rows = checklistRows({
            ...base,
            camera: { status: 'denied' },
            clock: { synced: false, samples: 3, errorMs: null, rttMs: 1500 },
            wakeLock: 'idle',
            connection: { online: false, lastOkAgoMs: null, failing: false },
            uploads: { pending: 3, refused: 0, uploaded: 0, offline: true, blocked: null },
            emptyMat: false,
        });
        assert.deepEqual(rows.camera, { level: 'bad', code: 'denied' });
        assert.deepEqual(rows.clock, { level: 'bad', code: 'slow' }, 'samples came, none under a second');
        assert.deepEqual(rows.wake, { level: 'info', code: 'on_ready' });
        assert.deepEqual(rows.connection, { level: 'bad', code: 'offline' });
        assert.deepEqual(rows.uploads, { level: 'warn', code: 'offline', count: 3 });
        assert.deepEqual(rows.emptyMat, { level: 'info', code: 'take' });

        assert.deepEqual(checklistRows({ ...base, clock: { synced: false, samples: 0 }, clockSyncing: true }).clock, { level: 'warn', code: 'syncing' });
        assert.deepEqual(checklistRows({ ...base, uploads: { pending: 2, refused: 1, uploaded: 4, offline: false, blocked: null } }).uploads, { level: 'bad', code: 'refused', count: 1 });
        assert.deepEqual(checklistRows({ ...base, uploads: { pending: 2, refused: 0, uploaded: 0, offline: false, blocked: 'unknown_link' } }).uploads, { level: 'bad', code: 'blocked' });
        assert.deepEqual(checklistRows({ ...base, uploads: null }).uploads, { level: 'info', code: 'none' });
        assert.deepEqual(checklistRows({ ...base, connection: { online: true, lastOkAgoMs: null, failing: false } }).connection, { level: 'warn', code: 'checking' });
        assert.deepEqual(checklistRows({ ...base, connection: { online: true, lastOkAgoMs: 1000, failing: true } }).connection, { level: 'bad', code: 'failing' });

        // Every code the rows can take has its text (tests/CompeteTextsTest.php reads CHECK_CODES)
        const cameraStatuses = ['idle', 'opening', 'live', 'muted', 'ended', 'denied', 'unavailable', 'busy', 'error', undefined];
        const seen = { camera: new Set(), clock: new Set(), wake: new Set(), connection: new Set(), uploads: new Set(), emptyMat: new Set() };
        const variants = [];

        for (const status of cameraStatuses) {
            for (const wakeLock of ['idle', 'pending', 'active', 'released', 'denied', 'unsupported']) {
                variants.push({ ...base, camera: { status }, wakeLock });
            }
        }

        variants.push(
            { ...base, clock: { synced: false, samples: 0 }, clockSyncing: true },
            { ...base, clock: { synced: false, samples: 2 }, clockSyncing: false },
            { ...base, connection: { online: false } },
            { ...base, connection: { online: true, failing: true } },
            { ...base, connection: { online: true, lastOkAgoMs: null } },
            { ...base, uploads: null, emptyMat: false },
            { ...base, uploads: { pending: 1, refused: 0, uploaded: 0, offline: false, blocked: null } },
            { ...base, uploads: { pending: 1, refused: 0, uploaded: 0, offline: true, blocked: null } },
            { ...base, uploads: { pending: 0, refused: 2, uploaded: 0, offline: false, blocked: null } },
            { ...base, uploads: { pending: 0, refused: 0, uploaded: 0, offline: false, blocked: 'unknown_link' } },
        );

        for (const variant of variants) {
            for (const [row, value] of Object.entries(checklistRows(variant))) {
                assert.ok(CHECK_CODES[row].includes(value.code), `${row}: ${value.code}`);
                assert.ok(['ok', 'warn', 'bad', 'info'].includes(value.level));
                seen[row].add(value.code);
            }
        }

        for (const [row, codes] of Object.entries(CHECK_CODES)) {
            assert.deepEqual([...seen[row]].sort(), [...codes].sort(), `every code of ${row} is reachable`);
        }
    },

    async 'periodic photos: every 30 s, every 10 s in the last 3 minutes before GO, none hours ahead or after the end'() {
        const scheduled = state({ startedAtMs: START });

        assert.equal(periodicGapMs(deriveView(state(), START)), 30_000, 'waiting for the organiser');
        assert.equal(periodicGapMs(deriveView(scheduled, START - 2 * 3_600_000)), null, 'two hours ahead: nothing to see yet');
        assert.equal(periodicGapMs(deriveView(scheduled, START - 20 * MINUTE)), 30_000);
        assert.equal(periodicGapMs(deriveView(scheduled, START - 3 * MINUTE)), 10_000, 'the unwrapping on camera');
        assert.equal(periodicGapMs(deriveView(scheduled, START - 5_000)), 10_000, 'the countdown');
        assert.equal(periodicGapMs(deriveView(scheduled, START + 5 * MINUTE)), 30_000, 'running');
        assert.equal(periodicGapMs(deriveView(scheduled, START + 61 * MINUTE)), null, 'ended');

        const running = deriveView(scheduled, START + 5 * MINUTE);
        assert.equal(nextPeriodicPhotoAt(running, START + 5 * MINUTE, null), START + 5 * MINUTE, 'none taken yet: now');
        assert.equal(nextPeriodicPhotoAt(running, START + 5 * MINUTE, START + 5 * MINUTE - 12_000), START + 5 * MINUTE + 18_000);
        assert.equal(nextPeriodicPhotoAt(running, START + 5 * MINUTE, START + 6 * MINUTE), START + 5 * MINUTE, 'a mark from the future (a clock fix): now');
        assert.equal(nextPeriodicPhotoAt(deriveView(scheduled, START + 61 * MINUTE), START + 61 * MINUTE, START), null);

        const unwrapping = deriveView(scheduled, START - 2 * MINUTE);
        assert.equal(nextPeriodicPhotoAt(unwrapping, START - 2 * MINUTE, START - 2 * MINUTE - 4_000), START - 2 * MINUTE + 6_000);
    },

    async 'pieces at time-up: a whole number from 0 to the puzzle\'s pieces'() {
        assert.deepEqual(readPieces(' 12 ', 500), { ok: true, pieces: 12 });
        assert.deepEqual(readPieces('0', 500), { ok: true, pieces: 0 });
        assert.deepEqual(readPieces('500', 500), { ok: true, pieces: 500 });
        assert.deepEqual(readPieces('501', 500), { ok: false, reason: 'too_many' });
        assert.deepEqual(readPieces('501', null), { ok: true, pieces: 501 }, 'the pieces unknown (a secret puzzle)');
        assert.deepEqual(readPieces('', 500), { ok: false, reason: 'empty' });
        assert.deepEqual(readPieces('   ', 500), { ok: false, reason: 'empty' });
        assert.deepEqual(readPieces('12.5', 500), { ok: false, reason: 'not_a_number' });
        assert.deepEqual(readPieces('-3', 500), { ok: false, reason: 'not_a_number' });
        assert.deepEqual(readPieces('abc', 500), { ok: false, reason: 'not_a_number' });
        assert.deepEqual(readPieces(null, 500), { ok: false, reason: 'empty' });
    },

    async 'practice: a whole second at least 10 s ahead, one minute, only while nothing real is coming'() {
        assert.equal(practiceStartAt(START + 1), START + 11_000);
        assert.equal(practiceStartAt(START), START + 10_000);
        assert.equal(practiceStartAt(START + 999), START + 11_000);

        const practice = { startedAtMs: START + 10_000 };
        const asRound = practiceState(practice);
        assert.equal(deriveView(asRound, START + 5_000).screen, 'countdown');
        assert.equal(deriveView(asRound, START + 40_000).screen, 'running');
        assert.equal(deriveView(asRound, START + 70_000).screen, 'ended', 'one minute');

        assert.equal(practiceAllowed(deriveView(state(), START)), true, 'waiting for the organiser');
        assert.equal(practiceAllowed(deriveView(state({ startedAtMs: START }), START - 2 * MINUTE)), true, 'the minute fits before the start');
        assert.equal(practiceAllowed(deriveView(state({ startedAtMs: START }), START - 80_000)), false, 'it would not fit any more');
        assert.equal(practiceAllowed(deriveView(state({ startedAtMs: START }), START - 5_000)), false, 'the countdown');
        assert.equal(practiceAllowed(deriveView(state({ startedAtMs: START }), START + MINUTE)), false, 'running');
        assert.equal(practiceAllowed(deriveView(state({ startedAtMs: START }), START + 2 * 3_600_000)), true, 'after the round');
    },

    async 'practice: closes by itself on the real countdown at any step; its steps, undo and robots live in the page only (venue-parts.md §2)'() {
        const practice = { startedAtMs: START - 30_000, finishMs: START - 25_000, alarmed: false };
        assert.equal(practiceEndsNow(practice, deriveView(state(), START)), false, 'waiting for the organiser');
        assert.equal(practiceEndsNow(practice, deriveView(state({ startedAtMs: START }), START - 2 * MINUTE)), false, 'the start is far');
        assert.equal(practiceEndsNow(practice, deriveView(state({ startedAtMs: START }), START - 5_000)), true, 'the real countdown');
        assert.equal(practiceEndsNow(practice, deriveView(state({ startedAtMs: START }), START + MINUTE)), true, 'the round runs');
        assert.equal(practiceEndsNow(practice, deriveView(state({ startedAtMs: START }), START + 2 * 3_600_000)), false, 'after the round it may go on');
        assert.equal(practiceEndsNow(null, deriveView(state({ startedAtMs: START }), START - 5_000)), false);

        // Pure: a new object or the same one - nothing kept, nothing sent
        const done = { startedAtMs: START, finishMs: START + 20_000, alarmed: true };
        const frozen = Object.freeze({ ...done });
        assert.equal(practiceUndone(frozen, START + 20_100), frozen, 'the Finished tap\'s own click is no undo');
        assert.deepEqual(practiceUndone(frozen, START + 22_000), { ...done, finishMs: null, alarmed: false });
        assert.equal(practiceStep(frozen, START + 22_000), 3);
        assert.equal(practiceStep(frozen, START + 31_000), 4);
        assert.deepEqual(practiceBoard(frozen, START + 22_000).rows.map((row) => row.ids[0]), ['practice-robot-1', 'practice-robot-2', 'practice-you']);
    },

    async 'the clock: MM:SS for a round of up to an hour (60:00 at its end), HH:MM:SS for a longer one'() {
        assert.equal(shortClock(60 * MINUTE), true);
        assert.equal(shortClock(90 * MINUTE), false);
        assert.equal(shortClock(null), false);

        assert.equal(clockText(47 * MINUTE + 12_999, { limitMs: 60 * MINUTE }), '47:12');
        assert.equal(clockText(60 * MINUTE, { limitMs: 60 * MINUTE }), '60:00');
        assert.equal(clockText(0, { limitMs: 30 * MINUTE }), '00:00');
        assert.equal(clockText(1, { limitMs: 30 * MINUTE, ceil: true }), '00:01', 'what is left rounds up');
        assert.equal(clockText(75 * MINUTE + 5_000, { limitMs: 90 * MINUTE }), '01:15:05');
        assert.equal(clockText(5_000), '00:00:05', 'no limit known: the long form');

        // The time to a start: rounded up, hours only when there are some
        assert.equal(countdownText(30_000), '00:30');
        assert.equal(countdownText(29_001), '00:30');
        assert.equal(countdownText(2 * 3_600_000 + 13 * MINUTE + 4_200), '02:13:05');
        assert.equal(countdownText(0), '00:00');

        // The lobby's big number: read like a clock, without the leading zero
        assert.equal(lobbyCountdownText(4 * MINUTE + 18_200), '4:19');
        assert.equal(lobbyCountdownText(30_000), '0:30');
        assert.equal(lobbyCountdownText(12 * MINUTE), '12:00');
        assert.equal(lobbyCountdownText(2 * 3_600_000 + 13 * MINUTE + 4_200), '2:13:05');

        // No start scheduled yet: the planned moment in the viewer's own zone, its day only when not today there
        const at = Date.UTC(2026, 11, 20, 23, 25);
        assert.equal(plannedStartText(at, at - 2 * 3_600_000, 'en-GB', 'America/Toronto'), '18:25');
        assert.equal(plannedStartText(at, at - 2 * 3_600_000, 'en-GB', 'Europe/Prague'), 'Mon 21 Dec, 00:25', 'past midnight there: the day says so');
        // Two-digit hours as every time of the site, English in 24 hours ("Planned start: 6:28" read otherwise)
        const early = Date.UTC(2026, 11, 21, 11, 28);
        assert.equal(plannedStartText(early, early - 3_600_000, 'en', 'America/Toronto'), '06:28');
        assert.equal(plannedStartText(early, early - 3_600_000, 'de', 'America/Toronto'), '06:28');
        assert.equal(plannedStartText(early, early - 3_600_000, 'cs', 'America/Toronto'), '06:28');
        assert.equal(plannedStartText(0, at), '');
        assert.equal(plannedStartText(Number.NaN, at), '');
    },

    async 'what the device remembers: consent per participant, the set-up per round, taps and pieces per run, nothing breaks on a broken storage'() {
        const storage = memoryStorage();

        assert.equal(loadConsent(storage, PARTICIPANT), false);
        saveConsent(storage, PARTICIPANT, START);
        assert.equal(loadConsent(storage, PARTICIPANT), true);
        assert.equal(loadConsent(storage, 'other'), false);

        const mine = loadProgress(storage, PARTICIPANT, ROUND, START);
        assert.deepEqual(mine, emptyProgress());
        mine.ready = true;
        mine.consentSent = true;
        mine.finishes.push({ eventId: 'e1', momentMs: START + 1000, undone: false, continued: false });
        mine.pieces = { measure: 'placed', pieces: 812 };
        mine.seen['start:1'] = true;
        assert.equal(saveProgress(storage, PARTICIPANT, ROUND, mine, START), true);

        const again = loadProgress(storage, PARTICIPANT, ROUND, START);
        assert.deepEqual(again, mine);
        assert.notEqual(again, mine);
        assert.deepEqual(loadProgress(storage, PARTICIPANT, 'another-round', START), emptyProgress(), 'a new round starts afresh');
        assert.deepEqual(loadProgress(storage, PARTICIPANT, null, START), emptyProgress());
        assert.equal(saveProgress(storage, PARTICIPANT, null, mine, START), false);

        // Junk stored: the defaults, junk finishes dropped
        storage.setItem(`msp-compete:${PARTICIPANT}:${ROUND}`, '{not json');
        storage.setItem(`msp-compete:${PARTICIPANT}:${ROUND}:run:${START}`, '{not json');
        assert.deepEqual(loadProgress(storage, PARTICIPANT, ROUND, START), emptyProgress());
        storage.setItem(`msp-compete:${PARTICIPANT}:${ROUND}`, JSON.stringify({ ready: 'yes' }));
        storage.setItem(`msp-compete:${PARTICIPANT}:${ROUND}:run:${START}`, JSON.stringify({ finishes: [{ eventId: 1 }, { eventId: 'ok', momentMs: START + 5 }], pieces: { pieces: 'many' } }));
        const cleaned = loadProgress(storage, PARTICIPANT, ROUND, START);
        assert.equal(cleaned.ready, false);
        assert.deepEqual(cleaned.finishes, [{ eventId: 'ok', momentMs: START + 5, undone: false, continued: false }]);
        assert.equal(cleaned.pieces, null);

        // A storage that throws (private mode, quota): defaults, and saving says it failed
        const broken = { getItem() { throw new Error('denied'); }, setItem() { throw new Error('denied'); } };
        assert.deepEqual(loadProgress(broken, PARTICIPANT, ROUND, START), emptyProgress());
        assert.equal(saveProgress(broken, PARTICIPANT, ROUND, mine, START), false);
        assert.equal(loadConsent(broken, PARTICIPANT), false);
    },

    'the broadcast line: consent.given says `broadcast` only for an agreement given on a card that carried it - never one from before, carried into a later round'() {
        const storage = memoryStorage();
        const solo = state();
        const pairs = state({ round: { id: 'round-pairs' } });
        pairs.team = { id: 'team-1', name: 'The Edge Pieces', members: [{ name: 'Pablo' }, { name: 'Mia' }], everyoneHasLink: true };

        // Agreed before the Broadcast was on: this round and every later one say nothing of it
        saveConsent(storage, PARTICIPANT, START);
        assert.equal(loadConsentBroadcast(storage, PARTICIPANT), false);
        assert.deepEqual(consentData(solo, loadConsentBroadcast(storage, PARTICIPANT), loadProgress(storage, PARTICIPANT, ROUND, null)), {});
        assert.deepEqual(consentData(state({ round: { id: 'round-later' } }), loadConsentBroadcast(storage, PARTICIPANT), emptyProgress()), {});
        // Jan, 12-24: "Don't ask again" - that agreement still lets them compete; they only stay off the program's wall
        assert.equal(photosAgreed(state({ round: { id: 'round-later' } }), loadConsent(storage, PARTICIPANT), emptyProgress()), true);

        // Agreed on a card with the line: said - in this round and the next ones, for the person's own agreement
        saveConsent(storage, PARTICIPANT, START, true);
        assert.equal(loadConsent(storage, PARTICIPANT), true);
        assert.equal(loadConsentBroadcast(storage, PARTICIPANT), true);
        assert.deepEqual(consentData(solo, true, emptyProgress()), { broadcast: true });

        // A pair/team round counts the team's agreement only: the person's own line does not carry over to the table
        const progress = loadProgress(storage, PARTICIPANT, 'round-pairs', null);
        progress.teamConsent = 'team-1';
        saveProgress(storage, PARTICIPANT, 'round-pairs', progress);
        assert.deepEqual(consentData(pairs, true, loadProgress(storage, PARTICIPANT, 'round-pairs', null)), {});
        progress.teamConsentBroadcast = true;
        saveProgress(storage, PARTICIPANT, 'round-pairs', progress);
        assert.deepEqual(consentData(pairs, false, loadProgress(storage, PARTICIPANT, 'round-pairs', null)), { broadcast: true }, 'kept after a reload');

        // Agreed again without the line: the newest card counts; an old progress without the key reads as no line
        saveConsent(storage, PARTICIPANT, START);
        assert.equal(loadConsentBroadcast(storage, PARTICIPANT), false);
        assert.equal('teamConsentBroadcast' in emptyProgress(), false, 'no new key on a progress of before');
    },

    async 'the photos: a solo consent does not count for a pair/team round, which asks once - also after a reload'() {
        const storage = memoryStorage();
        const solo = state();
        const pairs = state({ round: { id: 'round-pairs' } });
        pairs.team = { id: 'team-1', name: 'The Edge Pieces', members: [{ name: 'Pablo' }, { name: 'Mia' }], everyoneHasLink: true };
        const open = (roundState) => {
            const progress = loadProgress(storage, PARTICIPANT, roundState.round.id, null);

            return { progress, agreed: photosAgreed(roundState, loadConsent(storage, PARTICIPANT), progress) };
        };
        const screen = (roundState) => {
            const { progress, agreed } = open(roundState);

            return screenFor({ state: roundState, view: deriveView(roundState, START - MINUTE), consent: agreed, progress });
        };

        assert.equal(screen(solo), 'welcome');
        saveConsent(storage, PARTICIPANT, START);
        assert.equal(screen(solo), 'checklist');
        assert.equal(screen(pairs), 'welcome', 'agreed for themselves only - asked for the table');

        const { progress } = open(pairs);
        progress.teamConsent = 'team-1';
        saveProgress(storage, PARTICIPANT, 'round-pairs', progress);
        assert.equal(screen(pairs), 'checklist', 'the same pair/team round after a reload: not asked twice');

        pairs.team.id = 'team-2';
        assert.equal(screen(pairs), 'welcome', 'moved to another pair in the round: another table');
        pairs.team.id = 'team-1';

        pairs.round.id = 'round-teams';
        assert.equal(screen(pairs), 'welcome', 'another pair/team round: another table');
        assert.equal(screen(solo), 'checklist', 'the solo rounds stay agreed to');

        // Ready in this very round before the team's agreement had its own mark: never interrupted
        storage.setItem(`msp-compete:${PARTICIPANT}:round-teams`, JSON.stringify({ consentSent: true, ready: true }));
        assert.equal(screen(pairs), 'waiting');
        storage.setItem(`msp-compete:${PARTICIPANT}:round-teams`, JSON.stringify({ consentSent: true, ready: false }));
        assert.equal(screen(pairs), 'welcome');
    },

    async 'recording waits for the welcome of the round on screen - the report of a photo taken before never does'() {
        const open = { preview: false, linkDead: false, welcomeDone: true, secondScreen: false, state: state() };

        assert.equal(recordingAllowed(open), true);
        assert.equal(recordingAllowed({ ...open, welcomeDone: false }), false);
        assert.equal(recordingAllowed({ ...open, secondScreen: true }), false);
        assert.equal(recordingAllowed({ ...open, state: state({ entry: null }) }), false);
        // A solo round's photo finished uploading while the pairs round's welcome is on screen, or on a second screen
        assert.equal(recordingAllowed({ ...open, welcomeDone: false, ofTakenPhoto: true }), true);
        assert.equal(recordingAllowed({ ...open, secondScreen: true, state: state({ entry: null }), ofTakenPhoto: true }), true);
        assert.equal(recordingAllowed({ ...open, preview: true, ofTakenPhoto: true }), false);
        assert.equal(recordingAllowed({ ...open, linkDead: true, ofTakenPhoto: true }), false);
    },

    async 'a run is one start of the round clock: after a Reset and a new start no tap and no pieces carry over - the set-up does'() {
        const storage = memoryStorage();
        const firstRun = state({ startedAtMs: START, minutesLimit: 30 });
        assert.equal(runKeyOf(firstRun), START);
        assert.equal(runKeyOf(state()), null, 'no start - no run');
        assert.equal(runKeyOf({ ...state(), round: null }), null);
        assert.equal(runKeyOf(null), null);

        const first = loadProgress(storage, PARTICIPANT, ROUND, START);
        first.consentSent = true;
        first.ready = true;
        first.emptyMat = true;
        first.finishes.push({ eventId: 'e1', momentMs: START + 20 * MINUTE, undone: false, continued: false });
        first.pieces = { measure: 'left', pieces: 12 };
        first.seen[`start:${START}`] = true;
        saveProgress(storage, PARTICIPANT, ROUND, first, START);

        // The organiser resets: no run - the set-up stays, nothing of the run that was
        const reset = loadProgress(storage, PARTICIPANT, ROUND, null);
        assert.deepEqual([reset.consentSent, reset.ready, reset.emptyMat, reset.seen[`start:${START}`]], [true, true, true, true]);
        assert.deepEqual([reset.finishes, reset.pieces], [[], null]);
        assert.equal(saveProgress(storage, PARTICIPANT, ROUND, reset, null), true, 'no run: the set-up only');
        assert.deepEqual(loadProgress(storage, PARTICIPANT, ROUND, START).finishes.length, 1, 'the run that was is still on the device');

        // ...and starts again an hour later: a fresh run
        const secondStart = START + 60 * MINUTE;
        const secondRun = state({ startedAtMs: secondStart, minutesLimit: 30 });
        const second = loadProgress(storage, PARTICIPANT, ROUND, runKeyOf(secondRun));
        assert.deepEqual([second.finishes, second.pieces, second.ready], [[], null, true]);

        const screen = (serverNowMs, progress, entry = {}) => screenFor({
            state: state({ startedAtMs: secondStart, minutesLimit: 30, entry }),
            view: deriveView(secondRun, serverNowMs),
            consent: true,
            progress,
        });
        // The server counts the new run's taps only (OnlineRoundState) - GO is GO, not "Finish recorded"
        assert.equal(screen(secondStart + 5 * MINUTE, second), 'running');
        // ...and at its end the pieces question comes again
        assert.equal(screen(secondStart + 31 * MINUTE, second), 'timeup');

        // A tap in the second run is kept with it
        second.finishes.push({ eventId: 'e2', momentMs: secondStart + 25 * MINUTE, undone: false, continued: false });
        saveProgress(storage, PARTICIPANT, ROUND, second, secondStart);
        assert.deepEqual(loadProgress(storage, PARTICIPANT, ROUND, secondStart).finishes.map((finish) => finish.eventId), ['e2']);
        assert.deepEqual(loadProgress(storage, PARTICIPANT, ROUND, START).finishes.map((finish) => finish.eventId), ['e1']);
    },

    'a host\'s result taken back: solving again with the right clock - their own Done, wherever it is, always stands'() {
        const decided = { decidedByPerson: { seconds: 160 }, confirmedMomentMs: START + 160_000 };
        const at = START + 5 * MINUTE;
        const tap = (momentMs, extra = {}) => ({ eventId: `t-${momentMs}`, momentMs, undone: false, continued: false, ...extra });
        const running = (entry) => state({ startedAtMs: START, minutesLimit: 30, entry });

        assert.equal(screenAt(running(decided), at), 'finished');
        assert.equal(screenAt(running({}), at), 'running');
        assert.equal(deriveView(running({}), at).elapsedMs, 5 * MINUTE);

        // Done kept on this device only (the outbox offline, tapped while the change was on its way): shown under the
        // decision, and theirs once it is gone
        const mine = [tap(START + 4 * MINUTE)];
        assert.equal(screenAt(running(decided), at, { finishes: mine }), 'finished');
        assert.equal(screenAt(running({}), at, { finishes: mine }), 'finished');
        assert.equal(pageFinish(running({}), progress({ finishes: mine }), 'device').momentMs, START + 4 * MINUTE);
        // ...the other device's tap a moment later arrived first: the first moment still counts
        const theirs = { runTaps: [{ ...tap(START + 4 * MINUTE + 5000), deviceId: 'other', receivedAtMs: START + 4 * MINUTE + 5200 }] };
        assert.equal(pageFinish(running(theirs), progress({ finishes: mine }), 'device').momentMs, START + 4 * MINUTE);

        // The round ended meanwhile: never a running clock
        assert.notEqual(screenAt(running({}), START + 31 * MINUTE), 'running');
        assert.equal(screenAt(running(decided), START + 31 * MINUTE), 'after');
    },

    'the page\'s controller uses only names it has (no harness runs it: a missing import would stop the page while solving)'() {
        const require = createRequire(import.meta.url);
        const code = readFileSync(new URL('../assets/controllers/compete_controller.js', import.meta.url), 'utf8');
        let unknown = null;
        require('@babel/traverse').default(require('@babel/parser').parse(code, { sourceType: 'module' }), {
            Program(path) {
                unknown = Object.keys(path.scope.globals).filter((name) => !(name in globalThis) && !['window', 'document', 'require'].includes(name));
            },
        });

        assert.deepEqual(unknown, []);
    },

    'the slow check under the live board: a result a host may take back, or still enter'() {
        const round = state({ startedAtMs: START, minutesLimit: 30 });
        const ask = (atMs, input) => deskPollMs({ decided: false, report: null, boardRead: true, view: deriveView(round, atMs), serverNowMs: atMs, ...input });
        const solving = START + MINUTE;
        const ended = START + 31 * MINUTE;

        assert.equal(ask(solving, {}), null, 'solving: the board tells it');
        assert.equal(ask(solving, { decided: true }), DECISION_POLL_MS);
        assert.equal(ask(solving, { decided: true, boardRead: false }), DESK_POLL_MS, '"Live results" off: this is all there is');
        assert.equal(ask(solving, { boardRead: false }), null);
        const done = { report: { momentMs: START } };
        assert.equal(ask(solving, { ...done, boardRead: false }), DESK_POLL_MS, 'a host may enter another result over their Done');
        assert.equal(ask(solving, done), null);
        assert.equal(ask(ended, {}), DECISION_POLL_MS);
        assert.equal(ask(ended, { report: { momentMs: ended } }), null, 'their own: confirmationPollMs()');
        assert.equal(ask(ended, { decided: true, boardRead: false }), DECISION_POLL_MS);
        assert.equal(ask(ended, { decided: true }), null);
        assert.equal(ask(ended + DECISION_WATCH_MS, {}), null, 'not for ever');
    },

    async 'progress an older page kept with the round: the run keeps only the taps from its own start on'() {
        const storage = memoryStorage();
        storage.setItem(`msp-compete:${PARTICIPANT}:${ROUND}`, JSON.stringify({
            consentSent: true,
            ready: true,
            finishes: [
                { eventId: 'earlier', momentMs: START - 30 * MINUTE },
                { eventId: 'this-run', momentMs: START + 10 * MINUTE },
            ],
            pieces: { measure: 'left', pieces: 3 },
        }));

        const progress = loadProgress(storage, PARTICIPANT, ROUND, START);
        assert.equal(progress.ready, true);
        assert.deepEqual(progress.finishes.map((finish) => finish.eventId), ['this-run']);
        assert.equal(progress.pieces, null, 'a report can not be told apart from an earlier run\'s');
    },

    async 'the device id is kept, so a reload is no takeover; a broken storage gets one for the page'() {
        const storage = memoryStorage();
        let made = 0;
        const make = () => {
            made += 1;

            return `018d0050-0000-7000-8000-00000000000${made}`;
        };

        const first = deviceIdFrom(storage, make);
        assert.equal(first, '018d0050-0000-7000-8000-000000000001');
        assert.equal(deviceIdFrom(storage, make), first);
        assert.equal(storage.getItem(DEVICE_KEY), first);
        assert.equal(made, 1);

        storage.setItem(DEVICE_KEY, '<script>');
        assert.equal(deviceIdFrom(storage, make), '018d0050-0000-7000-8000-000000000002', 'junk is replaced');

        const broken = { getItem() { throw new Error('denied'); }, setItem() { throw new Error('denied'); } };
        assert.equal(deviceIdFrom(broken, make), '018d0050-0000-7000-8000-000000000003');
    },

    async 'an event: its id, type, round, the clock stamp and its data; texts filled'() {
        const stamp = { clientMs: START + 2_832_345, perfMs: 2_832_345.5, offsetMs: -1234.5, rttMs: 38 };

        assert.deepEqual(buildEvent('finish.button', stamp, { id: 'id-1', roundId: ROUND }), {
            id: 'id-1',
            type: 'finish.button',
            roundId: ROUND,
            clientMs: START + 2_832_345,
            perfMs: 2_832_345.5,
            offsetMs: -1234.5,
            rttMs: 38,
            data: {},
        });
        assert.deepEqual(buildEvent('timeup.pieces', stamp, { id: 'id-2', roundId: ROUND, data: { measure: 'left', pieces: 3 } }).data, { measure: 'left', pieces: 3 });

        assert.equal(fill('On - %width% × %height%', { width: 1920, height: 1080 }), 'On - 1920 × 1080');
        assert.equal(fill('No placeholders'), 'No placeholders');
        assert.equal(fill(null), '');
    },

    async 'the clock on screen changes on the round\'s whole seconds and when GO ends - the page draws those frames at once'() {
        const scheduled = state({ startedAtMs: START });
        const at = (serverNow, from = scheduled) => nextDisplayChangeAt(deriveView(from, serverNow), serverNow);

        // Nothing counts: no start, or the round is over
        assert.equal(at(START - 5_000, state()), null);
        assert.equal(at(START + 70 * MINUTE, scheduled), null, 'the time limit ended it');
        assert.equal(at(START + 5_000, state({ startedAtMs: START, stoppedAtMs: START + 3_000 })), null, 'stopped');

        // The countdown: "4" until 3 s are left, … "1" until the start itself = GO (end-to-end run 2026-10-13: GO was
        // drawn up to 50 ms late when the next render came on its own)
        assert.equal(at(START - 3_400), START - 3_000);
        assert.equal(at(START - 3_000), START - 2_000, 'at exactly 3 s left "3" is shown already');
        assert.equal(at(START - 1), START, 'GO at the start');
        // "Starts in 2:13:06" changes to "2:13:05" on the second too
        assert.equal(at(START - (2 * 3_600_000 + 13 * MINUTE + 5_400)), START - (2 * 3_600_000 + 13 * MINUTE + 5_000));

        // Running: the next whole second - and GO_SHOWN_MS, when GO gives way to the stopwatch
        assert.equal(at(START), START + 1_000);
        assert.equal(at(START + 1_200), START + GO_SHOWN_MS);
        assert.equal(at(START + GO_SHOWN_MS), START + 2_000);
        assert.equal(at(START + 61_234), START + 62_000);
        // Always ahead of now, so a frame drawn on the change never asks for itself again
        for (const serverNow of [START - 10_000, START - 999, START, START + 999, START + 1_499, START + 1_500, START + 59 * MINUTE + 59_999]) {
            assert.ok(at(serverNow) > serverNow, String(serverNow - START));
        }
    },

    async 'Finished counts a completed tap at the moment of its touch - never a touch alone, a scroll or a touch that slid away'() {
        const press = (timeStamp, more = {}) => ({ type: 'pointerdown', button: 0, timeStamp, ...more });
        const click = (timeStamp, detail = 1) => ({ type: 'click', detail, timeStamp });
        const tap = new FinishTap();

        // A touch alone records nothing: only the click asks for a moment
        tap.press(press(1_000), 1_000);
        // ... and the click that completes it counts from the touch, not the lift
        assert.equal(tap.click(click(1_180), 1_180), 1_000);
        // A second click of the same tap (a double tap) has no press left: it is its own moment - the page takes it as no second finish
        assert.equal(tap.click(click(1_300), 1_300), 1_300);

        // A scroll begun on the button: the browser cancels the pointer and sends no click; a later click is not that touch
        tap.press(press(5_000), 5_000);
        tap.cancel();
        assert.equal(tap.click(click(5_400), 5_400), 5_400);

        // A keyboard's Enter / Space, a screen reader: a click without a pointer (detail 0) - now, even right after a press
        tap.press(press(8_000), 8_000);
        assert.equal(tap.click(click(8_200, 0), 8_200), 8_200);
        assert.equal(tap.click({ type: 'click', detail: 0 }, 8_300), 8_300, 'no timestamp: now');

        // A long press (or a press that slid off without a cancel) does not lend its moment to a click much later
        tap.press(press(10_000), 10_000);
        assert.equal(tap.click(click(10_000 + FINISH_TAP_MS - 1), 10_000 + FINISH_TAP_MS - 1), 10_000);
        tap.press(press(20_000), 20_000);
        assert.equal(tap.click(click(20_000 + FINISH_TAP_MS), 20_000 + FINISH_TAP_MS), 20_000 + FINISH_TAP_MS);

        // Another button than the primary one presses nothing
        tap.press(press(30_000, { button: 2 }), 30_000);
        assert.equal(tap.click(click(30_100), 30_100), 30_100);

        // The undo guard still holds a moment after the lift of the slowest tap that counts from its touch
        assert.ok(FINISH_TAP_MS < UNDO_GUARD_MS);
        // The moment itself: the event's own stamp, unless it is not on performance.now()'s clock or stale
        assert.equal(tapMoment({ timeStamp: 900 }, 1_000), 900);
        assert.equal(tapMoment({ timeStamp: Date.UTC(2026, 0, 1) }, 1_000), 1_000, 'an epoch value');
        assert.equal(tapMoment({ timeStamp: 1 }, 5_000), 5_000, 'stale');
        assert.equal(tapMoment(undefined, 7), 7);
    },

    async '"tap here once" keeps its place until the tap that answered it is over: the page never moves under the finger'() {
        const hold = new TapHold();

        assert.equal(hold.held(0), false);
        // A click without a press before it (a keyboard) holds nothing
        hold.up(5);
        assert.equal(hold.held(6), false);

        hold.down();
        assert.equal(hold.held(10_000), true, 'a long press');
        hold.up(10_000);
        assert.equal(hold.held(10_000 + WAKE_TAP_HOLD_MS - 1), true, 'the click of that tap comes now');
        assert.equal(hold.held(10_000 + WAKE_TAP_HOLD_MS), false);
        // The next taps find it gone
        hold.up(20_000);
        assert.equal(hold.held(20_001), false);
    },

    async '"tap here once": a ready participant whose page loaded again, on the round\'s screens, until the first touch'() {
        // A reload after "I'm ready" (end-to-end run 2026-10-13): no sound, no screen lock asked for, nobody touched it
        const reloaded = { ready: true, screen: 'waiting', touched: false, soundLocked: true, wakeLock: 'idle' };

        for (const screen of WAKE_SCREENS) {
            assert.equal(wakeTapNeeded({ ...reloaded, screen }), true, screen);
        }

        assert.deepEqual(WAKE_SCREENS, ['waiting', 'countdown', 'running', 'finished']);

        // Chrome granted the lock without a tap - the sound still waits for one
        assert.equal(wakeTapNeeded({ ...reloaded, wakeLock: 'active' }), true);
        // Safari refused the lock without a tap - a tap gets it
        assert.equal(wakeTapNeeded({ ...reloaded, soundLocked: false, wakeLock: 'denied' }), true);
        assert.equal(wakeTapNeeded({ ...reloaded, soundLocked: false, wakeLock: 'released' }), true);
        // The sound unlocked and the lock held, being asked for, or impossible here: a tap would change nothing
        for (const wakeLock of ['active', 'pending', 'unsupported']) {
            assert.equal(wakeTapNeeded({ ...reloaded, soundLocked: false, wakeLock }), false, wakeLock);
        }

        // The first touch of the page ends it, whatever the browser granted then
        assert.equal(wakeTapNeeded({ ...reloaded, touched: true }), false);
        assert.equal(wakeTapNeeded({ ...reloaded, touched: true, wakeLock: 'denied' }), false);

        // Not ready (the checklist's own "I'm ready" tap unlocks both), a practice, or no screen of the round
        assert.equal(wakeTapNeeded({ ...reloaded, ready: false }), false);
        assert.equal(wakeTapNeeded({ ...reloaded, practice: true }), false);

        for (const screen of SCREENS.filter((name) => !WAKE_SCREENS.includes(name))) {
            assert.equal(wakeTapNeeded({ ...reloaded, screen }), false, screen);
        }
    },

    async 'the bar and the welcome name the round and the team the page is about now, not the ones it was loaded with'() {
        const solo = state();
        assert.deepEqual(pageNames(solo), { round: 'Online Round', person: 'Arthur Anonymous', team: null });

        const pairs = {
            ...state({ round: { id: 'pairs', name: 'Pairs round' } }),
            team: { id: 't', name: 'The Edge Pieces', members: [{ name: 'Arthur Anonymous' }, { name: 'Mia Novak' }], everyoneHasLink: false },
        };
        assert.deepEqual(pageNames(pairs), {
            round: 'Pairs round',
            person: 'Arthur Anonymous',
            team: { name: 'The Edge Pieces', members: ['Arthur Anonymous', 'Mia Novak'], everyoneHasLink: false },
        });
        assert.deepEqual(pageNames({ ...solo, round: null }), { round: '', person: 'Arthur Anonymous', team: null });
        assert.equal(fill('Your team: %name%', { name: 'A$$AP $& Co' }), 'Your team: A$$AP $& Co');
        assert.deepEqual(pageNames(null), { round: '', person: '', team: null });
    },

    async '"tap here once" says what it is for by the round: the start before GO, time\'s up while it runs - never after the end (stream RP)'() {
        const at = (roundState, serverNow) => wakeTapText(deriveView(roundState, serverNow));
        const started = state({ startedAtMs: START });

        assert.equal(at(state(), START), 'start', 'waiting for the organiser');
        assert.equal(at(started, START - 2 * MINUTE), 'start', 'a start set');
        assert.equal(at(started, START - 5_000), 'start', 'the countdown');
        assert.equal(at(started, START + 500), 'timeup', 'GO - the start is behind');
        assert.equal(at(started, START + 30 * MINUTE), 'timeup', 'running');
        assert.equal(at(started, START + 61 * MINUTE), null, 'time is up');
        assert.equal(at(state({ startedAtMs: START, stoppedAtMs: START + 10 * MINUTE }), START + 11 * MINUTE), null, 'ended by the organiser');
        assert.equal(wakeTapText(null), 'start', 'no view yet: nothing has started');

        // A page loaded again after the end lands on time's up or the after screen - the banner never asks there
        // (nothing left to hear: the alarm rang on the page that was open at the end)
        const ended = deriveView(started, START + 61 * MINUTE);
        const reloaded = { ready: true, touched: false, soundLocked: true, wakeLock: 'idle' };

        for (const progress of [
            { ...emptyProgress(), ready: true },
            { ...emptyProgress(), ready: true, finishes: [{ eventId: 'tap', momentMs: START + 20 * MINUTE, undone: false, continued: false }] },
            { ...emptyProgress(), ready: true, pieces: { measure: 'left', pieces: 12 } },
        ]) {
            const screen = screenFor({ state: started, view: ended, consent: true, progress });
            assert.ok(['timeup', 'after'].includes(screen), screen);
            assert.equal(wakeTapNeeded({ ...reloaded, screen }), false, screen);
        }
    },

    async 'after the end only time\'s up and the after screen - the practice still offered there, so its hint never says "before the round" (stream RP)'() {
        const started = state({ startedAtMs: START });

        for (const ended of [deriveView(started, START + 2 * 3_600_000), deriveView(state({ startedAtMs: START, stoppedAtMs: START + MINUTE }), START + 2 * MINUTE)]) {
            assert.equal(ended.screen, 'ended');
            assert.equal(practiceAllowed(ended), true, 'the practice run is still there after the round');

            // Whatever this device did - never a screen of before the round (the waiting / checklist screens carry the
            // hint; the after screen's practice comes without it - templates/compete/_screens_round.html.twig)
            for (const consent of [true, false]) {
                for (const progress of [emptyProgress(), { ...emptyProgress(), ready: true }, { ...emptyProgress(), ready: true, pieces: { measure: 'left', pieces: 3 } }]) {
                    const screen = screenFor({ state: started, view: ended, consent, progress });
                    assert.ok(['timeup', 'after'].includes(screen), `${consent} ${JSON.stringify(progress)}: ${screen}`);
                }
            }
        }
    },

    async 'a page (re)opened during the round on a device that was ready leaves one trace, with how long it was gone (stream RP)'() {
        const started = state({ startedAtMs: START });
        const running = deriveView(started, START + 5 * MINUTE);

        assert.equal(reloadReported({ ready: true, view: running }), true);
        assert.equal(reloadReported({ ready: true, view: deriveView(started, START + 200) }), true, 'right after GO');
        assert.equal(reloadReported({ ready: false, view: running }), false, 'never ready on this device - a first visit mid-round');

        for (const [name, view] of [
            ['waiting', deriveView(state(), START)],
            ['a start set', deriveView(started, START - 2 * MINUTE)],
            ['the countdown', deriveView(started, START - 3_000)],
            ['after the end', deriveView(started, START + 61 * MINUTE)],
            ['no view', null],
        ]) {
            assert.equal(reloadReported({ ready: true, view }), false, name);
        }

        assert.equal(reloadReported({ ready: true, view: running, preview: true }), false, 'an organiser\'s preview records nothing');
        assert.equal(reloadReported({ ready: true, view: running, secondScreen: true }), false, 'a second screen records nothing');
        assert.equal(reloadReported({ ready: true, view: running, practice: true }), false, 'a practice records nothing');

        // How long the page was gone: the last alive mark of the same round on this device
        const storage = memoryStorage();
        assert.equal(goneSince(storage, PARTICIPANT, ROUND, START), null, 'nothing kept yet');
        assert.equal(markAlive(storage, PARTICIPANT, ROUND, START), true);
        assert.equal(goneSince(storage, PARTICIPANT, ROUND, START + 4_321), 4_321);
        assert.equal(goneSince(storage, PARTICIPANT, '018d0050-0000-0000-0000-000000000999', START + 4_321), null, 'another round\'s mark');
        assert.equal(goneSince(storage, '018d0050-0000-0000-0000-000000000999', ROUND, START + 4_321), null, 'another participant\'s');
        assert.equal(goneSince(storage, PARTICIPANT, ROUND, START - 1), null, 'a clock that went back');
        assert.equal(goneSince(storage, PARTICIPANT, ROUND, START + RELOAD_GONE_MAX_MS), RELOAD_GONE_MAX_MS);
        assert.equal(goneSince(storage, PARTICIPANT, ROUND, START + RELOAD_GONE_MAX_MS + 1), null, 'too old to tell');
        assert.equal(markAlive(storage, PARTICIPANT, null, START + 9_000), false, 'no round - nothing kept');
        assert.equal(goneSince(storage, PARTICIPANT, ROUND, START + 4_321), 4_321);

        storage.setItem(`msp-compete-alive:${PARTICIPANT}`, JSON.stringify({ roundId: ROUND, atMs: '12' }));
        assert.equal(goneSince(storage, PARTICIPANT, ROUND, START), null, 'a mark that is no moment');
        storage.setItem(`msp-compete-alive:${PARTICIPANT}`, '{broken');
        assert.equal(goneSince(storage, PARTICIPANT, ROUND, START), null);

        // A storage that refuses (private mode, blocked site data): nothing known, nothing breaks
        const refusing = { getItem() { throw new Error('denied'); }, setItem() { throw new Error('denied'); } };
        assert.equal(markAlive(refusing, PARTICIPANT, ROUND, START), false);
        assert.equal(goneSince(refusing, PARTICIPANT, ROUND, START + 1_000), null);

        // The event as the outbox keeps it - stamped with the load's moment on the synced clock
        const stamp = { clientMs: START + 5 * MINUTE, perfMs: 812.5, offsetMs: -20.5, rttMs: 31 };
        assert.deepEqual(buildEvent('page.reloaded', stamp, { id: 'e-1', roundId: ROUND, data: { goneMs: 4_321, screen: 'running' } }), {
            id: 'e-1',
            type: 'page.reloaded',
            roundId: ROUND,
            clientMs: START + 5 * MINUTE,
            perfMs: 812.5,
            offsetMs: -20.5,
            rttMs: 31,
            data: { goneMs: 4_321, screen: 'running' },
        });
        assert.equal(RELOAD_DECIDE_WITHIN_MS, 10_000, 'an unsynced clock decides by the phone\'s own after 10 s');
    },

    async 'the camera runs on the screens of the round and the practice only'() {
        for (const screen of ['checklist', 'waiting', 'countdown', 'running', 'finished', 'timeup']) {
            assert.equal(cameraWanted(screen), true, screen);
        }

        for (const screen of ['welcome', 'after', 'no_round', 'not_entered', 'taken_over', 'dead_link']) {
            assert.equal(cameraWanted(screen), false, screen);
            assert.equal(cameraWanted(screen, true), true, `${screen} with a practice`);
        }
    },

    async 'the API: every JSON answer is a clock sample, nothing carries a cookie, no answer is cached'() {
        const requests = [];
        const samples = [];
        const names = [];
        let perf = 1000;
        let wall = START;
        const api = createCompeteApi({
            urls: { state: '/api/compete/T/state', heartbeat: '/api/compete/T/heartbeat', events: '/api/compete/T/events', media: '/api/compete/T/media' },
            fetch: async (url, init) => {
                requests.push({ url, init });
                perf += 40;
                wall += 40;

                return response(200, { serverNowMs: START + 5_000, stateHash: 'abc', takenOverBy: null });
            },
            now: () => perf,
            wallNow: () => wall,
            onSample: (sample, name) => {
                samples.push(sample);
                names.push(name);
            },
        });

        const answer = await api.heartbeat({ deviceId: 'd', roundId: ROUND });
        assert.equal(answer.kind, 'ok');
        assert.equal(answer.data.stateHash, 'abc');
        assert.deepEqual(samples, [{ t0: 1000, t1: 1040, w0: START, w1: START + 40, serverNowMs: START + 5_000 }]);

        const sent = requests[0];
        assert.equal(sent.url, '/api/compete/T/heartbeat');
        assert.equal(sent.init.method, 'POST');
        assert.equal(sent.init.credentials, 'omit', 'the token is the only credential');
        assert.equal(sent.init.cache, 'no-store');
        assert.equal(sent.init.redirect, 'manual');
        assert.equal(sent.init.headers['Content-Type'], 'application/json');
        assert.equal(sent.init.headers['X-CSRF-Token'], undefined);
        assert.deepEqual(JSON.parse(sent.init.body), { deviceId: 'd', roundId: ROUND });

        await api.state();
        assert.equal(requests[1].init.method, 'GET');
        assert.equal(requests[1].init.credentials, 'omit');
        assert.equal(requests[1].init.body, undefined);

        await api.events({ deviceId: 'd', events: [] });
        await api.media({ deviceId: 'd', kind: 'periodic' });
        assert.deepEqual(requests.map((request) => request.url), ['/api/compete/T/heartbeat', '/api/compete/T/state', '/api/compete/T/events', '/api/compete/T/media']);
        assert.equal(samples.length, 4);
        // The page takes the light requests' samples only (compete_controller.js) - each comes with its request's name
        assert.deepEqual(names, ['heartbeat', 'state', 'events', 'media']);
    },

    async 'several devices on one link: the device that claimed last holds it; an answer older than this device\'s own claim never makes it give way'() {
        const verdict = (input) => takeoverVerdict({ deviceId: 'phone-b', ready: true, takenOver: false, claim: null, beatSentAt: START, ...input });

        // Nobody else, or this device itself
        assert.deepEqual(verdict({ activeDevice: null }), { otherDeviceActive: false, takenOver: false, recheckAt: null });
        assert.deepEqual(verdict({ activeDevice: 'phone-b' }), { otherDeviceActive: false, takenOver: false, recheckAt: null });
        // Still setting up: the checklist only says the link is in use elsewhere
        assert.deepEqual(verdict({ activeDevice: 'phone-a', ready: false }), { otherDeviceActive: true, takenOver: false, recheckAt: null });
        // Ready, no claim on this page (a reload): another device holds it - give way
        assert.deepEqual(verdict({ activeDevice: 'phone-a' }), { otherDeviceActive: true, takenOver: true, recheckAt: null });
        // This device's claim is not stored yet: the answer says nothing about it
        assert.deepEqual(verdict({ activeDevice: 'phone-a', claim: { pending: true, ackedAt: null } }), { otherDeviceActive: true, takenOver: false, recheckAt: null });
        // Stored, but the heartbeat was sent before the grace ended: set aside, asked again when it ends
        const claim = { pending: false, ackedAt: START };
        assert.deepEqual(verdict({ activeDevice: 'phone-a', claim, beatSentAt: START + TAKEOVER_GRACE_MS - 1 }), { otherDeviceActive: true, takenOver: false, recheckAt: START + TAKEOVER_GRACE_MS });
        // Sent after it: another device took the link since - give way
        assert.deepEqual(verdict({ activeDevice: 'phone-a', claim, beatSentAt: START + TAKEOVER_GRACE_MS }), { otherDeviceActive: true, takenOver: true, recheckAt: null });
        // Given way, it stays so - only its own claim takes the link back, never an answer
        assert.deepEqual(verdict({ activeDevice: 'phone-b', takenOver: true }), { otherDeviceActive: false, takenOver: true, recheckAt: null });
        assert.deepEqual(verdict({ activeDevice: null, takenOver: true }), { otherDeviceActive: false, takenOver: true, recheckAt: null });
    },

    async 'take-back: the device that lost the link stops within 20 s - whenever its heartbeat comes and however recently it claimed'() {
        let worst = 0;

        for (const takeBackAfterMs of [1_000, 2_500, 3_500, 5_000, 10_000, 20_000, 45_000]) {
            for (let phaseMs = 100; phaseMs < HEARTBEAT_MS; phaseMs += 700) {
                // phone-a got ready first, phone-b took the link at 0, phone-a takes it back
                const devices = simulateDevices({
                    devices: [{ id: 'phone-a', phaseMs: (phaseMs * 7) % HEARTBEAT_MS }, { id: 'phone-b', phaseMs }],
                    claims: [{ device: 'phone-a', atMs: -60_000 }, { device: 'phone-b', atMs: 0 }, { device: 'phone-a', atMs: takeBackAfterMs }],
                    untilMs: takeBackAfterMs + 60_000,
                });
                const storedAt = takeBackAfterMs + 300;
                const gaveWay = devices['phone-b'].gaveWayAt.filter((at) => at >= storedAt);

                assert.equal(gaveWay.length, 1, `phone-b gives way once (take back after ${takeBackAfterMs} ms, phase ${phaseMs} ms)`);
                assert.ok(gaveWay[0] - storedAt <= 20_000, `phone-b gave way ${gaveWay[0] - storedAt} ms after the take-back was stored`);
                assert.equal(devices['phone-b'].takenOver, true);
                assert.equal(devices['phone-a'].takenOver, false, 'phone-a records');
                worst = Math.max(worst, gaveWay[0] - storedAt);
            }
        }

        // The heartbeat's 15 s and its round trip - no 30-s grace on top any more
        assert.ok(worst <= HEARTBEAT_MS + 500, `worst ${worst} ms`);
    },

    async 'two devices fighting over the link never flap: each gives way only to a newer claim, and once'() {
        const devices = simulateDevices({
            devices: [{ id: 'phone-a', phaseMs: 4_000 }, { id: 'laptop', phaseMs: 11_000 }],
            // Taps on both, a second apart, then quiet
            claims: [
                { device: 'phone-a', atMs: 0 },
                { device: 'laptop', atMs: 1_000 },
                { device: 'phone-a', atMs: 2_000 },
                { device: 'laptop', atMs: 2_600 },
                { device: 'phone-a', atMs: 4_200 },
            ],
            untilMs: 120_000,
        });

        // The last claim wins; the other gives way after it - once, and only to it
        assert.equal(devices['phone-a'].takenOver, false);
        assert.equal(devices.laptop.takenOver, true);
        assert.deepEqual(devices['phone-a'].gaveWayAt.filter((at) => at > 4_200), [], 'the last claimer never gives way after its claim');
        const laptopAfter = devices.laptop.gaveWayAt.filter((at) => at > 4_200 + 300);
        assert.equal(laptopAfter.length, 1);
        assert.ok(laptopAfter[0] - 4_500 <= 20_000);
    },

    async 'the panels\' reads never move the connection line - a dead link still does'() {
        const offline = { kind: 'offline' };
        const failed = { kind: 'server', status: 503, data: null };
        const dead = { kind: 'forbidden', status: 403, data: { error: 'unknown_link' } };

        for (const name of ['people', 'board', 'messages', 'sendMessage']) {
            assert.equal(countsForConnection(name, offline), false, name);
            assert.equal(countsForConnection(name, failed), false, name);
            assert.equal(countsForConnection(name, dead), true, `${name}: a dead link`);
        }

        assert.equal(countsForConnection('connect', dead), false);

        for (const name of ['state', 'heartbeat', 'events', 'media']) {
            assert.equal(countsForConnection(name, offline), true, name);
        }
    },

    async 'the status line: "Offline" only when the network is down - a refusal or a server error is a connection problem, retried'() {
        assert.equal(connectionStatus({ online: false }), 'offline', 'the browser says so');
        assert.equal(connectionStatus({ online: true, noAnswers: 2 }), 'offline', 'no answer twice in a row');
        assert.equal(connectionStatus({ online: true, noAnswers: 1 }), 'online', 'one is a hiccup');
        assert.equal(connectionStatus({ online: true, failedAnswers: 2 }), 'problem');
        assert.equal(connectionStatus({ online: true, failedAnswers: 1 }), 'online');
        assert.equal(connectionStatus({ online: true }), 'online');

        const now = START;
        // 429 rate_limited, 503 retry, a 500 page, a ban page: the server answered - a problem, not offline
        assert.equal(answerReach(readCompeteAnswer(response(429, null, { headers: { 'Retry-After': '30' } }), { error: 'rate_limited' }, now)), 'failed');
        assert.equal(answerReach(readCompeteAnswer(response(503, null), { error: 'retry' }, now)), 'failed');
        assert.equal(answerReach(readCompeteAnswer(response(500, null, { contentType: 'text/html' }), null, now)), 'failed');
        assert.equal(answerReach(readCompeteAnswer(response(403, null, { contentType: 'text/html' }), null, now)), 'failed');
        // No answer, or not ours (a captive portal): offline
        assert.equal(answerReach(readCompeteAnswer(null, null, now)), 'none');
        assert.equal(answerReach(readCompeteAnswer(response(200, null, { contentType: 'text/html' }), null, now)), 'none');
        assert.equal(answerReach(undefined), 'none');
        // Our answers, refusals of ours included: connected
        assert.equal(answerReach(readCompeteAnswer(response(200, { serverNowMs: 1 }), { serverNowMs: 1 }, now)), 'ok');
        assert.equal(answerReach(readCompeteAnswer(response(404, null), { error: 'unknown_link' }, now)), 'ok');
        assert.equal(answerReach(readCompeteAnswer(response(403, null), { error: 'forbidden' }, now)), 'ok');
    },

    async 'the API\'s answers: ok, our refusals, busy, failing, a portal page, offline - and a dead link'() {
        const now = START;

        assert.equal(readCompeteAnswer(response(200, { serverNowMs: 1 }), { serverNowMs: 1 }, now).kind, 'ok');
        assert.deepEqual(readCompeteAnswer(response(404, null), { error: 'unknown_link', serverNowMs: 1 }, now), { kind: 'client', status: 404, data: { error: 'unknown_link', serverNowMs: 1 } });
        assert.equal(readCompeteAnswer(response(403, null), { error: 'forbidden' }, now).kind, 'forbidden');
        assert.deepEqual(readCompeteAnswer(response(429, null, { headers: { 'Retry-After': '30' } }), { error: 'rate_limited' }, now), { kind: 'server', status: 429, retryAfter: 30_000, busy: true });
        assert.deepEqual(readCompeteAnswer(response(403, null, { contentType: 'text/html' }), null, now), { kind: 'server', status: 403, retryAfter: null, busy: true }, 'a ban page, not our JSON');
        assert.deepEqual(readCompeteAnswer(response(503, null), null, now), { kind: 'server', status: 503, retryAfter: null, busy: false });
        assert.deepEqual(readCompeteAnswer(response(200, null, { contentType: 'text/html' }), null, now), { kind: 'auth', status: 200 }, 'a captive portal');
        assert.deepEqual(readCompeteAnswer(response(302, null), null, now), { kind: 'auth', status: 302 });
        assert.deepEqual(readCompeteAnswer({ type: 'opaqueredirect', status: 0, ok: false, headers: { get: () => null } }, null, now), { kind: 'auth', status: 0 });
        assert.deepEqual(readCompeteAnswer(null, null, now), { kind: 'offline' });

        assert.equal(isDeadLink({ kind: 'client', status: 404, data: { error: 'unknown_link' } }), true);
        assert.equal(isDeadLink({ kind: 'client', status: 409, data: { error: 'round_not_online' } }), false);
        assert.equal(isDeadLink({ kind: 'offline' }), false);

        // A request that throws, or never answers before the timeout: offline - and no sample
        const timers = [];
        const samples = [];
        const answers = [];
        const api = createCompeteApi({
            urls: { state: '/s', heartbeat: '/h', events: '/e', media: '/m' },
            fetch: (url, init) => new Promise((resolve, reject) => {
                init.signal?.addEventListener('abort', () => reject(new Error('aborted')));
            }),
            now: () => 0,
            wallNow: () => START,
            onSample: (sample) => samples.push(sample),
            onAnswer: (name, answer) => answers.push([name, answer.kind]),
            timeoutMs: 15_000,
            schedule: (task, ms) => {
                timers.push({ task, ms });

                return timers.length;
            },
            cancel: () => {},
        });
        const pending = api.state();
        assert.equal(timers[0].ms, 15_000);
        timers[0].task();
        assert.deepEqual(await pending, { kind: 'offline' });
        assert.deepEqual(answers, [['state', 'offline']]);
        assert.deepEqual(samples, []);

        const thrown = createCompeteApi({ urls: { state: '/s' }, fetch: async () => { throw new TypeError('Load failed'); } });
        assert.deepEqual(await thrown.state(), { kind: 'offline' });

        // An error answer carries serverNowMs too: still a clock sample
        const errorSamples = [];
        const refused = createCompeteApi({
            urls: { events: '/e' },
            fetch: async () => response(400, { error: 'invalid_json', serverNowMs: START }),
            now: () => 5,
            wallNow: () => START,
            onSample: (sample) => errorSamples.push(sample.serverNowMs),
        });
        assert.equal((await refused.events({})).kind, 'client');
        assert.deepEqual(errorSamples, [START]);
    },

    async 'connect to the profile: the visitor\'s own cookies, the stateless CSRF token, confirm for an organiser'() {
        const requests = [];
        const api = createCompeteApi({
            urls: { state: '/s', connect: '/en/compete/T/connect' },
            fetch: async (url, init) => {
                requests.push({ url, init });

                return response(200, { status: 'connected' });
            },
        });

        const answer = await api.connect({ csrfToken: 'csrf-token', confirm: true });
        assert.deepEqual(answer, { kind: 'ok', status: 200, data: { status: 'connected' } });

        const { url, init } = requests[0];
        assert.equal(url, '/en/compete/T/connect');
        assert.equal(init.method, 'POST');
        assert.equal(init.credentials, 'same-origin');
        assert.equal(init.redirect, 'manual');
        assert.equal(init.headers['X-CSRF-Token'], 'csrf-token');
        assert.equal(init.body.get('_token'), 'csrf-token');
        assert.equal(init.body.get('confirm'), '1');

        await api.connect({ csrfToken: 'csrf-token' });
        assert.equal(requests[1].init.body.get('confirm'), null, 'no confirm for the automatic connect');

        // No connect route (yet): nothing is sent
        const without = createCompeteApi({ urls: { state: '/s' }, fetch: async () => { throw new Error('must not be called'); } });
        assert.deepEqual(await without.connect({ csrfToken: 'x' }), { kind: 'offline' });
    },
    async 'the puzzle at GO: nothing with several puzzles, the hatched placeholder while hidden, the puzzle once public (join-link.md §3.5)'() {
        // Several puzzles, none, or an older server: no card
        assert.deepEqual(puzzleCard(state()), { kind: 'none' });
        assert.deepEqual(puzzleCard(state({ round: { puzzle: null, puzzleReveal: null } })), { kind: 'none' });
        assert.deepEqual(puzzleCard({ ...state(), round: null }), { kind: 'none' });

        // Hidden entirely: when it comes out and its piece count (the one thing the server gives), nothing else
        assert.deepEqual(puzzleCard(state({ round: { puzzle: null, puzzleReveal: { held: 'name', atMs: null, atGo: true } } })), { kind: 'secret', pieces: null, reveal: { when: 'go', atMs: null } });
        assert.deepEqual(puzzleCard(state({ round: { puzzle: null, puzzleReveal: { held: 'name', atMs: START + 5 * MINUTE, atGo: false, pieces: 500 } } })), { kind: 'secret', pieces: 500, reveal: { when: 'at', atMs: START + 5 * MINUTE } });
        assert.deepEqual(puzzleCard(state({ round: { puzzle: null, puzzleReveal: { held: 'name', atMs: null, atGo: false, pieces: 0 } } })), { kind: 'secret', pieces: null, reveal: { when: 'later', atMs: null } });
        assert.equal(puzzleCard(state({ round: { puzzle: null, puzzleReveal: { held: 'name', atMs: null, atGo: true, pieces: '500' } } })).pieces, null, 'a count only');

        // The one wording (puzzleCardLines): "Secret puzzle", "500 pieces · Revealed at GO" - no brand, no stand-in for it
        const t = (key, params = {}) => ({ puzzle_secret: 'Secret puzzle', puzzle_pieces: `${params.count} pieces`, puzzle_reveal_go: 'Revealed at GO', puzzle_reveal_at: `Revealed at ${params.time}`, puzzle_reveal_later: 'Revealed by the host', puzzle_picture_go: 'Picture at GO', puzzle_picture_at: `Picture at ${params.time}`, puzzle_picture_later: 'Picture revealed by the host' })[key];
        const time = (atMs) => `t${atMs}`;
        const lines = (round, startedAtMs = null) => puzzleCardLines(puzzleCard(state({ round })), { t, time, startedAtMs });
        assert.deepEqual(lines({ puzzle: null, puzzleReveal: { held: 'name', atMs: null, atGo: true, pieces: 500 } }), { name: 'Secret puzzle', meta: '500 pieces · Revealed at GO', placeholder: true, imageUrl: null });
        assert.deepEqual(lines({ puzzle: null, puzzleReveal: { held: 'name', atMs: 90, atGo: false, pieces: null } }), { name: 'Secret puzzle', meta: 'Revealed at t90', placeholder: true, imageUrl: null });
        assert.equal(lines({ puzzle: null, puzzleReveal: { held: 'name', atMs: 90, atGo: false, pieces: 500 } }, 90).meta, '500 pieces · Revealed at GO', 'a moment that is the start');
        assert.equal(lines({ puzzle: null, puzzleReveal: { held: 'name', atMs: null, atGo: false, pieces: 500 } }).meta, '500 pieces · Revealed by the host');
        assert.equal(lines({ puzzle: null, puzzleReveal: null }), null);

        const puzzle = { name: 'Starry Night', brand: 'Ravensburger', pieces: 1000, imageUrl: 'https://img.example/preset:puzzle_medium/plain/puzzles/x.jpg' };

        // Public: name, brand, pieces and the picture
        assert.deepEqual(puzzleCard(state({ round: { puzzle, puzzleReveal: null } })), {
            kind: 'puzzle', name: 'Starry Night', brand: 'Ravensburger', pieces: 1000, imageUrl: puzzle.imageUrl, pictureHeld: false, reveal: null,
        });

        // Picture only: the name now, the picture at GO - never a picture while the state holds it back
        assert.deepEqual(puzzleCard(state({ round: { puzzle, puzzleReveal: { held: 'image', atMs: START, atGo: true } } })), {
            kind: 'puzzle', name: 'Starry Night', brand: 'Ravensburger', pieces: 1000, imageUrl: null, pictureHeld: true, reveal: { when: 'go', atMs: START },
        });

        // Only a picture the page may load; a blank name is no puzzle
        assert.equal(puzzleCard(state({ round: { puzzle: { ...puzzle, imageUrl: 'javascript:alert(1)' }, puzzleReveal: null } })).imageUrl, null);
        assert.equal(puzzleCard(state({ round: { puzzle: { ...puzzle, imageUrl: '//evil.example/x.jpg' }, puzzleReveal: null } })).imageUrl, null);
        assert.equal(puzzleCard(state({ round: { puzzle: { ...puzzle, brand: null, pieces: 0 }, puzzleReveal: null } })).pieces, null);
        assert.deepEqual(puzzleCard(state({ round: { puzzle: { ...puzzle, name: ' ' }, puzzleReveal: null } })), { kind: 'none' });

        // Public and picture-only lines: brand, pieces and when the picture comes; a picture only once it is out
        assert.deepEqual(lines({ puzzle, puzzleReveal: null }), { name: 'Starry Night', meta: 'Ravensburger · 1000 pieces', placeholder: false, imageUrl: puzzle.imageUrl });
        assert.deepEqual(lines({ puzzle, puzzleReveal: { held: 'image', atMs: START, atGo: true, pieces: 1000 } }), { name: 'Starry Night', meta: 'Ravensburger · 1000 pieces · Picture at GO', placeholder: true, imageUrl: null });
        assert.equal(puzzleCard(state({ round: { puzzle, puzzleReveal: { held: 'image', atMs: null, atGo: false, pieces: 1 } } })).pieces, 1000, 'picture only: the puzzle\'s own count');

        // The one painter (paintPuzzleCard): the placeholder stays under the picture until it has loaded, a picture that
        // fails leaves the placeholder (never an empty box), the same URL again changes nothing (no blink on a repaint)
        const element = () => {
            const classes = new Set();
            const attributes = new Map();
            return {
                hidden: true, textContent: '', src: '', complete: false, naturalWidth: 0, onload: null, onerror: null,
                classList: { add: (name) => classes.add(name), remove: (name) => classes.delete(name), contains: (name) => classes.has(name) },
                getAttribute: (name) => attributes.get(name) ?? null,
                setAttribute: (name, value) => attributes.set(name, String(value)),
                removeAttribute: (name) => attributes.delete(name),
            };
        };
        const parts = { box: element(), image: element(), name: element(), meta: element() };
        const root = { ...element(), querySelector: (selector) => parts[/data-puzzle-card="(\w+)"/.exec(selector)[1]] ?? null };

        paintPuzzleCard(root, lines({ puzzle: null, puzzleReveal: { held: 'name', atMs: null, atGo: true, pieces: 500 } }));
        assert.deepEqual([root.hidden, parts.box.hidden, parts.image.hidden, parts.name.textContent, parts.meta.textContent], [false, false, true, 'Secret puzzle', '500 pieces · Revealed at GO']);

        paintPuzzleCard(root, lines({ puzzle, puzzleReveal: null }));
        assert.deepEqual([parts.box.hidden, parts.image.hidden, parts.image.src, parts.image.classList.contains('is-loaded')], [false, false, puzzle.imageUrl, false], 'loading: the placeholder shows through');
        parts.image.onload();
        assert.equal(parts.image.classList.contains('is-loaded'), true);
        paintPuzzleCard(root, lines({ puzzle, puzzleReveal: null }));
        assert.equal(parts.image.classList.contains('is-loaded'), true, 'a repaint keeps the picture');

        paintPuzzleCard(root, lines({ puzzle: { ...puzzle, imageUrl: 'https://img.example/broken.jpg' }, puzzleReveal: null }));
        parts.image.onerror();
        assert.deepEqual([parts.box.hidden, parts.image.hidden], [false, true], 'a broken picture: the placeholder, never an empty box');

        paintPuzzleCard(root, lines({ puzzle: { ...puzzle, imageUrl: null }, puzzleReveal: null }));
        assert.deepEqual([parts.box.hidden, parts.image.hidden], [true, true], 'no picture: text only');

        paintPuzzleCard(root, null);
        assert.equal(root.hidden, true);
    },

    async 'the puzzle at GO: the page fetches its state at the reveal - the push, the heartbeat\'s hash, the known moment (join-link.md §3.5)'() {
        const hidden = state({ round: { stateHash: 'h-held', settingsHash: 's', puzzle: null, puzzleReveal: { held: 'name', atMs: null, atGo: true } } });

        // The reveal push of this round: always fetched - it carries no puzzle
        assert.equal(needsStateFetch(hidden, { type: PUZZLE_MESSAGE, roundId: ROUND }), true);
        assert.equal(needsStateFetch(hidden, { type: PUZZLE_MESSAGE, roundId: ROUND.toUpperCase() }), true);
        // Another message type on the topic says nothing about the puzzle
        assert.equal(needsStateFetch(hidden, { type: SETTINGS_MESSAGE, roundId: ROUND, settingsHash: 's' }), false);
        assert.equal(needsStateFetch(hidden, { type: 'official_results.refresh', roundId: ROUND }), false);

        // A missed push: the heartbeat names the hash of what is visible now - another one once the puzzle came out
        assert.equal(needsStateFetch(hidden, { stateHash: 'h-held', settingsHash: 's', roundId: ROUND }), false);
        assert.equal(needsStateFetch(hidden, { stateHash: 'h-clock', settingsHash: 's', roundId: ROUND }), true);

        // A scheduled reveal comes with no write and no push: the page checks 1 s after its moment, before the start too
        const scheduled = state({ round: { puzzle: null, puzzleReveal: { held: 'name', atMs: START - 5 * MINUTE, atGo: false } } });
        assert.equal(nextStateCheckAt(scheduled, START - 10 * MINUTE), START - 5 * MINUTE + CHECK_AFTER_MS);
        assert.equal(nextStateCheckAt(scheduled, START - 4 * MINUTE), null, 'the moment passed - nothing else coming without a start');

        // The reveal at the start: the start's checks already cover it - and a stopwatch push keeps the reveal
        const started = adoptRoundClock(hidden, { roundId: ROUND, status: 'scheduled', startedAtMs: START, stoppedAtMs: null, minutesLimit: 60, asOfMs: START - 10_000, stateHash: 'h-clock' });
        assert.equal(nextStateCheckAt(started, START - 5_000), START - 2_000);
        assert.equal(nextStateCheckAt(started, START), START + CHECK_AFTER_MS);
        assert.deepEqual(started.round.puzzleReveal, hidden.round.puzzleReveal, 'a clock push never touches the puzzle');
        // ... nor the held hash: after the reveal the heartbeat names the clock's own one - another than the held one
        assert.equal(started.round.stateHash, 'h-held');
        assert.equal(needsStateFetch(started, { stateHash: 'h-clock', settingsHash: 's', roundId: ROUND }), true);
        // A puzzle shown: its hash carries the shown puzzle, so a push keeps it too - a swapped puzzle still reaches the phone
        const shown = adoptRoundClock(state({ round: { stateHash: 'h-shown', puzzle: { name: 'Sunset', brand: null, pieces: 500, imageUrl: null }, puzzleReveal: null } }), { roundId: ROUND, status: 'running', startedAtMs: START, stoppedAtMs: null, minutesLimit: 60, asOfMs: START, stateHash: 'h-clock' });
        assert.equal(shown.round.stateHash, 'h-shown');
        assert.equal(needsStateFetch(shown, { stateHash: 'h-swapped', settingsHash: 's', roundId: ROUND }), true);
        // Nothing shown, nothing held back: the push's hash is taken, as always
        const plain = adoptRoundClock(state({ round: { stateHash: 'h-old', puzzle: null, puzzleReveal: null } }), { roundId: ROUND, status: 'running', startedAtMs: START, stoppedAtMs: null, minutesLimit: 60, asOfMs: START, stateHash: 'h-clock' });
        assert.equal(plain.round.stateHash, 'h-clock');

        // A round that ended checks nothing more for its puzzle
        const ended = state({ startedAtMs: START, stoppedAtMs: START + MINUTE, round: { puzzle: null, puzzleReveal: { held: 'name', atMs: START + 5 * MINUTE, atGo: false } } });
        assert.equal(nextStateCheckAt(ended, START + 2 * MINUTE), null);
    },
};

// The simple timer and automatic confirmation (docs/features/online-competitions/join-link.md §3.1, §3.2)
Object.assign(scenarios, {
    async 'the simple timer: the camera mode comes from the state, a round without the key is a camera round'() {
        assert.equal(cameraModeOf(state()), CAMERA_REQUIRED, 'no camera key = camera round, as before');
        assert.equal(cameraModeOf(state({ round: { settings: { camera: 'required' } } })), CAMERA_REQUIRED);
        assert.equal(cameraModeOf(state({ round: { settings: { camera: 'none' } } })), CAMERA_NONE);
        assert.equal(cameraModeOf(state({ round: { settings: { camera: 'something new' } } })), CAMERA_REQUIRED);
        assert.equal(cameraModeOf(null), CAMERA_REQUIRED);
    },

    async 'get ready says who can watch the camera: what is true for the round shown, never more'() {
        const settings = (values) => state({ round: { settings: { video: true, seeEachOther: true, ...values } } });
        assert.equal(cameraWatchers(settings({})), 'not_puzzling', 'no camera key = a camera round');
        assert.equal(cameraWatchers(settings({ camera: 'required', autoConfirm: true })), 'not_puzzling');
        assert.equal(cameraWatchers(settings({ callsWhilePuzzling: 'second_screen' })), 'always');
        assert.equal(cameraWatchers(settings({ callsWhilePuzzling: 'everywhere' })), 'always');
        assert.equal(cameraWatchers(settings({ seeEachOther: false })), 'hosts');
        assert.equal(cameraWatchers(settings({ seeEachOther: false, callsWhilePuzzling: 'second_screen' })), 'hosts');
        assert.equal(cameraWatchers(settings({ video: false })), null);
        assert.equal(cameraWatchers(settings({ camera: 'none' })), null, 'the simple timer films nothing');
        assert.equal(cameraWatchers({ round: null }), null);
        assert.equal(cameraWatchers(null), null);
    },

    async 'the simple timer: ready needs the synced clock only, the camera round still needs both'() {
        const noCamera = { status: 'idle' };

        assert.deepEqual(readiness(noCamera, { synced: true }, CAMERA_NONE), { cameraOk: false, clockOk: true, canBeReady: true });
        assert.deepEqual(readiness(noCamera, { synced: false }, CAMERA_NONE), { cameraOk: false, clockOk: false, canBeReady: false });
        assert.deepEqual(readiness(null, null, CAMERA_NONE).canBeReady, false);
        // The camera round, explicitly and by default - unchanged
        assert.equal(readiness(noCamera, { synced: true }, CAMERA_REQUIRED).canBeReady, false);
        assert.equal(readiness(noCamera, { synced: true }).canBeReady, false);
        assert.equal(readiness({ status: 'live' }, { synced: true }, CAMERA_REQUIRED).canBeReady, true);
    },

    async 'the simple timer: its welcome intro is remembered apart from the photo consent'() {
        const storage = memoryStorage();

        assert.equal(loadIntroSeen(storage, PARTICIPANT), false);
        saveIntroSeen(storage, PARTICIPANT, START);
        assert.equal(loadIntroSeen(storage, PARTICIPANT), true);
        assert.equal(loadConsent(storage, PARTICIPANT), false, 'reading the intro is no photo consent');
        assert.equal(loadIntroSeen(storage, 'another participant'), false);

        saveConsent(storage, 'consenting', START);
        assert.equal(loadIntroSeen(storage, 'consenting'), false, 'the photo consent does not skip the intro');
    },

    async 'the simple timer: the same screens as the camera round - welcome until the intro, then the checklist'() {
        const timer = state({ round: { settings: { camera: 'none', autoConfirm: true } } });

        assert.equal(screenAt(timer, START - 3_600_000, { consent: false, ready: false }), 'welcome');
        assert.equal(screenAt(timer, START - 3_600_000, { consent: true, ready: false }), 'checklist');
    },

    async 'automatic confirmation: the finished screen says recorded once the server recorded it'() {
        assert.equal(autoConfirmOf(state()), false, 'no key = the organiser reviews, as before');
        assert.equal(autoConfirmOf(state({ round: { settings: { autoConfirm: true } } })), true);
        assert.equal(autoConfirmOf(state({ round: { settings: { autoConfirm: 'yes' } } })), false);

        const caption = (more = {}) => finishCaption({ autoConfirm: true, undoLeft: 0, waiting: false, settled: false, ageMs: 15_000, ...more });

        assert.equal(caption({ autoConfirm: false, undoLeft: 5_000 }), 'verifying');
        assert.equal(caption({ autoConfirm: false, waiting: true, settled: true }), 'verifying', 'a reviewed round says what it always said');
        assert.equal(caption({ undoLeft: UNDO_WINDOW_MS, settled: true }), 'undo');
        assert.equal(caption({ undoLeft: 1, waiting: true }), 'undo', 'the undo first');
        assert.equal(caption(), 'saved', 'nothing final before the server recorded it');
        assert.equal(caption({ ageMs: CONFIRM_LONG_MS - 1 }), 'saved');
        assert.equal(caption({ waiting: true }), 'waiting');
        assert.equal(caption({ settled: true }), 'recorded');
        assert.equal(caption({ settled: true, waiting: true }), 'recorded', 'decided meanwhile');
        assert.equal(caption({ ageMs: CONFIRM_LONG_MS }), 'verifying', 'it should have come by itself: a person looks');
        assert.equal(caption({ ageMs: Infinity }), 'verifying', 'nothing reported here');
    },

    async 'a person decided the result: final on every screen, no Keep puzzling, no pieces question'() {
        const decided = (decidedByPerson, more = {}) => state({ startedAtMs: START, round: { status: 'running', settings: { autoConfirm: true } }, entry: { decidedByPerson, ...more } });
        const running = START + 120_000;

        assert.equal(personDecision(state()), null);
        assert.equal(personDecision(decided({ seconds: 754 })).seconds, 754);
        assert.equal(personDecision(decided({ piecesPlaced: 412 })).piecesPlaced, 412);
        assert.equal(personDecision(decided({ didNotStart: true })).didNotStart, true);
        assert.equal(personDecision(decided(null)), null);
        assert.equal(personDecision(decided({ seconds: 'x' })), null, 'nothing readable: nothing decided');

        // The result screen - also when it came while they were still on the Finished button
        assert.equal(screenAt(decided({ seconds: 754 }), running, { finishes: [] }), 'finished');
        assert.equal(screenAt(state({ startedAtMs: START, round: { status: 'running' } }), running), 'running', 'nothing decided: the round goes on');
        // Time up: no pieces question over a person's result
        const ended = (entry) => state({ startedAtMs: START, stoppedAtMs: START + 3_600_000, round: { status: 'ended' }, entry });
        assert.equal(screenAt(ended({}), START + 3_700_000), 'timeup');
        assert.equal(screenAt(ended({ decidedByPerson: { piecesPlaced: 412 } }), START + 3_700_000), 'after');

        // What it says: the person's word first - before the undo, the wait, the review's "being verified"
        const caption = (more = {}) => finishCaption({ decided: true, autoConfirm: true, undoLeft: 0, waiting: false, settled: false, ageMs: 15_000, ...more });
        assert.equal(caption(), 'decided');
        assert.equal(caption({ undoLeft: 5_000, waiting: true }), 'decided', 'a tap that came after it changes nothing');
        assert.equal(caption({ autoConfirm: false }), 'decided', 'a round the organiser reviews too');
        assert.equal(caption({ ageMs: CONFIRM_LONG_MS }), 'decided', 'never "being verified" for good');
        assert.equal(caption({ decided: false }), 'saved');
    },

    async 'a host removed the recorded result: no "recorded", no "being verified" - the page says there is none'() {
        const finish = { eventId: 'tap-1', momentMs: START + 113_000 };
        const confirmed = { review: 'confirmed', confirmedMomentMs: finish.momentMs, finish: { eventId: 'tap-1' } };
        const recorded = state({ round: { settings: { autoConfirm: true } }, entry: confirmed });
        const removed = state({ round: { settings: { autoConfirm: true } }, entry: { ...confirmed, noResult: true } });

        assert.equal(resultSettled(recorded, null), true);
        assert.equal(resultRemoved(recorded, finish), false);
        assert.equal(resultSettled(removed, null), false);
        assert.equal(resultRemoved(removed, finish), true);
        assert.equal(resultRemoved(removed, { eventId: 'tap-2', momentMs: START + 200_000 }), false, 'a newer Done: the state says nothing of it yet');
        assert.equal(resultRemoved({ ...removed, entry: { ...removed.entry, decidedByPerson: { seconds: 160 } } }, finish), false, 'a person\'s result');
        assert.equal(resultRemoved(state({ entry: { review: 'confirmed', noResult: true } }), null), true, 'the pieces at the time-up');

        const caption = (more = {}) => finishCaption({ removed: true, autoConfirm: true, undoLeft: 0, waiting: false, settled: false, ageMs: 15_000, ...more });
        assert.equal(caption(), 'no_result');
        assert.equal(caption({ ageMs: CONFIRM_LONG_MS }), 'no_result', 'published within the half minute: nothing is being verified');
        assert.equal(caption({ waiting: true }), 'no_result');
        assert.equal(caption({ autoConfirm: false }), 'no_result', 'a round the organiser reviews too');
        assert.equal(caption({ undoLeft: 5_000 }), 'undo', 'the undo first');
        assert.equal(caption({ decided: true }), 'decided');
        // Their own time is about to come back: pending, so it is saved until then - never "no result" in between
        assert.equal(caption({ removed: resultRemoved(state({ entry: { review: 'pending', finish: { eventId: 'tap-1' } } }), finish) }), 'saved');
    },

    async 'a Done made offline: the page says it waits for the organiser as soon as it can only arrive too late'() {
        const auto = state({ round: { settings: { autoConfirm: true } } });
        const finish = { eventId: 'tap-1', momentMs: START + 600_000 };
        const ask = (afterMs, more = {}) => waitsForHost({
            state: auto, finish, progress: emptyProgress(), isPending: () => true, serverNowMs: finish.momentMs + afterMs, ...more,
        });

        assert.equal(ask(LATE_MAX_MS), false, 'it may still come in time');
        assert.equal(ask(LATE_MAX_MS + 1), true);
        assert.equal(ask(LATE_MAX_MS + 1, { isPending: () => false }), false, 'it reached the server - the state says how');
        assert.equal(ask(LATE_MAX_MS + 1, { isPending: () => false, arrivedLate: 'tap-1' }), true, 'until the state is here');
        assert.equal(ask(LATE_MAX_MS + 1, { state: state() }), false, 'in a reviewed round the organiser confirms everything');

        // The server's word - about the finish shown only
        const held = { ...auto, entry: { ...auto.entry, waitsForHost: true, finish: { eventId: 'tap-1' } } };
        assert.equal(ask(0, { state: held, isPending: () => false }), true);
        assert.equal(ask(0, { state: held, isPending: () => false, finish: { eventId: 'tap-2', momentMs: START } }), false);

        // A state answered before the event was stored says nothing about it
        assert.equal(reportKnown(auto, 'tap-1'), false);
        assert.equal(reportKnown({ entry: { runTaps: [{ eventId: 'tap-1' }], reportedPieces: null } }, 'tap-1'), true);
        assert.equal(reportKnown({ entry: { runTaps: [], reportedPieces: 0 } }, 'pieces-1'), true);

        // The pieces at time-up too
        const progress = { ...emptyProgress(), pieces: { measure: 'left', pieces: 12, eventId: 'pieces-1', momentMs: START } };
        assert.equal(waitsForHost({ state: auto, finish: null, progress, isPending: (id) => id === 'pieces-1', serverNowMs: START + LATE_MAX_MS + 1 }), true);
        assert.deepEqual(resultReport(null, progress), { eventId: 'pieces-1', momentMs: START });
        assert.equal(resultReport(null, { pieces: { measure: 'left', pieces: 12 } }), null, 'pieces an older page kept');
    },

    async 'the pairing page and the compete page of one browser are the same device'() {
        const storage = memoryStorage();
        const had = globalThis.window;
        globalThis.window = { localStorage: storage };

        try {
            let made = 0;
            const id = () => deviceIdFrom(browserStorage() ?? memoryStorage(), () => `device-number-${made += 1}`);

            assert.equal(id(), 'device-number-1', 'the pairing page, opened first');
            assert.equal(id(), 'device-number-1', 'the compete page after it');
        } finally {
            globalThis.window = had;
        }
    },

    async 'a Done and the pieces made offline survive a reload with their own event and moment'() {
        const storage = memoryStorage();
        const progress = { ...emptyProgress(), finishes: [{ eventId: 'tap-1', momentMs: START + 1, undone: false, continued: false }], pieces: { measure: 'left', pieces: 12, eventId: 'pieces-1', momentMs: START + 2 } };
        saveProgress(storage, PARTICIPANT, 'round-1', progress, START);
        const loaded = loadProgress(storage, PARTICIPANT, 'round-1', START);

        assert.deepEqual([loaded.finishes[0].eventId, loaded.finishes[0].momentMs], ['tap-1', START + 1]);
        assert.deepEqual(loaded.pieces, progress.pieces);
    },
});

// ---- the page in the background (puzzler_away.js): a host with what the module reads, the clock by hand
function awayPage({ phone = true, nativeApp = false, camera = 'live', wanted = true, session = { type: 'auto' }, hold = {} } = {}) {
    let now = 0;
    const timers = new Map();
    let next = 1;
    const page = {
        beats: [],
        opens: [],
        videoAway: [],
        renders: 0,
        body: { deviceId: 'd', roundId: 'r', visible: true, camera: { ok: true }, screen: 'running' },
        beepsCalls: [],
        hidden: false,
    };
    const context = (state) => ({
        state,
        suspend() { this.state = 'suspended'; return Promise.resolve(); },
        resume() { this.state = 'running'; return Promise.resolve(); },
    });
    page.host = {
        heartbeatBody: () => page.body,
        api: { heartbeat: (body, options) => { page.beats.push({ body, options }); return Promise.resolve({ kind: 'ok' }); } },
        beeps: {
            context: context('running'),
            cancelCountdown: () => page.beepsCalls.push('cancel'),
            resume() { page.beepsCalls.push('resume'); if (this.context.state !== 'closed') { this.context.state = 'running'; } },
            scheduleCountdown: (startedAtMs, serverNowMs) => page.beepsCalls.push(['schedule', startedAtMs - serverNowMs]),
            isUnlocked() { return this.context !== null; },
            alarm: () => { page.beepsCalls.push('alarm'); return true; },
        },
        voiceContext: context('running'),
        videoPage: { pageAway: (hidden, awayMs, options) => page.videoAway.push(options === undefined ? [hidden, awayMs] : [hidden, awayMs, options]) },
        camera: { status: camera },
        cameraIsWanted: () => wanted,
        ensureCamera: (options) => page.opens.push(options),
        requestRender: () => { page.renders += 1; },
    };
    const setTimer = (task, ms) => { timers.set(next, { task, at: now + ms }); return next++; };
    const clearTimer = (id) => timers.delete(id);
    page.session = new AudioSessionHold({ audioSession: session }, { setTimer, clearTimer, ...hold });
    page.away = new PuzzlerAway({
        host: page.host,
        isHidden: () => page.hidden,
        nativeApp: () => nativeApp,
        isPhone: () => phone,
        now: () => now,
        setTimer,
        clearTimer,
        session: page.session,
    });
    page.audioSession = session;
    page.now = () => now;
    // The clock goes on, no timer fires (a frozen page)
    page.skip = (ms) => { now += ms; };
    page.hide = () => { page.hidden = true; page.away.hidden(); };
    page.show = (awayMs) => { page.hidden = false; now += awayMs; page.away.shown(awayMs); };
    page.pass = (ms) => {
        const until = now + ms;

        for (;;) {
            const due = [...timers].filter(([, { at }]) => at <= until).sort((a, b) => a[1].at - b[1].at)[0];

            if (due === undefined) {
                break;
            }

            timers.delete(due[0]);
            now = due[1].at;
            due[1].task();
        }

        now = until;
    };

    return page;
}

Object.assign(scenarios, {
    'the page hidden: one away beat at once - keepalive, `visible: false`, the very keys of a beat - also when pagehide follows; none without a beat'() {
        const page = awayPage();
        page.hide();
        assert.equal(page.beats.length, 1);
        assert.deepEqual(Object.keys(page.beats[0].body), Object.keys(page.body), 'the pinned key set, nothing new');
        assert.equal(page.beats[0].body.visible, false, 'pagehide may come while the page still says visible');
        assert.deepEqual(page.beats[0].options, { keepalive: true });
        // pagehide after visibilitychange: once per hiding
        page.away.hidden();
        assert.equal(page.beats.length, 1);
        page.show(5_000);
        page.hide();
        assert.equal(page.beats.length, 2, 'the next hiding beats again');

        const none = awayPage();
        none.body = null;
        none.hide();
        assert.equal(none.beats.length, 0, 'a preview, a dead link, no round: nothing');
        none.body = { visible: true };
        none.away.hidden();
        assert.equal(none.beats.length, 1, 'asked again at the next hiding moment (pagehide)');
    },

    async 'the page hidden: on a phone its microphones stop (the video page) and the lounge and the talk pause - a computer keeps both; shown again: the sound back without a tap'() {
        const phone = awayPage();
        phone.hide();
        assert.deepEqual(phone.videoAway, [[true, 0, { microphones: true }]]);
        assert.equal(phone.host.voiceContext.state, 'suspended', 'nothing from the pocket');
        assert.equal(phone.host.beeps.context.state, 'running', 'GO and time\'s up are still heard');
        phone.show(10_000);
        assert.deepEqual(phone.videoAway.at(-1), [false, 10_000]);
        assert.equal(phone.host.voiceContext.state, 'running', 'resumed by itself');

        const computer = awayPage({ phone: false });
        computer.hide();
        assert.equal(computer.host.voiceContext.state, 'running', 'behind another tab the voices play on');
        assert.deepEqual(computer.videoAway, [[true, 0, { microphones: false }]], 'and the microphone stays open, as hosts\' pages and calls');
        assert.equal(computer.beats.length, 1, 'the away beat on every platform');

        // WebKit interrupted both while hidden: both resume; a countdown on the clock that stood still is planned anew
        const ios = awayPage({ phone: false });
        ios.hide();
        ios.host.voiceContext.state = 'interrupted';
        ios.host.beeps.context.state = 'interrupted';
        ios.show(8_000);
        assert.equal(ios.host.voiceContext.state, 'running');
        assert.deepEqual(ios.beepsCalls, ['cancel', 'resume']);
        await new Promise((resolve) => setTimeout(resolve, 0));
        assert.ok(ios.renders >= 1, 'once the beeps\' context runs, the render plans the countdown again');

        // Never a countdown put on a context that stands still (it would beep late) - nor through the silent switch; one
        // stopped without the page hidden (a call, Siri) is asked to run again and the render after it plans the beeps
        const still = awayPage();
        still.host.beeps.context.state = 'interrupted';
        still.host.beeps.resume = () => still.beepsCalls.push('resume');
        let running = () => {};
        still.host.beeps.context.resume = () => new Promise((resolve) => { running = () => { still.host.beeps.context.state = 'running'; resolve(); }; });
        still.away.countdown(10_000, 6_000);
        still.away.countdown(10_000, 6_250);
        assert.deepEqual(still.beepsCalls, ['resume'], 'asked once, nothing scheduled');
        assert.equal(still.audioSession.type, 'auto');
        const rendersBefore = still.renders;
        running();
        await new Promise((resolve) => setTimeout(resolve, 0));
        assert.equal(still.renders, rendersBefore + 1, 'running again: the render plans the countdown');
        still.away.countdown(10_000, 6_500);
        assert.deepEqual(still.beepsCalls, ['resume', ['schedule', 3_500]]);
        assert.equal(still.audioSession.type, 'playback');

        // A voice context that never had its tap stays for the tap ("Tap here once")
        const fresh = awayPage({ phone: false });
        fresh.host.voiceContext.state = 'suspended';
        fresh.hide();
        fresh.show(3_000);
        assert.equal(fresh.host.voiceContext.state, 'suspended');

        // Away a long while: the video page is told so (its microphones wait for a tap) - in our apps too: a microphone
        // opening by itself in a pocket is worse than a tap
        const long = awayPage();
        long.hide();
        long.show(BACK_BY_ITSELF_MS + 1);
        assert.deepEqual(long.videoAway.at(-1), [false, Number.POSITIVE_INFINITY]);
        const app = awayPage({ nativeApp: true });
        app.hide();
        app.show(BACK_BY_ITSELF_MS + 1);
        assert.deepEqual(app.videoAway.at(-1), [false, Number.POSITIVE_INFINITY]);
    },

    'the camera back: still muted 2 s after the page shows = taken again (after a short while); no red banner meanwhile; after a long while only by a tap, the calm banner'() {
        const page = awayPage({ camera: 'muted' });
        page.hide();
        page.show(20_000);
        assert.equal(page.away.cameraBanner('muted'), 'wait', 'iOS mostly gives it back at once');
        // Not tried again yet (Android let it go, reopened after 600 ms) = nothing; tried and failed = red at once
        assert.equal(page.away.cameraBanner('ended'), 'wait', 'Android: no red flash before the reopen');
        assert.equal(page.away.cameraBanner('idle'), 'wait');
        for (const failed of ['denied', 'busy', 'unavailable']) {
            assert.equal(page.away.cameraBanner(failed), null, `${failed}: the reopen was tried and failed - red`);
        }
        assert.equal(page.away.camerasByItself(), true);
        page.pass(CAMERA_RECHECK_MS - 1);
        assert.deepEqual(page.opens, []);
        page.pass(1);
        assert.deepEqual(page.opens, [{ force: true }], 'taken again');
        assert.equal(page.away.cameraBanner('muted'), 'back', 'still held by iOS after the recheck: the calm "Tap to turn your camera back on"');
        for (const failed of ['denied', 'busy', 'ended', 'unavailable']) {
            assert.equal(page.away.cameraBanner(failed), null, `${failed}: the reopen failed (or still gone after the recheck) - the red camera alert as ever`);
        }
        page.away.cameraChanged('live');
        assert.equal(page.away.cameraBanner('muted'), null, 'live again: a later stop is the camera alarm as ever');

        // It came back by itself: nothing asked
        const itself = awayPage({ camera: 'muted' });
        itself.hide();
        itself.show(20_000);
        itself.host.camera.status = 'live';
        itself.pass(CAMERA_RECHECK_MS);
        assert.deepEqual(itself.opens, []);
        assert.equal(itself.away.cameraBanner('muted'), null);

        // A long while away (iOS would ask without a tap): never asked by itself, the banner asks for the tap
        const long = awayPage({ camera: 'muted' });
        long.hide();
        long.show(BACK_BY_ITSELF_MS + 1);
        assert.equal(long.away.camerasByItself(), false, 'not even an ended camera by itself');
        long.pass(CAMERA_RECHECK_MS);
        assert.deepEqual(long.opens, []);
        assert.equal(long.away.cameraBanner('muted'), 'back');
        assert.equal(long.away.cameraBanner('ended'), 'back');
        // The tap opens it: from then on as ever
        long.away.cameraChanged('opening');
        assert.equal(long.away.camerasByItself(), true);
        assert.equal(long.away.cameraBanner('opening'), null);

        // In our apps the camera comes back by itself whatever the while (nothing prompts there)
        const app = awayPage({ camera: 'muted', nativeApp: true });
        app.hide();
        app.show(5 * 60_000);
        app.pass(CAMERA_RECHECK_MS);
        assert.deepEqual(app.opens, [{ force: true }]);

        // Hidden again before the recheck, or no camera wanted: nothing
        const again = awayPage({ camera: 'muted' });
        again.hide();
        again.show(5_000);
        again.hide();
        again.pass(CAMERA_RECHECK_MS);
        assert.deepEqual(again.opens, []);
        const none = awayPage({ camera: 'muted', wanted: false });
        none.hide();
        none.show(5_000);
        none.pass(CAMERA_RECHECK_MS);
        assert.deepEqual(none.opens, []);
        assert.equal(none.away.cameraBanner('muted'), null);
    },

    'the silent switch: playback only from shortly before the 3 beeps until just after GO and for the time\'s-up alarm (play-and-record if a microphone is open then), the default the rest of the time; nothing where the browser has none'() {
        const session = { type: 'auto' };
        const hold = new AudioSessionHold({ audioSession: session });
        hold.microphoneOpen(true);
        assert.equal(session.type, 'auto', 'an open microphone alone changes nothing: the page follows the switch, mixes with music');
        hold.loudNow(true);
        assert.equal(session.type, 'play-and-record');
        hold.microphoneOpen(false);
        assert.equal(session.type, 'playback');
        hold.loudNow(false);
        assert.equal(session.type, 'auto', 'the default right after');
        hold.loudNow(true);
        hold.release();
        assert.equal(session.type, 'auto', 'the page goes: the default');

        // The countdown: nothing while GO is far, playback from LOUD_BEFORE_MS before the first beep, the default after GO
        const page = awayPage({ session: { type: 'auto' } });
        const go = 100_000;
        page.away.countdown(go, go - 9_000);
        assert.equal(page.audioSession.type, 'auto', '9 s before GO: still following the switch');
        page.away.countdown(go, go - COUNTDOWN_BEEPS_MS[0] - LOUD_BEFORE_MS);
        assert.equal(page.audioSession.type, 'playback', 'shortly before the first beep');
        page.pass(COUNTDOWN_BEEPS_MS[0] + LOUD_BEFORE_MS + 600 + LOUD_AFTER_MS - 1);
        assert.equal(page.audioSession.type, 'playback', 'GO itself is heard');
        page.pass(1);
        assert.equal(page.audioSession.type, 'auto', 'just after GO: the switch again, music mixes');
        // A countdown cancelled (the start moved) ends its window at once
        page.away.countdown(go + 60_000, go + 60_000 - 3_000);
        assert.equal(page.audioSession.type, 'playback');
        page.away.cancelCountdown();
        assert.equal(page.audioSession.type, 'auto');
        // Time's up: the alarm through the switch, a microphone open then = play-and-record, the default after
        page.session.microphoneOpen(true);
        assert.equal(page.away.alarm(), true);
        assert.equal(page.audioSession.type, 'play-and-record');
        page.pass(5_000);
        assert.equal(page.audioSession.type, 'auto');
        // A countdown cancelled while the alarm still sounds: the alarm keeps its window
        page.away.alarm();
        page.away.countdown(go + 200_000, go + 200_000 - 3_000);
        page.away.cancelCountdown();
        assert.equal(page.audioSession.type, 'play-and-record', 'the alarm\'s window runs on');
        page.pass(5_000);
        assert.equal(page.audioSession.type, 'auto');
        // Hidden after a window's end while its timer stood still (a frozen page): never `playback` in the background -
        // but a window still running is never cut
        page.session.microphoneOpen(false);
        page.away.alarm();
        page.hide();
        assert.equal(page.audioSession.type, 'playback', 'still sounding');
        page.show(1_000);
        page.skip(10_000);
        page.hide();
        assert.equal(page.audioSession.type, 'auto', 'its end passed: the default');
        page.show(1_000);
        // The beeps never unlocked here (or the Beeps switch off: no countdown asked) - nothing loud
        const silent = awayPage();
        silent.host.beeps.context = null;
        silent.away.countdown(go, go - 3_000);
        silent.away.alarm();
        assert.equal(silent.audioSession.type, 'auto');
        // The page goes in the middle of a window: the default
        const going = awayPage({ session: { type: 'ambient' } });
        going.away.alarm();
        assert.equal(going.audioSession.type, 'playback');
        going.away.close();
        assert.equal(going.audioSession.type, 'ambient', 'what the site had');

        const chrome = new AudioSessionHold({});
        chrome.loudNow(true);
        chrome.microphoneOpen(true);
        chrome.release();
        assert.equal(chrome.supported(), false);
        const refusing = new AudioSessionHold({ audioSession: { get type() { return 'auto'; }, set type(value) { throw new TypeError(value); } } });
        refusing.loudNow(true);
        refusing.release();
    },

    'a microphone closed: playback for a moment, then the default - whichever microphone it was, only after the last one'() {
        const page = awayPage();
        const { session, audioSession } = page;
        session.microphoneOpen(true);
        session.microphoneOpen(true, 'test');
        session.microphoneOpen(false);
        assert.equal(audioSession.type, 'auto', 'the other one still captures');
        session.microphoneOpen(false, 'test');
        assert.equal(audioSession.type, 'playback', 'out of the call\'s volume');
        page.pass(AFTER_MICROPHONE_MS - 1);
        assert.equal(audioSession.type, 'playback');
        page.pass(1);
        assert.equal(audioSession.type, 'auto', 'silent mode and the music as before');

        // Told again and again (every frame): nothing starts over
        session.microphoneOpen(false);
        assert.equal(audioSession.type, 'auto');

        // Opened again within the moment: WebKit refuses a microphone on `playback`, so it goes at once
        session.microphoneOpen(true);
        session.microphoneOpen(false);
        assert.equal(audioSession.type, 'playback');
        session.microphoneOpen(true);
        assert.equal(audioSession.type, 'auto');
        page.pass(AFTER_MICROPHONE_MS);
        assert.equal(audioSession.type, 'auto', 'no timer left behind');

        // Closed while the alarm sounds: the alarm has the type set already
        page.away.alarm();
        assert.equal(audioSession.type, 'play-and-record');
        session.microphoneOpen(false);
        assert.equal(audioSession.type, 'playback');
        page.pass(5_000);
        assert.equal(audioSession.type, 'auto');
    },

    'a microphone closed by hiding the page on a phone: never playback in the background, the moment comes on return'() {
        const page = awayPage();
        page.session.microphoneOpen(true);
        page.host.videoPage.pageAway = (hidden) => { if (hidden) { page.session.microphoneOpen(false); } };
        page.hide();
        assert.equal(page.audioSession.type, 'auto');
        page.pass(60_000);
        assert.equal(page.audioSession.type, 'auto');
        page.show(0);
        assert.equal(page.audioSession.type, 'playback');
        page.pass(AFTER_MICROPHONE_MS);
        assert.equal(page.audioSession.type, 'auto');
    },

    'a talking host: silent mode is followed, or - decided so - played through, never in the background and with a microphone as play-and-record'() {
        const quiet = awayPage({ hold: { hostVoiceIsLoud: false } });
        quiet.session.hostTalks(true);
        assert.equal(quiet.audioSession.type, 'auto');

        const loud = awayPage({ hold: { hostVoiceIsLoud: true } });
        const { session, audioSession } = loud;
        session.hostTalks(true);
        assert.equal(audioSession.type, 'playback');
        session.microphoneOpen(true);
        assert.equal(audioSession.type, 'play-and-record', 'a microphone opens while the host talks');
        session.microphoneOpen(false);
        assert.equal(audioSession.type, 'playback');
        // The alarm's window ends while the host goes on
        loud.away.alarm();
        loud.pass(5_000);
        assert.equal(audioSession.type, 'playback');
        loud.hide();
        assert.equal(audioSession.type, 'auto', 'the page is hidden: its voices are paused');
        loud.show(1_000);
        assert.equal(audioSession.type, 'playback');
        session.hostTalks(false);
        assert.equal(audioSession.type, 'auto', 'the music may come back');
        // A computer's hidden tab plays on
        const computer = awayPage({ phone: false, hold: { hostVoiceIsLoud: true } });
        computer.session.hostTalks(true);
        computer.hide();
        assert.equal(computer.audioSession.type, 'playback');
        computer.away.close();
        assert.equal(computer.audioSession.type, 'auto');
    },
});

const results = {};

for (const [name, run] of Object.entries(scenarios)) {
    try {
        await run();
        results[name] = 'ok';
    } catch (error) {
        results[name] = String(error?.stack ?? error);
    }
}

process.stdout.write(JSON.stringify(results));
