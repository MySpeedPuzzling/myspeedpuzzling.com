/**
 * The puzzlers' call: which pictures of others a device receives, in which size, and what it gives up when the line or the
 * device gets weak (docs/features/online-competitions/call-while-puzzling.md). Pure - no DOM, no session, the time comes in
 * with every call (tests/online-call-plan-harness.mjs). The page draws and subscribes to what comes out.
 *
 * - BigSpeaker: whose picture is big because they talk.
 * - StepLadder: one step down after two bad looks in a row, one step back after a quiet minute.
 * - CallPictures: both and the people → who is big, who is small, and the size to ask for.
 *
 * The big picture is asked for with "keep" (realtimekit_layers.js), so the video service no longer lowers it on a thin line:
 * only the StepLadder does. A page that asks for "keep" has to feed one.
 */

import { SPEAKING_FOR_MS } from './voice_activity.js';

export const TALKS_FROM_MS = 1000;
export const STAYS_BIG_MS = 5000;

export const LOOK_EVERY_MS = 5000;
export const BAD_LOOKS = 2;
export const GIVES_BACK_AFTER_MS = 60_000;
// Every step comes back once: after its second fall it stays for the rest of the round, so nothing goes up and down forever
export const GIVES_BACK_TIMES = 1;
// The large picture after heavy loss: a Wi-Fi hiccup must not leave it small for hours, a thin line must not break every minute
export const LARGE_AGAIN_AFTER_HEAVY_MS = 10 * 60_000;
export const FEWER = 2;
// Pictures a second of the big one: 24 on a good line, 0-1 on a thin one that drops, 11 on one that only delays (measured)
export const SLOW_BELOW = 12;

// Heavy loss: the voices of the hosts come before every picture. Looked at every second: after HEAVY_SECONDS of it ALL pictures
// are let go; the big one and two others come back small once the line was clean for CLEAN_SECONDS
export const HEAVY_LOSS = 20;
export const CLEAN_LOSS = 5;
export const HEAVY_SECONDS = 3;
export const CLEAN_SECONDS = 5;
// A round starts with the big picture small; the large one is asked for after so many clean seconds
export const STARTS_LARGE_AFTER_SECONDS = 10;

// A camera that is gone for a moment finds its place again
export const PLACE_KEPT_MS = 10_000;

/**
 * Whoever is big stays while they talk and at least STAYS_BIG_MS; in silence the last one stays.
 */
export class BigSpeaker {
    constructor() {
        this.big = null;
        this.sinceMs = null;
        this.talkedMs = new Map();
    }

    /**
     * @param {Map<string, {fromMs: number, untilMs: number}>} stretches  VoiceActivity.stretches()
     * @param {Array<string>} present  who may be big for talking, in the order of the stage
     * @returns {string|null} null = nobody has talked yet
     */
    look(stretches, present, atMs) {
        const talks = (key) => stretches.has(key) && atMs - stretches.get(key).untilMs <= SPEAKING_FOR_MS;
        const talking = present
            .filter((key) => talks(key) && stretches.get(key).untilMs - stretches.get(key).fromMs >= TALKS_FROM_MS)
            .sort((a, b) => stretches.get(a).fromMs - stretches.get(b).fromMs);
        talking.forEach((key) => this.talkedMs.set(key, atMs));

        const here = this.big !== null && present.includes(this.big);

        if (here && (talks(this.big) || atMs - this.sinceMs < STAYS_BIG_MS)) {
            return this.big;
        }

        const lastTalked = present.filter((key) => this.talkedMs.has(key)).sort((a, b) => this.talkedMs.get(b) - this.talkedMs.get(a));
        const next = talking[0] ?? (here ? this.big : lastTalked[0] ?? null);

        if (next !== this.big) {
            this.big = next;
            this.sinceMs = atMs;
        }

        return next;
    }
}

/**
 * What counts as a bad look, and what it is a sign of. A value that is not told (undefined, null) is no sign. All limits
 * are first guesses until phones are measured.
 */
export const SIGNS = {
    // The page itself hangs, or the phone is about to go out: everything at once
    stoodStillMs: { of: 'danger', bad: (ms) => ms > 500 },
    battery: { of: 'danger', bad: ({ level, charging }) => level < 0.15 && charging === false },
    // Only of pictures that are wanted: one just let go stands still as well
    lostShare: { of: 'line', bad: (share) => share > 5 },
    frozenMs: { of: 'line', bad: (ms) => ms > 2000 },
    // The big picture comes slowly: a thin line without a lost packet or a freeze. `usual` = what the same camera gave before,
    // small or big: one that sends few pictures itself (little light) is no thin line. Somebody who sits still sends as many
    bigRate: { of: 'line', bad: ({ now, usual }) => now < SLOW_BELOW && now < usual / 2 },
    poorLine: { of: 'line', bad: (poor) => poor === true },
    // The page's own pictures of the finish and the time-lapse come before everything received
    finishGapMs: { of: 'device', bad: (ms) => ms > 300 },
    timelapseMissed: { of: 'device', bad: (count) => count > 0 },
    slowedByProcessor: { of: 'device', bad: (slowed) => slowed === true },
    droppedShare: { of: 'device', bad: (share) => share > 10 },
};

// The large size is most of what comes in (900 of 1500 kbit/s): a thin line gives it back first. A tired device drops
// pictures first, each of them has to be opened.
const ORDER = {
    danger: ['paused'],
    line: ['small', 'fewer', 'alone', 'paused'],
    device: ['fewer', 'alone', 'small', 'paused'],
};

export class StepLadder {
    /**
     * @param {Array<'small'|'fewer'|'alone'|'paused'>} [taken]  the steps it starts with, in their order (after a reload)
     */
    constructor({ taken = [] } = {}) {
        this.taken = [...taken];
        this.badLooks = new Map();
        this.givenBack = new Map();
        this.quietSinceMs = null;
        this.lookedMs = null;
        this.secondMs = null;
        this.heavySeconds = 0;
        this.cleanSeconds = 0;
        this.started = false;
        this.cut = false;
        // Since the last heavy loss the large picture has not come back
        this.heavyBefore = false;
        // The last moment with a fault, or with nothing to judge
        this.faultMs = null;
    }

    /**
     * Every second.
     *
     * @param {?number} lostShare  packets lost in this second, of 100: of the voices, else of the pictures; null = nobody talks
     *   and no picture comes, nothing is lost then
     * @returns {{step: string, down: boolean, sign: string|null}|null} what changed
     */
    second(lostShare, atMs) {
        const away = this.secondMs !== null && atMs - this.secondMs > 3000;
        this.secondMs = atMs;
        this.heavySeconds = !away && lostShare > HEAVY_LOSS ? this.heavySeconds + 1 : 0;
        this.cleanSeconds = !away && (lostShare ?? 0) <= CLEAN_LOSS ? this.cleanSeconds + 1 : 0;

        if (away || this.cut || lostShare > HEAVY_LOSS) {
            this.faultMs = atMs;
        }

        if (this.cut) {
            if (this.cleanSeconds < CLEAN_SECONDS) {
                return null;
            }

            this.cut = false;
            this.quietSinceMs = atMs;

            return { step: 'cut', down: false, sign: null };
        }

        if (this.heavySeconds >= HEAVY_SECONDS && !this.taken.includes('paused')) {
            // Five small ones coming back at once broke the voices again (measured), three did not. Every further time one step less
            this.down('line', 'heavyLoss');

            if (!this.taken.includes('fewer')) {
                this.down('line', 'heavyLoss');
            }

            this.cut = true;
            this.heavyBefore = true;

            return { step: 'cut', down: true, sign: 'heavyLoss' };
        }

        if (!this.started && this.cleanSeconds >= STARTS_LARGE_AFTER_SECONDS) {
            this.started = true;

            return { step: 'start', down: false, sign: null };
        }

        return null;
    }

    /**
     * Every LOOK_EVERY_MS.
     *
     * @param {object|null} told  by the names of SIGNS; null = nothing to judge (hidden, joining, the connection is lost)
     * @param {{finishing?: boolean}} [now]  somebody in view is finishing: the large picture does not come back just then
     * @returns {{step: string, down: boolean, sign: string|null}|null} what changed
     */
    look(told, atMs, { finishing = false } = {}) {
        // Nothing to judge while every picture is let go
        const signs = this.cut ? null : told;
        const away = this.lookedMs !== null && atMs - this.lookedMs > 3 * LOOK_EVERY_MS;
        this.lookedMs = atMs;

        if (signs === null || away || this.quietSinceMs === null) {
            this.badLooks.clear();
            this.quietSinceMs = atMs;
            this.faultMs = atMs;
        }

        const seen = signs === null ? [] : Object.keys(SIGNS).filter((name) => signs[name] !== undefined && signs[name] !== null && SIGNS[name].bad(signs[name]));

        for (const of of Object.keys(ORDER)) {
            this.badLooks.set(of, seen.some((name) => SIGNS[name].of === of) ? (this.badLooks.get(of) ?? 0) + 1 : 0);
        }

        if (seen.length > 0) {
            this.quietSinceMs = atMs;
            this.faultMs = atMs;
        }

        const because = Object.keys(ORDER).find((of) => this.badLooks.get(of) >= BAD_LOOKS);

        if (because !== undefined) {
            return this.down(because, seen.find((name) => SIGNS[name].of === because));
        }

        return atMs - this.quietSinceMs >= GIVES_BACK_AFTER_MS ? this.up(atMs, finishing) : null;
    }

    down(because, sign) {
        const step = this.taken.includes('paused') ? undefined : ORDER[because].find((one) => !this.taken.includes(one));

        if (step === undefined) {
            return null;
        }

        this.taken.push(step);
        this.badLooks.clear();

        return { step, down: true, sign };
    }

    up(atMs, finishing) {
        const waits = (one) => (one === 'small' && (finishing || (this.heavyBefore && atMs - this.faultMs < LARGE_AGAIN_AFTER_HEAVY_MS)))
            || (one === 'fewer' && this.taken.includes('alone'));
        const last = this.taken.includes('paused') ? ['paused'] : [...this.taken].reverse();
        const step = last.find((one) => (this.givenBack.get(one) ?? 0) < GIVES_BACK_TIMES && !waits(one));

        if (step === undefined) {
            return null;
        }

        this.taken = this.taken.filter((one) => one !== step);
        this.givenBack.set(step, (this.givenBack.get(step) ?? 0) + 1);
        this.quietSinceMs = atMs;
        this.heavyBefore = this.heavyBefore && step !== 'small';

        return { step, down: false, sign: null };
    }

    /** The person's tap on "Show again" ends the pause, and the pause alone: a tap makes no line better */
    showAgain(atMs) {
        this.taken = this.taken.filter((one) => one !== 'paused');
        this.givenBack.delete('paused');
        this.badLooks.clear();
        this.quietSinceMs = atMs;
    }

    /** @returns {{small: number, big: 'keep'|'small', paused: boolean, cut: boolean}} */
    view() {
        const paused = this.taken.includes('paused');

        return {
            small: paused || this.cut || this.taken.includes('alone') ? 0 : (this.taken.includes('fewer') ? FEWER : Infinity),
            big: this.taken.includes('small') || !this.started ? 'small' : 'keep',
            paused,
            cut: this.cut,
        };
    }
}

const idOf = ({ why, key, since }) => `${why}|${key}|${since ?? ''}`;

export class CallPictures {
    constructor() {
        this.speaker = new BigSpeaker();
        // The puzzlers' places: a key, or null = free. Nobody moves when somebody else comes or goes
        this.places = [];
        this.seenMs = new Map();
        this.tappedAway = new Set();
        this.big = null;
    }

    /**
     * @param {object} state
     * @param {Array<{key: string, kind: 'host'|'guest'|'puzzler', camera: boolean, frame: boolean}>} state.people  whom our
     *   server lets this viewer see, in its order; one entry a person, whatever devices they have; never the viewer.
     *   `camera` = it is on, `frame` = its first picture has come
     * @param {{key: string, since: number, frame: boolean}|null} [state.screen]  a shared screen
     * @param {{key: string, since: number}|null} [state.shown]  whom the hosts show to everybody
     * @param {string|null} [state.pinned]  whom the viewer keeps big
     * @param {Map} [state.stretches]  VoiceActivity.stretches()
     * @param {{small: number, big: string, paused: boolean, cut: boolean}} state.steps  StepLadder.view()
     * @param {number} state.room  how many small pictures have room
     * @param {boolean} [state.still]  around the start: nobody changes place
     * @returns {{big: {key: string, why: string}|null, coming: string|null, small: Array<string>, receive: Map<string, 'small'|'keep'>, screen: string|null}}
     *   `coming` = will be big as soon as its first picture is there; `screen` = whose shared screen to receive
     */
    update({ people, screen = null, shown = null, pinned = null, stretches = new Map(), steps, room, still = false }, atMs) {
        const cameras = new Map(people.filter((person) => person.camera).map((person) => [person.key, person]));
        const stage = [...cameras.values()].filter((person) => person.kind !== 'puzzler').map((person) => person.key);
        this.#seat(cameras, room, still, atMs);

        const talker = this.speaker.look(stretches, stage, atMs);
        const candidates = [
            screen === null ? null : { why: 'screen', key: screen.key, since: screen.since, frame: screen.frame },
            shown === null ? null : { why: 'shown', key: shown.key, since: shown.since },
            pinned === null ? null : { why: 'pinned', key: pinned },
            talker === null ? null : { why: 'talks', key: talker },
            // Who is big now, while the next one's first picture is still on its way - never a puzzler the hosts no longer show
            this.big !== null && stage.includes(this.big.key) && this.big.why !== 'screen' ? { why: this.big.why === 'host' ? 'host' : 'talks', key: this.big.key } : null,
            ...[...cameras.values()].filter((person) => person.kind === 'host').map((person) => ({ why: 'host', key: person.key })),
        ]
            .filter((one) => one !== null && !this.tappedAway.has(idOf(one)) && (one.why === 'screen' || cameras.has(one.key)))
            .map((one) => ({ ...one, frame: one.frame ?? cameras.get(one.key).frame }));

        const before = still && this.big !== null ? candidates.find((one) => one.key === this.big.key && one.why === this.big.why) : undefined;
        const wanted = before ?? candidates[0] ?? null;
        const nothing = steps.paused || steps.cut;
        const big = nothing ? null : (wanted?.frame ? wanted : candidates.find((one) => one.frame) ?? null);
        const coming = nothing || big === wanted ? null : wanted;
        this.big = big;

        const bigPerson = big === null || big.why === 'screen' ? null : big.key;
        const atMost = nothing ? 0 : Math.min(room, steps.small);
        const fromStage = stage.filter((key) => key !== bigPerson).slice(0, atMost);
        const small = [
            ...fromStage,
            ...this.places.filter((key) => key !== null && key !== bigPerson).slice(0, atMost - fromStage.length).filter((key) => cameras.has(key)),
        ];

        const receive = new Map(small.map((key) => [key, 'small']));

        for (const one of [coming, big]) {
            if (one !== null && one.why !== 'screen') {
                receive.set(one.key, steps.big);
            }
        }

        return {
            big: big === null ? null : { key: big.key, why: big.why },
            coming: coming?.key ?? null,
            small,
            receive,
            screen: [big, coming].find((one) => one?.why === 'screen')?.key ?? null,
        };
    }

    /** The viewer taps the big one away: only a shared screen or whom the hosts show - until they show it anew */
    tapAway() {
        if (this.big !== null && ['screen', 'shown'].includes(this.big.why)) {
            this.tappedAway.add(idOf(this.big));
            this.big = null;
        }
    }

    #seat(cameras, room, still, atMs) {
        const puzzlers = [...cameras.values()].filter((person) => person.kind === 'puzzler').map((person) => person.key);
        puzzlers.forEach((key) => this.seenMs.set(key, atMs));
        this.places = this.places
            // A puzzler who became the guest stands with the hosts now
            .filter((key) => (cameras.get(key)?.kind ?? 'puzzler') === 'puzzler')
            .map((key) => (key !== null && atMs - this.seenMs.get(key) <= PLACE_KEPT_MS ? key : null));

        if (still) {
            return;
        }

        while (this.places.length < room) {
            this.places.push(null);
        }

        const waiting = puzzlers.filter((key) => !this.places.includes(key));
        this.places = this.places.map((key) => key ?? waiting.shift() ?? null);
    }
}
