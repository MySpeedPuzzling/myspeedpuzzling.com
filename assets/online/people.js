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
 *   still does not know after UNKNOWN_TRIES reads is somebody the viewer blocked, or nobody of this event. A participant
 *   known by id only - a row of the live board, who has no video (missedId()) - is asked for the same way, within 10-15 s;
 * - on the server's signal `{type: 'online.people', roundId}` (changed()): a name, a block, a private profile, a round's
 *   "Participants see each other" - whoever it gave up on is asked for again;
 * - every NET_MS, for a signal that got lost (sooner without a live stream, below).
 * Never more often than once per MIN_BETWEEN_READS_MS, spread over SPREAD_MS so that a hall does not ask at one moment. A
 * read that fails (a struggling server, a 429, an expired login, no answer within REQUEST_TIMEOUT_MS here - 15 s through
 * compete_api.js on a participant's page) keeps the last
 * answer and is tried again after 3 s, 6, 12, 24 and then every 30 s, each ±20 %, never before the server's Retry-After -
 * whoever asks for it meanwhile. An answer ends it.
 *
 * state(): `loading` (no answer yet), `failing` (the last read failed - the answer before is kept), `ready`; the listeners
 * hear a change of it too, so a page can say "Names are loading" instead of "0 other participants".
 *
 * **The strip of "other participants" fails closed** (onStrip(), as the lounge does): when the answer must be read again -
 * changed(): the signal, another round's clock, the page back; the moment the answer names (`stripChangesAtMs`: a start
 * comes near); a read under way or failing - and no good one came for STALE_ANSWER_MS, only whom the answer marks
 * `stripStays` (the own team, whoever solves the link's own round) stays on it: anybody else may be solving another round
 * by now. The next good answer brings them back; a quiet page keeps its strip. Names and voices keep the last answer.
 * **Without a live stream** (`stream`, a participant's page; silent for CAMERAS_SILENCE_MS is gone too) nothing tells of a start: while somebody who may leave it
 * is on the strip, the answer is read again every CAMERAS_WITHOUT_STREAM_MS and trusted STALE_WITHOUT_STREAM_MS at most.
 * **A camera that came back** (camerasBack(), compete_video_runtime.js vouches()): the same person's camera may show
 * something else now - not on the strip until an answer read since then (vouchesForCamera()), except `stripStays`.
 * **Who is shown while people puzzle** (isShownWhilePuzzling()) goes with an old answer altogether, `stripStays` or not.
 * **A page that was away** (away(): hidden, asleep, offline, its stream lost) for more than AWAY_MS does not trust what it
 * holds at all: the strip is down to `stripStays` at once, until an answer read since then.
 *
 * No DOM at import; the reading, the clock and the timers are injected - tests/online-people-harness.mjs.
 */

import { retryAfterMs } from '../official_results_api.js';
import { ConfirmingReads } from './confirming_reads.js';
import { withoutDevice } from './host_voices.js';
import { awayGap, CAMERAS_WITHOUT_STREAM_MS, CAMERAS_WITHOUT_STREAM_SPREAD_MS, readDelayFor, trustedUntilMs } from './paced_reader.js';

export const PEOPLE_MESSAGE = 'online.people';
// The lounge's signal (LoungeSignal) - with `clock: true` after a round's clock moved: who is on the strip may have changed
export const VENUE_MESSAGE = 'online.venue';

export const MIN_BETWEEN_READS_MS = 3000;
export const SPREAD_MS = 2000;
export const UNKNOWN_SPREAD_MS = 700;
export const NET_MS = 60_000;
export const UNKNOWN_TRIES = 3;
// A voice nobody is named for has to be closed this long before its next opening gets fresh tries: one that goes on and off
// all the time must not keep the whole hall reading
export const VOICE_CLOSED_MS = 15_000;
// The same look at the room lists a person's other device without a voice: not a closed voice
const SAME_LOOK_MS = 100;
// Somebody the page would not show or play yet
export const UNSEEN_DELAY_MS = 10_000;
export const UNSEEN_SPREAD_MS = 5000;
export const RETRY_MAX_MS = 30_000;
// This share of a retry's wait more or less, so that the pages a server refused together do not come back together
export const RETRY_SPREAD = 0.2;
// A longer Retry-After is a mistake, not a wish
const RETRY_AFTER_MAX_MS = 10 * 60_000;

const REQUEST_TIMEOUT_MS = 10_000;

// How old the rows behind an answer may be when it is read (OnlinePeopleDirectory::TTL_SECONDS) - an answer says it
// (`ageMs`) - and how long after a camera came back the read that confirms it starts: the server's own work counts too
export const PEOPLE_AGE_MAX_MS = 3000;
export const CONFIRM_AFTER_MS = PEOPLE_AGE_MAX_MS + 500;

/**
 * What a directory's load() answers instead of the people
 *
 * @param {number|null} retryAfterMs  the server's Retry-After
 */
export const noAnswer = (retryAfterMs = null) => ({ retryAfterMs });

/** A flag of a two-letter country code (regional indicators) - nothing for anything else */
export function flagOf(country) {
    if (typeof country !== 'string' || !/^[a-z]{2}$/i.test(country)) {
        return '';
    }

    return [...country.toUpperCase()].map((letter) => String.fromCodePoint(0x1F1E6 + letter.charCodeAt(0) - 65)).join('');
}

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
        // The server's time (clock_sync.js), for `stripChangesAtMs`
        serverNow = now,
        // Whether the server's signals arrive (official_results_events.js facts()) - a page without a stream of its own says
        // nothing (hosts, the watch page)
        stream = () => ({ live: true }),
        random = Math.random,
        timers = { set: (task, ms) => setTimeout(task, ms), clear: (timer) => clearTimeout(timer) },
    }) {
        this.load = load;
        this.now = now;
        this.serverNow = serverNow;
        this.stream = stream;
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
        this.failing = false;
        this.wasFailing = false;
        // The participant the answer is for (a personal link's), null for a host or the watch page
        this.self = null;
        // The round until whose end nobody but the hosts sees this person's own camera (solved in advance) - null: no such round
        this.cameraHostsOnly = null;
        // The round is without the box picture and not over: nobody's table is shown yet - the page says why
        this.camerasAfterRound = false;
        // A round that shows cameras while people puzzle: this person (or their pair or team) answered whether they are seen
        // then, and whether they are - null: no such round, or not read yet (calls_consent.js)
        this.callsAnswered = null;
        this.callsShown = null;
        // Since when a newer answer is wanted (null: the one held is current), when one was asked for during the read under
        // way, the timer that tells the listeners that it is too old for the strip, and whether they were told
        this.wantedSinceMs = null;
        this.wantedAgainAtMs = null;
        this.lastWantedAtMs = null;
        // The cameras that came back and wait for an answer read since (camerasBack())
        this.camerasWaiting = [];
        this.confirming = new ConfirmingReads({ now, answerAgeMs: CONFIRM_AFTER_MS });
        this.confirmTimer = null;
        this.ageTimer = null;
        this.toldOld = false;
        // The read at the answer's `stripChangesAtMs`
        this.changeTimer = null;
        // When the answer held was read
        this.currentAsOfMs = null;
        // ... and as of when what it says is true: a camera that came back since is not the one it means
        this.camerasAsOfMs = null;
        // The page was away and has no answer from after it (paced_reader.js awayGap())
        this.awayFor = null;
        this.streamTimer = null;
    }

    /**
     * May the strip of "other participants" show this person now (above)?
     */
    onStrip(person) {
        return person.strip === true && (person.stripStays === true || !this.isOld());
    }

    /**
     * May this person's camera be shown while the viewer puzzles (the answer's `whilePuzzling`, call-while-puzzling.md "Who is
     * shown")? In doubt nobody: unlike on the strip, an answer too old to trust keeps not even the own team - whoever was
     * marked may have taken their yes back since
     */
    isShownWhilePuzzling(person) {
        return person.whilePuzzling === true && !this.isOld();
    }

    isOld() {
        return this.now() >= this.trustedUntil();
    }

    trustedUntil() {
        return trustedUntilMs({ wantedSinceMs: this.wantedSinceMs, readAtMs: this.currentAsOfMs, stream: this.stream(), away: this.awayFor });
    }

    /**
     * Does the answer speak for a camera that came back at `sinceMs`? Only for the strip - whoever is not on it, or stays on
     * it anyway, is not asked about
     */
    vouchesForCamera(identity, sinceMs) {
        const person = this.person(identity);

        return person === null || person.strip !== true || person.stripStays === true
            || (this.camerasAsOfMs !== null && this.camerasAsOfMs >= sinceMs);
    }

    /**
     * Which connection is this person's camera, when it is their lounge camera and the viewer may see it (`cameraConnection`):
     * null = the server does not know yet, undefined = no lounge camera - the latest of theirs to join
     */
    cameraConnectionOf(identity) {
        return this.person(identity)?.cameraConnection;
    }

    /**
     * The cameras that came back and wait (vouchesForCamera()), all of them every time: one read for them, spread - not
     * without end for one that keeps going and coming (confirming_reads.js)
     *
     * @param {Array<{identity: string, sinceMs: number, own?: boolean, unnamed?: boolean}>} waiting
     */
    camerasBack(waiting) {
        this.timers.clear(this.confirmTimer);
        this.confirmTimer = null;
        this.camerasWaiting = waiting.filter(({ sinceMs, unnamed }) => unnamed === true || this.camerasAsOfMs === null || this.camerasAsOfMs < sinceMs);
        const { due, nextAtMs } = this.confirming.ask(this.camerasWaiting, Math.max(this.lastWantedAtMs ?? -Infinity, this.startedAt ?? -Infinity));

        if (nextAtMs !== null) {
            this.confirmTimer = this.timers.set(() => this.camerasBack(this.camerasWaiting), nextAtMs - this.now());
        }

        if (!due) {
            return;
        }

        if (this.reading) {
            this.askedWhileReading = true;
        }

        this.want();
        this.ask(this.random() * SPREAD_MS);
    }

    someMayLeaveTheStrip() {
        return [...this.byId.values()].some((person) => person.whilePuzzling === true || (person.strip === true && person.stripStays !== true));
    }

    /**
     * A look at the stream every CAMERAS_WITHOUT_STREAM_MS (+ a spread, from the start of the last read - `goneMs`): live =
     * the answer is current, not live (silent for CAMERAS_SILENCE_MS too) = read again (the end of that read looks on)
     */
    watchStream(goneMs = 0) {
        this.timers.clear(this.streamTimer);
        this.streamTimer = null;

        if (this.listeners.size === 0) {
            return;
        }

        const every = CAMERAS_WITHOUT_STREAM_MS + this.random() * CAMERAS_WITHOUT_STREAM_SPREAD_MS;
        this.streamTimer = this.timers.set(() => {
            this.streamTimer = null;

            if (!this.stream().live && this.someMayLeaveTheStrip()) {
                this.watchAge();
                this.ask(0);

                return;
            }

            this.watchStream();
        }, Math.max(0, every - goneMs));
    }

    want() {
        const at = this.now();
        this.wantedSinceMs ??= at;
        this.lastWantedAtMs = at;

        if (this.reading) {
            this.wantedAgainAtMs = at;
        }

        this.watchAge();
    }

    watchAge() {
        const until = this.trustedUntil();

        if (this.listeners.size === 0 || until === Infinity || this.toldOld) {
            return;
        }

        this.timers.clear(this.ageTimer);
        this.ageTimer = this.timers.set(() => {
            this.ageTimer = null;

            if (!this.isOld()) {
                this.watchAge();

                return;
            }

            this.tellOld();

            // The stream went silent just now: nothing else would ask before the next look at it
            if (this.wantedSinceMs === null && this.someMayLeaveTheStrip()) {
                this.ask(0);
            }
        }, Math.max(0, until - this.now()));
    }

    tellOld() {
        this.toldOld = true;

        if (this.someMayLeaveTheStrip()) {
            [...this.listeners].forEach((listener) => listener());
        }
    }

    forgetAge() {
        this.timers.clear(this.ageTimer);
        this.ageTimer = null;
        this.toldOld = false;
    }

    /**
     * Who may be on the strip changes by the clock alone then (OnlinePeople: a start comes near) - nothing signals it
     */
    armChangeRead(atMs) {
        this.timers.clear(this.changeTimer);
        this.changeTimer = null;
        const delay = this.listeners.size === 0 ? null : readDelayFor(atMs, this.serverNow());

        if (delay !== null) {
            this.changeTimer = this.timers.set(() => {
                this.changeTimer = null;
                this.changed();
            }, delay);
        }
    }

    /**
     * @returns {'loading'|'failing'|'ready'}
     */
    state() {
        if (this.answer === null) {
            return 'loading';
        }

        return this.failing ? 'failing' : 'ready';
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

        if (this.streamTimer === null) {
            this.watchStream();
        }

        // A second listener of a directory that already reads on its own asks nothing more
        if (this.answer === null || (this.timer === null && !this.reading)) {
            // Nobody listened meanwhile: the answer held is from before
            this.want();
            this.ask(0);
        }

        return () => {
            this.listeners.delete(fn);

            if (this.listeners.size === 0) {
                this.timers.clear(this.timer);
                this.timer = null;
                this.dueAt = null;
                this.forgetAge();
                this.camerasBack([]);
                this.armChangeRead(null);
                this.watchStream();
            }
        };
    }

    /**
     * Somebody appeared whom the directory does not know
     *
     * Somebody given up on who now matters more - a camera nobody showed that is shown, and above all a microphone: a
     * voice opened in the lounge, whom the server names only from that moment - gets fresh tries, once per step up;
     * otherwise their name and sound waited for the NET_MS read (venue-parts.md §4: a phone subscribed a minute late). A
     * voice closed for VOICE_CLOSED_MS counts as a new one when it opens again
     *
     * @param {{soon?: boolean, voice?: boolean}} [options]  soon: the page would show or play them now; voice: their
     *                                                        microphone is listed (the server's voices)
     */
    missed(identity, { soon = true, voice = false } = {}) {
        const key = withoutDevice(identity);
        const known = this.unknown.get(key);
        const level = voice ? 2 : (soon ? 1 : 0);
        const now = this.now();
        const steppedUp = known !== undefined && level > (known.level ?? 0);
        const openedAgain = voice && (known?.voiceClosedAt ?? null) !== null && now - known.voiceClosedAt >= VOICE_CLOSED_MS;
        const reads = steppedUp || openedAgain ? 0 : (known?.reads ?? 0);
        const voiceAt = voice ? now : (known?.voiceAt ?? null);
        const voiceClosedAt = voice ? null : (known?.voiceClosedAt ?? (voiceAt !== null && now - voiceAt >= SAME_LOOK_MS ? now : null));
        this.unknown.set(key, { reads, soon, level: Math.max(level, known?.level ?? 0), voiceAt, voiceClosedAt });

        if (reads < UNKNOWN_TRIES) {
            this.askForUnknown(soon);
        }
    }

    /**
     * Somebody known by their participant id only (the live board's rows, board_panel.js) whom the directory does not know:
     * asked for within UNSEEN_DELAY_MS + UNSEEN_SPREAD_MS, at most UNKNOWN_TRIES reads - a person the viewer blocked stops
     * asking then (until changed())
     */
    missedId(id) {
        if (typeof id !== 'string' || id === '' || this.personById(id) !== null) {
            return;
        }

        const key = `id:${id.toLowerCase()}`;
        const reads = this.unknown.get(key)?.reads ?? 0;
        this.unknown.set(key, { reads, soon: false });

        if (reads < UNKNOWN_TRIES) {
            this.askForUnknown(false);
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
        // Who this viewer may meet may have changed (a block, "Participants see each other"): whoever it gave up on is
        // asked for again. A newcomer needs no such reset - their read answers for everybody still unknown
        for (const [key, entry] of this.unknown) {
            this.unknown.set(key, { ...entry, reads: 0 });
        }

        if (this.reading) {
            // What is being read may be from before the change
            this.askedWhileReading = true;
        }

        this.want();
        this.ask(this.random() * SPREAD_MS);
    }

    /**
     * The page is back, it may have heard nothing since `sinceMs` (null: unknown, only read again): what it holds is not
     * trusted as before - after AWAY_MS not at all, the listeners hear it at once. `atOnce`: read without the spread (only
     * this page is back)
     */
    away(sinceMs = null, { atOnce = false } = {}) {
        if (sinceMs !== null) {
            this.awayFor = awayGap(this.awayFor, sinceMs, this.now());
        }

        this.changed();

        if (atOnce) {
            this.ask(0);
        }

        if (this.listeners.size > 0 && this.answer !== null && !this.toldOld && this.isOld()) {
            this.timers.clear(this.ageTimer);
            this.ageTimer = null;
            this.tellOld();
        }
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
        // A read that hangs counts like one that fails
        this.wantedAgainAtMs = null;
        this.wantedSinceMs ??= this.startedAt;
        this.watchAge();
        let answer = null;

        try {
            answer = await this.load();
        } catch (e) {
            // Kept as it is, tried again below
        }

        this.reading = false;
        const usable = answer !== null && typeof answer === 'object' && Array.isArray(answer.people);
        const stateBefore = this.state();

        if (usable) {
            this.failures = 0;
            this.notBefore = 0;
            this.failing = false;
            // Asked for again after this read began: a newer one is still wanted
            this.wantedSinceMs = this.wantedAgainAtMs;
            this.currentAsOfMs = this.startedAt;
            this.camerasAsOfMs = this.startedAt - (Number.isFinite(answer.ageMs) && answer.ageMs >= 0 ? answer.ageMs : PEOPLE_AGE_MAX_MS);

            if (this.awayFor !== null && this.startedAt >= this.awayFor.atMs) {
                this.awayFor = null;
            }

            // Said again although nothing else changed: the strip is whole again
            const wasOld = this.toldOld || this.camerasWaiting.some(({ sinceMs }) => sinceMs <= this.camerasAsOfMs);
            this.camerasWaiting = this.camerasWaiting.filter(({ sinceMs, unnamed }) => unnamed === true || sinceMs > this.camerasAsOfMs);

            this.forgetAge();
            this.take(answer, wasOld);
            this.watchAge();
            this.armChangeRead(answer.stripChangesAtMs);
        } else {
            this.failing = true;
            this.wasFailing = true;
            this.backOff(answer?.retryAfterMs);

            if (this.state() !== stateBefore) {
                [...this.listeners].forEach((listener) => listener());
            }
        }

        this.watchStream(this.now() - this.startedAt);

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
        const wait = Math.min(RETRY_MAX_MS, MIN_BETWEEN_READS_MS * 2 ** (this.failures - 1)) * (1 - RETRY_SPREAD + this.random() * 2 * RETRY_SPREAD);
        const asked = Number.isFinite(retryAfter) ? Math.min(RETRY_AFTER_MAX_MS, retryAfter) + this.random() * SPREAD_MS : 0;
        this.notBefore = this.now() + Math.max(wait, asked);
    }

    take({ people, hosts, self = null, cameraHostsOnly = null, camerasAfterRound = false, callsAnswered = null, callsShown = null }, wasOld = false) {
        const answer = JSON.stringify([people, hosts, self, cameraHostsOnly, camerasAfterRound, callsAnswered, callsShown]);
        // Back after failing reads: the page may say the names again, the strip is whole again
        const changed = answer !== this.answer || this.wasFailing === true || wasOld;
        this.wasFailing = false;
        this.answer = answer;
        this.self = typeof self === 'string' ? self.toLowerCase() : null;
        this.cameraHostsOnly = typeof cameraHostsOnly === 'string' && cameraHostsOnly !== '' ? cameraHostsOnly : null;
        this.camerasAfterRound = camerasAfterRound === true;
        this.callsAnswered = typeof callsAnswered === 'boolean' ? callsAnswered : null;
        this.callsShown = typeof callsShown === 'boolean' ? callsShown : null;

        if (changed) {
            const valid = people.filter((person) => typeof person?.id === 'string' && typeof person.name === 'string');
            this.people = new Map(valid.filter(({ video }) => typeof video === 'string').map((person) => [person.video.toLowerCase(), person]));
            this.byId = new Map(valid.map((person) => [person.id.toLowerCase(), person]));
            this.hosts = new Map((Array.isArray(hosts) ? hosts : [])
                .filter((host) => typeof host?.video === 'string')
                .map((host) => [host.video.toLowerCase(), host]));
        }

        for (const [key, entry] of this.unknown) {
            if (this.people.has(key) || this.hosts.has(key) || (key.startsWith('id:') && this.byId.has(key.slice(3)))) {
                this.unknown.delete(key);
            } else {
                this.unknown.set(key, { ...entry, reads: entry.reads + 1 });
            }
        }

        if (changed) {
            [...this.listeners].forEach((listener) => listener());
        }
    }
}
