/**
 * One clock on several phones, as one of them knows it (docs/features/stopwatch.md "The same clock"): the newest answer of the server,
 * and on top of it the taps of this phone that the server has not heard of yet. So a tap is seen at once and waits for nothing, and what
 * the others did comes with the next answer. Which tap counts is the server's to say; then the clock goes by that.
 *
 * No DOM: what it needs is handed in (tests/stopwatch-same-clock-harness.mjs). stopwatch_controller.js draws what it says.
 */
import { afterTap, totalAt, withWaiting } from './stopwatch_same_clock.js';

// The server heard of a Stop that long after its tap: on the other phones the clock has gone on and now jumps back, so they are asked
export const LATE_STOP_MS = 10_000;
export const LATE_QUESTION_MS = 10 * 60_000;
// Somebody else's tap has changed the buttons under a finger that was on its way
export const REST_MS = 1000;
const KNOWN_KEY = 'stopwatch-shared-known';
const ANSWER_KEY = 'stopwatch-shared-answer';
const SERVER_CLOCK_KEY = 'stopwatch-server-clock';

/**
 * @param {object} options
 * @param {object} options.clock        what the page was drawn with, as /api/stopwatch/{id}/clock answers
 * @param {string} options.me           what the clock calls this player: their place on the list or "owner"
 * @param {number} options.pageOffsetMs the server's clock less the phone's by the page, until an answer says it better
 * @param {{offsetMs: function(number): ?number}} options.serverClock
 * @param {object} options.outbox       sharedOutbox()
 * @param {Storage} options.storage     what this phone last knew outlives the page: a reload must not swallow the question
 * @param {function(): number} options.now
 * @param {function(): string} options.newId
 * @param {function({isOthers: boolean}): void} options.onChange       draw it again
 * @param {function({tappedBy: ?string, totalMs: number, shownMs: number}): void} options.onNotCounted a Stop of this phone came after another
 * @param {function(): void} options.onSaved
 * @param {function(string): void} options.onLedOn  "Back to 0:00" went on with another stopwatch
 * @param {function(): void} options.onOtherPage    its name, its puzzle or its people are not those of the page any more
 */
export function createSharedClock({ clock, me, pageOffsetMs, serverClock, outbox, storage, now, newId, onChange, onNotCounted, onSaved, onLedOn, onOtherPage }) {
    const id = clock.stopwatchId;
    let answered = newest(clock, storage);
    let drawnMark = clock.mark;
    let tapHeardAt = 0;
    let restsUntil = 0;
    let isOver = false;

    const offsetMs = () => serverClock.offsetMs(now()) ?? pageOffsetMs;

    const waiting = () => outbox.pendingFor(id).map((item) => ({
        ...item.body,
        atMs: item.body.atMs ?? Math.round(item.at + offsetMs()),
    }));

    const shown = () => {
        const next = withWaiting(answered, waiting());

        return next === answered ? answered : { ...next, tappedBy: me, tapLateMs: null };
    };

    // --- The question after a late Stop ---

    const readKnown = () => {
        const known = read(storage, KNOWN_KEY);

        return known?.stopwatchId === id ? known : null;
    };

    const remember = (known) => write(storage, KNOWN_KEY, { stopwatchId: id, ...known });

    // Asked once for each Stop, on a phone that last knew the clock as running
    const look = () => {
        const current = shown();
        const known = readKnown();

        if (known !== null && known.tapId === current.tapId && known.status === current.status) {
            return;
        }

        const isLateStop = known?.status === 'running' && current.status === 'paused' && current.tapLateMs !== null && current.tapLateMs > LATE_STOP_MS;
        remember({ tapId: current.tapId, status: current.status, askUntil: isLateStop ? now() + LATE_QUESTION_MS : null });
    };

    const isAsking = () => {
        const known = readKnown();

        return known !== null && known.askUntil !== null && now() < known.askUntil && known.tapId === shown().tapId && shown().status === 'paused';
    };

    // --- What the server says ---

    const isSame = (one, other) => ['status', 'laps', 'totalMs', 'lastStartAtMs', 'tapId', 'tappedBy'].every((name) => one[name] === other[name]);

    /**
     * @param {object} heard
     * @returns {boolean} false: the clock is somewhere else from now on
     */
    const take = (heard) => {
        if (heard.stopwatchId !== id) {
            isOver = true;
            onLedOn(heard.stopwatchId);

            return false;
        }

        const before = shown();
        answered = heard;
        write(storage, ANSWER_KEY, heard);

        if (heard.status === 'finished') {
            isOver = true;
            onSaved();

            return false;
        }

        const after = shown();
        look();

        if (!isSame(before, after)) {
            if (before.status !== after.status) {
                restsUntil = now() + REST_MS;
            }

            onChange({ isOthers: true });
        }

        if (heard.mark !== drawnMark) {
            onOtherPage();
        }

        return true;
    };

    look();

    return {
        id,
        shown,
        isAsking,
        offsetMs,
        /** What it shows at this moment of the phone's clock */
        totalAt: (atMs) => totalAt(shown(), atMs + offsetMs()),
        /** Where it would go with "Still puzzling, keep going": as if nobody had stopped it */
        totalIfKeptGoing: (atMs) => {
            const current = shown();

            return current.totalMs + Math.max(0, atMs + offsetMs() - current.tappedAtMs);
        },
        /** The state as the page of one phone has it, its moments by the phone's clock */
        state: () => {
            const current = shown();

            return {
                status: current.status,
                laps: current.laps,
                totalMs: current.totalMs,
                // Down, never up: a start of this very moment must not lie ahead of it
                lastStartAt: current.lastStartAtMs === null ? null : Math.floor(current.lastStartAtMs - offsetMs()),
            };
        },
        tappedAt: () => {
            const { tappedAtMs } = shown();

            return tappedAtMs === null ? null : Math.round(tappedAtMs - offsetMs());
        },
        /** A finger that was on its way to another button */
        isResting: (atMs) => atMs < restsUntil,
        pending: () => outbox.pendingFor(id).length,
        /**
         * Kept first, shown at once, sent when it can be
         *
         * @param {'start'|'stop'|'continue'} action
         * @param {number} at              the phone's clock at the tap
         * @param {?number} [shownTotalMs] what the clock showed then
         * @param {?number} [exactAtMs]    its moment by the server's clock, where it is known to the millisecond
         * @returns {boolean} false: it is not what the clock can do now
         */
        tap(action, at, shownTotalMs = null, exactAtMs = null) {
            const current = shown();
            // By the server's clock only once it has answered: the page alone says it too roughly
            const knownOffset = serverClock.offsetMs(now());
            const atMs = exactAtMs ?? (knownOffset === null ? null : Math.round(at + knownOffset));
            const body = {
                id: newId(at),
                on: current.tapId,
                action,
                shownTotalMs: shownTotalMs === null ? null : Math.max(0, Math.floor(shownTotalMs)),
                ...(atMs === null ? {} : { atMs }),
            };

            if (isOver || afterTap(current, { ...body, atMs: atMs ?? Math.round(at + offsetMs()) }) === null) {
                return false;
            }

            outbox.add({ action: 'tap', stopwatchId: id, at, body });
            look();

            return true;
        },
        /** "Still puzzling, keep going": the Continue has the moment of the Stop, so no millisecond is lost */
        keepGoing() {
            const { tappedAtMs } = shown();

            return tappedAtMs !== null && this.tap('continue', Math.round(tappedAtMs - offsetMs()), null, tappedAtMs);
        },
        stopWasRight() {
            const { tapId, status } = shown();
            remember({ tapId, status, askUntil: null });
        },
        /**
         * @param {object} answer of createPartyAsker()
         * @returns {boolean} false: asked before the server had the last tap, so it may not know of it. Ask once more
         */
        hearAnswer({ sentAt, offsetMs: ignored, ...heard }) {
            if (isOver) {
                return true;
            }

            if (sentAt < tapHeardAt) {
                return false;
            }

            take(heard);

            return true;
        },
        /** The answer to a tap of this phone, while the tap is still in the outbox */
        hearTap({ data, heardAt }) {
            if (isOver || data.clock?.stopwatchId !== id) {
                return;
            }

            const [tap] = waiting();
            tapHeardAt = heardAt;

            if (take(data.clock) && data.outcome === 'not_counted' && tap?.action === 'stop' && data.clock.status === 'paused' && tap.shownTotalMs !== null) {
                onNotCounted({ tappedBy: data.clock.tappedBy, totalMs: data.clock.totalMs, shownMs: tap.shownTotalMs });
            }
        },
        /** What changed is on the page already */
        isDrawn() {
            drawnMark = answered.mark;
        },
        /** The player goes, or the page does */
        close() {
            isOver = true;
        },
    };
}

/** The samples of the server's clock stay in the tab: the next page knows it at once */
export function keptServerClock(storage) {
    return {
        read: () => {
            const samples = read(storage, SERVER_CLOCK_KEY);

            return Array.isArray(samples) ? samples.filter((sample) => Number.isFinite(sample?.at) && Number.isFinite(sample.way) && Number.isFinite(sample.offsetMs)) : [];
        },
        write: (samples) => write(storage, SERVER_CLOCK_KEY, samples),
    };
}

// A page can be older than the last answer: drawn while a tap was on its way, or shown once more by Back
function newest(clock, storage) {
    const kept = read(storage, ANSWER_KEY);

    return kept?.stopwatchId === clock.stopwatchId && kept.serverNowMs > clock.serverNowMs ? kept : clock;
}

function read(storage, key) {
    try {
        return JSON.parse(storage.getItem(key) ?? 'null');
    } catch {
        return null;
    }
}

function write(storage, key, value) {
    try {
        storage.setItem(key, JSON.stringify(value));
    } catch {
        // Full or blocked: the page still works, only the next one knows less
    }
}
