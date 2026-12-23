/**
 * What a phone shows for a round, from the round's clock and the server's time (docs/features/online-competitions/
 * README.md §5.1, §5.3, §5.5) - the participant page and the organiser's control room alike. Pure: a state in, a
 * screen out.
 *
 * The round's clock is a few timestamps - `startedAtMs` (a start in the future is the countdown), `stoppedAtMs` (the
 * organiser ended the round) and the time limit - so with the server's time (clock_sync.js) everything is arithmetic:
 * - no start → `waiting`; a start more than COUNTDOWN_MS away → `scheduled` ("Starts in 2:13:05"); the last 10 s →
 *   `countdown`; from the start → `running`; stopped, or the time limit reached → `ended`, the time frozen at that
 *   moment. A late joiner simply lands on `running` at the right time - it counts from the official start for everyone.
 * - States come from several places - the state fetch, the round's Mercure push, a fetch after a heartbeat's hint - and
 *   the newest one wins by `asOfMs` (when the server read the round), so a slow fetch can never undo a newer push: a
 *   cancelled countdown never comes back.
 *
 * A state is the participant state of implementation-plan.md §3.1 (`{asOfMs, round: {…}, …}`) or a round clock alone
 * (the round stopwatch payload `{status, startedAtMs, stoppedAtMs, minutesLimit, asOfMs, stateHash, …}` - the ATOM
 * `startedAt` / `stoppedAt` of older payloads are read too). A message with a `type` on the round's topic is never a
 * clock (the online timing settings' `online.settings` - needsStateFetch()). Pinned by tests/online-round-state-harness.mjs.
 */

export const COUNTDOWN_MS = 10000;
// The page fetches the state this long before the start and this long after the start / the end (README §5.3: a
// missed cancel or a missed "End now" is caught right there)
export const CHECK_BEFORE_START_MS = 2000;
export const CHECK_AFTER_MS = 1000;
// The push after an organiser saved the round's online timing settings (OnlineRoundSettingsLiveUpdates)
export const SETTINGS_MESSAGE = 'online.settings';
// The reveal push (OnlineRoundPuzzleLiveUpdates): what of the round's puzzles is visible changed - no puzzle in it, the
// page fetches its state (join-link.md §3.5, the puzzle at GO)
export const PUZZLE_MESSAGE = 'online.puzzle';
// Somebody of the round was invited to the studio (StudioLiveUpdates::HINT_TYPE) - it names nobody, the heartbeat's answer
// says whether it is this participant (venue.md §2.6)
export const STUDIO_MESSAGE = 'online.studio';

// The fields of a round clock - what a push carries and replaces. A push's `status` is the stopwatch's own vocabulary
// (null / 'scheduled' / 'running' / 'stopped'): it is kept as `stopwatchStatus` and never written over the state's
// `status` (RoundClock's waiting / scheduled / running / ended, as of the last full state). Nothing reads `status` to
// decide a screen - deriveView() goes by the moments.
const CLOCK_FIELDS = ['startedAtMs', 'stoppedAtMs', 'startedAt', 'stoppedAt', 'minutesLimit', 'endsAtMs', 'stateHash', 'stopwatchStatus'];

/**
 * @typedef {object} RoundView
 * @property {'waiting'|'scheduled'|'countdown'|'running'|'ended'} screen
 * @property {number|null} countdownMs   until the start (> 0 while scheduled / counting down), 0 once started, null
 *                                       without a start
 * @property {number} elapsedMs          0 before the start, frozen at the end
 * @property {number|null} remainingMs   until the time limit (the whole limit before the start, 0 once ended), null
 *                                       without a limit
 * @property {number|null} startedAtMs
 * @property {number|null} endsAtMs      start + limit
 * @property {number|null} endedAtMs     the stop, or the limit - whichever came first
 * @property {'stop'|'limit'|null} endedBy
 * @property {number|null} limitMs
 * In a round with extra time (docs/features/online-competitions/extra-time.md - the state's `round.extraEndsAtMs`) the
 * view keeps `ended` at the limit, as the server does, and adds - only then, every other view keeps its keys:
 * @property {number} [extraEndsAtMs]    when the extra time ends (a host's stop inside it ends it there)
 * @property {boolean} [inExtraTime]     past the limit, before that end: whoever is not done may keep going
 * @property {number} [extraLeftMs]      until that end (0 once over)
 * @property {number} [totalMs]          the time since the start, still running in the extra time (frozen at its end)
 */

function finiteOrNull(value) {
    return typeof value === 'number' && Number.isFinite(value) ? value : null;
}

function epochMs(milliseconds, atom) {
    const value = finiteOrNull(milliseconds);

    if (value !== null) {
        return value;
    }

    if (typeof atom === 'string' && atom !== '') {
        const parsed = Date.parse(atom);

        return Number.isNaN(parsed) ? null : parsed;
    }

    return null;
}

/**
 * The round of a state: `state.round` of a participant state (null when it has none), else the state itself.
 */
function roundOf(state) {
    if (state === null || typeof state !== 'object') {
        return null;
    }

    if (Object.prototype.hasOwnProperty.call(state, 'round')) {
        return state.round !== null && typeof state.round === 'object' ? state.round : null;
    }

    return state;
}

/**
 * The round clock of a state in milliseconds - null without a round.
 *
 * @returns {{roundId: string|null, startedAtMs: number|null, stoppedAtMs: number|null, limitMs: number|null, endsAtMs: number|null}|null}
 */
export function readClock(state) {
    const round = roundOf(state);

    if (round === null) {
        return null;
    }

    const startedAtMs = epochMs(round.startedAtMs, round.startedAt);
    const stoppedAtMs = epochMs(round.stoppedAtMs, round.stoppedAt);
    const minutes = finiteOrNull(round.minutesLimit);
    const limitMs = minutes !== null && minutes > 0 ? minutes * 60000 : null;
    let endsAtMs = null;

    if (startedAtMs !== null && limitMs !== null) {
        endsAtMs = startedAtMs + limitMs;
    } else if (startedAtMs !== null) {
        endsAtMs = finiteOrNull(round.endsAtMs);
    }

    const clock = {
        roundId: typeof round.id === 'string' ? round.id : (typeof round.roundId === 'string' ? round.roundId : null),
        startedAtMs,
        // A stop without a start means nothing
        stoppedAtMs: startedAtMs === null ? null : stoppedAtMs,
        limitMs,
        endsAtMs,
    };
    // The state's own (RoundClock), else its settings' minutes - a phone whose fetches failed since the start still knows it
    const extraMinutes = finiteOrNull(round.settings?.extraMinutes);
    const extraEndsAtMs = extraEndOf(
        finiteOrNull(round.extraEndsAtMs) ?? (endsAtMs !== null && extraMinutes !== null && extraMinutes > 0 ? endsAtMs + extraMinutes * 60000 : null),
        endsAtMs,
        clock.stoppedAtMs,
    );

    // Only in a round with extra time - every other clock keeps its keys
    if (extraEndsAtMs !== null) {
        clock.extraEndsAtMs = extraEndsAtMs;
    }

    return clock;
}

/**
 * The end of the extra time (RoundClock::$extraEndsAtMs) as the clock stands now: none without the limit, none after a
 * stop before the limit ("End now" ends the round as without extra time), a stop inside the extra time ends it there - so
 * a push of the clock (which carries no extra time) is right before the state that follows it
 */
function extraEndOf(extraEndsAtMs, endsAtMs, stoppedAtMs) {
    if (extraEndsAtMs === null || endsAtMs === null || extraEndsAtMs <= endsAtMs) {
        return null;
    }

    if (stoppedAtMs === null) {
        return extraEndsAtMs;
    }

    return stoppedAtMs > endsAtMs ? Math.min(stoppedAtMs, extraEndsAtMs) : null;
}

/**
 * The screen at `serverNowMs` (the server's time - clock_sync.js serverNow()).
 *
 * @returns {RoundView}
 */
export function deriveView(state, serverNowMs) {
    const clock = readClock(state);
    const limitMs = clock?.limitMs ?? null;
    const view = {
        screen: 'waiting',
        countdownMs: null,
        elapsedMs: 0,
        remainingMs: limitMs,
        startedAtMs: null,
        endsAtMs: null,
        endedAtMs: null,
        endedBy: null,
        limitMs,
    };

    if (clock === null || clock.startedAtMs === null || !Number.isFinite(serverNowMs)) {
        return view;
    }

    const { startedAtMs, stoppedAtMs, endsAtMs } = clock;
    view.startedAtMs = startedAtMs;
    view.endsAtMs = endsAtMs;

    // Any stop ends the round (online rounds have no resume) - even one the phone's clock has not reached yet
    let endedAtMs = null;
    let endedBy = null;

    if (stoppedAtMs !== null) {
        const limitFirst = endsAtMs !== null && endsAtMs <= stoppedAtMs;
        endedAtMs = limitFirst ? endsAtMs : stoppedAtMs;
        endedBy = limitFirst ? 'limit' : 'stop';
    } else if (endsAtMs !== null && serverNowMs >= endsAtMs) {
        endedAtMs = endsAtMs;
        endedBy = 'limit';
    }

    if (endedAtMs !== null) {
        const ended = {
            ...view,
            screen: 'ended',
            countdownMs: 0,
            elapsedMs: Math.max(0, endedAtMs - startedAtMs),
            remainingMs: limitMs === null ? null : 0,
            endedAtMs,
            endedBy,
        };
        const extraEndsAtMs = endedBy === 'limit' ? (clock.extraEndsAtMs ?? null) : null;

        // The extra time (extra-time.md): ended at the limit, as on the server - and who is not done keeps going until its end
        if (extraEndsAtMs !== null) {
            const inExtraTime = serverNowMs < extraEndsAtMs;

            return {
                ...ended,
                extraEndsAtMs,
                inExtraTime,
                extraLeftMs: Math.max(0, extraEndsAtMs - serverNowMs),
                totalMs: Math.max(0, Math.min(serverNowMs, extraEndsAtMs) - startedAtMs),
            };
        }

        return ended;
    }

    if (serverNowMs < startedAtMs) {
        const countdownMs = startedAtMs - serverNowMs;

        return { ...view, screen: countdownMs <= COUNTDOWN_MS ? 'countdown' : 'scheduled', countdownMs };
    }

    return {
        ...view,
        screen: 'running',
        countdownMs: 0,
        elapsedMs: serverNowMs - startedAtMs,
        remainingMs: endsAtMs === null ? null : endsAtMs - serverNowMs,
    };
}

function asOfOf(state) {
    return state !== null && typeof state === 'object' ? finiteOrNull(state.asOfMs) : null;
}

/**
 * The newer of two states by `asOfMs` - `a` on a tie (the same read can not be told apart). A state without `asOfMs`
 * never replaces one with it; between two without, the later arrival (`b`) wins.
 */
export function newer(a, b) {
    if (b === null || b === undefined) {
        return a ?? null;
    }

    if (a === null || a === undefined) {
        return b;
    }

    const asOfA = asOfOf(a);
    const asOfB = asOfOf(b);

    if (asOfB === null) {
        return asOfA === null ? b : a;
    }

    if (asOfA === null) {
        return b;
    }

    return asOfB > asOfA ? b : a;
}

/**
 * The clock fields of `source` - a stopwatch push (`push`: its `status` becomes `stopwatchStatus`) or a round holding
 * a pushed clock.
 */
function clockFieldsOf(source, { push = false } = {}) {
    const fields = {};

    for (const field of CLOCK_FIELDS) {
        if (Object.prototype.hasOwnProperty.call(source, field)) {
            fields[field] = source[field];
        }
    }

    if (push && Object.prototype.hasOwnProperty.call(source, 'status')) {
        fields.stopwatchStatus = source.status;
    }

    // A payload with only the ATOM times (older shape) replaces the millisecond ones too - never a stale mix
    for (const [ms, atom] of [['startedAtMs', 'startedAt'], ['stoppedAtMs', 'stoppedAt']]) {
        if (!Object.prototype.hasOwnProperty.call(fields, ms) && Object.prototype.hasOwnProperty.call(fields, atom)) {
            fields[ms] = epochMs(null, fields[atom]);
        }
    }

    return fields;
}

function clockAsOfOf(state) {
    return finiteOrNull(state?.round?.clockAsOfMs) ?? asOfOf(state);
}

function sameRound(state, update) {
    const updateRound = typeof update.roundId === 'string' ? update.roundId : (typeof update.id === 'string' ? update.id : null);
    const stateRound = typeof state.round?.id === 'string' ? state.round.id : null;

    return updateRound === null || stateRound === null || updateRound.toLowerCase() === stateRound.toLowerCase();
}

/**
 * A round clock pushed on the round's topic (`/round-stopwatch/{roundId}`), applied to the state's round when it is
 * newer than what that clock was read at. Returns the state unchanged (the same object) otherwise - also for a message
 * with a `type` (never a clock: the stopwatch payload has none).
 */
export function adoptRoundClock(state, update) {
    if (state === null || typeof state !== 'object' || state.round === null || typeof state.round !== 'object') {
        return state;
    }

    if (update === null || typeof update !== 'object' || typeof update.type === 'string' || !sameRound(state, update)) {
        return state;
    }

    const incoming = asOfOf(update);
    const known = clockAsOfOf(state);

    if (incoming === null || (known !== null && incoming <= known)) {
        return state;
    }

    const fields = clockFieldsOf(update, { push: true });

    // While the page shows the round's puzzle or a reveal holds it back the state's hash is not the clock's own
    // (OnlineRoundPuzzleNow::stateHash()): the push's would match the heartbeat after a reveal or a swapped puzzle and
    // hide it - the state's stays until the next state (one fetch after a clock push)
    const holdsPuzzle = (value) => value !== null && typeof value === 'object';

    if (holdsPuzzle(state.round.puzzleReveal) || holdsPuzzle(state.round.puzzle)) {
        delete fields.stateHash;
    }

    return { ...state, round: { ...state.round, ...fields, clockAsOfMs: incoming } };
}

/**
 * A full state (the state fetch): taken when newer than the one held - keeping a round clock pushed meanwhile that is
 * newer still. Returns `current` (the same object) when nothing changes.
 */
export function adoptState(current, incoming) {
    if (newer(current, incoming) !== incoming || incoming === current) {
        return current;
    }

    const pushedAsOf = finiteOrNull(current?.round?.clockAsOfMs);
    const incomingAsOf = asOfOf(incoming);

    if (
        pushedAsOf !== null
        && incomingAsOf !== null
        && pushedAsOf > incomingAsOf
        && incoming.round !== null
        && typeof incoming.round === 'object'
        && sameRound(incoming, current.round)
    ) {
        return { ...incoming, round: { ...incoming.round, ...clockFieldsOf(current.round), clockAsOfMs: pushedAsOf } };
    }

    return incoming;
}

/**
 * Whether a hint says the state held is out of date - fetch it again (README §5.3): a heartbeat answer
 * `{stateHash, settingsHash, roundId, …}` or the `online.settings` push `{type, roundId, settingsHash}`.
 * - another round (neither hash has the round in it - two waiting rounds hash alike);
 * - another round clock (`stateHash` - start, schedule, cancel, end, the time limit);
 * - other online timing settings (`settingsHash` - live video, see each other, the studio, finish detection, what time's
 *   up asks): the organiser saved them while the page was open;
 * - the reveal push of the round held (`{type: "online.puzzle", roundId}`): its puzzle came out, or a reveal setting
 *   changed - always fetched, the push carries no puzzle. The heartbeat's `stateHash` covers a missed one: while a
 *   reveal keeps something of the puzzle back the hash is not the clock's own (OnlineRoundPuzzleNow::stateHash()).
 * A hint without a field (an older server, a push of another kind) says nothing about it. A state without a round:
 * only a round named by the hint counts.
 */
export function needsStateFetch(state, hint) {
    if (hint === null || typeof hint !== 'object') {
        return false;
    }

    const round = state !== null && typeof state === 'object' && state.round !== null && typeof state.round === 'object' ? state.round : null;
    const heldRound = typeof round?.id === 'string' ? round.id.toLowerCase() : '';

    if (typeof hint.roundId === 'string' && hint.roundId.toLowerCase() !== heldRound) {
        return true;
    }

    if (round === null) {
        return false;
    }

    if (hint.type === PUZZLE_MESSAGE) {
        return true;
    }

    // The push carries no clock - its hash would not be the round clock's
    if (typeof hint.type !== 'string' && typeof hint.stateHash === 'string' && hint.stateHash !== round.stateHash) {
        return true;
    }

    return typeof hint.settingsHash === 'string' && hint.settingsHash !== round.settingsHash;
}

/**
 * What the participant's page does with a message of its stream - the stream brings every round of the event with online
 * timing (OfficialResultsSubscription::forOnlineParticipantOfEvent()), the page shows one of them:
 * - `adopt`: the shown round's clock - adoptRoundClock();
 * - `fetch`: the shown round's settings or puzzle changed (needsStateFetch());
 * - `fetch_newer`: another round's clock changed (started, scheduled, called off, ended, reset) - which round the page is
 *   about may change with it, and only the server knows (OnlineAccess): the state is fetched, one read at the push's
 *   `asOfMs` or later (coversPush());
 * - `beat`: a studio invitation of the shown round - the heartbeat is asked now;
 * - `ignore`: anything else - another round's settings and puzzles are none of this page's business.
 *
 * @returns {'adopt'|'fetch'|'fetch_newer'|'beat'|'ignore'}
 */
export function pushAction(state, data) {
    if (state === null || typeof state !== 'object' || data === null || typeof data !== 'object') {
        return 'ignore';
    }

    const shown = sameRound(state, data);

    if (data.type === STUDIO_MESSAGE) {
        return shown ? 'beat' : 'ignore';
    }

    if (typeof data.type === 'string') {
        const known = data.type === SETTINGS_MESSAGE || data.type === PUZZLE_MESSAGE;

        return shown && known && needsStateFetch(state, data) ? 'fetch' : 'ignore';
    }

    return shown ? 'adopt' : 'fetch_newer';
}

/**
 * Whether the shown round's own clock push may move the page to another round of the event - the state is then fetched
 * (the push alone keeps the page where it is): a Reset or a start called off, and an end while another round is live
 * (`otherRoundLive`, known from its push) or on a page without an entry here. An end is otherwise left to the page: it
 * keeps the "recorded" screen and the 10 seconds to take a tap back.
 */
export function needsNewerState(state, data, otherRoundLive) {
    if (pushAction(state, data) !== 'adopt' || roundTopicCount(state) < 2) {
        return false;
    }

    const clock = readClock(data);

    if (clock.startedAtMs === null) {
        return true;
    }

    return clock.stoppedAtMs !== null && (otherRoundLive || !state.entry);
}

/**
 * Whether a clock push says the round counts down or runs (a start without a stop)
 */
export function isLiveClock(data) {
    const clock = readClock(data);

    return clock !== null && clock.startedAtMs !== null && clock.stoppedAtMs === null;
}

/**
 * Whether a state was read at or after a push (both `asOfMs` are the server's read moment) - a state fetch already under
 * way when the push came may have read the rounds before the change. A push without `asOfMs` can not be compared.
 */
export function coversPush(state, pushAsOfMs) {
    const wanted = finiteOrNull(pushAsOfMs);

    return wanted === null || (asOfOf(state) ?? -Infinity) >= wanted;
}

/**
 * How many rounds the page's stream follows - every topic but the entry's private signal topic (two devices,
 * OnlineEntryLiveSignal: `/online-entry/…`, venue.md §4), which says nothing about the event's rounds
 */
export function roundTopicCount(state) {
    const topics = Array.isArray(state?.mercure?.topics) ? state.mercure.topics : [];

    return topics.filter((topic) => !String(topic).startsWith('/online-entry/')).length;
}

/**
 * Whether two subscriptions (`state.mercure`) follow the same topics, in any order - the page then keeps its one stream
 * when the round it shows changes.
 */
export function sameTopics(a, b) {
    const topics = (subscription) => (Array.isArray(subscription?.topics) ? [...subscription.topics].sort() : []);
    const left = topics(a);
    const right = topics(b);

    return left.length === right.length && left.every((topic, index) => topic === right[index]);
}

// The participant page's heartbeat (presence, clock quality - and the round clock's hash, the fallback for a missed push)
export const HEARTBEAT_MS = 15000;
// The heartbeat while the round runs and the page has no live Mercure stream (a hub that is down, a network that
// blocks it): "End now" then reaches the phone within ~5 s, not ~15 s. Only then - with the stream up, the push carries
// the end to every phone at once.
export const HEARTBEAT_WITHOUT_STREAM_MS = 5000;
// The heartbeat while a start may still come - whatever the stream looks like: a half-open connection looks live for
// over a minute and delivers nothing. The answer carries the round's clock, so the start reaches a phone that is online
// within HEARTBEAT_BEFORE_START_MS + HEARTBEAT_TIMEOUT_MS even when one beat gets lost - less than the shortest time the
// server gives the phones (ScheduledRoundStart::MINIMUM_LEAD_SECONDS, start-precision.md)
export const HEARTBEAT_BEFORE_START_MS = 3000;
// Before the start the next beat waits for an answer at most this long - then it goes, and the late answer still counts
export const HEARTBEAT_TIMEOUT_MS = 3000;

/**
 * Whether the page may still hear of a start: its round has not started, or it is about a round that is not theirs or
 * is over while the event has others - the next one's countdown may begin any moment.
 */
export function waitsForStart(state, view) {
    if (view?.screen === 'running') {
        return !state?.entry;
    }

    if (view?.screen === 'ended') {
        return !state?.entry || roundTopicCount(state) > 1;
    }

    return true;
}

/**
 * How often the participant page beats: HEARTBEAT_BEFORE_START_MS while it may hear of a start (waitsForStart()),
 * HEARTBEAT_WITHOUT_STREAM_MS while their round runs (`view` of deriveView()) without a live stream - the heartbeat is
 * then how an end reaches the phone; otherwise HEARTBEAT_MS.
 */
export function heartbeatEveryMs(state, view, streamLive) {
    if (waitsForStart(state, view)) {
        return HEARTBEAT_BEFORE_START_MS;
    }

    // The extra time runs like the round (extra-time.md): a host's "End now" in it reaches the phone the same way
    const running = view?.screen === 'running' || view?.inExtraTime === true;

    return running && streamLive !== true ? HEARTBEAT_WITHOUT_STREAM_MS : HEARTBEAT_MS;
}

/**
 * The next moment (server time) the page should fetch the state - 2 s before the start, 1 s after it (a missed
 * cancel), 1 s after the time limit (a missed "End now" is long caught by then, this one confirms the end), and 1 s
 * after a known reveal of the round's puzzle (`round.puzzleReveal.atMs` - a scheduled or automatic reveal comes with
 * no write, so no push; a stopwatch reveal is the start's moment, already checked); null when nothing is coming.
 */
export function nextStateCheckAt(state, serverNowMs) {
    const clock = readClock(state);

    if (clock === null || !Number.isFinite(serverNowMs)) {
        return null;
    }

    const moments = [];

    if (clock.startedAtMs !== null && clock.stoppedAtMs === null) {
        moments.push(clock.startedAtMs - CHECK_BEFORE_START_MS, clock.startedAtMs + CHECK_AFTER_MS);

        if (clock.endsAtMs !== null) {
            moments.push(clock.endsAtMs + CHECK_AFTER_MS);
        }
    }

    // ... and 1 s after the end of the extra time (a stop inside it is the end)
    if (Number.isFinite(clock.extraEndsAtMs)) {
        moments.push(clock.extraEndsAtMs + CHECK_AFTER_MS);
    }

    const revealAtMs = finiteOrNull(roundOf(state)?.puzzleReveal?.atMs);

    if (revealAtMs !== null && clock.stoppedAtMs === null) {
        moments.push(revealAtMs + CHECK_AFTER_MS);
    }

    return moments.filter((moment) => moment > serverNowMs).sort((a, b) => a - b)[0] ?? null;
}

/**
 * A duration as HH:MM:SS - whole seconds rounded down (the stopwatch and the official time do), or up (`ceil`: what
 * is left, so it reaches 00:00:00 exactly at the end). Never negative.
 */
export function formatClock(ms, { ceil = false } = {}) {
    let seconds = 0;

    if (Number.isFinite(ms) && ms > 0) {
        seconds = ceil ? Math.ceil(ms / 1000) : Math.floor(ms / 1000);
    }

    const hours = Math.floor(seconds / 3600);
    const minutes = Math.floor((seconds % 3600) / 60);

    return [hours, minutes, seconds % 60].map((part) => String(part).padStart(2, '0')).join(':');
}

/**
 * The countdown's big digit: 10 … 1, then 0 = GO. The digit changes on the whole seconds before the start.
 */
export function countdownDigit(countdownMs) {
    return Number.isFinite(countdownMs) && countdownMs > 0 ? Math.ceil(countdownMs / 1000) : 0;
}

/**
 * The time a finish moment gives (README §5.9): whole seconds since the start, rounded down. Null when the moment is
 * missing or before the start.
 */
export function resultSeconds(momentMs, startedAtMs) {
    if (!Number.isFinite(momentMs) || !Number.isFinite(startedAtMs) || momentMs < startedAtMs) {
        return null;
    }

    return Math.floor((momentMs - startedAtMs) / 1000);
}
