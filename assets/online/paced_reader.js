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
// Without a live stream no signal says that somebody starts to solve: an answer about who may be seen is read again this
// often (+ a spread, counted from the read before), and trusted at most STALE_WITHOUT_STREAM_MS from its own read - a read
// that fails or hangs has the cameras gone before GO whenever "Start in 10 s" was pressed. The longest gap + a slow answer
// (about a second) < STALE_WITHOUT_STREAM_MS < 10 s: change them together
export const CAMERAS_WITHOUT_STREAM_MS = 7000;
export const CAMERAS_WITHOUT_STREAM_SPREAD_MS = 800;
export const STALE_WITHOUT_STREAM_MS = 9000;

// For who may be seen the stream counts as gone after this silence (the hub's heartbeat comes every 40 s) - everything else
// waits SILENCE_MS (official_results_events.js), and so does closing it
export const CAMERAS_SILENCE_MS = 50_000;
// A page that heard nothing for longer (hidden, asleep, offline, its stream gone) knows nothing about who solves now: its
// answer is not trusted from the moment it is back, until one read since then
export const AWAY_MS = 5000;

/**
 * The page is back at `atMs`, it may have heard nothing since `sinceMs` - with what was still open from before
 *
 * @param {{sinceMs: number, atMs: number}|null} before
 */
export function awayGap(before, sinceMs, atMs) {
    return { sinceMs: Math.min(before?.sinceMs ?? Infinity, sinceMs), atMs };
}

/**
 * Until when an answer about who may be seen is trusted (ms of the caller's clock) - Infinity: nothing newer is wanted,
 * -Infinity: not at all
 *
 * @param {object} facts
 * @param {number|null} facts.wantedSinceMs
 * @param {number|null} facts.readAtMs  when the answer held was read
 * @param {{live: boolean, silentAtMs?: number|null, heardUntilMs?: number|null}} facts.stream  OfficialResultsEvents.facts():
 *        until when it would have told of a change
 * @param {{sinceMs: number, atMs: number}|null} facts.away  awayGap(), null once an answer read after it is here
 */
export function trustedUntilMs({ wantedSinceMs, readAtMs, stream, away = null }) {
    if (away !== null && away.atMs - away.sinceMs > AWAY_MS) {
        return -Infinity;
    }

    const byRead = readAtMs === null ? Infinity : readAtMs + STALE_WITHOUT_STREAM_MS;
    const byStream = stream.live === true
        ? stream.silentAtMs ?? Infinity
        : (stream.heardUntilMs ?? -Infinity) + STALE_WITHOUT_STREAM_MS;

    return Math.min(
        wantedSinceMs === null ? Infinity : wantedSinceMs + STALE_ANSWER_MS,
        Math.max(byRead, byStream),
        away === null ? Infinity : away.sinceMs + STALE_WITHOUT_STREAM_MS,
    );
}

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
 * stop(). `withoutStreamMs` / `withoutStreamSpreadMs`: another pace without a stream (the lounge's cameras,
 * CAMERAS_WITHOUT_STREAM_MS), counted from the start of the read before. venue-parts.md §0 "pacing": a signal is data-free, so a hall of phones must not ask at one moment.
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
        withoutStreamMs = WITHOUT_STREAM_MS,
        withoutStreamSpreadMs = 0,
    }) {
        this.load = load;
        this.onAnswer = onAnswer;
        this.streamLive = streamLive;
        this.now = now;
        this.random = random;
        this.timers = timers;
        this.withoutStreamMs = withoutStreamMs;
        this.withoutStreamSpreadMs = withoutStreamSpreadMs;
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

    /**
     * `spread`: the first read too within SPREAD_MS - a panel that comes to every page of a round at one moment
     */
    start({ spread = false } = {}) {
        if (this.running) {
            return;
        }

        this.running = true;
        this.ask(spread ? this.random() * SPREAD_MS : 0);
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
            this.again ||= true;

            return;
        }

        this.ask(this.random() * SPREAD_MS);
    }

    /**
     * This page did something itself that changes its own answer (its Done reached the server): read now, also right
     * after another read - one page's own act is no hall asking at one moment
     */
    readAtOnce() {
        if (this.reading) {
            this.again = 'at_once';

            return;
        }

        this.ask(0, true);
    }

    /**
     * The page is back (shown again, online again): what was sent meanwhile is read now (spread), a failing read's
     * backoff starts over. `atOnce`: without the spread - only this page is back, and what it shows waits for the answer
     */
    resume({ atOnce = false } = {}) {
        this.failures = 0;

        if (atOnce && !this.reading) {
            this.ask(0);

            return;
        }

        this.signal();
    }

    ask(delayMs, atOnce = false) {
        if (!this.running) {
            return;
        }

        const earliest = this.startedAt === null || atOnce ? 0 : this.startedAt + MIN_BETWEEN_READS_MS;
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
            this.ask(0, this.again === 'at_once');
        } else if (failed) {
            this.ask(Math.min(FAILED_READ_RETRY_MS * 2 ** (this.failures - 1), FAILED_READ_RETRY_MAX_MS) + this.random() * SPREAD_MS);
        }

        // From the read's start: a slow answer does not stretch the gap
        this.poll(this.now() - this.startedAt);
    }

    // Without a live stream nothing tells the page - it asks every `withoutStreamMs` while it is on the screen; the stream
    // open again after a read made without it - once, for the signals sent while it was down
    poll(goneMs = 0) {
        this.timers.clear(this.pollTimer);
        const every = this.withoutStreamMs + this.random() * this.withoutStreamSpreadMs;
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
        }, Math.max(0, every - goneMs));
    }
}
