// How long the side on turn has been at it: from the entry that started its time to the tap that ends it.
//
// Two clocks are read at the start and at the tap. `performance.now()` knows nothing of a phone clock that is changed, but may stand
// still while the phone sleeps; `Date.now()` goes on, but can be set. So a page that was awake all the time takes the first one, any
// other the longer of the two. A clock set forward exactly during the sleep adds time: nothing here can tell it apart.

// The page draws all the time. A longer gap between two pictures and it was asleep
const ASLEEP_MS = 2000;

export class Stretch {
    /** @param {number} already what the stretch had before this page was loaded */
    constructor(now, already = 0) {
        this.from = now;
        this.already = Math.max(0, already);
        this.last = now.ticks;
        this.hasSlept = false;
    }

    /** With every picture, and when the page comes back */
    awake({ ticks }) {
        this.hasSlept ||= ticks - this.last > ASLEEP_MS;
        this.last = ticks;
    }

    /** The page was hidden: from here on both clocks are asked */
    slept() {
        this.hasSlept = true;
    }

    /** Whole milliseconds, never under 0 */
    length(now) {
        const ticks = now.ticks - this.from.ticks;
        const hasSlept = this.hasSlept || now.ticks - this.last > ASLEEP_MS;

        return Math.round(this.already + Math.max(0, ticks, hasSlept ? now.date - this.from.date : 0));
    }
}

/** Both clocks, read before anything else at a tap */
export const readClocks = () => ({ ticks: performance.now(), date: Date.now() });
