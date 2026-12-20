/**
 * A solve recorded in advance (docs/features/online-competitions/venue-parts.md §7) - what the page shows, decided from
 * the server's state (AdvanceRunState) and what this device remembers of its own taps. Pure: no DOM, no clock of its own -
 * tests/online-advance-harness.mjs.
 *
 * One try, the server's clock: nothing here starts or ends a run. A Done tapped without a network is kept on the device
 * with its moment and counts for the page at once; the server hears of it later and tells the host it came late.
 */

export const UNDO_WINDOW_MS = 10000;
// The last picture before a Send is checked by the server too - the page waits a moment longer than the undo window
export const SEND_SLACK_MS = 500;

export const STEPS = Object.freeze([
    'blocked', 'prepare', 'box', 'ready', 'countdown', 'running', 'undo', 'pieces', 'check', 'sent', 'accepted', 'official', 'refused', 'dropped',
]);

// The steps the camera is on in (the box, the solve, the photo at its end)
export const CAMERA_STEPS = Object.freeze(['prepare', 'box', 'ready', 'countdown', 'running', 'undo', 'pieces']);

/**
 * What the device remembers of a run: its taps and the pieces it reported
 */
export function emptyProgress() {
    return { taps: [], pieces: null, endPhoto: false, consent: false, firstTry: null };
}

export function readProgress(storage, runId) {
    try {
        const stored = JSON.parse(storage?.getItem(`msp-advance:${runId}`) ?? 'null');

        if (stored === null || typeof stored !== 'object' || !Array.isArray(stored.taps)) {
            return emptyProgress();
        }

        return {
            taps: stored.taps.filter((tap) => typeof tap?.id === 'string' && Number.isFinite(tap?.ms)).map((tap) => ({ id: tap.id, ms: tap.ms, undone: tap.undone === true })),
            pieces: Number.isInteger(stored.pieces?.count) ? { count: stored.pieces.count, measure: stored.pieces.measure === 'placed' ? 'placed' : 'left' } : null,
            endPhoto: stored.endPhoto === true,
            consent: stored.consent === true,
            firstTry: typeof stored.firstTry === 'boolean' ? stored.firstTry : null,
        };
    } catch (e) {
        return emptyProgress();
    }
}

export function writeProgress(storage, runId, progress) {
    try {
        storage?.setItem(`msp-advance:${runId}`, JSON.stringify(progress));
    } catch (e) {
        // A private window or a full store - the events themselves are in the outbox
    }
}

export function eraseProgress(storage, runId) {
    try {
        storage?.removeItem(`msp-advance:${runId}`);
    } catch (e) {
        // As above
    }
}

/**
 * The Done that counts: this device's own taps know more than the server may (an undo on its way, no network); a device
 * that tapped nothing takes the server's. `lastMs` = from when the undo window is counted.
 *
 * @returns {{id: string, ms: number, lastMs: number}|null}
 */
export function finishOf(run, progress) {
    if (progress.taps.length > 0) {
        const standing = progress.taps.filter((tap) => !tap.undone);

        if (standing.length > 0) {
            return { id: standing[0].id, ms: standing[0].ms, lastMs: standing[standing.length - 1].ms };
        }

        // Every tap of this device taken back - another device's Done may still stand
        const known = new Set(progress.taps.map((tap) => tap.id));
        const other = run?.finish ?? null;

        return other !== null && !known.has(other.eventId) ? { id: other.eventId, ms: other.momentMs, lastMs: other.lastMomentMs } : null;
    }

    const finish = run?.finish ?? null;

    return finish === null ? null : { id: finish.eventId, ms: finish.momentMs, lastMs: finish.lastMomentMs };
}

/**
 * A new run may be prepared: there is none, or a host gave another try after the last one (after a running one only when
 * nobody has been at it for long - the server's rule, AdvanceRunGoing)
 */
export function mayPrepare(run) {
    return run === null || run === undefined || (run.anotherTry === true && ['running', 'refused', 'dropped'].includes(run.status));
}

/**
 * A host gave another try while this page heard nothing (no network for half an hour) - and the solve is not lost by it: until
 * a new one is begun it may be finished and sent, then the hosts decide. It goes on where something of it is finished already,
 * on the device that films it while its clock runs, and on a page that has been at it (`here`) to its very end. Anywhere else
 * nobody is at it any more: the new try is offered at once.
 */
export function stillCounts({ run, progress, nowMs, deviceId = null, here = false }) {
    if (run?.status !== 'running' || run.anotherTry !== true) {
        return false;
    }

    return finishOf(run, progress) !== null || progress.pieces !== null || (run.pieces ?? null) !== null
        || here || (nowMs < run.endsAtMs && typeof run.deviceId === 'string' && run.deviceId === deviceId);
}

/**
 * @param {object} input
 * @param {object} input.state       AdvanceRunState
 * @param {object} input.progress    readProgress()
 * @param {number} input.nowMs       the server's clock
 * @param {string|null} [input.deviceId]
 * @param {boolean} [input.here]     this page has been at the clock of this very run
 * @param {boolean} [input.again]    "Start again instead": the other try, although this one could still be finished
 */
export function stepOf({ state, progress, nowMs, deviceId = null, here = false, again = false }) {
    const run = state?.run ?? null;

    if (mayPrepare(run) && (again || !stillCounts({ run, progress, nowMs, deviceId, here }))) {
        return state?.problem ? 'blocked' : 'prepare';
    }

    if (run.status === 'prepared') {
        if (state.problem) {
            return 'blocked';
        }

        return run.boxPicture === true && !codeRanOut(run, nowMs) ? 'ready' : 'box';
    }

    if (run.status === 'running') {
        const finish = finishOf(run, progress);

        if (finish !== null) {
            return nowMs < finish.lastMs + UNDO_WINDOW_MS + SEND_SLACK_MS ? 'undo' : 'check';
        }

        if (nowMs < run.startedAtMs) {
            return 'countdown';
        }

        if (nowMs < run.endsAtMs) {
            return 'running';
        }

        return progress.pieces === null && run.pieces === null ? 'pieces' : 'check';
    }

    if (run.status === 'accepted') {
        return run.official === true ? 'official' : 'accepted';
    }

    return STEPS.includes(run.status) ? run.status : 'sent';
}

/**
 * The code proves the day: one shown longer ago is made anew
 */
export function codeRanOut(run, nowMs) {
    return run.codeValid === false || (Number.isFinite(run.codeValidUntilMs) && nowMs >= run.codeValidUntilMs);
}

/**
 * This device films: the one that started the run - or whichever the person told to
 */
export function filmsHere({ run, deviceId, chosen }) {
    return chosen === true || !run?.deviceId || run.deviceId === deviceId;
}

/**
 * The time solved, whole seconds rounded down as everywhere
 */
export function secondsOf(run, finish) {
    return finish === null || !Number.isFinite(run?.startedAtMs) ? null : Math.max(0, Math.floor((finish.ms - run.startedAtMs) / 1000));
}

/**
 * The result that counts, one of the three: what the server says once it was sent (the host may have corrected a time to
 * pieces) - until then this device's own Done, or the pieces reported
 */
export function resultOf(run, progress) {
    const none = { seconds: null, piecesPlaced: null, piecesLeft: null };

    if (run?.result) {
        return { ...none, seconds: run.result.seconds ?? null, piecesPlaced: run.result.piecesPlaced ?? null, piecesLeft: run.result.piecesLeft ?? null };
    }

    const seconds = secondsOf(run, finishOf(run, progress));

    return seconds !== null ? { ...none, seconds } : { ...none, piecesLeft: progress.pieces?.count ?? run?.pieces ?? null };
}

/**
 * This device finished a run that counts no more (another one was begun, maybe on another device): it is told so, never
 * dropped without a word. The run shown now speaks for itself.
 */
export function finishedInVain({ goneRuns, run, read }) {
    return (goneRuns ?? []).filter((id) => id !== run?.id).some((id) => {
        const progress = read(id);

        return progress.pieces !== null || progress.taps.some((tap) => !tap.undone);
    });
}

/**
 * The pictures not with the server yet, and those that never will be
 */
export function picturesLeft({ media, events }) {
    const waiting = (media?.pendingCount?.() ?? 0) + (media?.timelapsePendingCount?.() ?? 0);
    const status = media?.status?.() ?? {};

    return {
        waiting: waiting + (events?.pendingCount?.() ?? 0),
        pictures: waiting,
        lost: (status.timelapse?.refused ?? 0) + (status.timelapse?.dropped ?? 0) + (status.refused ?? 0),
    };
}
