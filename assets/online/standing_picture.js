/**
 * One large camera picture that somebody judges by (the control room's spotlight): does it still move, and what to ask for
 * when it does not (docs/features/online-competitions/venue.md §2.1 "A large picture that stands still").
 *
 * Why: when the sender's own line is weak, its browser stops the large size, and the video service may leave the viewer with
 * a picture that stands still although the small size goes out all the time (measured 1 January 2027). A puzzle that stands
 * still looks exactly like a live one.
 *
 * StandingPicture decides only - no DOM, no timers, the time is handed in. In this order:
 * 1. the small size: the same subscription, nothing blinks and the phone has no work with it;
 * 2. that brings nothing either: subscribed to again, with a growing wait and SUBSCRIPTIONS_A_MINUTE at most;
 * 3. it moved for a while: the large size again - after every large one that stood still the wait for it doubles.
 * A picture that moves but loses packets (`isLosing`, LossOfPicture): the small size as well, for a minute at least. Who asks
 * for the large size with `keep` needs it: then the video service never steps down by itself.
 */

import { lostBetween } from './voices_first.js';

// So long with (nearly) no new picture = it stands still. Measured while the large size was stopped: one in five seconds;
// the slowest phone that still sent had three a second
export const STANDS_AFTER_MS = 3000;
// Fewer pictures than this within STANDS_AFTER_MS = stands still; it moves again from the second number on. The gap between
// them keeps the line from coming and going
const STANDS_BELOW = 3;
const MOVES_FROM = 6;
export const SMALL_BRINGS_MS = 4000;
export const AGAIN_BRINGS_MS = 6000;
const AGAIN_GROWTH = 1.5;
const AGAIN_BRINGS_AT_MOST_MS = 30_000;
export const SUBSCRIPTIONS_A_MINUTE = 3;
export const LARGE_AFTER_MS = 10_000;
export const LARGE_AFTER_AT_MOST_MS = 160_000;
// A large one that moved for this long was no failed try
export const LARGE_LASTS_MS = 60_000;
// The same wait after the large one lost packets: a line too thin for it breaks for some seconds at every try
export const LARGE_AFTER_LOSS_MS = 60_000;
export const LARGE_AFTER_LOSS_AT_MOST_MS = 10 * 60_000;
// So much of it lost in each of so many seconds in a row
export const LOSING = 5;
export const LOSING_SECONDS = 3;
export const LOOK_EVERY_MS = 500;
// One host's camera stands still on every second screen at once, and moves again on all of them at once: each waits up to so
// long of its own before it asks, and before it takes the large size again
export const ASKS_SPREAD_MS = 3000;
export const LARGE_SPREAD_MS = 5000;
// A page that stays open for hours without anybody at it: once it stood still for so long it goes on asking, now and then
export const RARELY_AFTER_MS = 49_000;
export const RARELY_EVERY_MS = 60_000;
// No look, or no drawing by the browser, for longer than this: the page slept or another window covers it, and the counting
// stopped with it. Shorter than STANDS_AFTER_MS, so a covered page claims nothing; a busy one may miss a drawing
export const SLEPT_MS = 2000;

export class StandingPicture {
    #pictures = [];
    #count = null;
    #lookedAtMs = null;
    #watchingSinceMs = null;
    #lastPictureMs = null;
    #standsSinceMs = null;
    #askedAtMs = null;
    #waitMs = SMALL_BRINGS_MS;
    #goodSinceMs = null;
    #largeSinceMs = null;
    #largeAfterMs = LARGE_AFTER_MS;
    #subscribedAtMs;
    #awaitsFirst;
    #random;
    #mayAskFromMs = 0;
    #largeSpreadMs = 0;
    #rareWaitMs = RARELY_EVERY_MS;

    /**
     * @param {number[]} [subscribedAtMs]  when the page subscribed again: one list for every picture it opens, so that opening
     *                                     and closing does not get around the limit
     * @param {object} [options]
     * @param {boolean} [options.startsSmall]  the page asked for the small size first: large once it moved for LARGE_AFTER_MS,
     *                                     so a line too thin for it is known by what the small one did
     * @param {boolean} [options.onManyPages]  a host's picture, the same one on every second screen: what it asks for waits
     *                                     a random moment longer, drawn anew each time, and it never gives up
     * @param {function(): number} [options.random]
     */
    constructor(subscribedAtMs = [], { startsSmall = false, onManyPages = false, random = Math.random } = {}) {
        this.size = startsSmall ? 'small' : 'large';
        this.#awaitsFirst = startsSmall;
        this.onManyPages = onManyPages;
        this.#random = random;
        this.#subscribedAtMs = subscribedAtMs;
    }

    /**
     * @param {object} now
     * @param {number} now.count      pictures shown so far (pictureCounter()); less than before = the element started over
     * @param {number} now.nowMs
     * @param {boolean} now.watching  a picture is to be expected: the camera is on, the room connected, the page visible and
     *                                drawn by the browser (another window may cover it)
     * @param {boolean} [now.isLosing]  LossOfPicture
     * @returns {{standsMs: number|null, ask: 'small'|'again'|'large'|null}}
     */
    look({ count, nowMs, watching, isLosing = false }) {
        const added = this.#count === null ? 0 : count < this.#count ? count : count - this.#count;
        this.#count = count;
        const slept = this.#lookedAtMs !== null && nowMs - this.#lookedAtMs > SLEPT_MS;
        this.#lookedAtMs = nowMs;

        if (slept) {
            this.#forget();
        }

        if (!watching) {
            this.#forget();

            return { standsMs: null, ask: null };
        }

        this.#watchingSinceMs ??= nowMs;

        if (added > 0) {
            this.#pictures.push({ atMs: nowMs, added });
        }

        this.#pictures = this.#pictures.filter(({ atMs }) => nowMs - atMs < STANDS_AFTER_MS);
        const lately = this.#pictures.reduce((sum, picture) => sum + picture.added, 0);

        if (this.#standsSinceMs === null) {
            if (lately < STANDS_BELOW && nowMs - this.#watchingSinceMs >= STANDS_AFTER_MS) {
                this.#standsSinceMs = this.#lastPictureMs ?? this.#watchingSinceMs;
                this.#mayAskFromMs = nowMs + this.#ownMoment(ASKS_SPREAD_MS);
                this.#goodSinceMs = null;
            }
        } else if (lately >= MOVES_FROM) {
            this.#standsSinceMs = null;
            this.#askedAtMs = null;
            this.#waitMs = SMALL_BRINGS_MS;
        }

        if (added > 0) {
            this.#lastPictureMs = nowMs;
            this.#awaitsFirst = false;
        }

        return this.#standsSinceMs === null
            ? { standsMs: null, ask: this.#whileMoving(nowMs, isLosing) }
            : { standsMs: nowMs - this.#standsSinceMs, ask: this.#whileStanding(nowMs) };
    }

    #whileMoving(nowMs, isLosing) {
        if (isLosing) {
            this.#goodSinceMs = null;

            if (this.size === 'small') {
                return null;
            }

            this.#largeFailed(LARGE_AFTER_LOSS_MS, LARGE_AFTER_LOSS_AT_MOST_MS);

            return 'small';
        }

        if (this.size === 'large') {
            if (this.#largeSinceMs !== null && nowMs - this.#largeSinceMs >= LARGE_LASTS_MS) {
                this.#largeSinceMs = null;
                this.#largeAfterMs = LARGE_AFTER_MS;
            }

            return null;
        }

        if (this.#pictures.length === 0) {
            return null;
        }

        if (this.#goodSinceMs === null) {
            this.#goodSinceMs = nowMs;
            this.#largeSpreadMs = this.#ownMoment(LARGE_SPREAD_MS);
        }

        if (nowMs - this.#goodSinceMs < this.#largeAfterMs + this.#largeSpreadMs) {
            return null;
        }

        this.size = 'large';
        this.#largeSinceMs = nowMs;

        return 'large';
    }

    #whileStanding(nowMs) {
        if (nowMs < this.#mayAskFromMs) {
            return null;
        }

        if (this.size === 'large') {
            this.#largeFailed(LARGE_AFTER_MS, LARGE_AFTER_AT_MOST_MS);
            this.#askedAtMs = nowMs;
            this.#waitMs = SMALL_BRINGS_MS;

            return 'small';
        }

        // The very first picture gets the time a large one gets before it is asked for again
        if (this.#awaitsFirst && nowMs - this.#standsSinceMs < STANDS_AFTER_MS + SMALL_BRINGS_MS) {
            return null;
        }

        const isRare = this.onManyPages && nowMs - this.#standsSinceMs >= RARELY_AFTER_MS;

        if (this.#askedAtMs !== null && nowMs - this.#askedAtMs < (isRare ? this.#rareWaitMs : this.#waitMs)) {
            return null;
        }

        if (this.#subscribedAtMs.filter((atMs) => nowMs - atMs < 60_000).length >= SUBSCRIPTIONS_A_MINUTE) {
            return null;
        }

        const first = this.#askedAtMs === null || this.#waitMs === SMALL_BRINGS_MS;
        this.#waitMs = first ? AGAIN_BRINGS_MS : Math.min(AGAIN_BRINGS_AT_MOST_MS, this.#waitMs * AGAIN_GROWTH);
        this.#rareWaitMs = RARELY_EVERY_MS + this.#ownMoment(ASKS_SPREAD_MS);
        this.#askedAtMs = nowMs;
        this.#subscribedAtMs.push(nowMs);
        this.#subscribedAtMs.splice(0, this.#subscribedAtMs.length - SUBSCRIPTIONS_A_MINUTE);

        return 'again';
    }

    #ownMoment(atMostMs) {
        return this.onManyPages ? this.#random() * atMostMs : 0;
    }

    /** Small from now on; a large one that was asked for again and did not last doubles the wait for the next */
    #largeFailed(firstMs, atMostMs) {
        const doubled = this.#largeSinceMs === null ? firstMs : Math.max(firstMs, this.#largeAfterMs * 2);
        this.#largeAfterMs = Math.max(this.#largeAfterMs, Math.min(atMostMs, doubled));
        this.#largeSinceMs = null;
        this.size = 'small';
    }

    /** The camera off, the page hidden, the room gone: nothing seen before counts when it goes on. The size stays */
    #forget() {
        this.#pictures = [];
        this.#watchingSinceMs = null;
        this.#lastPictureMs = null;
        this.#standsSinceMs = null;
        this.#askedAtMs = null;
        this.#waitMs = SMALL_BRINGS_MS;
        this.#goodSinceMs = null;
    }
}

/**
 * Does one picture lose packets, second after second? Read once a second (the camera's `received()`)
 */
export class LossOfPicture {
    #before = null;
    #seconds = 0;
    #readAtMs = null;
    #isReading = false;

    get isLosing() {
        return this.#seconds >= LOSING_SECONDS;
    }

    /**
     * @param {{received?: function(): Promise<?Array>}|null} camera
     */
    async read(camera, nowMs) {
        if (this.#isReading || (this.#readAtMs !== null && nowMs - this.#readAtMs < 1000)) {
            return;
        }

        const slept = this.#readAtMs !== null && nowMs - this.#readAtMs > SLEPT_MS;
        this.#readAtMs = nowMs;
        this.#isReading = true;
        const now = await Promise.resolve(camera?.received?.()).catch(() => null) ?? null;
        this.#isReading = false;
        const lost = slept || now === null || this.#before === null ? null : lostBetween(this.#before, now).pictures;
        this.#before = now;
        // Too little came to say: as good as nothing lost
        this.#seconds = lost !== null && lost > LOSING ? this.#seconds + 1 : 0;
    }
}

/**
 * How many pictures an element has shown, one by one - also after its stream changed. Null where the browser does not tell
 * them: nobody may be told that a picture stands still on a guess. `totalVideoFrames` is no replacement: WebKit stops
 * counting while the element is scrolled out of sight; and the clock of a live stream goes on under a picture that stands
 */
export function pictureCounter(video) {
    if (typeof video?.requestVideoFrameCallback !== 'function') {
        return null;
    }

    const counter = { count: 0, stop: () => video.cancelVideoFrameCallback?.(handle) };
    const next = () => {
        counter.count++;
        handle = video.requestVideoFrameCallback(next);
    };
    let handle = video.requestVideoFrameCallback(next);

    return counter;
}
