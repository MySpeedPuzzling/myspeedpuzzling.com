/**
 * Voices before pictures on a line that is too thin (docs/features/online-competitions/venue.md §2.1 "Voices first"): the
 * strip and the lounge let their pictures go until the voices are whole again, and take them back step by step. Measured
 * 1 January 2027 with a computer: on a line too thin for both the voices never got clean while the pictures went on.
 *
 * Pure - no DOM, no clock of its own; tests/online-voices-first-harness.mjs.
 */

// So much of a voice lost in a second is heard as holes; so little is not
export const HEAVY_LOSS = 20;
export const CLEAN_LOSS = 5;
export const HEAVY_SECONDS = 3;
export const CLEAN_SECONDS = 5;
// Between two steps back, and before the large picture: it is most of what comes in
export const STEP_AFTER_MS = 60_000;
export const LARGE_AFTER_MS = 10 * 60_000;
// No look for longer than this: the page slept, its counters say nothing about one second
export const SLEPT_MS = 3000;
// The second fall from the same step: that step stays away for so long without a heavy loss, then it is tried once more.
// Every further fall from it doubles the wait: a line that stays bad is not asked again and again, one that is good again
// gets its pictures back
export const FALLS = 2;
export const TRIED_AGAIN_AFTER_MS = 10 * 60_000;

// Fewer packets in a second say nothing: nobody talks
const PACKETS_TO_JUDGE = 10;

// What is received, step by step; the last one is the page as it always was. Five small ones at once broke the voices again
// (measured), so they come in parts
const STEPS = [
    { large: 'none', small: 0 },
    { large: 'small', small: 0 },
    { large: 'small', small: 2 },
    { large: 'small', small: 8 },
    { large: 'small', small: Infinity },
    { large: 'large', small: Infinity },
];

/**
 * The voices and pictures of one report of the receiving connection
 *
 * @param {Map<string, object>} report  RTCStatsReport
 * @returns {Array<{id: string, kind: 'voice'|'received', counters: {packetsLost: number, packetsReceived: number}}>}
 */
export function receivedOf(report) {
    return [...report.values()]
        .filter((stat) => stat.type === 'inbound-rtp' && Number.isFinite(stat.packetsLost) && Number.isFinite(stat.packetsReceived))
        .map((stat) => ({
            id: stat.id,
            kind: stat.kind === 'audio' ? 'voice' : 'received',
            counters: { packetsLost: stat.packetsLost, packetsReceived: stat.packetsReceived },
        }));
}

/**
 * What was lost between two readings, of 100: of the voices and of the pictures. null = too little came to say
 *
 * @returns {{voice: ?number, pictures: ?number, everyPicture: ?number, picturesRead: number}}  everyPicture: of the one that
 *   lost the least of the `picturesRead`
 */
export function lostBetween(before, now) {
    const earlier = new Map(before.map((group) => [group.id, group.counters]));
    const shareOf = (groups) => {
        let lost = 0;
        let received = 0;

        for (const { id, counters } of groups) {
            lost += Math.max(0, counters.packetsLost - earlier.get(id).packetsLost) || 0;
            received += Math.max(0, counters.packetsReceived - earlier.get(id).packetsReceived) || 0;
        }

        return lost + received < PACKETS_TO_JUDGE ? null : (lost / (lost + received)) * 100;
    };

    const of = (kind) => now.filter((group) => group.kind === kind && earlier.has(group.id));
    const each = of('received').map((group) => shareOf([group])).filter((share) => share !== null);

    return { voice: shareOf(of('voice')), pictures: shareOf(of('received')), everyPicture: each.length === 0 ? null : Math.min(...each), picturesRead: each.length };
}

export class VoicesFirst {
    #step = STEPS.length - 1;
    #highest = STEPS.length - 1;
    #falls = new Map();
    #heavySeconds = 0;
    #cleanSeconds = 0;
    #lookedAtMs = null;
    #heavyAtMs = null;
    #cleanSinceMs = null;
    #onStepSinceMs = null;

    /**
     * Every second while pictures are wanted.
     *
     * @param {{voice: ?number, pictures: ?number, everyPicture: ?number, picturesRead: number}|null} lost  lostBetween(); null = not read
     * @param {{large: boolean, small: number}} wanted  the pictures the page would show
     * @returns {boolean} what is received changes
     */
    second(lost, wanted, nowMs) {
        const slept = this.#lookedAtMs !== null && nowMs - this.#lookedAtMs > SLEPT_MS;
        this.#lookedAtMs = nowMs;

        if (slept || lost === null) {
            this.#heavySeconds = 0;
            this.#cleanSeconds = 0;
            this.#cleanSinceMs = null;

            return false;
        }

        const isHeavy = lost.voice !== null && lost.voice > HEAVY_LOSS;
        // Only together with the pictures is it this line. A voice alone may come broken from its own phone: then everybody
        // hears the holes, and letting pictures go helps nobody
        const breaksVoices = isHeavy && lost.pictures !== null && lost.pictures > CLEAN_LOSS;
        // Nobody talks: every picture breaking is this line, too. Kept, they would break the first words of whoever speaks
        // next (measured: 4 s). A single one may come broken from its own phone: it counts only once this line fell before
        const isThisLine = lost.picturesRead >= 2 || this.#step < STEPS.length - 1;
        const wouldBreakThem = lost.voice === null && isThisLine && (lost.everyPicture ?? 0) > HEAVY_LOSS;
        this.#heavySeconds = breaksVoices || wouldBreakThem ? this.#heavySeconds + 1 : 0;
        const isClean = (lost.voice ?? 0) <= CLEAN_LOSS;
        this.#cleanSeconds = isClean ? this.#cleanSeconds + 1 : 0;

        if (isHeavy || wouldBreakThem) {
            this.#heavyAtMs = nowMs;
        }

        this.#cleanSinceMs = isClean ? this.#cleanSinceMs ?? nowMs : null;

        return this.#heavySeconds >= HEAVY_SECONDS ? this.#down(wanted, nowMs) : this.#up(wanted, nowMs);
    }

    #down(wanted, nowMs) {
        const before = this.view(wanted);

        if (!(before.small > 0 && wanted.small > 0) && !(wanted.large && before.large !== 'none')) {
            return false;
        }

        // By what was shown, not by the step's number: with five people several steps show the same
        const from = STEPS.findIndex((_, step) => same(this.#shown(step, wanted), this.#shown(this.#step, wanted)));
        const falls = (this.#falls.get(from) ?? 0) + 1;
        this.#falls.set(from, falls);

        if (falls >= FALLS) {
            this.#highest = Math.min(this.#highest, from - 1);
        }

        this.#step = 0;
        this.#heavySeconds = 0;
        this.#cleanSeconds = 0;
        this.#cleanSinceMs = null;
        this.#onStepSinceMs = nowMs;

        return true;
    }

    #up(wanted, nowMs) {
        const waits = this.#step === 0 ? this.#cleanSeconds < CLEAN_SECONDS : this.#cleanSinceMs === null || nowMs - this.#cleanSinceMs < STEP_AFTER_MS;

        if (waits || (this.#step >= this.#highest && !this.#triesAgain(nowMs))) {
            return false;
        }

        const before = this.view(wanted);
        let step = this.#step + 1;

        // A step that shows nothing more is no step: two pictures in all, or nobody large
        while (step < this.#highest && same(this.#shown(step, wanted), before)) {
            step++;
        }

        // Also while nobody is large: a tap would bring one at once
        if (STEPS[step].large === 'large' && nowMs - this.#heavyAtMs < LARGE_AFTER_MS) {
            return false;
        }

        this.#step = step;
        this.#cleanSinceMs = nowMs;
        this.#onStepSinceMs = nowMs;

        return !same(this.view(wanted), before);
    }

    /** The step that fell twice, once more? Those above it that fell twice, too, wait for their own turn */
    #triesAgain(nowMs) {
        const blocked = this.#highest + 1;
        const wait = TRIED_AGAIN_AFTER_MS * 2 ** ((this.#falls.get(blocked) ?? FALLS) - FALLS);

        if (blocked >= STEPS.length || nowMs - Math.max(this.#onStepSinceMs, this.#heavyAtMs) < wait) {
            return false;
        }

        const next = [...this.#falls].filter(([step, falls]) => step > blocked && falls >= FALLS).map(([step]) => step);
        this.#highest = Math.min(STEPS.length, ...next) - 1;

        return true;
    }

    #shown(step, wanted) {
        return { large: wanted.large ? STEPS[step].large : 'large', small: Math.min(STEPS[step].small, wanted.small) };
    }

    /**
     * What is to be received: of the large picture, and how many small ones
     *
     * @returns {{large: 'none'|'small'|'large', small: number, isLess: boolean}}  isLess: somebody's picture is let go
     */
    view(wanted) {
        const { large, small } = this.#shown(this.#step, wanted);

        return { large, small, isLess: large === 'none' || small < wanted.small };
    }
}

const same = (one, other) => one.large === other.large && one.small === other.small;
