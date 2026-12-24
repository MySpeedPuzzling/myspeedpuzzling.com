/**
 * The control room's list without live video (docs/features/organizer-pages.md "The online pages") - pure, no DOM,
 * pinned by tests/online-review-harness.mjs. A row per person: their name, one word of state and their time; whoever
 * needs help first, the finished folded at the end. Reads what review_control.js participantView() made of one
 * participant of `online_live` - never asks anything of its own.
 *
 * With live video the console keeps its cards and its own order (console_video.js): nothing here is used then.
 */

// Who needs help, who is fine, who is done (finished or reported their pieces)
export const GROUP_PROBLEM = 0;
export const GROUP_FINE = 1;
export const GROUP_DONE = 2;

const BEFORE_START = ['waiting', 'scheduled', 'countdown'];
// The control room's phase while the extra time runs (docs/features/online-competitions/extra-time.md): deriveView()'s
// screen stays `ended` at the limit, the page passes this instead (extraPhase())
export const EXTRA = 'extra';

/**
 * The phase the control room draws: deriveView()'s screen, `extra` while the extra time after the limit runs - who is not
 * done is still going, and nothing is over yet
 *
 * @param {{screen: string, inExtraTime?: boolean}} view  deriveView()
 * @returns {string}
 */
export function extraPhase(view) {
    return view?.screen === 'ended' && view.inExtraTime === true ? EXTRA : view?.screen;
}

/**
 * The extra time left as the phones say it: m:ss, rounded up as a countdown ("1:48") - an extra time is at most an hour
 *
 * @param {number} ms
 * @returns {string}
 */
export function extraLeftText(ms) {
    const seconds = Number.isFinite(ms) && ms > 0 ? Math.ceil(ms / 1000) : 0;

    return `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`;
}

/**
 * Still going in the extra time: no finish, no stop, no pieces - and their page was there (a page never opened is a no-show)
 *
 * @param {ReturnType<import('./review_control.js').participantView>} view
 */
export function stillGoing(view) {
    return (view.ahead ?? null) === null
        && view.finished !== true
        && (view.reported === null || view.reported === undefined)
        && (view.stop ?? null) === null
        && view.readiness !== 'not_seen'
        && view.readiness !== 'staying';
}

/**
 * One word of a person's state, its colour and its group - the first that applies:
 *
 * - solved (or still solving) the round in advance (venue-parts.md §7): fine, whatever their page does;
 * - finished: again after a host removed the result, or waits for a host's decision because it came late, or waits for
 *   pictures (a problem), else confirmed /
 *   finished (done);
 * - in a round with extra time (extra-time.md): finished in it, or stopped - at the limit or later in the extra time
 *   (the server's `atLimit`) - (done), and while it runs whoever is not done is "still going" instead of "puzzling";
 * - reported their pieces when time was up (done);
 * - their open page still stays with the result of an earlier round (README §5.4 "After a round"): fine, it comes in time;
 * - their page never opened, offline, not ready before the start ("not started - time runs" once it runs: their time
 *   counts from the official start), camera off in a camera round, the page hidden, a second device not paired with a
 *   code (a problem);
 * - else ready before the start, puzzling while it runs, no finish once it has ended (fine).
 *
 * Inside the problems the most urgent first (`urgency`, see urgencyOf()).
 *
 * @param {ReturnType<import('./review_control.js').participantView>} view
 * @param {object} participant  one of online_live's participants
 * @param {{screen: string, camera: boolean}} round  deriveView()'s screen; false for a simple-timer round
 * @returns {{word: string, kind: 'ok'|'warn'|'bad'|'info'|'muted', group: number, urgency: number}}
 */
export function rowState(view, participant, { screen, camera = true } = {}) {
    const state = stateOf(view, participant, { screen, camera });

    return { ...state, urgency: urgencyOf(state.word) };
}

/**
 * Inside the problems: who is there and in trouble first (offline, late, no pictures, camera off, page hidden, another
 * device; before the start not ready too), then who has not started while the time runs, then who never opened the
 * page - with 150 people the no-shows must not bury the one who just dropped out.
 *
 * @param {string} word
 * @returns {number}
 */
export function urgencyOf(word) {
    if (word === 'not_opened') {
        return 2;
    }

    return word === 'not_started' ? 1 : 0;
}

/**
 * Offline and still to come - the one rule of the number beside the clock and of the "Offline" filter: a phone that
 * never opened the page was never there, whoever finished or sent their pieces may close it, after the end nobody is
 * chased.
 *
 * @param {ReturnType<import('./review_control.js').participantView>} view
 * @param {string} screen  deriveView()'s screen
 * @returns {boolean}
 */
export function offlineToCome(view, screen) {
    return screen !== 'ended'
        && (view.ahead ?? null) === null
        && view.finished !== true
        && (view.reported === null || view.reported === undefined)
        && (view.stop ?? null) === null
        && view.readiness !== 'not_seen'
        && view.online === false;
}

function stateOf(view, participant, { screen, camera }) {
    const reported = view.reported !== null && view.reported !== undefined;

    if ((view.ahead ?? null) !== null) {
        return { word: view.ahead === 'solving' ? 'solving_ahead' : 'solved_ahead', kind: 'info', group: GROUP_FINE };
    }

    // A host removed the official result of their finish (or pieces): decided, and not "Confirmed"
    if (participant?.resultRemoved === true && (view.finished || reported)) {
        return { word: 'removed', kind: 'muted', group: GROUP_DONE };
    }

    if (view.finished) {
        if (participant?.waitsAfterRemoval === true) {
            return { word: 'finished_again', kind: 'warn', group: GROUP_PROBLEM };
        }

        if (Number.isFinite(participant?.waitsLateMs)) {
            return { word: 'late', kind: 'warn', group: GROUP_PROBLEM };
        }

        if (participant?.waitsForPictures === true) {
            return { word: 'no_pictures', kind: 'warn', group: GROUP_PROBLEM };
        }

        if (view.confirmed) {
            return { word: 'confirmed', kind: 'ok', group: GROUP_DONE };
        }

        return view.finishInExtraTime === true
            ? { word: 'finished_extra', kind: 'ok', group: GROUP_DONE }
            : { word: 'finished', kind: 'ok', group: GROUP_DONE };
    }

    // "I have not finished" in a round with extra time - with or without the pieces yet
    if ((view.stop ?? null) !== null) {
        return { word: view.stop.atLimit ? 'stopped_at_limit' : 'stopped_extra', kind: 'info', group: GROUP_DONE };
    }

    if (reported) {
        return { word: 'reported', kind: 'info', group: GROUP_DONE };
    }

    if (screen === 'ended') {
        return { word: 'no_finish', kind: 'muted', group: GROUP_FINE };
    }

    if (view.readiness === 'staying') {
        return { word: 'staying', kind: 'info', group: GROUP_FINE };
    }

    if (view.readiness === 'not_seen') {
        return { word: 'not_opened', kind: 'bad', group: GROUP_PROBLEM };
    }

    if (view.online === false) {
        return { word: 'offline', kind: 'bad', group: GROUP_PROBLEM };
    }

    if (view.readiness === 'waiting') {
        return BEFORE_START.includes(screen)
            ? { word: 'not_ready', kind: 'warn', group: GROUP_PROBLEM }
            : { word: 'not_started', kind: 'bad', group: GROUP_PROBLEM };
    }

    if (camera && view.camera === 'off') {
        return { word: 'camera_off', kind: 'bad', group: GROUP_PROBLEM };
    }

    if (view.hidden) {
        return { word: 'page_hidden', kind: 'warn', group: GROUP_PROBLEM };
    }

    if (view.otherDevice && !view.otherDevicePaired) {
        return { word: 'other_device', kind: 'warn', group: GROUP_PROBLEM };
    }

    if (screen === EXTRA) {
        return { word: 'still_going', kind: 'ok', group: GROUP_FINE };
    }

    return BEFORE_START.includes(screen)
        ? { word: 'ready', kind: 'ok', group: GROUP_FINE }
        : { word: 'solving', kind: 'ok', group: GROUP_FINE };
}

/**
 * The order of the rows: problems first (the most urgent first - `urgency`), then the others, the done ones last - each
 * in the answer's order (by name). `held` = the ids in the order shown now, while the organiser has a row open or touched one a moment ago: then
 * nobody moves under their finger - the rows shown keep their places, new ones come at the end.
 *
 * @param {Array<{id: string, group: number, urgency?: number}>} rows  in the answer's order
 * @param {string[]|null} held
 * @returns {string[]}
 */
export function rowOrder(rows, held = null) {
    const list = Array.isArray(rows) ? rows : [];

    if (Array.isArray(held)) {
        const known = new Set(list.map((row) => row.id));
        const kept = held.filter((id) => known.has(id));
        const keptSet = new Set(kept);

        return [...kept, ...list.filter((row) => !keptSet.has(row.id)).map((row) => row.id)];
    }

    return list
        .map((row, index) => ({ row, index }))
        .sort((a, b) => a.row.group - b.row.group || (a.row.urgency ?? 0) - (b.row.urgency ?? 0) || a.index - b.index)
        .map(({ row }) => row.id);
}

/**
 * "Review · 4": finishes nobody has confirmed yet - the round's review takes them now, also while it runs
 *
 * @param {Array<ReturnType<import('./review_control.js').participantView>>} views
 */
export function waitingForReview(views) {
    return (Array.isArray(views) ? views : []).filter((view) => view.finished && !view.confirmed).length;
}

/**
 * After the end, the clock card's solid button (organizer-pages.md rule 2): "Publish results" (the Results desk) once
 * no finish waits for a review - a host whose results are final never passes the review page - else "Review · N"
 *
 * @param {number} waiting  waitingForReview()
 * @returns {'publish'|'review'}
 */
export function endedLeadsTo(waiting) {
    return waiting > 0 ? 'review' : 'publish';
}

/**
 * The one number beside the clock: before the start who is ready, from the start who has finished - of everybody
 * entered; and who is offline among those still to come (rowState()'s "offline": a phone that never opened the page
 * was never there, whoever finished or sent their pieces may close it, after the end nobody is chased). Whoever solved the
 * round in advance is in neither number, but in one of their own.
 *
 * @param {ReturnType<import('./review_control.js').countsOf>} counts
 * @param {string} screen  deriveView()'s screen
 * @param {Array<ReturnType<import('./review_control.js').participantView>>} views
 * Without the "I'm ready" step (`asksReady` false, ready-step.md) every page is ready by itself: before the start the
 * number says whose page is open now (`present` = countsOf()'s `online`).
 *
 * While the extra time runs (`extra`) it also says who is still going (`stillGoing`, only then).
 *
 * @returns {{key: 'ready'|'present'|'finished', count: number, of: number, offline: number, ahead: number, stillGoing?: number}}
 */
export function summaryOf(counts, screen, views = [], { stale = false, asksReady = true } = {}) {
    const before = BEFORE_START.includes(screen);
    const beforeKey = asksReady ? 'ready' : 'present';
    const list = Array.isArray(views) ? views : [];

    return {
        ...(screen === EXTRA ? { stillGoing: list.filter(stillGoing).length } : {}),
        key: before ? beforeKey : 'finished',
        count: before ? (asksReady ? counts.ready : counts.online) : counts.finished,
        of: counts.entered - (counts.ahead ?? 0),
        ahead: counts.ahead ?? 0,
        // Not known while the page itself has no fresh answer - "Offline: ?" in grey, never a red alarm
        offline: stale ? null : (Array.isArray(views) ? views : []).filter((view) => offlineToCome(view, screen)).length,
    };
}

/**
 * The page's own connection (UX review M1: her hotel Wi-Fi must never turn everybody "Offline"). While no answer came
 * for `staleAfterMs`, or the page cannot ask at all (signed out, no access, gone), the picture is stale: the people are
 * drawn as the last answer saw them - the time that decides who is online (and "seen … ago") stops at the server's time
 * of that answer, so nobody turns offline and nothing re-sorts. The round's clock keeps running: it needs no answer.
 *
 * @param {{nowMs: number, lastAnswerAt: number, staleAfterMs: number, connection: string, serverNowMs: number, answeredServerNowMs: number|null}} at
 * @returns {{stale: boolean, viewNowMs: number}}
 */
export function freshness({ nowMs, lastAnswerAt, staleAfterMs, connection, serverNowMs, answeredServerNowMs }) {
    const stale = connection !== 'ok' || nowMs - lastAnswerAt > staleAfterMs;

    return {
        stale,
        viewNowMs: stale && Number.isFinite(answeredServerNowMs) ? Math.min(serverNowMs, answeredServerNowMs) : serverNowMs,
    };
}
