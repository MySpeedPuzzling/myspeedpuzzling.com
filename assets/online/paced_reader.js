/**
 * The paced reader of the compete page's panels (docs/features/online-competitions/venue-parts.md §0): the live board
 * (board_panel.js) and the messages (messages_panel.js) read their answer through it.
 */

export const SPREAD_MS = 2000;
export const MIN_BETWEEN_READS_MS = 3000;
export const WITHOUT_STREAM_MS = 20_000;
// A read that failed (no answer, a timeout, a refusal) is tried again after 3 s, 6 s, 12 s… at most 20 s apart - also
// while the stream is live: the signal it missed comes no second time
export const FAILED_READ_RETRY_MS = 3000;
export const FAILED_READ_RETRY_MAX_MS = 20_000;

// An answer that must be read again (a signal, a moment the clock alone changes it, a failing read) is not trusted any more
// about who may be seen once no newer one came for this long: the lounge's tiles (lounge_panel.js) and the strip of "other
// participants" (people.js onStrip()) let the cameras go. Below the 10 s of "Start in 10 s": a solver's camera is gone
// before GO although the read at the click failed
export const STALE_ANSWER_MS = 8000;
// An answer that changes by the clock alone is read again this long after the moment
export const CHANGE_READ_AFTER_MS = 250;
// A moment further ahead is armed again by a later answer
const CHANGE_READ_MAX_MS = 6 * 3600_000;

/**
 * ms until the read for a moment (server's epoch ms) at which an answer changes by the clock alone - null: none, or too
 * far ahead to wait for in one go
 */
export function readDelayFor(atMs, serverNowMs) {
    if (!Number.isFinite(atMs) || !Number.isFinite(serverNowMs)) {
        return null;
    }

    const delay = Math.max(0, atMs - serverNowMs) + CHANGE_READ_AFTER_MS;

    return delay > CHANGE_READ_MAX_MS ? null : delay;
}

/**
 * When a panel reads its answer (the board, the messages): at once, on a signal (spread), never closer than
 * MIN_BETWEEN_READS_MS, and every WITHOUT_STREAM_MS while the page has no live stream. Reads only between start() and
 * stop(). venue-parts.md §0 "pacing": a signal is data-free, so a hall of phones must not ask at one moment.
 *
 * Nothing missed stays missed:
 * - a failed read (load() gave null or threw) is tried again after FAILED_READ_RETRY_MS, doubling up to
 *   FAILED_READ_RETRY_MAX_MS (+ a spread, so a hall whose Wi-Fi came back does not ask at one moment), with a stream too;
 * - resume() (the page shown again, the network back, the stream open again after a drop - panels.js resumed())
 *   reads again (spread) and starts the backoff over;
 * - the stream open again after a read made without it: read once on the next WITHOUT_STREAM_MS tick - the signals
 *   sent while it was down never come.
 */
export class PacedReader {
    constructor({
        load,
        onAnswer,
        streamLive = () => false,
        now = () => Date.now(),
        random = Math.random,
        timers = { set: (task, ms) => setTimeout(task, ms), clear: (timer) => clearTimeout(timer) },
    }) {
        this.load = load;
        this.onAnswer = onAnswer;
        this.streamLive = streamLive;
        this.now = now;
        this.random = random;
        this.timers = timers;
        this.running = false;
        this.reading = false;
        this.again = false;
        this.timer = null;
        this.dueAt = null;
        this.pollTimer = null;
        this.startedAt = null;
        this.failures = 0;
        // Whether the stream was live when the last read started (null = no read yet)
        this.readWithStream = null;
    }

    start() {
        if (this.running) {
            return;
        }

        this.running = true;
        this.ask(0);
    }

    stop() {
        this.running = false;
        this.timers.clear(this.timer);
        this.timers.clear(this.pollTimer);
        this.timer = null;
        this.pollTimer = null;
        this.dueAt = null;
    }

    /**
     * The panel's data-free signal (`online.board`, `online.message`): read within SPREAD_MS, so a hall does not ask at
     * one moment
     */
    signal() {
        if (this.reading) {
            this.again = true;

            return;
        }

        this.ask(this.random() * SPREAD_MS);
    }

    /**
     * The page is back (shown again, online again): what was sent meanwhile is read now (spread), a failing read's
     * backoff starts over
     */
    resume() {
        this.failures = 0;
        this.signal();
    }

    ask(delayMs) {
        if (!this.running) {
            return;
        }

        const earliest = this.startedAt === null ? 0 : this.startedAt + MIN_BETWEEN_READS_MS;
        const dueAt = Math.max(this.now() + delayMs, earliest);

        if (this.dueAt !== null && this.dueAt <= dueAt) {
            return;
        }

        this.timers.clear(this.timer);
        this.dueAt = dueAt;
        this.timer = this.timers.set(() => {
            this.timer = null;
            this.dueAt = null;
            this.read();
        }, dueAt - this.now());
    }

    async read() {
        if (!this.running) {
            return;
        }

        if (this.reading) {
            this.again = true;

            return;
        }

        this.reading = true;
        this.again = false;
        this.startedAt = this.now();
        this.readWithStream = this.streamLive();
        let answer = null;

        try {
            answer = await this.load();
        } catch (e) {
            answer = null;
        }

        this.reading = false;
        const failed = answer === null || answer === undefined;
        this.failures = failed ? this.failures + 1 : 0;

        if (!this.running) {
            return;
        }

        try {
            this.onAnswer(answer);
        } catch (e) {
            // Drawing must never stop the reading
        }

        if (this.again) {
            this.ask(0);
        } else if (failed) {
            this.ask(Math.min(FAILED_READ_RETRY_MS * 2 ** (this.failures - 1), FAILED_READ_RETRY_MAX_MS) + this.random() * SPREAD_MS);
        }

        this.poll();
    }

    // Without a live stream nothing tells the page - it asks every WITHOUT_STREAM_MS while it is on the screen; the stream
    // open again after a read made without it - once, for the signals sent while it was down
    poll() {
        this.timers.clear(this.pollTimer);
        this.pollTimer = this.timers.set(() => {
            this.pollTimer = null;

            if (!this.running) {
                return;
            }

            if (this.streamLive() && this.readWithStream !== false) {
                this.poll();
            } else {
                this.ask(0);
            }
        }, WITHOUT_STREAM_MS);
    }
}
