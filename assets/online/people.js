/**
 * Who is who in an online event, as our server tells THIS viewer (docs/features/online-competitions/venue-parts.md §0,
 * §1; src/Services/OnlineRounds/OnlinePeople.php): `{people: [{id, name, country, avatar, video}], hosts: [{video, name}]}` -
 * `compete_api_people` for a participant, `online_live_people` for a host, `online_watch_people` for the public watch
 * page. The video rooms carry numbers only (`video`); live_session.js puts a person to every camera and voice from here,
 * so no page cares who carries the video.
 *
 * Read when somebody needs it (the first onChange()), then again
 * - when somebody appears whom it does not know (missed()): soon when this page would show or play them now, else within
 *   10-15 s, one read for everybody who came meanwhile - 150 people arriving must not make 150 pages read 150 times. Who it
 *   still does not know after UNKNOWN_TRIES reads is somebody the viewer blocked, or nobody of this event;
 * - on the server's signal `{type: 'online.people', roundId}` (changed()): a name, a block, a private profile;
 * - every NET_MS, for a signal that got lost.
 * Never more often than once per MIN_BETWEEN_READS_MS, spread over SPREAD_MS so that a hall does not ask at one moment. A
 * read that fails (a struggling server, a 429, an expired login) keeps the last answer and is tried again after 3 s,
 * doubling to a minute, never before the server's Retry-After - whoever asks for it meanwhile. An answer ends it.
 *
 * No DOM at import; the reading, the clock and the timers are injected - tests/online-people-harness.mjs.
 */

import { retryAfterMs } from '../official_results_api.js';

export const PEOPLE_MESSAGE = 'online.people';

export const MIN_BETWEEN_READS_MS = 3000;
export const SPREAD_MS = 2000;
export const UNKNOWN_SPREAD_MS = 700;
export const NET_MS = 60_000;
export const UNKNOWN_TRIES = 3;
// Somebody the page would not show or play yet
export const UNSEEN_DELAY_MS = 10_000;
export const UNSEEN_SPREAD_MS = 5000;
export const RETRY_MAX_MS = 60_000;
// Up to this share of a retry's wait on top, so that the pages a server refused together do not come back together
export const RETRY_SPREAD = 0.5;
// A longer Retry-After is a mistake, not a wish
const RETRY_AFTER_MAX_MS = 10 * 60_000;

const REQUEST_TIMEOUT_MS = 10_000;

/**
 * What a directory's load() answers instead of the people
 *
 * @param {number|null} retryAfterMs  the server's Retry-After
 */
export const noAnswer = (retryAfterMs = null) => ({ retryAfterMs });

// A participant's second LiveKit connection is the same person
const withoutDevice = (identity) => String(identity).toLowerCase().replace(/:screen$/, '');

/**
 * A host's or a spectator's page reads its address with this (a participant's page: compete_api.js people()). A redirect -
 * the sign-in page - is no answer.
 */
export async function readPeople(url, { fetch: request = (...args) => globalThis.fetch(...args), timeoutMs = REQUEST_TIMEOUT_MS } = {}) {
    const response = await request(url, {
        cache: 'no-store',
        credentials: 'same-origin',
        headers: { Accept: 'application/json' },
        redirect: 'manual',
        signal: globalThis.AbortSignal?.timeout?.(timeoutMs),
    });

    return response.ok ? response.json() : noAnswer(retryAfterMs(response.headers?.get?.('Retry-After') ?? null));
}

export class PeopleDirectory {
    /**
     * @param {object} options
     * @param {function(): Promise<object|null>} options.load  the answer; noAnswer(), null or a rejection when there is none
     */
    constructor({
        load,
        now = () => Date.now(),
        random = Math.random,
        timers = { set: (task, ms) => setTimeout(task, ms), clear: (timer) => clearTimeout(timer) },
    }) {
        this.load = load;
        this.now = now;
        this.random = random;
        this.timers = timers;

        this.people = new Map();
        this.byId = new Map();
        this.hosts = new Map();
        this.listeners = new Set();
        // Who was looked for and not found: identity → {reads since, soon}
        this.unknown = new Map();
        this.answer = null;
        this.timer = null;
        this.dueAt = null;
        this.startedAt = null;
        // Reads that failed in a row, and when the next one may start
        this.failures = 0;
        this.notBefore = 0;
        this.reading = false;
        this.askedWhileReading = false;
    }

    /**
     * {id, name, country, avatar, video} of a participant's video id - null: not (or not any more) for this viewer
     */
    person(identity) {
        return this.people.get(withoutDevice(identity)) ?? null;
    }

    personById(id) {
        return this.byId.get(String(id).toLowerCase()) ?? null;
    }

    /**
     * {video, name} of a host's video id - the name null when it is not to be shown
     */
    host(identity) {
        return this.hosts.get(withoutDevice(identity)) ?? null;
    }

    /**
     * Called after every answer that says something else than the last one. Reads for as long as somebody listens.
     *
     * @returns {function(): void} off
     */
    onChange(fn) {
        this.listeners.add(fn);
        this.ask(0);

        return () => {
            this.listeners.delete(fn);

            if (this.listeners.size === 0) {
                this.timers.clear(this.timer);
                this.timer = null;
                this.dueAt = null;
            }
        };
    }

    /**
     * Somebody appeared whom the directory does not know
     *
     * @param {{soon?: boolean}} [options]  soon: the page would show or play them now
     */
    missed(identity, { soon = true } = {}) {
        const key = withoutDevice(identity);
        const reads = this.unknown.get(key)?.reads ?? 0;
        this.unknown.set(key, { reads, soon });

        if (reads < UNKNOWN_TRIES) {
            this.askForUnknown(soon);
        }
    }

    askForUnknown(soon) {
        if (this.answer === null) {
            this.ask(0);
        } else {
            this.ask(soon ? this.random() * UNKNOWN_SPREAD_MS : UNSEEN_DELAY_MS + this.random() * UNSEEN_SPREAD_MS);
        }
    }

    /**
     * The server says somebody changed
     */
    changed() {
        if (this.reading) {
            // What is being read may be from before the change
            this.askedWhileReading = true;
        }

        this.ask(this.random() * SPREAD_MS);
    }

    ask(delayMs) {
        if (this.listeners.size === 0) {
            return;
        }

        const earliest = Math.max(this.notBefore, this.startedAt === null ? 0 : this.startedAt + MIN_BETWEEN_READS_MS);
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
        if (this.reading) {
            this.askedWhileReading = true;

            return;
        }

        this.reading = true;
        this.askedWhileReading = false;
        this.startedAt = this.now();
        let answer = null;

        try {
            answer = await this.load();
        } catch (e) {
            // Kept as it is, tried again below
        }

        this.reading = false;
        const usable = answer !== null && typeof answer === 'object' && Array.isArray(answer.people);

        if (usable) {
            this.failures = 0;
            this.notBefore = 0;
            this.take(answer);
        } else {
            this.backOff(answer?.retryAfterMs);
        }

        // Somebody asked for meanwhile may be in this answer - what is still open is asked for below
        this.timers.clear(this.timer);
        this.timer = null;
        this.dueAt = null;
        const open = [...this.unknown.values()].filter(({ reads }) => reads < UNKNOWN_TRIES);

        if (!usable || this.askedWhileReading || open.some(({ soon }) => soon)) {
            this.ask(0);
        } else if (open.length > 0) {
            this.askForUnknown(false);
        } else {
            this.ask(NET_MS);
        }
    }

    backOff(retryAfter) {
        this.failures += 1;
        const wait = Math.min(RETRY_MAX_MS, MIN_BETWEEN_READS_MS * 2 ** (this.failures - 1)) * (1 + this.random() * RETRY_SPREAD);
        const asked = Number.isFinite(retryAfter) ? Math.min(RETRY_AFTER_MAX_MS, retryAfter) + this.random() * SPREAD_MS : 0;
        this.notBefore = this.now() + Math.max(wait, asked);
    }

    take({ people, hosts }) {
        const answer = JSON.stringify([people, hosts]);
        const changed = answer !== this.answer;
        this.answer = answer;

        if (changed) {
            const valid = people.filter((person) => typeof person?.id === 'string' && typeof person.name === 'string');
            this.people = new Map(valid.filter(({ video }) => typeof video === 'string').map((person) => [person.video.toLowerCase(), person]));
            this.byId = new Map(valid.map((person) => [person.id.toLowerCase(), person]));
            this.hosts = new Map((Array.isArray(hosts) ? hosts : [])
                .filter((host) => typeof host?.video === 'string')
                .map((host) => [host.video.toLowerCase(), host]));
        }

        for (const [key, { reads, soon }] of this.unknown) {
            if (this.people.has(key) || this.hosts.has(key)) {
                this.unknown.delete(key);
            } else {
                this.unknown.set(key, { reads: reads + 1, soon });
            }
        }

        if (changed) {
            [...this.listeners].forEach((listener) => listener());
        }
    }
}
