/**
 * The paced reader of the compete page's panels (docs/features/online-competitions/venue-parts.md §0): the live board
 * (board_panel.js) and the messages (messages_panel.js) read their answer through it.
 */

export const SPREAD_MS = 2000;
export const MIN_BETWEEN_READS_MS = 3000;
export const WITHOUT_STREAM_MS = 20_000;

/**
 * When a panel reads its answer (the board, the messages): at once, on a signal (spread), never closer than
 * MIN_BETWEEN_READS_MS, and every WITHOUT_STREAM_MS while the page has no live stream. Reads only between start() and
 * stop(). venue-parts.md §0 "pacing": a signal is data-free, so a hall of phones must not ask at one moment.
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
        let answer = null;

        try {
            answer = await this.load();
        } catch (e) {
            answer = null;
        }

        this.reading = false;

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
        }

        this.poll();
    }

    // Without a live stream nothing tells the page - it asks every WITHOUT_STREAM_MS while it is on the screen
    poll() {
        this.timers.clear(this.pollTimer);
        this.pollTimer = this.timers.set(() => {
            this.pollTimer = null;

            if (!this.running) {
                return;
            }

            if (this.streamLive()) {
                this.poll();
            } else {
                this.ask(0);
            }
        }, WITHOUT_STREAM_MS);
    }
}
