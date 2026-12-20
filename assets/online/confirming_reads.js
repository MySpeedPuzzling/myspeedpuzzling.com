/**
 * The reads that confirm a camera that came back (docs/features/online-competitions/venue-parts.md §4 "As built: F2"): the
 * server's answer speaks only for cameras that were there when it was read, so a newcomer waits for one read started after
 * it came. One person whose camera keeps going and coming must not have every page of the hall read every few seconds:
 * after CONFIRM_TRIES such reads for them within CONFIRM_WINDOW_MS their camera stays hidden until it was there for
 * CALM_MS, at most CONFIRM_TRIES reads a window - then it comes back by itself. Cameras that are new only because this
 * page's own connection came back (`own`) are read for, but not held against anybody: it was not them who went.
 *
 * A camera the answer does not name (`unnamed`: another connection of somebody whose camera the server names) may be
 * ahead of its own page's report: after the first read it is read for again at UNNAMED_AGAIN_MS - past one beat of that
 * page - then only with whatever else is read: it is another device's.
 */

export const CONFIRM_TRIES = 3;
export const CONFIRM_WINDOW_MS = 60_000;
export const CALM_MS = 15_000;
// After the camera came; the second one past a page's heartbeat (round_state.js HEARTBEAT_MS)
export const UNNAMED_AGAIN_MS = [5000, 17_000];

export class ConfirmingReads {
    /**
     * @param {object} options
     * @param {function(): number} options.now
     * @param {number} [options.answerAgeMs]  how old an answer may be when it is read (the server's shared cache): a read
     *                                        started sooner after the camera came may say nothing about it
     */
    constructor({ now, answerAgeMs = 0 }) {
        this.now = now;
        this.answerAgeMs = answerAgeMs;
        // identity → when a read was asked for because of them
        this.asked = new Map();
    }

    /**
     * Is a read due for the cameras that wait? Counted as asked for when it is.
     *
     * @param {Array<{identity: string, sinceMs: number, own?: boolean, unnamed?: boolean}>} waiting
     * @param {number} coveredMs  the newest read started, or asked for and still to start
     * @returns {{due: boolean, nextAtMs: number|null}}  nextAtMs: when to ask here again (null: nothing waits longer)
     */
    ask(waiting, coveredMs) {
        const at = this.now();
        const counted = [];
        let due = false;
        let nextAtMs = null;

        for (const { identity, sinceMs, own = false, unnamed = false } of waiting) {
            const afterMs = [this.answerAgeMs, ...(unnamed ? UNNAMED_AGAIN_MS : [])].find((ms) => coveredMs < sinceMs + ms);

            if (afterMs === undefined) {
                continue;
            }

            const from = this.dueAt(identity, sinceMs, afterMs, at);

            if (from <= at) {
                due = true;

                if (!own) {
                    counted.push(identity);
                }
            } else {
                nextAtMs = Math.min(nextAtMs ?? Infinity, from);
            }
        }

        counted.forEach((identity) => this.asked.set(identity, [...this.recent(identity, at), at]));

        return { due, nextAtMs };
    }

    recent(identity, at) {
        return (this.asked.get(identity) ?? []).filter((askedAt) => at - askedAt < CONFIRM_WINDOW_MS);
    }

    dueAt(identity, sinceMs, afterMs, at) {
        const recent = this.recent(identity, at);
        const from = sinceMs + afterMs;

        return recent.length < CONFIRM_TRIES
            ? from
            : Math.max(from, sinceMs + CALM_MS, recent[recent.length - 1] + CONFIRM_WINDOW_MS / CONFIRM_TRIES);
    }
}
