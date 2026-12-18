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

/**
 * One word of a person's state, its colour and its group - the first that applies:
 *
 * - finished: waits for a host's decision because it came late, or waits for pictures (a problem), else confirmed /
 *   finished (done);
 * - reported their pieces when time was up (done);
 * - their page never opened, offline, not ready before the start or while it runs, camera off in a camera round, the page
 *   hidden, a second device not paired with a code (a problem);
 * - else ready before the start, puzzling while it runs, no finish once it has ended (fine).
 *
 * @param {ReturnType<import('./review_control.js').participantView>} view
 * @param {object} participant  one of online_live's participants
 * @param {{screen: string, camera: boolean}} round  deriveView()'s screen; false for a simple-timer round
 * @returns {{word: string, kind: 'ok'|'warn'|'bad'|'info'|'muted', group: number}}
 */
export function rowState(view, participant, { screen, camera = true } = {}) {
    if (view.finished) {
        if (Number.isFinite(participant?.waitsLateMs)) {
            return { word: 'late', kind: 'warn', group: GROUP_PROBLEM };
        }

        if (participant?.waitsForPictures === true) {
            return { word: 'no_pictures', kind: 'warn', group: GROUP_PROBLEM };
        }

        return view.confirmed
            ? { word: 'confirmed', kind: 'ok', group: GROUP_DONE }
            : { word: 'finished', kind: 'ok', group: GROUP_DONE };
    }

    if (view.reported !== null && view.reported !== undefined) {
        return { word: 'reported', kind: 'info', group: GROUP_DONE };
    }

    if (screen === 'ended') {
        return { word: 'no_finish', kind: 'muted', group: GROUP_FINE };
    }

    if (view.readiness === 'not_seen') {
        return { word: 'not_opened', kind: 'bad', group: GROUP_PROBLEM };
    }

    if (view.online === false) {
        return { word: 'offline', kind: 'bad', group: GROUP_PROBLEM };
    }

    if (view.readiness === 'waiting') {
        return { word: 'not_ready', kind: 'warn', group: GROUP_PROBLEM };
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

    return BEFORE_START.includes(screen)
        ? { word: 'ready', kind: 'ok', group: GROUP_FINE }
        : { word: 'solving', kind: 'ok', group: GROUP_FINE };
}

/**
 * The order of the rows: problems first, then the others, the done ones last - each group in the answer's order (by
 * name). `held` = the ids in the order shown now, while the organiser has a row open or touched one a moment ago: then
 * nobody moves under their finger - the rows shown keep their places, new ones come at the end.
 *
 * @param {Array<{id: string, group: number}>} rows  in the answer's order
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
        .sort((a, b) => a.row.group - b.row.group || a.index - b.index)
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
 * The one number beside the clock: before the start who is ready, from the start who has finished - of everybody
 * entered; and who is offline among those still to come (rowState()'s "offline": a phone that never opened the page
 * was never there, whoever finished or sent their pieces may close it, after the end nobody is chased).
 *
 * @param {ReturnType<import('./review_control.js').countsOf>} counts
 * @param {string} screen  deriveView()'s screen
 * @param {Array<ReturnType<import('./review_control.js').participantView>>} views
 * @returns {{key: 'ready'|'finished', count: number, of: number, offline: number}}
 */
export function summaryOf(counts, screen, views = []) {
    const before = BEFORE_START.includes(screen);

    return {
        key: before ? 'ready' : 'finished',
        count: before ? counts.ready : counts.finished,
        of: counts.entered,
        offline: screen === 'ended' ? 0 : (Array.isArray(views) ? views : []).filter((view) => !view.finished
            && (view.reported === null || view.reported === undefined)
            && view.readiness !== 'not_seen'
            && view.online === false).length,
    };
}
