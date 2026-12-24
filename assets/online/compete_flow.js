/**
 * The participant page's decisions (docs/features/online-competitions/README.md §5.5, §5.6, §5.10) - which screen it
 * shows, when the set-up checklist lets the participant say "I'm ready", when the next periodic photo is due, the
 * Finished tap's undo window, the pieces typed in at time-up, and what the page remembers on the device. Pure: the
 * state, the round's view (round_state.js deriveView()) and what the page knows in, a decision out.
 *
 * Screens (README §5.5): welcome → checklist → waiting (no start yet, or a scheduled one) → countdown (the last 10 s and
 * GO) → running → finished (a Finished tap recorded) → timeup (the round ended while still puzzling) → after. Besides:
 * no_round (the competition has no round with online timing), not_entered (the participant is not in the round),
 * taken_over (the link was opened on another device), dead_link (the organiser made a new link); with live video
 * second_screen (this device watches next to the camera phone - compete_video.js, implementation-plan.md 1B.6).
 *
 * Pinned by tests/online-compete-harness.mjs.
 */

import { formatClock, needsStateFetch, readClock, resultSeconds } from './round_state.js';

export const SCREENS = [
    'welcome', 'checklist', 'waiting', 'countdown', 'running', 'finished', 'timeup', 'after',
    'no_round', 'not_entered', 'taken_over', 'dead_link', 'second_screen',
];

// GO stays on screen this long after the start, then the running stopwatch takes over
export const GO_SHOWN_MS = 1500;
// "I tapped by mistake" is offered this long after a Finished tap
export const UNDO_WINDOW_MS = 10000;
// The Finished tap switches to the "Finish recorded" screen, and on a short screen "I tapped by mistake" lies right
// under the finger (the rehearsal of 2026-10-14, when the finish was the touch: 375 × 667 and 360 × 740 undid every tap
// within 0.1 s by the click the phone made of it after the lift). An undo this soon after the tap is the same tap or the
// second one of a double tap, never the participant's
export const UNDO_GUARD_MS = 1500;
// A click this soon after its pointerdown is that tap and counts from the touch (FinishTap) - shorter than
// UNDO_GUARD_MS, so the undo still waits a moment after the lift
export const FINISH_TAP_MS = 1000;
// Periodic photos (README §5.6): every 30 s, every 10 s in the last 3 minutes before GO (the unwrapping on camera)
export const PERIODIC_EVERY_MS = 30000;
export const PERIODIC_UNWRAP_EVERY_MS = 10000;
export const UNWRAP_WINDOW_MS = 3 * 60 * 1000;
// A scheduled start further away than this takes no periodic photos yet - nothing to see on an empty table for hours
export const PERIODIC_LEAD_MS = 30 * 60 * 1000;
// The practice round: a 10-second countdown, then one minute
export const PRACTICE_COUNTDOWN_MS = 10000;
export const PRACTICE_MINUTES = 1;
// A practice round must end before a scheduled start comes this close
export const PRACTICE_CLEARANCE_MS = 15000;
// The connection counts as working while an answer came this recently
export const CONNECTION_FRESH_MS = 45000;

// What the page remembers on the device: per participant the consent; per participant + round the set-up (consent sent,
// agreed for the team, ready, the empty mat, the once-per-start marks); per participant + round + run what happened in the run - the
// Finished taps, the finish candidates (raised hands) and the pieces reported at time-up. A run is one start of the round clock (its startedAtMs): a Reset and
// a new start begin a fresh one, so nothing of the run that was carries over (the server counts the same way)
// v2 since the photos rest on legitimate interest (December 2026): a returning participant sees the new information
// screen once (README §8)
const CONSENT_PREFIX = 'msp-compete-consent-v2:';
const INTRO_PREFIX = 'msp-compete-intro:';
const PROGRESS_PREFIX = 'msp-compete:';
const RUN_INFIX = ':run:';
export const DEVICE_KEY = 'msp-online-device';

/**
 * @typedef {object} Finish   a Finished tap this device recorded
 * @property {string} eventId
 * @property {number} momentMs        the tap on the server's clock (the event's clientMs)
 * @property {boolean} undone         "I tapped by mistake" within the undo window
 * @property {boolean} continued      "Keep puzzling" - the tap stays (evidence), the participant goes on
 * @property {number|null} [takenBackAtMs]   when it was undone / continued from (that event's moment) - a tap after it
 *                                    is a finish of its own
 */

/**
 * @typedef {object} Progress   one participant's progress in one round on this device - its run part (finishes,
 *                              pieces) is the current run's
 * @property {boolean} consentSent    consent.given was recorded for this round
 * @property {string|boolean} teamConsent   the pair/team (its id) the photos were agreed to for, false for none, true for
 *                                    a device that was ready before the mark existed
 * @property {boolean} ready          "I'm ready" was tapped (device.ready)
 * @property {boolean} takenOver      another device held the link when this page was last told - a page loaded again in a
 *                                    pair/team starts from it
 * @property {Finish[]} finishes      this run's Finished taps
 * @property {{eventId: string, momentMs: number}[]} detections   this run's finish candidates recorded on this device
 *                                    (Phase 2: raised hands - compete_detection_page.js; shown in `on` mode)
 * @property {{measure: string, pieces: number, eventId?: string, momentMs?: number}|null} pieces   reported at this run's time-up
 * @property {boolean} emptyMat       the empty-mat photo was taken
 * @property {Object<string, boolean>} seen   once-per-start marks: `countdown:<startedAtMs>`, `start:<…>`, `startPhoto:<…>`, …
 * @property {Object<string, {how: string, atMs: number|null}>} takenBack   this run's undo ('undone') / "Keep
 *                                    puzzling" ('continued') made here of another device's tap (venue.md §4) and its
 *                                    moment, by the tap's event id - until the state knows it
 * @property {string[]} evidence      this run's taps of another device whose photo and burst this camera device took
 * @property {Stop[]} stops           this run's "I have not finished" made here (a round with extra time, extra-time.md) -
 *                                    another device's stop taken back here is kept in `takenBack` ('undone')
 */

/**
 * @typedef {object} Stop   "I have not finished" in the extra time (`timeup.stopped`)
 * @property {string} eventId
 * @property {number} momentMs        the tap on the server's clock
 * @property {boolean} undone         "Back, I'm still going" (`timeup.stopped.undone`)
 * @property {number|null} [undoneAtMs]
 */

export function emptyProgress() {
    return { consentSent: false, teamConsent: false, ready: false, takenOver: false, finishes: [], detections: [], pieces: null, emptyMat: false, seen: {}, takenBack: {}, evidence: [], stops: [] };
}

/**
 * The tap the page stands on: the latest one neither undone nor continued from - null when there is none. This
 * device's own taps only (finishOf() for one device); the page with a state merges the other devices' (pageFinish()).
 *
 * @param {Progress} progress
 * @returns {Finish|null}
 */
export function currentFinish(progress) {
    const finishes = Array.isArray(progress?.finishes) ? progress.finishes.filter((finish) => finish && typeof finish.eventId === 'string') : [];
    const { finish } = finishOf(finishes.map((own) => ({ ...own, deviceId: 'this', arrivalMs: null })));

    return finish === null ? null : finishes.find((own) => own.eventId === finish.eventId) ?? null;
}

/**
 * The taps the page judges by (venue.md §4): the state's taps of the run (`entry.runTaps` - every device of the entry,
 * in the order the server got them), then this device's own taps the server does not have yet (they come last); an
 * undo or "Keep puzzling" known on either side counts - this device's own taps carry theirs, a take-back of another
 * device's tap made here is kept in `progress.takenBack` until the state knows it. Null without `runTaps` (an older
 * server): the page then judges by its own taps alone.
 *
 * @param {object|null} state
 * @param {Progress} progress
 * @param {string} deviceId
 * @returns {FinishTap[]|null}
 */
export function mergeFinishTaps(state, progress, deviceId) {
    const runTaps = state?.entry?.runTaps;

    if (!Array.isArray(runTaps)) {
        return null;
    }

    const key = (id) => String(id).toLowerCase();
    const byId = new Map();

    for (const tap of runTaps) {
        if (tap && typeof tap.eventId === 'string' && Number.isFinite(tap.momentMs)) {
            byId.set(key(tap.eventId), {
                eventId: tap.eventId,
                deviceId: String(tap.deviceId ?? ''),
                momentMs: tap.momentMs,
                arrivalMs: Number.isFinite(tap.receivedAtMs) ? tap.receivedAtMs : null,
                undone: tap.undone === true,
                continued: tap.continued === true,
                takenBackAtMs: Number.isFinite(tap.takenBackAtMs) ? tap.takenBackAtMs : null,
            });
        }
    }

    const earliest = (a, b) => (a === null ? b : (b === null ? a : Math.min(a, b)));

    for (const own of Array.isArray(progress?.finishes) ? progress.finishes : []) {
        if (!own || typeof own.eventId !== 'string' || !Number.isFinite(own.momentMs)) {
            continue;
        }

        const known = byId.get(key(own.eventId));

        if (known) {
            known.undone = known.undone || own.undone === true;
            known.continued = known.continued || own.continued === true;
            known.takenBackAtMs = earliest(known.takenBackAtMs, Number.isFinite(own.takenBackAtMs) ? own.takenBackAtMs : null);
        } else {
            byId.set(key(own.eventId), {
                eventId: own.eventId,
                deviceId,
                momentMs: own.momentMs,
                arrivalMs: null,
                undone: own.undone === true,
                continued: own.continued === true,
                takenBackAtMs: Number.isFinite(own.takenBackAtMs) ? own.takenBackAtMs : null,
            });
        }
    }

    for (const [id, taken] of Object.entries(progress?.takenBack ?? {})) {
        const tap = byId.get(key(id));
        const how = typeof taken === 'string' ? taken : taken?.how;

        if (!tap || (how !== 'undone' && how !== 'continued')) {
            continue;
        }

        tap[how] = true;
        tap.takenBackAtMs = earliest(tap.takenBackAtMs, Number.isFinite(taken?.atMs) ? taken.atMs : null);
    }

    return [...byId.values()];
}

/**
 * The finish this page stands on - of any device of the entry (finishOf() over mergeFinishTaps(), Keep puzzling taking
 * a finish back, a confirmed result's moment frozen): `{eventId, deviceId, momentMs, lastMomentMs, own}` (`own`: this
 * device's tap), null when there is none. Without the state's taps: this device's own (currentFinish()).
 */
export function pageFinish(state, progress, deviceId) {
    const taps = mergeFinishTaps(state, progress, deviceId);

    if (taps === null) {
        const own = currentFinish(progress);

        return own === null ? null : { eventId: own.eventId, deviceId, momentMs: own.momentMs, lastMomentMs: own.momentMs, own: true };
    }

    const entry = state?.entry ?? {};
    const confirmedMomentMs = entry.review === 'confirmed' && Number.isFinite(entry.confirmedMomentMs) ? entry.confirmedMomentMs : null;
    const { finish } = finishOf(taps, { keepPuzzlingTakesBack: true, confirmedMomentMs });

    if (finish === null) {
        return null;
    }

    const ownIds = new Set((progress?.finishes ?? []).map((own) => String(own?.eventId).toLowerCase()));

    return {
        eventId: finish.eventId,
        deviceId: finish.deviceId,
        momentMs: finish.momentMs,
        lastMomentMs: finish.lastMomentMs,
        own: finish.deviceId === deviceId || ownIds.has(finish.eventId.toLowerCase()),
    };
}

/**
 * Whether this device's pieces still count (extra-time.md): pieces sent in the extra time answer a stop - they count only
 * while a stop from before them stands (another device's "Back, I'm still going" took them along on the server). Pieces
 * of any other moment, or of a round without extra time, always count.
 */
export function localPiecesStand(state, progress, view) {
    const pieces = progress?.pieces;

    if (pieces === null || pieces === undefined) {
        return false;
    }

    const inExtraTime = Number.isFinite(view?.extraEndsAtMs) && Number.isFinite(view?.endsAtMs) && Number.isFinite(pieces.momentMs)
        && pieces.momentMs >= view.endsAtMs && pieces.momentMs < view.extraEndsAtMs;

    if (!inExtraTime) {
        return true;
    }

    const stop = pageStop(state, progress);

    return stop !== null && stop.momentMs <= pieces.momentMs;
}

/**
 * The "I have not finished" that stands in the extra time (docs/features/online-competitions/extra-time.md) - of any device
 * of the entry: the state's `entry.runStops` and this device's own stops the server may not have yet, an undo known on
 * either side counting (this device's own carry theirs, another device's taken back here is in `progress.takenBack`). The
 * last one not taken back stands, as on the server (OnlineExtraTime::standingStop()): `{eventId, momentMs, own}`, null
 * when none stands. The phone never says what the stop means for the ranking - the server decides that.
 *
 * @param {object|null} state
 * @param {Progress} progress
 * @returns {{eventId: string, momentMs: number, own: boolean}|null}
 */
export function pageStop(state, progress) {
    const key = (id) => String(id).toLowerCase();
    const stops = new Map();
    const runStops = state?.entry?.runStops;

    for (const stop of Array.isArray(runStops) ? runStops : []) {
        if (stop && typeof stop.eventId === 'string' && Number.isFinite(stop.momentMs)) {
            stops.set(key(stop.eventId), { eventId: stop.eventId, momentMs: stop.momentMs, undone: stop.undone === true, own: false });
        }
    }

    for (const own of Array.isArray(progress?.stops) ? progress.stops : []) {
        if (!own || typeof own.eventId !== 'string' || !Number.isFinite(own.momentMs)) {
            continue;
        }

        const known = stops.get(key(own.eventId));
        stops.set(key(own.eventId), {
            eventId: own.eventId,
            momentMs: own.momentMs,
            undone: own.undone === true || known?.undone === true,
            own: true,
        });
    }

    for (const [id, taken] of Object.entries(progress?.takenBack ?? {})) {
        const stop = stops.get(key(id));

        if (stop && (taken === 'undone' || taken?.how === 'undone')) {
            stop.undone = true;
        }
    }

    let standing = null;

    for (const stop of stops.values()) {
        if (!stop.undone && (standing === null || stop.momentMs > standing.momentMs)) {
            standing = stop;
        }
    }

    return standing === null ? null : { eventId: standing.eventId, momentMs: standing.momentMs, own: standing.own };
}

/**
 * "Back, I'm still going" after "I have not finished" (extra-time.md): offered while the pieces question is open, and for
 * UNDO_WINDOW_MS after the pieces were sent (under the automatic confirmation's 30 s, so the answer is taken back with
 * them) - never before UNDO_GUARD_MS after the stop (the pieces question appears under the finger that tapped). `leftMs`:
 * the countdown after the pieces (null while the question is open), `guardLeftMs` the wait before it may be tapped.
 *
 * @param {{momentMs: number}|null} stop       pageStop()
 * @param {{momentMs?: number}|null} pieces    the pieces sent from this device after the stop, else null
 * @param {number} serverNowMs
 * @returns {{shown: boolean, leftMs: number|null, guardLeftMs: number}}
 */
export function stopBack(stop, pieces, serverNowMs) {
    if (stop === null || !Number.isFinite(stop?.momentMs) || !Number.isFinite(serverNowMs)) {
        return { shown: false, leftMs: null, guardLeftMs: 0 };
    }

    const guardLeftMs = Math.max(0, stop.momentMs + UNDO_GUARD_MS - serverNowMs);
    const sentMs = Number.isFinite(pieces?.momentMs) && pieces.momentMs >= stop.momentMs ? pieces.momentMs : null;

    if (sentMs === null) {
        return { shown: true, leftMs: null, guardLeftMs };
    }

    const leftMs = Math.max(0, sentMs + UNDO_WINDOW_MS - serverNowMs);

    return { shown: leftMs > 0, leftMs, guardLeftMs };
}

/**
 * Whether "I have not finished" counts a tap now (extra-time.md): only in the extra time, and not in the first
 * UNDO_GUARD_MS after the limit - the button appears there, and a press meant for Finished just before must not land on it
 */
export function stopAccepted(view, serverNowMs) {
    return view?.inExtraTime === true && Number.isFinite(view.endsAtMs) && serverNowMs - view.endsAtMs >= UNDO_GUARD_MS;
}

/**
 * @typedef {object} FinishTap   one Finished tap as the finish rule reads it - of any device of the entry
 * @property {string} eventId
 * @property {string} deviceId
 * @property {number} momentMs        on the synced clock
 * @property {number|null} arrivalMs  when the server got it - null: not there yet (this device's outbox)
 * @property {boolean} undone
 * @property {boolean} continued
 * @property {number|null} [takenBackAtMs]   the undo's / "Keep puzzling"'s moment - a tap after it is a finish of its own
 */

/**
 * Which tap is the finish (docs/features/online-competitions/venue.md §4) - the twin of the server's
 * src/Value/OnlineFinishRule.php, pinned against the same cases (tests/fixtures/online-finish-cases.json):
 * taps of different devices within UNDO_WINDOW_MS of a finish's first tap (and before any of them was taken back) are
 * one finish, at its earliest moment; an
 * undo (and "Keep puzzling" with `keepPuzzlingTakesBack`, the page's way) of any of its taps takes back all of them;
 * without it a continued finish stays and gives way to any later one; which finish stands goes by arrival - a later one
 * replaces it only when a device has taps in both and it is later (one device alone: its last tap not taken back), so a
 * finish of another device never replaces one that stands and an earlier one that arrives late is only listed
 * (`earlierElsewhere`); a result confirmed from a tap of the finish that stands freezes it at that moment.
 *
 * @param {FinishTap[]} taps
 * @param {{keepPuzzlingTakesBack?: boolean, confirmedMomentMs?: number|null, fromMs?: number|null, toMs?: number|null}} [options]
 * @returns {{finish: {eventId: string, deviceId: string, momentMs: number, lastMomentMs: number, tapIds: string[], continued: boolean}|null, earlierElsewhere: string[], continuedMomentsMs: number[], countingFinishes: number}}
 */
export function finishOf(taps, { keepPuzzlingTakesBack = true, confirmedMomentMs = null, fromMs = null, toMs = null } = {}) {
    const compare = (a, b) => {
        for (let index = 0; index < a.length; index++) {
            if (a[index] < b[index]) {
                return -1;
            }

            if (a[index] > b[index]) {
                return 1;
            }
        }

        return 0;
    };
    const sorted = (Array.isArray(taps) ? taps : [])
        .filter((tap) => tap && typeof tap.eventId === 'string' && Number.isFinite(tap.momentMs)
            && (!Number.isFinite(fromMs) || tap.momentMs >= fromMs) && (!Number.isFinite(toMs) || tap.momentMs <= toMs))
        .map((tap) => ({
            eventId: tap.eventId,
            deviceId: String(tap.deviceId ?? ''),
            momentMs: tap.momentMs,
            arrivalMs: Number.isFinite(tap.arrivalMs) ? tap.arrivalMs : null,
            undone: tap.undone === true,
            continued: tap.continued === true,
            takenBackAtMs: Number.isFinite(tap.takenBackAtMs) ? tap.takenBackAtMs : null,
        }))
        .sort((a, b) => compare([a.momentMs, a.eventId], [b.momentMs, b.eventId]));

    const groups = [];

    for (const tap of sorted) {
        const last = groups[groups.length - 1];

        // A tap made after its finish was taken back (undo or "Keep puzzling" on either device) is a finish of its own
        if (last && tap.momentMs - last[0].momentMs <= UNDO_WINDOW_MS && !last.some((member) => member.deviceId === tap.deviceId)
            && !last.some((member) => member.takenBackAtMs !== null && tap.momentMs >= member.takenBackAtMs)) {
            last.push(tap);
        } else {
            groups.push([tap]);
        }
    }

    let countingFinishes = 0;
    const continuedMomentsMs = [];
    const live = [];

    for (const group of groups) {
        const continued = group.some((tap) => tap.continued);

        if (group.some((tap) => tap.undone)) {
            continue;
        }

        // Several taps: a finish none of whose taps was undone (one continued from counts, as it always did)
        countingFinishes += 1;

        if (continued) {
            continuedMomentsMs.push(...group.map((tap) => tap.momentMs));

            if (keepPuzzlingTakesBack) {
                continue;
            }
        }

        const arrivals = group.map((tap) => tap.arrivalMs).filter((arrival) => arrival !== null);
        live.push({ taps: group, continued, arrival: arrivals.length > 0 ? Math.min(...arrivals) : null });
    }

    live.sort((a, b) => compare(
        [a.arrival ?? Infinity, a.taps[0].momentMs, a.taps[0].eventId],
        [b.arrival ?? Infinity, b.taps[0].momentMs, b.taps[0].eventId],
    ));

    const shareDevice = (a, b) => a.some((tap) => b.some((other) => other.deviceId === tap.deviceId));
    let standing = null;
    const others = [];

    for (const group of live) {
        if (standing === null) {
            standing = group;
            continue;
        }

        const later = group.taps[0].momentMs > standing.taps[0].momentMs;

        if (later && (shareDevice(group.taps, standing.taps) || standing.continued)) {
            standing = group;
        } else {
            others.push(group);
        }
    }

    // A result confirmed from one of the standing finish's taps: it stands at that moment
    const frozenTap = Number.isFinite(confirmedMomentMs) && standing !== null && !standing.continued
        ? standing.taps.find((tap) => tap.momentMs === confirmedMomentMs) ?? null
        : null;

    if (standing === null) {
        return { finish: null, earlierElsewhere: [], continuedMomentsMs, countingFinishes };
    }

    const first = frozenTap ?? standing.taps[0];
    const earlier = others
        .filter((other) => other.taps[0].momentMs < first.momentMs && !shareDevice(other.taps, standing.taps))
        .map((other) => other.taps[0]);

    if (frozenTap !== null) {
        earlier.push(...standing.taps.filter((tap) => tap.momentMs < frozenTap.momentMs && tap.deviceId !== frozenTap.deviceId));
    }

    earlier.sort((a, b) => compare([a.momentMs, a.eventId], [b.momentMs, b.eventId]));

    return {
        finish: {
            eventId: first.eventId,
            deviceId: first.deviceId,
            momentMs: first.momentMs,
            lastMomentMs: Math.max(...standing.taps.map((tap) => tap.momentMs)),
            tapIds: standing.taps.map((tap) => tap.eventId),
            continued: standing.continued,
        },
        earlierElsewhere: earlier.map((tap) => tap.eventId),
        continuedMomentsMs,
        countingFinishes,
    };
}

/**
 * How long "I tapped by mistake" is still offered - on the server's clock, so a reload keeps the window.
 */
export function undoLeftMs(finish, serverNowMs) {
    if (!finish || !Number.isFinite(finish.momentMs) || !Number.isFinite(serverNowMs)) {
        return 0;
    }

    return Math.max(0, finish.momentMs + UNDO_WINDOW_MS - serverNowMs);
}

/**
 * Whether "I tapped by mistake" undoes the tap now: within the undo window, and not the Finished tap itself or the
 * second tap of a double tap (UNDO_GUARD_MS).
 */
export function undoAccepted(finish, serverNowMs) {
    return undoLeftMs(finish, serverNowMs) > 0 && serverNowMs - finish.momentMs >= UNDO_GUARD_MS;
}

/**
 * How long "I tapped by mistake" is still not taken (UNDO_GUARD_MS after the tap) - while it is not, the button shows
 * it (disabled, with its seconds) rather than swallowing a tap. 0 once it is taken, and outside the undo window.
 */
export function undoGuardLeftMs(finish, serverNowMs) {
    if (undoLeftMs(finish, serverNowMs) <= 0) {
        return 0;
    }

    return Math.max(0, finish.momentMs + UNDO_GUARD_MS - serverNowMs);
}

function hasRound(state) {
    return state !== null && typeof state === 'object' && state.round !== null && typeof state.round === 'object';
}

/**
 * What somebody reads who is not in the round (docs/features/online-competitions/venue-parts.md §9, the server's words:
 * templates/compete/_screens_other.html.twig): nothing of a pair or team ('not_entered'), nobody to play with yet ('nobody', while the round
 * runs 'nobody_late', once it is over 'nobody_over'),
 * a host still confirms whom they play with ('host'), the round runs already without that word ('host_late'), or it ended
 * before it ('not_confirmed' - by the time limit at once, the state says so a moment later).
 *
 * @param {object|null} state
 * @param {object} view   deriveView(state, serverNow)
 * @returns {'not_entered'|'nobody'|'nobody_late'|'nobody_over'|'host'|'host_late'|'not_confirmed'}
 */
export function waitsFor(state, view) {
    const round = state?.round ?? null;

    if (round?.notConfirmed === true || (round?.awaits === 'to_confirm' && view?.screen === 'ended')) {
        return 'not_confirmed';
    }

    if (round?.awaits === 'to_confirm') {
        return view?.screen === 'running' ? 'host_late' : 'host';
    }

    if (round?.awaits !== 'nobody') {
        return 'not_entered';
    }

    return { running: 'nobody_late', ended: 'nobody_over' }[view?.screen] ?? 'nobody';
}

/**
 * The screen.
 *
 * @param {object} input
 * @param {object|null} input.state            the participant state (implementation-plan.md §3.1)
 * @param {object} input.view                  deriveView(state, serverNow)
 * @param {boolean} input.consent
 * @param {Progress} input.progress
 * @param {boolean} [input.takenOver]          the link is active on another device
 * @param {boolean} [input.linkDead]           the token opens nothing any more
 * @param {boolean} [input.secondScreen]       this device is a second screen (live video): it watches, records nothing
 * @param {object|null} [input.finish]         the finish the page stands on, of whichever device (pageFinish()) - left
 *                                             out: this device's own taps, the server's count for a device without any
 * @param {boolean} [input.asksReady]          the round asks for "I'm ready" (asksReadyOf()) - off: no Get ready screen,
 *                                             the lobby until the page is ready by itself (autoReadyStep())
 * @param {boolean} [input.heldElsewhere]      another device holds the entry and this one is not ready (the heartbeat's
 *                                             `takenOverBy`) - without the step it is the "taken over" screen, whose
 *                                             "Use this device instead" is the person's choice
 * @returns {string} one of SCREENS
 */
export function screenFor({ state, view, consent, progress, takenOver = false, linkDead = false, secondScreen = false, finish: shownFinish = undefined, asksReady = true, heldElsewhere = false }) {
    if (linkDead) {
        return 'dead_link';
    }

    if (!hasRound(state)) {
        return 'no_round';
    }

    if (state.entry === null || typeof state.entry !== 'object') {
        return 'not_entered';
    }

    const ready = progress?.ready === true;
    const finish = currentFinish(progress);
    // This device's own taps decide (an undo or "keep puzzling" may not have reached the state held yet); the server's
    // count stands in only for a device that recorded none - a tap on another device, or this one's memory was cleared.
    // With the state's taps of every device (venue.md §4) the finish the page stands on decides (pageFinish())
    const tappedHere = (progress?.finishes ?? []).length > 0;
    const finished = shownFinish !== undefined
        ? shownFinish !== null
        : finish !== null || (!tappedHere && Number(state.entry.taps ?? 0) > 0);

    // The extra time (docs/features/online-competitions/extra-time.md): the round ended at the limit, as on the server, and
    // whoever is not done keeps going on the round's screens until it ends - "I have not finished" (pageStop()) asks for
    // the pieces. Pieces count there only while a stop stands: a stop taken back takes its pieces along
    const extra = view?.screen === 'ended' && view.inExtraTime === true;
    const stop = extra ? pageStop(state, progress) : null;
    const reported = (localPiecesStand(state, progress, view)
        || (state.entry.reportedPieces !== null && state.entry.reportedPieces !== undefined))
        && (!extra || stop !== null);

    // Watching next to the camera phone - the round's clock to its end, never Finished. In a pair/team also what the team's
    // phone recorded, and how the round ended: the pieces question is that phone's
    if (secondScreen) {
        if (!isTeamRound(state)) {
            return 'second_screen';
        }

        return (view?.screen === 'ended' && !extra) || (extra && reported) ? 'after' : (finished ? 'finished' : 'second_screen');
    }

    // A person decided the result (personDecision()): it is shown as final - no pieces question, no Finished button
    const decided = personDecision(state) !== null;

    if (view?.screen === 'ended' && !extra) {
        // Still puzzling when the time ran out: the pieces question - for a page that took part in the round
        return ready && consent && !finished && !reported && !decided ? 'timeup' : 'after';
    }

    // Answered already, or a person decided: it is over for this page. A page not ready (a new or reloaded device) gets
    // ready and takes over as while the round runs - the extra time is still the round
    if (extra && (reported || decided)) {
        return 'after';
    }

    // Said before the photos are asked for: a Done button that another device let go never agreed to them (venue.md §4).
    // In a pair/team the phone that took the place is a partner's: its result is this page's too
    if (ready && takenOver) {
        return finished && isTeamRound(state) ? 'finished' : 'taken_over';
    }

    // Another phone of the pair/team finished it (whoever joined them may open the page later): the result, not how it works
    if (!ready && finished && !tappedHere && isTeamRound(state)) {
        return 'finished';
    }

    if (!consent) {
        return 'welcome';
    }

    if (!ready) {
        if (asksReady) {
            return 'checklist';
        }

        // No "I'm ready" step (ready-step.md): the lobby - the page says it is ready by itself in a moment. A start that
        // came meanwhile shows GO until then (a page opened late), never a Finished button of a page that is not ready
        if (heldElsewhere) {
            return 'taken_over';
        }

        return ['countdown', 'running'].includes(view?.screen) || extra ? 'countdown' : 'waiting';
    }

    if (extra) {
        if (finished) {
            // Finished within the limit: over at the limit, as without extra time - once its undo window has passed
            const tap = shownFinish ?? finish;
            const nowMs = view.startedAtMs + view.totalMs;
            const lastMs = Number.isFinite(tap?.lastMomentMs) ? tap.lastMomentMs : tap?.momentMs;
            const inTime = Number.isFinite(tap?.momentMs) && tap.momentMs <= view.endsAtMs;

            return inTime && nowMs - lastMs >= UNDO_WINDOW_MS ? 'after' : 'finished';
        }

        return stop !== null ? 'timeup' : 'running';
    }

    switch (view?.screen) {
        case 'countdown':
            return 'countdown';
        case 'running':
            if (Number.isFinite(view.elapsedMs) && view.elapsedMs < GO_SHOWN_MS) {
                return 'countdown';
            }

            return finished || decided ? 'finished' : 'running';
        default:
            return 'waiting';
    }
}

// A page that never tapped "I'm ready" gets ready by itself at the countdown (ready-step.md): it waits this long for the
// clock's sync that is on its way (taps are measured on the synced clock), then goes on without it and says so
export const AUTO_READY_CLOCK_WAIT_MS = 4000;

/**
 * Whether the round asks the puzzlers to tap "I'm ready" (ready-step.md) - the state's `round.settings.asksReady`, sent
 * only when it is off: a missing key (every round of before) = on.
 */
export function asksReadyOf(state) {
    return state?.round?.settings?.asksReady !== false;
}

/**
 * Whether this page says it is ready by itself (ready-step.md), the same `device.ready` as the tap's but marked `auto`:
 * - `'now'`: go - in a round without the step as soon as the clock is synced (the lobby); with the step only once the
 *   round counts down or runs (the step is informative, it never keeps anybody out) - then with the synced clock and
 *   the camera on, or after AUTO_READY_CLOCK_WAIT_MS without them (the page warns of the clock, the camera bar asks for
 *   the camera, and a host checks the result: `no_camera`);
 * - `'wait'`: not yet - the clock is syncing, the camera opening, or no heartbeat answered yet who holds the entry;
 * - `null`: not by itself - ready already, the welcome not done, no entry, an organiser's preview, a second screen, a
 *   dead link, a round that is over, a start not coming in a round with the step, or **another device holds the entry**:
 *   a ready of the page never takes it from the phone that competes (a pair's/team's other phone, the person's other
 *   device) - this one follows as it always did, "Use this device instead" stays the person's choice. A device of a
 *   pairing that is only the Done button never takes the entry (venue.md §4): it goes on.
 *
 * @param {object} input
 * @param {boolean} input.asksReady       asksReadyOf()
 * @param {object} input.view             deriveView()
 * @param {boolean} input.ready           progress.ready
 * @param {boolean} input.welcomeDone     consent / the intro read
 * @param {boolean} input.hasEntry        the state names the person's entry in the round
 * @param {boolean} [input.preview]
 * @param {boolean} [input.linkDead]
 * @param {boolean} [input.secondScreen]
 * @param {boolean} input.holderKnown     a heartbeat answered since the page loaded (its `takenOverBy`)
 * @param {boolean} input.heldElsewhere   that answer named another device
 * @param {boolean} [input.controls]      this device is the Done button of a pairing
 * @param {boolean} [input.cameraMissing] ... and no other device of it films (cameraMissing())
 * @param {boolean} input.clockSynced     clock_sync.js quality().synced
 * @param {boolean} [input.withCamera]    this device films in a camera round (not the Done button of a pairing)
 * @param {boolean} [input.cameraLive]    ... and its camera is on
 * @param {number} [input.waitedMs]       since this page first waited for a start that came (countdown or running)
 * @returns {'now'|'wait'|null}
 */
export function autoReadyStep({ asksReady, view, ready, welcomeDone, hasEntry, preview = false, linkDead = false, secondScreen = false, holderKnown, heldElsewhere, controls = false, cameraMissing = false, clockSynced, withCamera = false, cameraLive = false, waitedMs = 0 }) {
    // The extra time is still the round (extra-time.md): a device that comes in it gets ready as in a running round
    if (ready || !welcomeDone || !hasEntry || preview || linkDead || secondScreen || (view?.screen === 'ended' && view.inExtraTime !== true)) {
        return null;
    }

    const starting = view?.screen === 'countdown' || view?.screen === 'running' || view?.inExtraTime === true;

    if (asksReady && !starting) {
        return null;
    }

    // Who holds the entry comes with the first heartbeat answer. Before the start it waits for it; once the round counts
    // down or runs, no answer (heartbeats failing or slow around GO) never holds a puzzler back from starting: after the
    // same 4 s as the clock it goes on - the server keeps such a ready from an entry another device holds
    // (OnlineAutoReadyRule), and the next answer that names another device still sends this one to "taken over"
    if (!holderKnown) {
        return starting && waitedMs >= AUTO_READY_CLOCK_WAIT_MS ? 'now' : 'wait';
    }

    if (heldElsewhere && !controls) {
        return null;
    }

    // The Done button of a pairing waits for the device that films (cameraMissing()) - until the start: then it goes on,
    // and the review holds what nobody filmed (`no_camera`)
    if (controls && cameraMissing && !starting) {
        return 'wait';
    }

    // A device that films says so with its ready - one ready by itself without the camera on is held for a host
    // (`no_camera`, OnlineReviewAssessment): so it waits for the camera that is opening, in the lobby as long as it takes
    const cameraOk = !withCamera || cameraLive;

    if (clockSynced && cameraOk) {
        return 'now';
    }

    return starting && waitedMs >= AUTO_READY_CLOCK_WAIT_MS ? 'now' : 'wait';
}

/**
 * A phone of a pair/team that only follows the one that competes for it: never ready, replaced by that one, or a second
 * screen. It reads the team's result and takes part in nothing: no camera, no undo, no "Keep puzzling" - until its person
 * taps "I'm ready" or "Use this device instead". Never one person's own devices.
 */
export function followsTeam({ state, ready, takenOver = false, secondScreen = false }) {
    return isTeamRound(state) && (ready !== true || takenOver || secondScreen);
}

/**
 * A pair's/team's phone that is not ready yet still films where it gets ready - its camera goes with its ready
 * (autoReadyStep() waits for it): on the Get ready screen - with the step an unready page is always on it, also while
 * the round counts down or runs (screenFor()) - and without that step (ready-step.md) in the lobby and the countdown,
 * once a heartbeat said nobody else holds the entry. A phone that knows another one competes films nothing.
 *
 * @param {object} input
 * @param {string} input.screen
 * @param {boolean} input.ready          progress.ready
 * @param {boolean} input.asksReady      asksReadyOf()
 * @param {boolean} input.holderKnown    a heartbeat answered who holds the entry
 * @param {boolean} input.heldElsewhere  ... and named another device
 */
export function filmsBeforeReady({ screen, ready, asksReady, holderKnown, heldElsewhere }) {
    return screen === 'checklist' || (ready !== true && !asksReady && holderKnown && !heldElsewhere);
}

/**
 * What a page that is not ready yet says of the start: 'countdown' / 'live', null = nothing. On the welcome screen too -
 * a start ahead of its time finds people there whose page stayed with the round before (README §5.4 "After a round")
 */
export function startBanner(screen, view) {
    if (!['welcome', 'checklist'].includes(screen)) {
        return null;
    }

    return { countdown: 'countdown', running: 'live' }[view?.screen] ?? null;
}

/**
 * The next moment (server time) the round's clock on screen changes: the countdown's next digit (GO at the start
 * itself), the stopwatch's next second, the end of GO_SHOWN_MS - null while nothing counts (no start, ended). The page
 * renders at that very frame instead of within its usual 50 ms, so GO and every second appear on time
 * (README §5.2: phones side by side within ±100 ms) - measured 2026-10-13: GO up to 50 ms late without it.
 *
 * @param {object} view           deriveView()
 * @param {number} serverNowMs
 * @returns {number|null}
 */
export function nextDisplayChangeAt(view, serverNowMs) {
    const startedAtMs = view?.startedAtMs;

    // The extra time's clock runs on (the total, extra-time.md): its next second, or its end
    if (view?.inExtraTime === true && Number.isFinite(startedAtMs) && Number.isFinite(serverNowMs)) {
        return Math.min(startedAtMs + (Math.floor((serverNowMs - startedAtMs) / 1000) + 1) * 1000, view.extraEndsAtMs);
    }

    if (!Number.isFinite(startedAtMs) || !Number.isFinite(serverNowMs) || view.screen === 'ended') {
        return null;
    }

    if (serverNowMs < startedAtMs) {
        // The digit shown is ceil(left / 1000): the next one comes when `left` reaches the whole second below it
        return startedAtMs - (Math.ceil((startedAtMs - serverNowMs) / 1000) - 1) * 1000;
    }

    const nextSecond = startedAtMs + (Math.floor((serverNowMs - startedAtMs) / 1000) + 1) * 1000;
    const goEnds = startedAtMs + GO_SHOWN_MS;

    return serverNowMs < goEnds ? Math.min(nextSecond, goEnds) : nextSecond;
}

// Several devices on one link (README §5.4): the device that said "I'm ready" last holds it. After this device claimed
// it ("I'm ready", "Use this device instead"), a heartbeat answer naming another device is believed only once the claim
// was stored by the server and this long has passed since - a heartbeat sent earlier may have been answered from before
// the claim. So a device never gives way to an answer older than its own claim (no flapping when two devices fight),
// and the device that lost the link learns it at its next heartbeat (every 15 s): ≤ 15 s + a round trip after the other
// device's claim was stored, and when it had claimed itself just before, a heartbeat goes again when the grace ends
// (≤ the grace + a round trip after its own claim was stored) - always under 20 s.
export const TAKEOVER_GRACE_MS = 3000;

/**
 * What a heartbeat's answer says about the link: is another device holding it (`otherDeviceActive` - the checklist's
 * "in use on another device"), was this device taken over (`takenOver` - it stops recording and says so), and when to
 * ask again (`recheckAt`: an answer set aside during the grace).
 *
 * `takenOver` is never undone by an answer: only this device's own claim takes the link back - a stale answer must
 * never make two devices record.
 *
 * @param {object} input
 * @param {string|null} input.activeDevice      the answer's `takenOverBy`
 * @param {string} input.deviceId
 * @param {boolean} input.ready                 "I'm ready" was tapped on this device
 * @param {boolean} input.takenOver             what the page shows now
 * @param {{pending: boolean, ackedAt: number|null}|null} [input.claim]   this page's last claim (null: none since it
 *                                              loaded - a reload of a ready page claims nothing)
 * @param {number} input.beatSentAt             when the heartbeat was sent (Date.now() of this device)
 * @returns {{otherDeviceActive: boolean, takenOver: boolean, recheckAt: number|null}}
 */
export function takeoverVerdict({ activeDevice, deviceId, ready, takenOver, claim = null, beatSentAt }) {
    const other = typeof activeDevice === 'string' && activeDevice !== '' && activeDevice !== deviceId;

    if (!other || !ready || takenOver) {
        return { otherDeviceActive: other, takenOver, recheckAt: null };
    }

    if (claim !== null && claim !== undefined) {
        // The server has not stored this device's claim yet - the answer says nothing about it
        if (claim.pending) {
            return { otherDeviceActive: true, takenOver: false, recheckAt: null };
        }

        const trustedFrom = (Number.isFinite(claim.ackedAt) ? claim.ackedAt : 0) + TAKEOVER_GRACE_MS;

        if (!Number.isFinite(beatSentAt) || beatSentAt < trustedFrom) {
            return { otherDeviceActive: true, takenOver: false, recheckAt: trustedFrom };
        }
    }

    return { otherDeviceActive: true, takenOver: true, recheckAt: null };
}

// Requests in a row that went wrong before the status line says so - one is a hiccup
export const CONNECTION_FAILURES_SHOWN = 2;

/**
 * The status line's connection (README §5.5): `offline` only when the network is down - the browser says so, or
 * requests got no answer at all (a captive portal's page counts as none); `problem` when the server answered with an
 * error or a refusal to wait (5xx, 429 …) - the page keeps retrying; `online` otherwise.
 *
 * @param {{online: boolean, noAnswers: number, failedAnswers: number}} input   failures in a row, by kind
 * @returns {'online'|'offline'|'problem'}
 */
export function connectionStatus({ online, noAnswers = 0, failedAnswers = 0 }) {
    if (online === false || noAnswers >= CONNECTION_FAILURES_SHOWN) {
        return 'offline';
    }

    return failedAnswers >= CONNECTION_FAILURES_SHOWN ? 'problem' : 'online';
}

/**
 * What an API answer (compete_api.js) says about the connection: `ok` (it answered - a refusal of ours included),
 * `none` (no answer, or a page that is not ours - a captive portal), `failed` (an error, or a refusal to wait).
 */
export function answerReach(answer) {
    switch (answer?.kind) {
        case 'ok':
        case 'client':
        case 'forbidden':
            return 'ok';
        case 'server':
            return 'failed';
        default:
            return 'none';
    }
}

/**
 * Screens on which the camera runs (and the preview is shown).
 */
export function cameraWanted(screen, practiceActive = false) {
    return practiceActive || ['checklist', 'waiting', 'countdown', 'running', 'finished', 'timeup'].includes(screen);
}

// The screens a ready participant waits and competes on: the start's beeps, GO and the time's-up alarm play here, and
// the screen must not lock (a locked phone stops the camera)
export const WAKE_SCREENS = ['waiting', 'countdown', 'running', 'finished'];

// The place of "Tap here once" stays while the finger that tapped is down, and until the click it makes has come: taken
// away at once the page moved up under it, and the button it was on never got its click
export const WAKE_TAP_HOLD_MS = 400;

/**
 * Keeps that place: `down` with the first tap while it was shown, `up` when the finger is lifted or the tap cancelled,
 * `held` until WAKE_TAP_HOLD_MS after that. One tap only - later ones never bring it back.
 */
export class TapHold {
    #until = null;

    down() {
        this.#until = Infinity;
    }

    up(now) {
        if (this.#until === Infinity) {
            this.#until = now + WAKE_TAP_HOLD_MS;
        }
    }

    held(now) {
        return this.#until !== null && now < this.#until;
    }
}

/**
 * A tap's moment on performance.now()'s clock: the event's own timestamp (taken when the finger touched, before any
 * handler ran) - unless an old engine gives an epoch value or a stale one.
 */
export function tapMoment(event, now = performance.now()) {
    const stamp = event?.timeStamp;

    return Number.isFinite(stamp) && stamp > 0 && stamp <= now + 1 && now - stamp < 1000 ? stamp : now;
}

/**
 * The Finished button's tap: the finish is its click - a tap completed on the button - never the touch alone, so a
 * scroll that starts on the button (the browser cancels the pointer, no click comes) or an accidental touch records
 * nothing. Its moment stays the touch's: press() keeps the pointerdown's, used when the click follows it within
 * FINISH_TAP_MS; a click without one (a keyboard, a screen reader) or after a long press counts from itself.
 */
export class FinishTap {
    #pressedAt = null;

    press(event, now = performance.now()) {
        this.#pressedAt = (event?.button ?? 0) === 0 ? tapMoment(event, now) : null;
    }

    cancel() {
        this.#pressedAt = null;
    }

    /**
     * The click's finish moment (performance.now()'s clock); the press is used once
     */
    click(event, now = performance.now()) {
        const pressedAt = this.#pressedAt;
        this.#pressedAt = null;

        if ((event?.detail ?? 0) > 0 && pressedAt !== null && now - pressedAt >= 0 && now - pressedAt < FINISH_TAP_MS) {
            return pressedAt;
        }

        return tapMoment(event, now);
    }
}

/**
 * "Tap here once" (README §5.5 "Browser realities"): a page that loads again - a reload, the browser bringing a
 * discarded tab back - has no sound (browsers play nothing before a tap) and, in Safari, no screen lock until the
 * participant touches it, though "I'm ready" was tapped long ago. Shown to a ready participant on the round's screens
 * until the first touch of this page (which unlocks the sound and asks for the lock) - not in a practice (its own tap
 * unlocked them), never twice.
 *
 * @param {object} input
 * @param {boolean} input.ready          "I'm ready" was tapped on this device (the progress survives a reload)
 * @param {string} input.screen          screenFor()
 * @param {boolean} [input.practice]
 * @param {boolean} input.touched        a tap on this page since it loaded
 * @param {boolean} input.soundLocked    the beeps are not unlocked
 * @param {string} input.wakeLock        wake_lock.js state
 */
export function wakeTapNeeded({ ready, screen, practice = false, touched, soundLocked, wakeLock }) {
    if (ready !== true || practice || touched || !WAKE_SCREENS.includes(screen)) {
        return false;
    }

    // Held, being asked for, or impossible on this browser: a tap would not change the lock
    return soundLocked || !['active', 'pending', 'unsupported'].includes(wakeLock);
}

/**
 * What "Tap here once" promises, by the round (stream RP): before GO the start (`start`), while it runs time's up
 * (`timeup`) - after the end nothing (null): the page then shows time's up or the after screen, where no sound is left
 * to wait for and the screen may lock, so wakeTapNeeded() never asks there.
 *
 * @param {object} view   round_state.js deriveView()
 * @returns {'start'|'timeup'|null}
 */
export function wakeTapText(view) {
    // In the extra time the end of it still sounds (extra-time.md)
    if (view?.inExtraTime === true) {
        return 'timeup';
    }

    if (view?.screen === 'ended') {
        return null;
    }

    return view?.screen === 'running' ? 'timeup' : 'start';
}

// A page (re)opened during the round (stream RP, `page.reloaded`): it waits this long for a synced clock before it
// judges by the phone's own; the gone time of a mark older than RELOAD_GONE_MAX_MS is not known
export const RELOAD_DECIDE_WITHIN_MS = 10000;
export const RELOAD_GONE_MAX_MS = 24 * 60 * 60 * 1000;
const ALIVE_PREFIX = 'msp-compete-alive:';

/**
 * Whether a page that loaded while the round's clock said `view` (at the load moment) reports `page.reloaded`: a
 * device that was ready (the progress survives a reload), the round running - never an organiser's preview, a second
 * screen or a practice (which records nothing).
 */
export function reloadReported({ ready, view, preview = false, secondScreen = false, practice = false }) {
    return ready === true && !preview && !secondScreen && !practice && (view?.screen === 'running' || view?.inExtraTime === true);
}

/**
 * The page is alive in this round on this device at `atMs` (Date.now()) - kept at every heartbeat, when it goes hidden
 * and when it goes away (pagehide): the next page of the round reads how long it was gone (goneSince()).
 */
export function markAlive(storage, participantId, roundId, atMs) {
    return roundId ? write(storage, ALIVE_PREFIX + participantId, { roundId, atMs }) : false;
}

/**
 * How long the page of this round was gone before this one loaded (ms) - null when the device does not know (no mark,
 * another round's, a clock that went back, older than RELOAD_GONE_MAX_MS).
 */
export function goneSince(storage, participantId, roundId, nowMs) {
    const mark = read(storage, ALIVE_PREFIX + participantId);
    const goneMs = Number.isFinite(mark?.atMs) ? nowMs - mark.atMs : NaN;

    return mark?.roundId === roundId && goneMs >= 0 && goneMs <= RELOAD_GONE_MAX_MS ? Math.round(goneMs) : null;
}

// ---- two devices (docs/features/online-competitions/venue.md §4)

// What this device is for, kept per participant on the device: `both` (films and has Done - a device alone, as before
// two devices), `camera` (films; the Done button is on the other device), `controls` (the clock, Done and undo; no camera)
export const DEVICE_MODES = ['both', 'camera', 'controls'];
const DEVICE_MODE_PREFIX = 'msp-compete-device:';
// A camera device with a partner keeps this much of the round in its frame buffer: a Done made on the other device reaches
// it up to ~15 s late (the push, else its poll) - about 12 MB at ~10 fps, capped
export const PAIRED_BUFFER_SECONDS = 60;
export const PAIRED_BUFFER_MAX_BYTES = 16 * 1024 * 1024;
// While a round of a pairing runs, every device fetches the state this often besides the push (with up to 2 s of jitter)
export const PAIRED_POLL_MS = 15000;
// A result that came late waits for the organiser: the page asks for their decision
export const HOST_POLL_MS = 30000;
// The other device of a pair was not heard of for a moment: is it gone, or was it one lost beat?
export const PARTNER_POLL_MS = 5000;
// A Done is confirmed 30 s after it arrived (OnlineAutoConfirmTiming::DELAY_MS): first asked right after that, then often
// - the page says "recorded" only once the server did. After CONFIRM_LONG_MS it says a person looks at it.
export const CONFIRM_FIRST_MS = 32000;
export const CONFIRM_POLL_MS = 5000;
export const CONFIRM_LONG_MS = 120000;
// Nothing tells a phone that a person decided its result (the review, the results desk, qualified, published - no push):
// while one may still come, the page asks this often (personDecision()), for this long after its finish or pieces
export const DECISION_POLL_MS = 60000;
export const DECISION_WATCH_MS = 2 * 60 * 60 * 1000;
// The same without the live board, which tells a page of it at once ("Live results" off): as often as that board is read
// without a live stream
export const DESK_POLL_MS = 20000;
// While the pairing code is on screen, the page looks this often whether the other device came
export const PAIRING_POLL_MS = 3000;

export function loadDeviceMode(storage, participantId) {
    const mode = read(storage, DEVICE_MODE_PREFIX + participantId)?.mode;

    return DEVICE_MODES.includes(mode) ? mode : 'both';
}

export function saveDeviceMode(storage, participantId, mode) {
    return write(storage, DEVICE_MODE_PREFIX + participantId, { mode: DEVICE_MODES.includes(mode) ? mode : 'both' });
}

/**
 * The page was opened from a pairing (`/pair` sends it to the personal link with `#paired`): this device is the Done
 * button of the pair.
 */
export function openedFromPairing(hash) {
    return String(hash ?? '').replace(/^#/, '') === 'paired';
}

/**
 * The other devices of the entry that compete in a pairing with this one (the state's `entry.devices`) - never one it is
 * no longer paired with ("Use only this device": its row stays for the review).
 */
export function partnerDevices(state, deviceId) {
    const devices = Array.isArray(state?.entry?.devices) ? state.entry.devices : [];
    const linked = codePartners(state, deviceId);

    return devices.filter((device) => device && typeof device.deviceId === 'string' && device.deviceId !== deviceId
        && (linked === null || linked.includes(device.deviceId)));
}

/**
 * The state without the pairs this device ended by itself ("Use only this device") until the server's own state no
 * longer lists them - each as `shown|typed`.
 *
 * @param {object|null} state
 * @param {Set<string>} ended   loses what the state no longer lists
 */
export function withoutEndedPairs(state, ended) {
    const pairs = state?.entry?.pairs;

    if (ended.size === 0 || !Array.isArray(pairs)) {
        return state;
    }

    const listed = new Set(pairs.map(pairKey));

    for (const key of [...ended]) {
        if (!listed.has(key)) {
            ended.delete(key);
        }
    }

    return ended.size === 0 ? state : { ...state, entry: { ...state.entry, pairs: pairs.filter((pair) => !ended.has(pairKey(pair))) } };
}

export function pairKey(pair) {
    return `${pair[0]}|${pair[1]}`;
}

/**
 * Another device ended this one's pairing between two states: it was paired, and the server says it is not any more.
 */
export function unpairedElsewhere(before, after, deviceId) {
    const linked = codePartners(after, deviceId);

    return before?.round?.id === after?.round?.id && (codePartners(before, deviceId) ?? []).length > 0 && linked !== null && linked.length === 0;
}

// A device of a pairing beats every 15 s while the round runs: from the first on it is asked about more often, from the
// second on the filming device gives its own Finished button the full size, from the third on it is said in words
export const PARTNER_SUSPECT_MS = 16000;
export const PARTNER_SILENT_MS = 20000;
export const PARTNER_GONE_MS = 45000;

/**
 * How long the device this one relies on was not heard of (venue.md §4): for the Done button the one that films, for the
 * one that films the others. Judged at the moment the server answered, never against the running clock - a page whose own
 * answers stop claims nothing new. Null: nobody to judge, or the server does not know now.
 */
export function partnerSilenceMs({ mode, state, deviceId }) {
    const partners = partnerDevices(state, deviceId);
    const filming = mode === 'controls' ? partners.filter((device) => device.camera === true) : [];
    const watched = filming.length > 0 ? filming : partners;
    const atMs = state?.serverNowMs;

    if (watched.length === 0 || !Number.isFinite(atMs) || watched.some((device) => !Number.isFinite(device.lastSeenMs))) {
        return null;
    }

    return Math.max(0, atMs - Math.max(...watched.map((device) => device.lastSeenMs)));
}

/**
 * What a device of a pairing shows (venue.md §4) - its mode is what it is *for*, this is what stands on the page. **The one
 * place that decides whether the other device answers**: the warning, the Devices panel's line and the size of Finished
 * all read it, so they never disagree.
 * - `look`: `camera` (films: the picture and a Finished button), `controls` (the clock and Finished, no camera), `both` (a
 *   device alone). A round without a camera films nothing: every device is simply a timer (`both`), whatever it is for;
 * - `partner`: `answers` / `silent` (not heard of for PARTNER_GONE_MS, `silentSinceMs` = when it was last, on the server's
 *   clock) / null (no partner, or the server does not say). `heard` false (this page itself has no answers, or got them
 *   back only just now) claims nothing new: a partner that answered goes on answering;
 * - `finish`: Finished is on every device - `small` only while this one films and its Done button answers (full from
 *   PARTNER_SILENT_MS on, before anything is said);
 * - `gone`: the one warning that fits this device, only while the partner is `silent` - `camera` on the Done button
 *   (nobody films now: "no pictures are taken"), `finish` on the filming device (use Finished here). Never on a device
 *   that does both: it needs nobody.
 */
export function deviceLook({ mode, state, deviceId, heard = true }) {
    const plan = devicePlan({ mode, state, deviceId });
    const look = cameraModeOf(state) === CAMERA_NONE ? 'both' : plan.mode;
    const silence = partnerSilenceMs({ mode: plan.mode, state, deviceId });
    const silent = heard && silence !== null && silence >= PARTNER_GONE_MS;
    const partner = silence === null ? null : (silent ? 'silent' : 'answers');

    return {
        look,
        partner,
        silentSinceMs: silent ? state.serverNowMs - silence : null,
        finish: look === 'camera' && (silence === null || silence < PARTNER_SILENT_MS) ? 'small' : 'full',
        gone: !silent || look === 'both' ? null : (look === 'controls' ? 'camera' : 'finish'),
        partnerGone: silent,
    };
}

/**
 * The devices this one was paired with by a code (the state's `entry.pairs`, the server's record - the twin of
 * OnlineDevicePairs::partnersOf()): a chain of codes counts. Null while the state does not say (no round, not entered).
 *
 * @returns {string[]|null}
 */
export function codePartners(state, deviceId) {
    const pairs = state?.entry?.pairs;

    if (!Array.isArray(pairs)) {
        return null;
    }

    const group = new Set([deviceId]);
    let size;

    do {
        size = group.size;

        for (const [shown, typed] of pairs) {
            if (group.has(shown) || group.has(typed)) {
                group.add(shown);
                group.add(typed);
            }
        }
    } while (group.size > size);

    group.delete(deviceId);

    return [...group];
}

/**
 * How many codes this device showed or typed that were used - one more while its code is on screen: the other device came.
 */
export function pairingsOf(state, deviceId) {
    const pairs = Array.isArray(state?.entry?.pairs) ? state.entry.pairs : [];

    return pairs.filter((pair) => Array.isArray(pair) && pair.includes(deviceId)).length;
}

/**
 * Where this device stands in a pairing: `paired` (a mode of its own, or another device of the entry competes with it),
 * `partner` (one other device, the first), whether it films (`films`), has Done (`controls`) and the sound (`sound` - the
 * state's word once it knows this device; before that the Done-button device has it, a device alone always).
 *
 * @returns {{paired: boolean, partner: object|null, films: boolean, controls: boolean, sound: boolean}}
 */
export function devicePlan({ mode: chosen, state, deviceId }) {
    const partners = partnerDevices(state, deviceId);
    const mode = effectiveMode(chosen, partners, codePartners(state, deviceId));
    const paired = mode !== 'both' || partners.length > 0;
    const own = ownDevice(state, deviceId);
    const films = mode !== 'controls';
    const controls = mode !== 'camera';
    let sound = !paired || mode === 'controls';

    if (paired && own !== null && typeof own.sound === 'boolean') {
        sound = own.sound;
    } else if (paired && mode === 'both') {
        sound = !partners.some((device) => device.sound === true);
    }

    return { paired, partner: partners[0] ?? null, films, controls, sound, mode };
}

function ownDevice(state, deviceId) {
    return (Array.isArray(state?.entry?.devices) ? state.entry.devices : []).find((device) => device?.deviceId === deviceId) ?? null;
}

/**
 * The mode as it counts now:
 * - a device kept as `camera` whose entry has no other device (the next round before the other device is ready, another
 *   day) films AND has Done - never a camera device without a Done button anywhere;
 * - a device the server does not know as paired (`linked` empty - the link was made anew, it was opened without a code)
 *   is a device alone: films and has Done, whatever it was before.
 *
 * @param {string} mode
 * @param {object[]} partners       partnerDevices()
 * @param {string[]|null} linked    codePartners() - null: not known now, the mode stays
 */
export function effectiveMode(mode, partners, linked = null) {
    if (linked !== null && linked.length === 0) {
        return 'both';
    }

    return mode === 'camera' && partners.length === 0 ? 'both' : mode;
}

/**
 * The Done-button device of a camera round that no other device of its entry films for (venue.md §4): it can not say
 * "I'm ready" - the page says what is missing and offers to film with this device. Never a camera round without a camera.
 */
export function cameraMissing({ mode, state, deviceId }) {
    return devicePlan({ mode, state, deviceId }).mode === 'controls'
        && cameraModeOf(state) !== CAMERA_NONE
        && !partnerDevices(state, deviceId).some((device) => device.camera === true);
}

/**
 * May this device become the Done button now? It was paired with a code, and another device films (a simple-timer round
 * films nothing). A device opened without a code types one first (`/pair`).
 *
 * @returns {'yes'|'pair'|'no'}   `pair`: another device holds the entry, and this one was never paired with it
 */
export function controlsOffer({ mode, state, deviceId, otherDeviceActive = false }) {
    const plan = devicePlan({ mode, state, deviceId });

    if (plan.mode === 'controls') {
        return 'no';
    }

    if ((codePartners(state, deviceId) ?? []).length === 0) {
        return otherDeviceActive ? 'pair' : 'no';
    }

    // Every device of a round without a camera has the Finished button already
    if (cameraModeOf(state) === CAMERA_NONE) {
        return 'no';
    }

    return partnerDevices(state, deviceId).some((device) => device.camera === true) || otherDeviceActive ? 'yes' : 'no';
}

/**
 * Why "I'm ready" can not be tapped yet - the first thing that is missing, in the order it is put right (null: nothing):
 * `camera_clock`, `camera`, `clock` (readiness()), `detection` (the finish detector's test), `partner` (the Done button
 * of a camera round nobody films for).
 */
export function readyBlocker({ camera, clock, mode, detectionBlocks = false, cameraMissing: nobodyFilms = false }) {
    const { cameraOk, clockOk } = readiness(camera, clock, mode);
    const needsCamera = mode !== CAMERA_NONE && !cameraOk;

    if (needsCamera) {
        return clockOk ? 'camera' : 'camera_clock';
    }

    if (!clockOk) {
        return 'clock';
    }

    if (detectionBlocks) {
        return 'detection';
    }

    return nobodyFilms ? 'partner' : null;
}

/**
 * Should a ready device say again what it is? The server does not list it among the entry's devices yet though it was
 * paired meanwhile, or lists it with another Done button / camera than it has now.
 */
export function rolesStale({ mode, state, deviceId }) {
    if ((codePartners(state, deviceId) ?? []).length === 0) {
        return false;
    }

    const plan = devicePlan({ mode, state, deviceId });
    const own = ownDevice(state, deviceId);

    return own === null || own.controls !== plan.controls || (!plan.films && own.camera === true);
}

/**
 * The pairing code on screen still works - the page drops it, and stops looking for the other device, once it has not.
 */
export function pairingLive(pairing, serverNowMs) {
    return pairing !== null && pairing !== undefined && Number.isFinite(pairing.expiresAtMs) && serverNowMs < pairing.expiresAtMs;
}

/**
 * How often the page fetches its state because of a pairing, besides the push and the planned checks - null: not at all.
 * While a live pairing code is on screen often, while a paired round runs or the Done button waits for a camera now and
 * then - more often for the moment the other device is missed -, before the start seldom, and seldom too while a result
 * waits for the organiser; a result not recorded yet is asked about when it may be (nothing pushes either).
 *
 * @param {number|null} [input.partnerSilence]   partnerSilenceMs()
 * @param {boolean} [input.waiting]   ready, the round has not started
 * @param {number|null} [input.confirmIn]   confirmationPollMs()
 */
export function pairingPollMs({ pairing, serverNowMs, paired, running, waitsForCamera, waitsForHost = false, partnerSilence = null, waiting = false, confirmIn = null }) {
    const planned = plannedPollMs({ pairing, serverNowMs, paired, running, waitsForCamera, waitsForHost, partnerSilence, waiting });

    return confirmIn === null ? planned : (planned === null ? confirmIn : Math.min(planned, confirmIn));
}

function plannedPollMs({ pairing, serverNowMs, paired, running, waitsForCamera, waitsForHost, partnerSilence, waiting }) {
    if (pairingLive(pairing, serverNowMs)) {
        return PAIRING_POLL_MS;
    }

    if (paired && (running || waiting) && partnerSilence !== null && partnerSilence >= PARTNER_SUSPECT_MS && partnerSilence < PARTNER_GONE_MS) {
        return PARTNER_POLL_MS;
    }

    if ((paired && running) || waitsForCamera) {
        return PAIRED_POLL_MS;
    }

    return waitsForHost || (paired && waiting) ? HOST_POLL_MS : null;
}

/**
 * The official result a person decided, as the state says it (`entry.decidedByPerson`, the server's
 * OnlineReviewAssessment::decidedByPerson() - confirmed in the review, typed, qualified, published): final on the page,
 * no "Keep puzzling". `{seconds}`, `{piecesPlaced}` or `{didNotStart}` - null: nobody decided (or only the automatic
 * confirmation did).
 *
 * @returns {{seconds?: number, piecesPlaced?: number, didNotStart?: boolean}|null}
 */
export function personDecision(state) {
    const decided = state?.entry?.decidedByPerson;

    if (decided === null || typeof decided !== 'object') {
        return null;
    }

    if (Number.isFinite(decided.seconds) || Number.isFinite(decided.piecesPlaced) || decided.didNotStart === true) {
        return decided;
    }

    return null;
}

/**
 * A host removed the result of the finish this page shows (the state's `entry.noResult`, the server's
 * OnlineReviewAssessment::isWithoutResult()): there is none, and none comes by itself. The state's word about its own finish
 * only - one tapped since is saved until the state knows it.
 *
 * @param {object|null} state
 * @param {{eventId: string}|null} finish   pageFinish()
 */
export function resultRemoved(state, finish) {
    return state?.entry?.noResult === true && personDecision(state) === null
        && (state.entry.finish?.eventId ?? null) === (finish?.eventId ?? null);
}

/**
 * Did the server settle the result this page shows? A person decided it (personDecision()), or it was confirmed by
 * itself - not while what it confirmed is a tap its puzzler took back since ("Keep puzzling"): that result goes. Nor one a
 * host removed (resultRemoved()).
 *
 * @param {FinishTap[]|null} taps   mergeFinishTaps()
 */
export function resultSettled(state, taps) {
    const entry = state?.entry;

    if (personDecision(state) !== null) {
        return true;
    }

    return entry?.review === 'confirmed' && entry.noResult !== true
        && !(taps ?? []).some((tap) => tap.momentMs === entry.confirmedMomentMs && (tap.undone || tap.continued));
}

/**
 * In how long the page asks whether the result was recorded - null: nothing to ask (no result, a person decided it,
 * waiting for the organiser: that has its own poll). Once recorded by itself, and in a round the organiser confirms, it
 * still asks now and then whether a person decided it (DECISION_POLL_MS, for DECISION_WATCH_MS), so the page shows
 * their result as final without a reload.
 *
 * @param {object} input
 * @param {object} input.state
 * @param {{momentMs: number}|null} input.report   resultReport()
 * @param {boolean} input.settled   resultSettled() - or removed for good (resultRemoved()): nothing comes by itself
 * @param {number} input.serverNowMs
 * @param {boolean} [input.decided]   personDecision() !== null
 */
export function confirmationPollMs({ state, report, settled, serverNowMs, decided = false }) {
    if (report === null || decided) {
        return null;
    }

    const age = serverNowMs - report.momentMs;

    if (!autoConfirmOf(state) || settled) {
        return age < DECISION_WATCH_MS ? DECISION_POLL_MS : null;
    }

    if (age < CONFIRM_FIRST_MS) {
        return CONFIRM_FIRST_MS - age;
    }

    return age < CONFIRM_LONG_MS ? CONFIRM_POLL_MS : HOST_POLL_MS;
}

/**
 * In how long the page asks whether a host entered or changed its person's result - null: nothing to ask. The live
 * board tells it at once (board_panel.js tellOwnResult()); this is the net under it, and all there is with "Live results"
 * off:
 * - a person decided while the clock runs: it may be taken back - the page then solves on, with its Finished button;
 * - the page shows its own Done while the clock runs and reads no board: a host may enter another result over it;
 * - the round is over and this page has nothing of its own to show: a host may still enter it.
 *
 * @param {object} input
 * @param {boolean} input.decided     personDecision() !== null
 * @param {object|null} input.report  resultReport()
 * @param {object|null} input.view    deriveView()
 * @param {number} input.serverNowMs
 * @param {boolean} input.boardRead   "Live results" are on
 */
export function deskPollMs({ decided, report, view, serverNowMs, boardRead }) {
    // The extra time polls as the round does (extra-time.md)
    if (view?.screen === 'running' || view?.inExtraTime === true) {
        if (!boardRead) {
            return decided || report !== null ? DESK_POLL_MS : null;
        }

        return decided ? DECISION_POLL_MS : null;
    }

    const watched = view?.screen === 'ended' && Number.isFinite(view.endedAtMs) && serverNowMs - view.endedAtMs < DECISION_WATCH_MS;

    return watched && (decided ? !boardRead : report === null) ? DECISION_POLL_MS : null;
}

/**
 * What this device's mode becomes after a state or a heartbeat (venue.md §4) - one place for every switch the page makes
 * by itself:
 * - a device that is in no pairing the server knows is a device alone (`both`): its mode never outlives the pairing;
 * - the device that showed the pairing code films from the moment the other device typed it (`partnerCame`, once),
 *   unless another device films - it keeps Done until the other one is there (effectiveMode());
 * - a device whose camera another device of the pair took (the heartbeat's holder is a device of the pairing) becomes
 *   the Done button - unless this device chose to film itself and its claim is not through yet (`filmChosen`: the
 *   other device may be dead and still named until this one's claim is stored);
 * - otherwise nothing: "Use only this device" stays `both`, a dead partner's row changes nothing.
 *
 * @returns {string} one of DEVICE_MODES
 */
export function nextDeviceMode({ mode, state, deviceId, partnerCame = false, otherDeviceActive = false, takenOver = false, holder = null, filmChosen = false }) {
    const linked = codePartners(state, deviceId);

    if (linked !== null && linked.length === 0) {
        return 'both';
    }

    if (partnerCame && mode === 'both' && !otherDeviceActive && !takenOver) {
        return 'camera';
    }

    if (takenOver && !filmChosen && mode !== 'controls' && takenByPartner(state, deviceId, holder)) {
        return 'controls';
    }

    return mode;
}

/**
 * The device that holds the entry now (the heartbeat's `takenOverBy`) is another device of this pairing: this one does
 * not show "Opened on another device" - it becomes the Done button (the other one took the camera).
 */
export function takenByPartner(state, deviceId, holder) {
    return typeof holder === 'string' && partnerDevices(state, deviceId).some((device) => device.deviceId === holder);
}

/**
 * What `device.ready` says about the device (venue.md §4): its roles and whether it thinks it competes in a pairing. The
 * server reads the roles of a device paired with a code only (its own record decides, never `paired`).
 */
export function readyRoles({ mode, paired, sound }) {
    // `mode` as it counts now (devicePlan().mode)
    return {
        paired: paired === true,
        roles: { camera: mode !== 'controls', controls: mode !== 'camera', sound: sound === true },
    };
}

/**
 * The taps of another device this camera device should take the photo and the burst for: in the run, not taken back,
 * not done yet and still in its buffer.
 */
export function evidenceWanted(state, progress, deviceId, serverNowMs, bufferMs = PAIRED_BUFFER_SECONDS * 1000) {
    const done = new Set((progress?.evidence ?? []).map((id) => String(id).toLowerCase()));
    const runTaps = Array.isArray(state?.entry?.runTaps) ? state.entry.runTaps : [];

    return runTaps.filter((tap) => tap && typeof tap.eventId === 'string' && tap.deviceId !== deviceId && !tap.undone
        && Number.isFinite(tap.momentMs) && !done.has(tap.eventId.toLowerCase()) && serverNowMs - tap.momentMs < bufferMs);
}

export const CAMERA_REQUIRED = 'required';
export const CAMERA_NONE = 'none';

/**
 * The checklist's verdict: "I'm ready" needs the camera on and the clock synced (README §5.5) - with the simple timer
 * (camera mode `none`, join-link.md §3.1) the synced clock alone.
 *
 * @param {{status: string}|null} camera
 * @param {{synced: boolean}|null} clock   clock_sync.js quality()
 * @param {'required'|'none'} [mode]       cameraModeOf()
 */
export function readiness(camera, clock, mode = CAMERA_REQUIRED) {
    const cameraOk = camera?.status === 'live';
    const clockOk = clock?.synced === true;

    return { cameraOk, clockOk, canBeReady: mode === CAMERA_NONE ? clockOk : cameraOk && clockOk };
}

/**
 * How the round's participants take part (join-link.md §3.1): `required` = the camera on the puzzle, `none` = the
 * simple timer - no camera, no photos, no consent. The state's `round.settings.camera` - a round without the key (every
 * round from before the simple timer, OnlineParticipantSettings) is a camera round.
 */
export function cameraModeOf(state) {
    return state?.round?.settings?.camera === CAMERA_NONE ? CAMERA_NONE : CAMERA_REQUIRED;
}

/**
 * Whether people who have finished can watch this puzzler's camera on the lounge's puzzle wall (venue-parts.md §4,
 * LoungeWall): a camera round with live video and "Participants see each other" on - Get ready says so before "I'm
 * ready" (Jan, 2026-12-20), read from the state of the round shown, so a round without it never says it.
 */
export function othersMayWatch(state) {
    const settings = state?.round?.settings ?? null;

    return settings?.video === true && settings?.seeEachOther === true && cameraModeOf(state) === CAMERA_REQUIRED;
}

/**
 * Whether a Finished tap becomes the result by itself once its undo window has passed (join-link.md §3.2) - the
 * state's `round.settings.autoConfirm`, missing = no (the organiser's review).
 */
export function autoConfirmOf(state) {
    return state?.round?.settings?.autoConfirm === true;
}

/**
 * What the finished screen says under the time (join-link.md §3.2, venue.md §4): `verifying` - the organiser's review
 * decides ("being verified"), also when a result that should come by itself did not for CONFIRM_LONG_MS; `undo` -
 * automatic, the tap may still be taken back (nothing more under the time, the undo button counts down); `saved` - on the
 * server, not recorded yet ("checking the pictures" in a camera round); `recorded` - the server recorded it; `waiting` -
 * it can not be recorded by itself (waitsForHost()); `decided` - a person decided it (personDecision()): final;
 * `no_result` - a host removed it (resultRemoved()). Nothing final before the server's word.
 *
 * @param {object} input
 * @param {boolean} input.autoConfirm   autoConfirmOf()
 * @param {number} [input.undoLeft]     undoLeftMs() of the tap shown
 * @param {boolean} input.waiting       waitsForHost()
 * @param {boolean} input.settled       resultSettled()
 * @param {number} input.ageMs          since the finish (or the pieces) shown
 * @param {boolean} [input.decided]    personDecision() !== null
 * @param {boolean} [input.removed]    resultRemoved()
 * @returns {'decided'|'no_result'|'verifying'|'undo'|'saved'|'recorded'|'waiting'}
 */
export function finishCaption({ decided = false, removed = false, autoConfirm, undoLeft = 0, waiting, settled, ageMs }) {
    // A person decided: their result, final - in a round the organiser reviews too
    if (decided) {
        return 'decided';
    }

    // Of a round the organiser reviews too
    if (removed && undoLeft <= 0) {
        return 'no_result';
    }

    if (!autoConfirm) {
        return 'verifying';
    }

    if (undoLeft > 0) {
        return 'undo';
    }

    if (settled) {
        return 'recorded';
    }

    if (waiting) {
        return 'waiting';
    }

    return ageMs < CONFIRM_LONG_MS ? 'saved' : 'verifying';
}

/**
 * The moment this device's own Finished tap of the run recorded - not taken back - for the page of a device let go
 * ("Use only this device" on the other one): a tap made here counts all the same. Null: none.
 *
 * @param {FinishTap[]|null} taps   mergeFinishTaps()
 */
export function ownTapMoment(taps, deviceId) {
    const own = (taps ?? []).filter((tap) => tap.deviceId === deviceId && !tap.undone && !tap.continued).map((tap) => tap.momentMs);

    return own.length === 0 ? null : Math.max(...own);
}

// A Done (or the pieces at time-up) that reaches the server later than this after its moment is never recorded by itself
// - the organiser decides (OnlineAutoConfirmTiming::MAX_LATE_MS, docs/features/online-competitions/venue.md §4)
export const LATE_MAX_MS = 15000;
// From here on an event still in the outbox may arrive too late - once it left, the state is asked how it was taken
export const LATE_WATCH_MS = LATE_MAX_MS - 5000;

/**
 * What would become the result by itself now: the finish shown, else the pieces reported - its event and moment, null
 * without one (pieces an older page kept have no event)
 *
 * @param {{eventId: string, momentMs: number}|null} finish   pageFinish()
 * @param {object} progress
 * @returns {{eventId: string, momentMs: number}|null}
 */
export function resultReport(finish, progress) {
    if (finish !== null && finish !== undefined) {
        return { eventId: finish.eventId, momentMs: finish.momentMs };
    }

    const pieces = progress?.pieces;

    return typeof pieces?.eventId === 'string' && Number.isFinite(pieces.momentMs) ? { eventId: pieces.eventId, momentMs: pieces.momentMs } : null;
}

/**
 * Does the state know the reported event? A Done is in its taps of the run; the pieces are the entry's reported ones.
 */
export function reportKnown(state, eventId) {
    if (eventId === null) {
        return true;
    }

    const taps = Array.isArray(state?.entry?.runTaps) ? state.entry.runTaps : [];

    return taps.some((tap) => tap?.eventId === eventId) || Number.isFinite(state?.entry?.reportedPieces);
}

/**
 * The result waits for the organiser (venue.md §4) in a round that records results by itself: the server got it too
 * late (the state's `entry.waitsForHost` - its word about the same finish), or it is still on this device and can only
 * arrive too late. The moment itself is never changed.
 *
 * @param {object} input
 * @param {object} input.state
 * @param {{eventId: string}|null} input.finish   pageFinish()
 * @param {object} input.progress
 * @param {(eventId: string) => boolean} input.isPending   the event is in this device's outbox
 * @param {string|null} [input.arrivedLate]   the event that left the outbox too late, until the state knows
 * @param {number} input.serverNowMs
 */
export function waitsForHost({ state, finish, progress, isPending, arrivedLate = null, serverNowMs }) {
    if (!autoConfirmOf(state)) {
        return false;
    }

    if (state?.entry?.waitsForHost === true && (state.entry.finish?.eventId ?? null) === (finish?.eventId ?? null)) {
        return true;
    }

    const report = resultReport(finish, progress);

    if (report === null) {
        return false;
    }

    return report.eventId === arrivedLate || (isPending(report.eventId) && serverNowMs - report.momentMs > LATE_MAX_MS);
}

/**
 * Why it waits: `pictures` - a camera round without pictures around the finish (the state's `entry.waitsForPictures`) -
 * `removal` - it came after the organiser removed the recorded result (`entry.waitsAfterRemoval`), else `late`
 */
export function waitReason(state) {
    if (state?.entry?.waitsForHost !== true) {
        return 'late';
    }

    if (state.entry.waitsAfterRemoval === true) {
        return 'removal';
    }

    return state.entry.waitsForPictures === true ? 'pictures' : 'late';
}

// Every code a checklist row can have - the page's texts are `check_<row>_<code>` (tests/CompeteTextsTest.php reads
// this list, tests/online-compete-harness.mjs keeps checklistRows() inside it)
export const CHECK_CODES = {
    camera: ['live', 'opening', 'muted', 'denied', 'unavailable', 'busy', 'ended', 'error', 'off'],
    clock: ['synced', 'slow', 'syncing'],
    wake: ['active', 'released', 'unsupported', 'denied', 'on_ready'],
    connection: ['offline', 'failing', 'ok', 'checking'],
    uploads: ['none', 'blocked', 'refused', 'offline', 'pending', 'ok'],
    emptyMat: ['taken', 'take'],
};

/**
 * One row per check, each `{level: 'ok'|'warn'|'bad'|'info', code}` - the page turns the code into a text.
 *
 * @param {object} input
 * @param {{status: string, width?: number, height?: number}} input.camera
 * @param {{synced: boolean, samples: number, errorMs: number|null, rttMs: number|null}} input.clock
 * @param {boolean} input.clockSyncing
 * @param {string} input.wakeLock            wake_lock.js state
 * @param {{online: boolean, lastOkAgoMs: number|null, failing: boolean}} input.connection
 * @param {{pending: number, refused: number, uploaded: number, offline: boolean, blocked: string|null}|null} input.uploads
 * @param {boolean} input.emptyMat
 */
export function checklistRows({ camera, clock, clockSyncing = false, wakeLock, connection, uploads, emptyMat }) {
    return {
        camera: cameraRow(camera),
        clock: clockRow(clock, clockSyncing),
        wake: wakeRow(wakeLock),
        connection: connectionRow(connection),
        uploads: uploadsRow(uploads),
        emptyMat: emptyMat ? { level: 'ok', code: 'taken' } : { level: 'info', code: 'take' },
    };
}

function cameraRow(camera) {
    switch (camera?.status) {
        case 'live':
            return { level: 'ok', code: 'live' };
        case 'opening':
            return { level: 'warn', code: 'opening' };
        case 'muted':
            return { level: 'warn', code: 'muted' };
        case 'denied':
        case 'unavailable':
        case 'busy':
        case 'ended':
        case 'error':
            return { level: 'bad', code: camera.status };
        default:
            return { level: 'warn', code: 'off' };
    }
}

function clockRow(clock, syncing) {
    if (clock?.synced) {
        return { level: 'ok', code: 'synced' };
    }

    // Samples came, all of them too slow to bound the clock (README §5.2 "Readiness gate")
    if (!syncing && Number(clock?.samples ?? 0) > 0) {
        return { level: 'bad', code: 'slow' };
    }

    return { level: 'warn', code: 'syncing' };
}

function wakeRow(state) {
    switch (state) {
        case 'active':
            return { level: 'ok', code: 'active' };
        case 'released':
            return { level: 'warn', code: 'released' };
        case 'unsupported':
            return { level: 'warn', code: 'unsupported' };
        case 'denied':
            return { level: 'warn', code: 'denied' };
        default:
            // Asked on the "I'm ready" tap - Safari grants it only right after one
            return { level: 'info', code: 'on_ready' };
    }
}

function connectionRow(connection) {
    if (connection?.online === false) {
        return { level: 'bad', code: 'offline' };
    }

    if (connection?.failing) {
        return { level: 'bad', code: 'failing' };
    }

    if (Number.isFinite(connection?.lastOkAgoMs) && connection.lastOkAgoMs <= CONNECTION_FRESH_MS) {
        return { level: 'ok', code: 'ok' };
    }

    return { level: 'warn', code: 'checking' };
}

function uploadsRow(uploads) {
    if (!uploads) {
        return { level: 'info', code: 'none' };
    }

    if (uploads.blocked) {
        return { level: 'bad', code: 'blocked' };
    }

    if (uploads.refused > 0) {
        return { level: 'bad', code: 'refused', count: uploads.refused };
    }

    if (uploads.offline) {
        return { level: 'warn', code: 'offline', count: uploads.pending };
    }

    if (uploads.pending > 0) {
        return { level: uploads.uploaded > 0 ? 'ok' : 'warn', code: 'pending', count: uploads.pending };
    }

    return uploads.uploaded > 0 ? { level: 'ok', code: 'ok' } : { level: 'info', code: 'none' };
}

/**
 * How often periodic photos are taken in this view - null: none (README §5.6: every 30 s to the end, every 10 s in the
 * last 3 minutes before GO; a start hours away takes none yet).
 *
 * @param {object} view   deriveView()
 */
export function periodicGapMs(view) {
    // The extra time is filmed like the round (extra-time.md): the pictures around a finish in it
    if (view?.inExtraTime === true) {
        return PERIODIC_EVERY_MS;
    }

    switch (view?.screen) {
        case 'waiting':
        case 'running':
            return PERIODIC_EVERY_MS;
        case 'scheduled':
        case 'countdown':
            if (!Number.isFinite(view.countdownMs) || view.countdownMs > PERIODIC_LEAD_MS) {
                return null;
            }

            return view.countdownMs <= UNWRAP_WINDOW_MS ? PERIODIC_UNWRAP_EVERY_MS : PERIODIC_EVERY_MS;
        default:
            return null;
    }
}

/**
 * When the next periodic photo is due (server time) - null when none is.
 *
 * @param {object} view
 * @param {number} serverNowMs
 * @param {number|null} lastTakenMs   the last periodic photo of this round (server time)
 */
export function nextPeriodicPhotoAt(view, serverNowMs, lastTakenMs) {
    const gap = periodicGapMs(view);

    if (gap === null || !Number.isFinite(serverNowMs)) {
        return null;
    }

    if (!Number.isFinite(lastTakenMs) || lastTakenMs > serverNowMs) {
        return serverNowMs;
    }

    return lastTakenMs + gap;
}

/**
 * The pieces typed in at time-up (README §5.10): a whole number from 0 up to the puzzle's pieces (when known).
 *
 * @returns {{ok: true, pieces: number}|{ok: false, reason: 'empty'|'not_a_number'|'too_many'}}
 */
export function readPieces(text, piecesTotal = null) {
    const value = String(text ?? '').trim();

    if (value === '') {
        return { ok: false, reason: 'empty' };
    }

    if (!/^\d{1,6}$/.test(value)) {
        return { ok: false, reason: 'not_a_number' };
    }

    const pieces = parseInt(value, 10);

    if (Number.isFinite(piecesTotal) && piecesTotal > 0 && pieces > piecesTotal) {
        return { ok: false, reason: 'too_many' };
    }

    return { ok: true, pieces };
}

/**
 * The practice round's clock as a round clock (deriveView() reads it like the real one).
 */
export function practiceState(practice) {
    return {
        asOfMs: 0,
        round: {
            id: 'practice',
            startedAtMs: practice.startedAtMs,
            stoppedAtMs: null,
            minutesLimit: PRACTICE_MINUTES,
        },
    };
}

/**
 * A practice round begins on the next whole second at least 10 s ahead (the real start's rule).
 */
export function practiceStartAt(serverNowMs) {
    return Math.ceil((serverNowMs + PRACTICE_COUNTDOWN_MS) / 1000) * 1000;
}

/**
 * Practice may start while nothing real is coming: no countdown, nothing running, and a scheduled start far enough
 * away that the minute fits in front of it.
 *
 * @param {object} view       the real round's view
 */
export function practiceAllowed(view) {
    const screen = view?.screen ?? 'waiting';

    // The extra time is still the round (extra-time.md): no practice on a phone of it
    if (view?.inExtraTime === true) {
        return false;
    }

    if (screen === 'waiting' || screen === 'ended') {
        return true;
    }

    if (screen !== 'scheduled') {
        return false;
    }

    return Number.isFinite(view.countdownMs)
        && view.countdownMs > PRACTICE_COUNTDOWN_MS + PRACTICE_MINUTES * 60000 + PRACTICE_CLEARANCE_MS;
}

/**
 * The real round comes first (venue-parts.md §2 "Practice"): a practice closes by itself the moment the real countdown
 * starts or the round runs - whichever of its four steps it is on. After the round it may go on.
 *
 * @param {object|null} practice
 * @param {object} view       the real round's view
 */
export function practiceEndsNow(practice, view) {
    return practice !== null && practice !== undefined && !practiceAllowed(view) && view?.screen !== 'ended';
}

// The practice's two robots (venue-parts.md §2 "Practice", step 2): they "finish" this long after the practice's GO.
// Only the practice panel ever draws them - they are no rows of any board, nothing of them leaves the page.
export const PRACTICE_ROBOTS = Object.freeze([
    Object.freeze({ id: 'practice-robot-1', afterMs: 7000 }),
    Object.freeze({ id: 'practice-robot-2', afterMs: 12000 }),
]);
// The page's own row in the practice's live results
export const PRACTICE_SELF = 'practice-you';
export const PRACTICE_STEPS = 4;

/**
 * How long the practice's "I tapped by mistake" is still offered (the real undo's 10 seconds)
 */
export function practiceUndoLeftMs(practice, serverNowMs) {
    return undoLeftMs({ momentMs: practice?.finishMs ?? null }, serverNowMs);
}

/**
 * The practice after "I tapped by mistake": its Done taken back while the undo window is open - never the Finished tap
 * itself or the second tap of a double tap (UNDO_GUARD_MS). The same object when nothing changes. Pure: the practice lives
 * in the page only, nothing of it is sent or kept.
 */
export function practiceUndone(practice, serverNowMs) {
    if (practice === null || practice === undefined || !Number.isFinite(practice.finishMs)) {
        return practice ?? null;
    }

    return undoAccepted({ momentMs: practice.finishMs }, serverNowMs) ? { ...practice, finishMs: null, alarmed: false } : practice;
}

/**
 * Which of the practice's four steps is on (1-4): (1) 3-2-1 and the clock runs, (2) the robots finished - now your
 * Done, (3) Done tapped: "I tapped by mistake" for 10 seconds, (4) the lounge (raise a hand, the microphone) and "You
 * are ready". Time's up without a Done goes to 4 too. Null without a practice.
 */
export function practiceStep(practice, serverNowMs) {
    if (practice === null || practice === undefined || !Number.isFinite(practice.startedAtMs)) {
        return null;
    }

    if (Number.isFinite(practice.finishMs)) {
        return practiceUndoLeftMs(practice, serverNowMs) > 0 ? 3 : 4;
    }

    const elapsedMs = serverNowMs - practice.startedAtMs;

    if (elapsedMs >= PRACTICE_MINUTES * 60000) {
        return 4;
    }

    return elapsedMs >= PRACTICE_ROBOTS[PRACTICE_ROBOTS.length - 1].afterMs ? 2 : 1;
}

/**
 * The practice's live results as a board answer of its own (board_panel.js boardView() draws it like the real one): the
 * robots that finished by now and the page's own Done. Never read, never sent - built here from the practice's clock.
 */
export function practiceBoard(practice, serverNowMs) {
    if (practice === null || practice === undefined || !Number.isFinite(practice.startedAtMs)) {
        return null;
    }

    const elapsedMs = serverNowMs - practice.startedAtMs;
    const rows = PRACTICE_ROBOTS
        .filter((robot) => elapsedMs >= robot.afterMs)
        .map((robot) => ({ ids: [robot.id], seconds: Math.floor(robot.afterMs / 1000) }));

    if (Number.isFinite(practice.finishMs)) {
        rows.push({ ids: [PRACTICE_SELF], seconds: resultSeconds(practice.finishMs, practice.startedAtMs) });
    }

    rows.sort((a, b) => a.seconds - b.seconds);

    return {
        status: 'running',
        counts: { total: PRACTICE_ROBOTS.length + 1, finished: rows.length, puzzling: PRACTICE_ROBOTS.length + 1 - rows.length },
        rows: rows.map((row, index) => ({ ...row, place: index + 1, state: 'just_now', pieces: null })),
    };
}

/**
 * An event as the outbox keeps it and the server receives it (implementation-plan.md §3.1).
 *
 * @param {string} type
 * @param {{clientMs: number, perfMs: number, offsetMs: number|null, rttMs: number|null}} stamp  clock_sync.js stamp()
 * @param {{id: string, roundId: string, data?: object}} details
 */
export function buildEvent(type, stamp, { id, roundId, data = {} }) {
    return {
        id,
        type,
        roundId,
        clientMs: stamp.clientMs,
        perfMs: stamp.perfMs,
        offsetMs: stamp.offsetMs,
        rttMs: stamp.rttMs,
        data: data ?? {},
    };
}

// A round this long or shorter shows its clock as MM:SS - five characters can be twice as big as HH:MM:SS
export const SHORT_CLOCK_LIMIT_MS = 60 * 60 * 1000;

/**
 * Whether the round's clock is shown as MM:SS (the whole round fits in an hour) - the page sizes the digits by it.
 */
export function shortClock(limitMs) {
    return Number.isFinite(limitMs) && limitMs > 0 && limitMs <= SHORT_CLOCK_LIMIT_MS;
}

/**
 * The stopwatch as the page shows it: HH:MM:SS, or MM:SS for a round of an hour or less (60:00 at its very end) - the
 * same whole seconds as formatClock() (rounded down, or up with `ceil`).
 */
export function clockText(ms, { limitMs = null, ceil = false } = {}) {
    const full = formatClock(ms, { ceil });

    if (!shortClock(limitMs)) {
        return full;
    }

    const [hours, minutes, seconds] = full.split(':').map((part) => parseInt(part, 10));

    return `${String(hours * 60 + minutes).padStart(2, '0')}:${String(seconds).padStart(2, '0')}`;
}

/**
 * The time to a start ("Starts in 2:13:05" / "Starts in 00:30"): rounded up - it reaches zero at the start itself -
 * without the hours while there are none.
 */
export function countdownText(ms) {
    const full = formatClock(ms, { ceil: true });

    return full.startsWith('00:') ? full.slice(3) : full;
}

/**
 * The lobby's big number (the time to a start, "4:19" / "2:13:05" / "0:30"): countdownText() without its leading zero -
 * read like a clock, not like a stopwatch's 00:00.
 */
export function lobbyCountdownText(ms) {
    return countdownText(ms).replace(/^0(?=\d)/, '');
}

/**
 * The lobby's small "Planned start: 18:25" while no start is scheduled: the round's planned moment in the viewer's own
 * zone (the browser's), its day too when that is not today there ("Sun 18:25"); '' for no or an unreadable moment.
 * Two-digit hours, English in 24 hours (en-GB) - as every time of the site ("06:28", round_puzzle.js revealClock()).
 * `timeZone` only for tests - the page leaves it to the browser.
 */
export function plannedStartText(atMs, nowMs, locale = undefined, timeZone = undefined) {
    if (!Number.isFinite(atMs) || atMs <= 0) {
        return '';
    }

    try {
        const day = (ms) => new Intl.DateTimeFormat('en-CA', { timeZone, year: 'numeric', month: '2-digit', day: '2-digit' }).format(new Date(ms));
        const sameDay = Number.isFinite(nowMs) && day(atMs) === day(nowMs);
        const options = sameDay
            ? { timeZone, hour: '2-digit', minute: '2-digit' }
            : { timeZone, weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' };

        return new Intl.DateTimeFormat(locale === 'en' ? 'en-GB' : locale, options).format(new Date(atMs));
    } catch (e) {
        return '';
    }
}

/**
 * The time left in the banner "The round is about to start." (the last COUNTDOWN_MS) - `seconds` is the text with
 * %seconds%; '' without a start
 */
export function startsInText(ms, seconds) {
    return Number.isFinite(ms) && ms > 0 ? fill(seconds, { seconds: Math.ceil(ms / 1000) }) : '';
}

/**
 * A text with its %placeholders% filled.
 */
export function fill(text, params = {}) {
    let result = String(text ?? '');

    for (const [name, value] of Object.entries(params)) {
        result = result.replaceAll(`%${name}%`, () => String(value));
    }

    return result;
}

// ---- what the page remembers on the device (any Storage: localStorage, or a memory one in preview / private mode)

function read(storage, key) {
    try {
        const raw = storage?.getItem(key);

        return raw === null || raw === undefined ? null : JSON.parse(raw);
    } catch (e) {
        return null;
    }
}

function write(storage, key, value) {
    try {
        storage?.setItem(key, JSON.stringify(value));

        return true;
    } catch (e) {
        return false;
    }
}

/**
 * The run a state is about: the start of its round clock (startedAtMs, a countdown's too) - null without a round or a
 * start (none yet, or reset since).
 */
export function runKeyOf(state) {
    return readClock(state)?.startedAtMs ?? null;
}

function readFinishes(stored, fromMs = null) {
    if (!Array.isArray(stored)) {
        return [];
    }

    return stored.filter((finish) => finish && typeof finish.eventId === 'string' && Number.isFinite(finish.momentMs)
        && (fromMs === null || finish.momentMs >= fromMs))
        .map((finish) => ({
            eventId: finish.eventId,
            momentMs: finish.momentMs,
            undone: finish.undone === true,
            continued: finish.continued === true,
            ...(Number.isFinite(finish.takenBackAtMs) ? { takenBackAtMs: finish.takenBackAtMs } : {}),
        }));
}

function readDetections(stored) {
    if (!Array.isArray(stored)) {
        return [];
    }

    return stored.filter((item) => item && typeof item.eventId === 'string' && Number.isFinite(item.momentMs))
        .map((item) => ({ eventId: item.eventId, momentMs: item.momentMs }));
}

function readStops(stored) {
    if (!Array.isArray(stored)) {
        return [];
    }

    return stored.filter((stop) => stop && typeof stop.eventId === 'string' && Number.isFinite(stop.momentMs))
        .map((stop) => ({
            eventId: stop.eventId,
            momentMs: stop.momentMs,
            undone: stop.undone === true,
            undoneAtMs: Number.isFinite(stop.undoneAtMs) ? stop.undoneAtMs : null,
        }));
}

function readTakenBack(stored) {
    const takenBack = {};

    if (stored !== null && typeof stored === 'object') {
        for (const [id, taken] of Object.entries(stored)) {
            // An older page kept the word alone
            const how = typeof taken === 'string' ? taken : taken?.how;

            if (how === 'undone' || how === 'continued') {
                takenBack[id] = { how, atMs: Number.isFinite(taken?.atMs) ? taken.atMs : null };
            }
        }
    }

    return takenBack;
}

function readReportedPieces(stored) {
    return stored && Number.isFinite(stored.pieces)
        ? {
            measure: String(stored.measure ?? ''),
            pieces: stored.pieces,
            // Its event, to know when it reached the server (resultReport()) - an older page kept none
            ...(typeof stored.eventId === 'string' && Number.isFinite(stored.momentMs) ? { eventId: stored.eventId, momentMs: stored.momentMs } : {}),
        }
        : null;
}

export function loadConsent(storage, participantId) {
    return read(storage, CONSENT_PREFIX + participantId)?.consent === true;
}

/**
 * @param {boolean} [broadcast] the card agreed to had the Broadcast's line on it (consentData())
 */
export function saveConsent(storage, participantId, atMs, broadcast = false) {
    return write(storage, CONSENT_PREFIX + participantId, broadcast ? { consent: true, atMs, broadcast: true } : { consent: true, atMs });
}

/**
 * The person's agreement was given on a card with the Broadcast's line (venue-parts.md §3 "As built: B")
 */
export function loadConsentBroadcast(storage, participantId) {
    return read(storage, CONSENT_PREFIX + participantId)?.broadcast === true;
}

/**
 * The data of `consent.given` (venue-parts.md §3 "As built: B"): `{broadcast: true}` only when the agreement that counts
 * for this round (photosAgreed(): the person's own, or for a pair/team round the one given for the team) was given on a
 * card that carried the Broadcast's line - the program's Live wall shows a camera only then (GetBroadcastWallConsents).
 * An agreement from before the line, carried into a later round, never says so: nobody is on the broadcast without having
 * read it.
 *
 * @param {object|null} state
 * @param {boolean} consentBroadcast loadConsentBroadcast()
 * @param {object|null} progress loadProgress() - `teamConsentBroadcast` for the team's agreement
 */
export function consentData(state, consentBroadcast, progress) {
    const broadcast = isTeamRound(state) ? progress?.teamConsentBroadcast === true : consentBroadcast === true;

    return broadcast ? { broadcast: true } : {};
}

/**
 * Ask again once (venue-parts.md §3 "As built: B"): the Broadcast was turned on after the person agreed on a card without
 * its line - their next round's welcome shows the card again (with the line). Never in the middle of a round already
 * begun on this device (its agreement recorded, or ready). A pair/team round asks every round anyway.
 *
 * @param {object|null} progress loadProgress()
 * @param {{line: boolean, agreed: boolean}|null} broadcast the page carries the line / loadConsentBroadcast()
 */
export function askedAgainForBroadcast(progress, broadcast) {
    if (broadcast === null || broadcast.line !== true || broadcast.agreed === true) {
        return false;
    }

    return progress?.consentSent !== true && progress?.ready !== true;
}

/**
 * The photos were agreed to for this round (join-link.md §3.3, D8). In a pair/team round the person holding the phone
 * agrees for everyone at the table, so what they agreed to for themselves in a solo round does not count there - they
 * are asked once per pair/team round (and again when the organiser moves them to another pair/team in it). Agreeing
 * for a team covers the person's own solo rounds too.
 */
export function photosAgreed(state, consent, progress, broadcast = null) {
    if (!isTeamRound(state)) {
        return consent === true && !askedAgainForBroadcast(progress, broadcast);
    }

    return progress?.teamConsent === true || (typeof state.team.id === 'string' && progress?.teamConsent === state.team.id);
}

/**
 * Whether the page may record an event or a photo (compete_controller.js mayRecord()). A report about a photo already
 * taken (`ofTakenPhoto`, with the round the photo is of) never waits for the welcome on screen: the photo was agreed to
 * in its own round, the page may be on the welcome of the next one by now - dropped here, its evidence would be lost.
 *
 * @param {{preview: boolean, linkDead: boolean, welcomeDone: boolean, secondScreen: boolean, state: object|null, ofTakenPhoto?: boolean}} input
 */
export function recordingAllowed({ preview, linkDead, welcomeDone, secondScreen, state, ofTakenPhoto = false }) {
    if (preview || linkDead) {
        return false;
    }

    // A second screen watches - the camera phone records (photos this device took before still report their upload)
    return ofTakenPhoto || (welcomeDone && !secondScreen && Boolean(state?.round) && Boolean(state?.entry));
}

export function isTeamRound(state) {
    return state?.team !== null && state?.team !== undefined;
}

/**
 * The simple timer's welcome (join-link.md §3.1): its short intro was read ("Continue") - kept apart from the photo
 * consent, so a round that turns its camera on asks for that consent all the same.
 */
export function loadIntroSeen(storage, participantId) {
    return read(storage, INTRO_PREFIX + participantId)?.seen === true;
}

export function saveIntroSeen(storage, participantId, atMs) {
    return write(storage, INTRO_PREFIX + participantId, { seen: true, atMs });
}

/**
 * The progress in a round on this device, with the run part of `runKey` (runKeyOf() - null: no run, nothing of one).
 *
 * @returns {Progress}
 */
export function loadProgress(storage, participantId, roundId, runKey = null) {
    const stored = roundId ? read(storage, `${PROGRESS_PREFIX}${participantId}:${roundId}`) : null;
    const progress = emptyProgress();

    if (stored !== null && typeof stored === 'object') {
        progress.consentSent = stored.consentSent === true;
        // A device that got ready before the team's agreement had a mark of its own (December 2026) is not asked again in
        // the middle of that round
        progress.teamConsent = stored.teamConsent === undefined
            ? stored.consentSent === true && stored.ready === true
            : (typeof stored.teamConsent === 'string' || stored.teamConsent === true) && stored.teamConsent;
        // The team's agreement was given with the Broadcast's line on the card (consentData()) - only then a key
        if (stored.teamConsentBroadcast === true) {
            progress.teamConsentBroadcast = true;
        }

        progress.ready = stored.ready === true;
        progress.takenOver = stored.takenOver === true;
        progress.emptyMat = stored.emptyMat === true;
        progress.seen = stored.seen && typeof stored.seen === 'object' ? { ...stored.seen } : {};
    }

    if (!roundId || !Number.isFinite(runKey)) {
        return progress;
    }

    const run = read(storage, `${PROGRESS_PREFIX}${participantId}:${roundId}${RUN_INFIX}${runKey}`);

    if (run !== null && typeof run === 'object') {
        progress.finishes = readFinishes(run.finishes);
        progress.detections = readDetections(run.detections);
        progress.pieces = readReportedPieces(run.pieces);
        progress.takenBack = readTakenBack(run.takenBack);
        progress.evidence = Array.isArray(run.evidence) ? run.evidence.filter((id) => typeof id === 'string') : [];
        progress.stops = readStops(run.stops);
    } else if (stored !== null && typeof stored === 'object') {
        // Kept by an older page in the round's part: the run's own taps lie from its start on; pieces can not be told
        // apart from an earlier run's - left out
        progress.finishes = readFinishes(stored.finishes, runKey);
    }

    return progress;
}

/**
 * Keeps the progress: the set-up with the round, the taps and pieces with the run `runKey` (none without a run).
 */
export function saveProgress(storage, participantId, roundId, progress, runKey = null) {
    if (!roundId) {
        return false;
    }

    const { finishes, detections, pieces, takenBack, evidence, stops, ...setUp } = progress;
    const savedSetUp = write(storage, `${PROGRESS_PREFIX}${participantId}:${roundId}`, setUp);

    if (!Number.isFinite(runKey)) {
        return savedSetUp;
    }

    // A page without detection (or a second device) keeps the run as it always did
    const run = Array.isArray(detections) && detections.length > 0 ? { finishes, detections, pieces } : { finishes, pieces };

    if (takenBack && Object.keys(takenBack).length > 0) {
        run.takenBack = takenBack;
    }

    if (Array.isArray(evidence) && evidence.length > 0) {
        run.evidence = evidence;
    }

    // Only in the extra time (extra-time.md) - every other run keeps its shape
    if (Array.isArray(stops) && stops.length > 0) {
        run.stops = stops;
    }

    return write(storage, `${PROGRESS_PREFIX}${participantId}:${roundId}${RUN_INFIX}${runKey}`, run) && savedSetUp;
}

const STORAGE_PROBE = 'msp-online-probe';

/**
 * localStorage, or null where it throws (private windows, blocked site data) - the page then keeps nothing.
 */
export function browserStorage() {
    try {
        const storage = window.localStorage;
        storage.getItem(STORAGE_PROBE);

        return storage;
    } catch (e) {
        return null;
    }
}

/**
 * This browser's device id (README §5.4 "Several devices on one link") - kept, so a reload is no takeover.
 */
export function deviceIdFrom(storage, newId) {
    try {
        const known = storage?.getItem(DEVICE_KEY);

        if (typeof known === 'string' && /^[A-Za-z0-9-]{8,64}$/.test(known)) {
            return known;
        }
    } catch (e) {
        // A private window - a new id for this page
    }

    const id = newId();

    try {
        storage?.setItem(DEVICE_KEY, id);
    } catch (e) {
        // Not kept - fine
    }

    return id;
}

/**
 * A Storage in memory (preview as organiser, private windows): same calls, nothing outlives the page.
 */
export function memoryStorage() {
    const items = new Map();

    return {
        getItem: (key) => (items.has(key) ? items.get(key) : null),
        setItem: (key, value) => {
            items.set(key, String(value));
        },
        removeItem: (key) => {
            items.delete(key);
        },
    };
}

/**
 * Who competes in what, for the page's bar and its welcome screen: the page moves to another round of the event without a
 * reload (a solo round in the morning, a pairs round in the afternoon), so the round and the team of the state held now,
 * never the ones the page was loaded with. `team` is null in a solo round and for somebody in no team.
 *
 * @returns {{round: string, person: string, team: null|{name: string, members: string[], everyoneHasLink: boolean}}}
 */
export function pageNames(state) {
    const text = (value) => (typeof value === 'string' ? value : '');
    const team = state?.team ?? null;

    return {
        round: text(state?.round?.name),
        person: text(state?.participant?.name),
        team: team === null ? null : {
            name: text(team.name),
            members: (Array.isArray(team.members) ? team.members : []).map((member) => text(member?.name)).filter((name) => name !== ''),
            everyoneHasLink: team.everyoneHasLink === true,
            ...(team.severalLinks === true ? { severalLinks: true } : {}),
        },
    };
}

// ---- going on to the next round by itself (README §5.4 "After a round")

// How long the page waits at most while its window is open or somebody types
export const GO_ON_WAITS_AT_MOST_MS = 5 * 60_000;
// The server's moment and this clock are not the same to the millisecond
const GO_ON_TOLERANCE_MS = 2000;

/**
 * Whether the step from a page that stays with a round that is over to the next one (`incoming`, a newer state) may wait a
 * little: only when it was simply time to get ready (`nextRound.staysUntilMs`). A countdown, a round that runs, the host's
 * button (`incoming.calledAtMs` after the end of the round the page stays with, or the push of it) and the person's own tap
 * (`called`) never wait.
 */
export function goesOnByItself(state, incoming, { serverNowMs, called = false } = {}) {
    const next = state?.nextRound ?? null;
    const endedAtMs = state?.round?.stoppedAtMs ?? state?.round?.endsAtMs ?? null;

    return next !== null
        && incoming?.round?.id === next.id
        && incoming.round.status === 'waiting'
        && called !== true
        && !(Number.isFinite(incoming.calledAtMs) && Number.isFinite(endedAtMs) && incoming.calledAtMs > endedAtMs)
        && Number.isFinite(next.staysUntilMs)
        && serverNowMs >= next.staysUntilMs - GO_ON_TOLERANCE_MS;
}

/**
 * Whether a heartbeat's answer says the same as the state the page holds back meanwhile (`waiting`, goesOnByItself()): the
 * same round, the same clock, nobody called since - nothing to read again at once.
 */
export function saysTheSame(waiting, hint) {
    return waiting !== null
        && !needsStateFetch(waiting, hint)
        && (hint?.calledAtMs ?? null) === (waiting.calledAtMs ?? null);
}

/**
 * Somebody is in the middle of something on the page: a window is open on it, or a field they write in holds words
 */
export function isInTheMiddle(root) {
    if (root.querySelector('dialog[open], .modal.show') !== null) {
        return true;
    }

    const field = root.ownerDocument.activeElement;

    return field !== null
        && root.contains(field)
        && field.matches('textarea, input:not([type="checkbox"]):not([type="radio"]):not([type="button"])')
        && field.value.trim() !== '';
}
