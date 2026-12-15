import { coversPush } from './round_state.js';

/**
 * The participant page's state catches up with a push that only says "something changed" (another round of the event
 * started, the shown one was reset - round_state.js pushAction(), needsNewerState()): the state is fetched, spread over a
 * second so that a hall of phones does not ask at once, until one was read at the push's moment or later - a fetch under
 * way when the push came may have read the rounds before the change, and a fetch can fail. The pauses grow, then the page's
 * own checks (heartbeat, poll) take over. No DOM, the timers injected - pinned by tests/online-round-state-harness.mjs.
 */

// The longest wait before each try (a random moment within it)
export const CATCH_UP_MS = [1000, 2000, 4000, 8000, 15000];

export class StateCatchUp {
    /**
     * @param {object} options
     * @param {function(): Promise<*>} options.refresh   fetches the state (never two at a time) - settles either way
     * @param {function(): object|null} options.state    the state the page holds now
     */
    constructor({
        refresh,
        state,
        schedule = (task, ms) => setTimeout(task, ms),
        cancel = (timer) => clearTimeout(timer),
        random = () => Math.random(),
    }) {
        this.refresh = refresh;
        this.state = state;
        this.schedule = schedule;
        this.cancel = cancel;
        this.random = random;
        this.wanted = null;
        this.tries = 0;
        this.timer = null;
        this.closed = false;
    }

    /**
     * @param {number} asOfMs the push's read moment (the server's clock)
     */
    want(asOfMs) {
        if (this.closed || !Number.isFinite(asOfMs) || (this.wanted === null && coversPush(this.state(), asOfMs))) {
            return;
        }

        this.wanted = Math.max(this.wanted ?? asOfMs, asOfMs);
        // A new push starts over - a long pause of the one before must not hold it up
        this.tries = 0;
        this.plan();
    }

    close() {
        this.closed = true;
        this.wanted = null;
        this.cancel(this.timer);
        this.timer = null;
    }

    plan() {
        this.cancel(this.timer);
        this.timer = this.schedule(() => this.attempt(), this.random() * CATCH_UP_MS[this.tries]);
    }

    async attempt() {
        this.timer = null;
        this.tries += 1;

        try {
            await this.refresh();
        } catch {
            // The next try, or the page's own checks
        }

        // Closed, or a newer push planned a try of its own meanwhile
        if (this.closed || this.timer !== null || this.wanted === null) {
            return;
        }

        if (coversPush(this.state(), this.wanted) || this.tries >= CATCH_UP_MS.length) {
            this.wanted = null;

            return;
        }

        this.plan();
    }
}
