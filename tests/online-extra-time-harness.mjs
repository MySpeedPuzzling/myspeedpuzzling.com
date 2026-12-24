// The extra time on the puzzler's phone (docs/features/online-competitions/extra-time.md "As built: PR 3"): the round's
// view at and after the limit (assets/online/round_state.js), the screens, "I have not finished" and its way back
// (assets/online/compete_flow.js), and the page itself on its real markup (assets/controllers/compete_controller.js on
// templates/compete/_screens_round.html.twig - the texts stay their translation keys): the calm shift at the limit, the
// stop sent at once, its undo, the beep and the alarm at the end. A round without extra time keeps every key and screen.
// Prints {scenario: "ok" | error} as JSON - tests/OnlineExtraTimeScriptTest.php asserts every one is "ok".

import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createRequire, registerHooks } from 'node:module';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(require.resolve('@hotwired/stimulus').replace(/stimulus(\.umd)?\.js$/, 'stimulus.js')).href;
registerHooks({
    resolve: (specifier, context, next) => (specifier === '@hotwired/stimulus'
        ? { url: stimulusUrl, format: 'module', shortCircuit: true }
        : next(specifier, context)),
});
process.removeAllListeners('warning');
process.on('warning', () => {});
// Webpack's list of the panel modules
globalThis.require = { context: () => Object.assign(() => ({}), { keys: () => [] }) };

const { default: CompeteController } = await import('../assets/controllers/compete_controller.js');
const { deriveView, heartbeatEveryMs, HEARTBEAT_WITHOUT_STREAM_MS, nextStateCheckAt, readClock } = await import('../assets/online/round_state.js');
const {
    autoReadyStep, emptyProgress, FinishTap, loadProgress, localPiecesStand, memoryStorage, nextDisplayChangeAt, pageStop, periodicGapMs, practiceAllowed, saveProgress,
    screenFor, stopAccepted, stopBack, UNDO_GUARD_MS, UNDO_WINDOW_MS, wakeTapText,
} = await import('../assets/online/compete_flow.js');

const MINUTE = 60_000;
const START = 1_700_000_000_000;
// A 2-minute round with 2 minutes of extra time
const LIMIT = START + 2 * MINUTE;
const EXTRA_END = LIMIT + 2 * MINUTE;

function state({ extra = true, stoppedAtMs = null, entry = {} } = {}) {
    return {
        asOfMs: START,
        round: {
            id: 'r1', status: 'running', startedAtMs: START, stoppedAtMs, endsAtMs: LIMIT, minutesLimit: 2, piecesTotal: 500,
            settings: { camera: 'none', autoConfirm: true, ...(extra ? { extraMinutes: 2 } : {}) },
            ...(extra ? { extraEndsAtMs: EXTRA_END } : {}),
        },
        entry: { review: 'pending', confirmedMomentMs: null, taps: 0, reportedPieces: null, finish: null, runTaps: [], devices: [], pairs: [], ...(extra ? { runStops: [] } : {}), ...entry },
    };
}

const ready = (more = {}) => ({ ...emptyProgress(), consentSent: true, ready: true, ...more });
const screenAt = (theState, nowMs, progress = ready()) => screenFor({ state: theState, view: deriveView(theState, nowMs), consent: true, progress, finish: undefined });
const stop = (eventId, momentMs, undone = false) => ({ eventId, momentMs, undone, undoneAtMs: undone ? momentMs + 5_000 : null });

const twig = readFileSync(new URL('../templates/compete/_screens_round.html.twig', import.meta.url), 'utf8');

/**
 * The page on its markup at `nowMs`: what paint() of the extra time shows, what it records and sounds
 */
function page({ theState = state(), progress = ready(), nowMs, screen = null, sound = true }) {
    const document = new JSDOM(`<!DOCTYPE html><body>${twig.replace(/\{#[\s\S]*?#\}/g, '')}</body>`).window.document;
    const named = (attribute) => {
        const found = new Map();
        document.querySelectorAll(`[${attribute}]`).forEach((element) => {
            const name = element.getAttribute(attribute);
            found.set(name, [...(found.get(name) ?? []), element]);
        });

        return found;
    };
    const recorded = [];
    const sounds = [];
    const stills = [];
    let now = nowMs;
    const controller = Object.assign(Object.create(CompeteController.prototype, { element: { value: document.body } }), {
        state: theState,
        progress,
        deviceId: 'd1',
        painted: new Map(),
        shows: named('data-compete-show'),
        fields: named('data-compete-field'),
        clock: { serverNow: () => now, stamp: () => ({ clientMs: now }) },
        t: (key, parameters = {}) => [key, ...Object.values(parameters)].join(' '),
        practice: null,
        stopTap: new FinishTap(),
        deviceStorage: memoryStorage(),
        beeps: { tap() {} },
        away: { alarm: () => sounds.push('alarm') },
        saveProgress() {},
        render() {},
        followsTeam: () => false,
        soundsHere: () => sound,
        takeStill: (kind, { momentMs }) => stills.push([kind, momentMs]),
        record: (type, data, { stamp, id = null }) => recorded.push({ type, data, atMs: stamp.clientMs, id }),
    });
    const draw = () => {
        const view = deriveView(controller.state, now);
        controller.view = view;
        // As render() does before it picks the screen
        controller.dropTakenBackPieces(view);
        controller.screen = screen ?? screenFor({ state: controller.state, view, consent: true, progress: controller.progress, finish: undefined });
        controller.paintExtraTime(controller.screen, view, now);
        // As effects() calls it: once the round reached its limit, in a round with extra time
        if (view.screen === 'ended' && Number.isFinite(view.extraEndsAtMs)) {
            controller.extraTimeEffects(controller.screen, view, now, START);
        }

        return controller.screen;
    };
    const shown = (name) => (controller.shows.get(name) ?? []).some((element) => !element.hidden);
    const text = (name) => (controller.fields.get(name) ?? []).map((element) => element.textContent).join(' ');

    return {
        controller, recorded, sounds, stills, draw, shown, text, document,
        at(ms) {
            now = ms;

            return draw();
        },
    };
}

const scenarios = {
    'the view: ended at the limit as on the server, the total runs on to the end of the extra time'() {
        const at = (nowMs, more) => deriveView(state(more), nowMs);
        const limit = at(LIMIT + 30_000);
        assert.equal(limit.screen, 'ended');
        assert.equal(limit.endedAtMs, LIMIT);
        assert.equal(limit.elapsedMs, 2 * MINUTE, 'the limit stays the end for every reader');
        assert.equal(limit.inExtraTime, true);
        assert.equal(limit.totalMs, 2 * MINUTE + 30_000);
        assert.equal(limit.extraLeftMs, 90_000);
        assert.equal(limit.extraEndsAtMs, EXTRA_END);

        const over = at(EXTRA_END + 5_000);
        assert.equal(over.inExtraTime, false);
        assert.equal(over.totalMs, 4 * MINUTE, 'frozen at its end');

        assert.equal(at(LIMIT - 1).screen, 'running');
        assert.equal(at(LIMIT - 1).inExtraTime, undefined, 'before the limit the view is the one of every round');
        // A host's "End now" inside the extra time ends it there; before the limit there is none
        assert.equal(deriveView(state({ stoppedAtMs: LIMIT + MINUTE }), LIMIT + MINUTE + 1).inExtraTime, false);
        assert.equal(readClock(state({ stoppedAtMs: LIMIT + MINUTE })).extraEndsAtMs, LIMIT + MINUTE);
        assert.equal(readClock(state({ stoppedAtMs: LIMIT - 1 })).extraEndsAtMs, undefined);
        assert.equal(deriveView(state({ stoppedAtMs: LIMIT - 1 }), LIMIT).inExtraTime, undefined);
    },

    'extra time off: the clock and the view keep their keys, the screens are today\'s'() {
        const off = state({ extra: false });
        assert.deepEqual(Object.keys(readClock(off)), ['roundId', 'startedAtMs', 'stoppedAtMs', 'limitMs', 'endsAtMs']);
        assert.deepEqual(Object.keys(deriveView(off, LIMIT + 1_000)), ['screen', 'countdownMs', 'elapsedMs', 'remainingMs', 'startedAtMs', 'endsAtMs', 'endedAtMs', 'endedBy', 'limitMs']);
        assert.equal(screenAt(off, LIMIT + 1_000), 'timeup');
        assert.equal(nextDisplayChangeAt(deriveView(off, LIMIT + 1_000), LIMIT + 1_000), null);
        assert.equal(wakeTapText(deriveView(off, LIMIT + 1_000)), null);
        assert.equal(periodicGapMs(deriveView(off, LIMIT + 1_000)), null);
        assert.equal(practiceAllowed(deriveView(off, LIMIT + 1_000)), true);
        assert.deepEqual(emptyProgress().stops, []);

        // The page of such a round paints nothing of it
        const today = page({ theState: off, nowMs: LIMIT + 1_000 });
        assert.equal(today.draw(), 'timeup');
        assert.equal(today.document.body.dataset.extra, undefined);
        assert.equal(today.shown('timeupStop'), true);
        assert.deepEqual([today.shown('notFinished'), today.shown('stillGoing'), today.shown('extraTime')], [false, false, false]);
    },

    'at the limit: doing nothing = keep going - the round screen, ticking, filmed; its end asks for the pieces'() {
        const theState = state();
        assert.equal(screenAt(theState, LIMIT + 5_000), 'running');
        assert.equal(screenAt(theState, EXTRA_END - 1), 'running');
        assert.equal(screenAt(theState, EXTRA_END), 'timeup', 'the extra time ran out: the pieces question');
        assert.equal(nextDisplayChangeAt(deriveView(theState, LIMIT + 5_400), LIMIT + 5_400), LIMIT + 6_000);
        assert.equal(nextDisplayChangeAt(deriveView(theState, EXTRA_END - 300), EXTRA_END - 300), EXTRA_END);
        assert.equal(wakeTapText(deriveView(theState, LIMIT + 5_000)), 'timeup', 'its end still sounds');
        assert.equal(periodicGapMs(deriveView(theState, LIMIT + 5_000)), 30_000, 'the periodic photos go on');
        assert.equal(practiceAllowed(deriveView(theState, LIMIT + 5_000)), false);
        assert.equal(heartbeatEveryMs({ ...theState, mercure: null }, deriveView(theState, LIMIT + 5_000), false), HEARTBEAT_WITHOUT_STREAM_MS);
        assert.equal(nextStateCheckAt(theState, LIMIT + 5_000), EXTRA_END + 1_000);

    },

    'a new or reloaded device in the extra time gets ready and takes over, as while the round runs'() {
        const theState = state();
        const fresh = { ...emptyProgress(), consentSent: true };
        const view = deriveView(theState, LIMIT + 60_000);
        const autoInput = { asksReady: false, view, ready: false, welcomeDone: true, hasEntry: true, holderKnown: true, heldElsewhere: false, clockSynced: true };
        // No "I'm ready" step: the lobby, then ready by itself - Finished and "I have not finished" come back
        assert.equal(screenFor({ state: theState, view, consent: true, progress: fresh, finish: undefined, asksReady: false }), 'countdown');
        assert.equal(autoReadyStep(autoInput), 'now');
        // The "I'm ready" step, and "Use this device instead" while another device holds the entry
        assert.equal(screenFor({ state: theState, view, consent: true, progress: fresh, finish: undefined, asksReady: true }), 'checklist');
        assert.equal(screenFor({ state: theState, view, consent: true, progress: fresh, finish: undefined, asksReady: false, heldElsewhere: true }), 'taken_over');
        assert.equal(screenFor({ state: theState, view, consent: true, progress: ready(), finish: undefined, takenOver: true }), 'taken_over');
        assert.equal(screenFor({ state: theState, view, consent: false, progress: { ...emptyProgress() }, finish: undefined }), 'welcome');
        // Over once the extra time is
        assert.equal(autoReadyStep({ ...autoInput, view: deriveView(theState, EXTRA_END + 1_000) }), null);
        assert.equal(screenFor({ state: theState, view: deriveView(theState, EXTRA_END + 1_000), consent: true, progress: fresh, finish: undefined }), 'after');
        // Once ready: the round screen with Finished and "I have not finished"
        const seen = page({ nowMs: LIMIT + 60_000, progress: { ...fresh, ready: true } });
        assert.equal(seen.draw(), 'running');
        assert.equal(seen.shown('notFinished'), true);
    },

    'pieces of a stop another device took back count no more: asked again at a new stop and at the extra time\'s end'() {
        const pieces = { measure: 'left', pieces: 7, eventId: 'p1', momentMs: LIMIT + 40_000 };
        const own = ready({ stops: [stop('s1', LIMIT + 30_000)], pieces });
        const standing = state({ entry: { runStops: [{ eventId: 's1', momentMs: LIMIT + 30_000, deviceId: 'a', undone: false }] } });
        const undone = state({ entry: { runStops: [{ eventId: 's1', momentMs: LIMIT + 30_000, deviceId: 'a', undone: true }] } });
        assert.equal(localPiecesStand(standing, own, deriveView(standing, LIMIT + 50_000)), true);
        assert.equal(screenAt(standing, LIMIT + 50_000, own), 'after');
        // B's "Back, I'm still going" reached A's state: A keeps going, then the extra time's end asks for the pieces
        assert.equal(localPiecesStand(undone, own, deriveView(undone, LIMIT + 50_000)), false);
        assert.equal(screenAt(undone, LIMIT + 50_000, own), 'running');
        assert.equal(screenAt(undone, EXTRA_END + 1_000, own), 'timeup');
        // A second stop on A asks again (its moment is after those pieces)
        const again = ready({ stops: [stop('s1', LIMIT + 30_000, true), stop('s2', LIMIT + 60_000)], pieces });
        assert.equal(screenAt(undone, LIMIT + 61_000, again), 'timeup');
        // Pieces at the extra time's end, and in a round without extra time, always count
        const atEnd = ready({ pieces: { ...pieces, momentMs: EXTRA_END + 2_000 } });
        assert.equal(screenAt(state(), EXTRA_END + 3_000, atEnd), 'after');
        assert.equal(screenAt(state({ extra: false }), LIMIT + 3_000, ready({ pieces: { ...pieces, momentMs: LIMIT + 2_000 } })), 'after');

        // The page drops them, so nothing shows them as sent
        const seen = page({ theState: undone, nowMs: LIMIT + 50_000, progress: own });
        assert.equal(seen.draw(), 'running');
        assert.equal(seen.controller.progress.pieces, null);
    },

    'a finish in the extra time: the finished screen with its undo window, as before the limit'() {
        const tap = { eventId: 'tap-1', momentMs: LIMIT + 30_000, undone: false, continued: false };
        assert.equal(screenAt(state(), LIMIT + 31_000, ready({ finishes: [tap] })), 'finished');
        assert.equal(screenAt(state(), EXTRA_END + 1_000, ready({ finishes: [tap] })), 'after');

        // Finished within the limit: over at the limit as without extra time - once the undo window of its tap has passed
        const inTime = { ...tap, eventId: 'tap-0', momentMs: LIMIT - 4_000 };
        assert.equal(screenAt(state(), LIMIT + 1_000, ready({ finishes: [inTime] })), 'finished', 'its undo still possible');
        assert.equal(screenAt(state(), LIMIT + 7_000, ready({ finishes: [inTime] })), 'after');
        assert.equal(screenAt(state(), LIMIT + 30_000, ready({ finishes: [{ ...tap, eventId: 'tap-old', momentMs: START + 60_000 }] })), 'after');
        // A person decided: final, as at the limit
        assert.equal(screenAt(state({ entry: { decidedByPerson: { seconds: 150 } } }), LIMIT + 30_000), 'after');
    },

    'the Finished tap in the extra time: the real finish(), at its moment, on the round screen'() {
        const seen = page({ nowMs: LIMIT + 45_000 });
        Object.assign(seen.controller, { finishTap: new FinishTap(), captureFinishEvidence() {}, scheduleStateCheck() {} });
        assert.equal(seen.draw(), 'running');
        seen.controller.finish(undefined);
        assert.deepEqual(seen.recorded.map(({ type, atMs }) => [type, atMs]), [['finish.button', LIMIT + 45_000]]);
        assert.equal(seen.draw(), 'finished');
    },

    'a state without the extra end keeps the hard limit, whatever its settings say (practice, a solve in advance)'() {
        const old = state();
        delete old.round.extraEndsAtMs;
        assert.equal(readClock(old).extraEndsAtMs, undefined);
        assert.equal(deriveView(old, LIMIT + 1_000).inExtraTime, undefined);
    },

    '"I have not finished": the pieces question; sent = done; taken back = the round screen again'() {
        const own = stop('s1', LIMIT + 40_000);
        assert.equal(screenAt(state(), LIMIT + 41_000, ready({ stops: [own] })), 'timeup');
        assert.equal(screenAt(state(), LIMIT + 61_000, ready({ stops: [own], pieces: { measure: 'left', pieces: 12, eventId: 'p1', momentMs: LIMIT + 60_000 } })), 'after');
        assert.equal(screenAt(state(), LIMIT + 61_000, ready({ stops: [stop('s1', LIMIT + 40_000, true)] })), 'running');
        // The server's pieces still standing in an older state after the undo do not count
        assert.equal(screenAt(state({ entry: { reportedPieces: 12, runStops: [{ eventId: 's1', momentMs: LIMIT + 40_000, deviceId: 'd1', undone: false }] } }), LIMIT + 61_000, ready({ stops: [stop('s1', LIMIT + 40_000, true)] })), 'running');
    },

    'two devices: a stop of the other device asks for the pieces here too; its undo here counts; the last one stands'() {
        const other = { eventId: 's-other', momentMs: LIMIT + 20_000, deviceId: 'd2', undone: false };
        const withOther = state({ entry: { runStops: [other] } });
        assert.deepEqual(pageStop(withOther, ready()), { eventId: 's-other', momentMs: LIMIT + 20_000, own: false });
        assert.equal(screenAt(withOther, LIMIT + 21_000), 'timeup');
        // Taken back here before the state knows it
        assert.equal(pageStop(withOther, ready({ takenBack: { 's-other': { how: 'undone', atMs: LIMIT + 25_000 } } })), null);
        assert.equal(pageStop(state({ entry: { runStops: [{ ...other, undone: true }] } }), ready()), null);
        // An own stop the server has, taken back on the other device: the state's word counts
        assert.equal(pageStop(state({ entry: { runStops: [{ ...other, eventId: 's1', deviceId: 'd1', undone: true }] } }), ready({ stops: [stop('s1', LIMIT + 20_000)] })), null);
        // The last one not taken back stands (OnlineExtraTime::standingStop())
        assert.equal(pageStop(withOther, ready({ stops: [stop('s1', LIMIT + 50_000)] })).eventId, 's1');
        assert.equal(pageStop(state(), ready()), null);
    },

    'the way back: until the pieces are sent and 10 s after, never in the first 1.5 s; the stop only after the shift'() {
        const at = LIMIT + 40_000;
        assert.deepEqual(stopBack({ momentMs: at }, null, at + 500), { shown: true, leftMs: null, guardLeftMs: UNDO_GUARD_MS - 500 });
        assert.deepEqual(stopBack({ momentMs: at }, null, at + 90_000), { shown: true, leftMs: null, guardLeftMs: 0 }, 'a mistaken stop is never a trap');
        assert.deepEqual(stopBack({ momentMs: at }, { momentMs: at + 20_000 }, at + 24_000), { shown: true, leftMs: UNDO_WINDOW_MS - 4_000, guardLeftMs: 0 });
        assert.equal(stopBack({ momentMs: at }, { momentMs: at + 20_000 }, at + 30_000).shown, false);
        assert.equal(stopBack(null, null, at).shown, false);

        assert.equal(stopAccepted(deriveView(state(), LIMIT + 1_000), LIMIT + 1_000), false, 'the button just appeared');
        assert.equal(stopAccepted(deriveView(state(), LIMIT + UNDO_GUARD_MS), LIMIT + UNDO_GUARD_MS), true);
        assert.equal(stopAccepted(deriveView(state(), LIMIT - 1), LIMIT - 1), false);
        assert.equal(stopAccepted(deriveView(state({ extra: false }), LIMIT + 5_000), LIMIT + 5_000), false);
    },

    'the device keeps its stops with the run - a run without one keeps its shape'() {
        const storage = memoryStorage();
        saveProgress(storage, 'p1', 'r1', ready({ stops: [stop('s1', LIMIT + 40_000, true)] }), START);
        assert.deepEqual(loadProgress(storage, 'p1', 'r1', START).stops, [stop('s1', LIMIT + 40_000, true)]);
        assert.deepEqual(loadProgress(storage, 'p1', 'r1', START + 1).stops, [], 'another run starts afresh');

        saveProgress(storage, 'p1', 'r2', ready(), START);
        assert.deepEqual(Object.keys(JSON.parse(storage.getItem(`msp-compete:p1:r2:run:${START}`))), ['finishes', 'pieces']);
    },

    'the page at the limit: "Time is up · up to …", the clock in its warning colour, "I have not finished" under Finished - Finished stays'() {
        const seen = page({ nowMs: LIMIT - 1_000 });
        assert.equal(seen.draw(), 'running');
        assert.equal(seen.document.body.dataset.extra, undefined, 'nothing of it before the limit');
        const finish = seen.document.querySelector('.compete-finish');

        assert.equal(seen.at(LIMIT + 200), 'running');
        assert.equal(seen.document.body.dataset.extra, 'on');
        assert.equal(seen.shown('extraTime'), true);
        assert.equal(seen.shown('notFinished'), true);
        assert.equal(seen.document.querySelector('.compete-finish'), finish, 'the same Finished button - a press over the limit lands on it');
        assert.ok(finish.compareDocumentPosition(seen.document.querySelector('.compete-not-finished')) & 4, 'under Finished, never above it');
        assert.deepEqual(seen.sounds, ['alarm'], 'the beep, on the device with the sound');
        assert.deepEqual(seen.stills, [['end', LIMIT]], 'the end photo of the table at the limit');

        seen.at(LIMIT + 5_000);
        assert.deepEqual(seen.sounds, ['alarm'], 'once');
    },

    'the alarm at the limit follows the device with the sound, as today\'s time\'s up - not the start beeps; a page opened late does not beep'() {
        const off = page({ nowMs: LIMIT + 200 });
        off.controller.deviceStorage.setItem('msp:compete:start-beeps', 'off');
        off.draw();
        assert.deepEqual(off.sounds, ['alarm'], 'the 2-minute grace needs the signal');
        assert.equal(off.stills.length, 1);

        const silent = page({ nowMs: LIMIT + 200, sound: false });
        silent.draw();
        assert.deepEqual(silent.sounds, []);

        const late = page({ nowMs: LIMIT + 60_000 });
        late.draw();
        assert.deepEqual(late.sounds, []);
        assert.deepEqual(late.stills, [], 'a frame of now is no picture of the limit');
    },

    '"I have not finished": sent at once with its moment, the pieces question with the way back; its undo takes the pieces along'() {
        const seen = page({ nowMs: LIMIT + 30_000 });
        seen.draw();
        seen.controller.stopPuzzling(undefined);
        assert.deepEqual(seen.recorded.map(({ type, atMs }) => [type, atMs]), [['timeup.stopped', LIMIT + 30_000]]);
        assert.equal(seen.draw(), 'timeup');
        assert.equal(seen.shown('timeupStop'), false, 'no "Stop puzzling." - they did');
        assert.equal(seen.shown('stillGoing'), true);
        assert.equal(seen.controller.shows.get('stillGoing')[0].disabled, true, 'not under the finger that tapped');

        // A second tap never sends a second stop
        seen.controller.screen = 'running';
        seen.controller.stopPuzzling(undefined);
        assert.equal(seen.recorded.length, 1);

        seen.at(LIMIT + 50_000);
        assert.equal(seen.controller.shows.get('stillGoing')[0].disabled, false);
        seen.controller.progress.pieces = { measure: 'left', pieces: 7, eventId: 'p1', momentMs: LIMIT + 50_000 };
        assert.equal(seen.at(LIMIT + 52_000), 'after');
        assert.equal(seen.shown('stillGoingAfter'), true);
        assert.match(seen.text('stillGoingLabel'), /still_going_seconds 8/);
        // The line under the pieces: "saved" alone only once the way back has closed - paintFinish() on the same page
        const savedLines = (ms) => {
            seen.at(ms);
            seen.controller.paintFinish('after', seen.controller.view, ms);

            return [seen.shown('afterSavedPiecesBack'), seen.shown('afterSavedPieces')];
        };
        assert.deepEqual(savedLines(LIMIT + 52_000), [true, false], 'saved - and the way back still open, says both');
        assert.deepEqual(savedLines(LIMIT + 61_000), [false, true], 'the way back closed: "Your result is saved."');
        seen.at(LIMIT + 52_000);
        // ... the rule itself
        assert.equal(seen.controller.stillGoingAfterShown('after', seen.controller.view, LIMIT + 52_000), true);
        assert.equal(seen.controller.stillGoingAfterShown('after', seen.controller.view, LIMIT + 60_001), false, 'its 10 seconds are over');
        assert.equal(seen.controller.stillGoingAfterShown('timeup', seen.controller.view, LIMIT + 52_000), false);

        seen.controller.undoStop();
        const undo = seen.recorded.at(-1);
        assert.equal(undo.type, 'timeup.stopped.undone');
        assert.equal(undo.data.eventId, seen.recorded[0].id, 'names the stop it takes back');
        assert.equal(seen.controller.progress.stops[0].undone, true);
        assert.equal(seen.controller.progress.pieces, null, 'the pieces go with the stop');
        assert.equal(seen.at(LIMIT + 53_000), 'running');
        assert.equal(seen.shown('notFinished'), true);

        // Last piece placed, "Back, I'm still going", Finished at once: the finish counts (a wrong one has its undo)
        Object.assign(seen.controller, { finishTap: new FinishTap(), captureFinishEvidence() {}, scheduleStateCheck() {} });
        seen.controller.finish(undefined);
        assert.equal(seen.recorded.at(-1).type, 'finish.button');
        assert.equal(seen.at(LIMIT + 53_500), 'finished');
    },

    '"I have not finished" counts only after the shift, never on another screen or after the extra time'() {
        const early = page({ nowMs: LIMIT + 500 });
        early.draw();
        early.controller.stopPuzzling(undefined);
        assert.deepEqual(early.recorded, []);

        const over = page({ nowMs: EXTRA_END + 1 });
        over.draw();
        over.controller.screen = 'running';
        over.controller.stopPuzzling(undefined);
        assert.deepEqual(over.recorded, []);
    },

    'the extra time runs out: the alarm and the end photo where the pieces are asked for, nothing for a finished one'() {
        const kept = page({ nowMs: LIMIT + 200 });
        kept.draw();
        assert.equal(kept.at(EXTRA_END + 100), 'timeup');
        assert.deepEqual(kept.sounds, ['alarm', 'alarm']);
        assert.deepEqual(kept.stills, [['end', LIMIT], ['end', EXTRA_END]]);
        assert.equal(kept.shown('stillGoing'), false, 'no way back once it is over');
        assert.equal(kept.shown('timeupStop'), true);
        assert.equal(kept.document.body.dataset.extra, 'off');

        // Stopped by themselves and still on the pieces question: no alarm, no "Stop puzzling." - the photo all the same
        const stopped = page({ nowMs: LIMIT + 30_000 });
        stopped.draw();
        stopped.controller.stopPuzzling(undefined);
        assert.equal(stopped.at(EXTRA_END + 100), 'timeup');
        assert.deepEqual(stopped.sounds, [], 'opened 30 s after the limit: no limit alarm either');
        assert.equal(stopped.shown('timeupStop'), false);
        assert.deepEqual(stopped.stills.at(-1), ['end', EXTRA_END]);

        const done = page({ nowMs: EXTRA_END + 100, progress: ready({ finishes: [{ eventId: 'tap-1', momentMs: LIMIT + 30_000, undone: false, continued: false }] }) });
        assert.equal(done.draw(), 'after');
        assert.deepEqual(done.sounds, []);
    },
};

const results = {};

for (const [name, scenario] of Object.entries(scenarios)) {
    try {
        scenario();
        results[name] = 'ok';
    } catch (e) {
        results[name] = String(e?.stack ?? e);
    }
}

process.stdout.write(JSON.stringify(results));
process.exit(0);
