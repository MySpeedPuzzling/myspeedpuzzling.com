/**
 * The player's stopwatch, reliable offline (docs/features/stopwatch.md "Precise and offline"). A pure module - the
 * storage, fetch, clock and timers are handed in - so tests/stopwatch-sync-harness.mjs runs it under node
 * (StopwatchSyncScriptTest).
 *
 * The rule: the moment of the tap is the time. The page reads the clock first, shows the new state at once and never
 * waits for the server; every tap goes into the outbox (localStorage) BEFORE it is sent and leaves it only when the
 * server took it. The outbox sends one tap at a time, in order; a tap that did not get through stays first, with every
 * tap after it, and is tried again (1, 2, 5, 10, 30, 60 s; at once when the phone is back online or "Try now").
 *
 * Sent again (the answer was lost, two tabs) a tap changes nothing a second time: Stop and Continue name the lap they
 * belong to (`lap` = laps the stopwatch had at the tap) and the server skips one whose lap is gone; Start carries the
 * stopwatch's id, made here (UUIDv7) - a second Start of the same id is a no-op. A Stop carries what the stopwatch showed,
 * a Continue and a Start when they were tapped (`tappedMsAgo`, counted when sent) - so a tap sent an hour later still
 * saves the tap's moment.
 *
 * What the phone showed is kept per stopwatch (anchors): a page loaded again goes on from exactly that when the server
 * has the same laps, instead of the server's moment moved by the network's delay (no jump); taps still in the outbox
 * are applied on top of the server's state (applyPending).
 *
 * A start everybody counts down to lies some seconds after its tap: the item's `lead` (ms) says how many. Only this phone needs it,
 * the request stays that of every Start - the server adds its own.
 */

export const OUTBOX_KEY = 'stopwatch-outbox';
export const LEGACY_QUEUE_KEY = 'stopwatch-queue';
export const ANCHORS_KEY = 'stopwatch-anchors';
// "Ida is done", tapped by the owner for somebody without a clock of their own (docs/features/stopwatch.md "Own pace")
export const DONE_OUTBOX_KEY = 'stopwatch-done-outbox';
// Taps on one clock that is on several phones (docs/features/stopwatch.md "The same clock")
export const SHARED_OUTBOX_KEY = 'stopwatch-shared-outbox';
const CARRIED_START_KEY = 'stopwatch-carried-start';

export const RETRY_DELAYS_MS = [1000, 2000, 5000, 10000, 30000, 60000];
export const REQUEST_TIMEOUT_MS = 15000;
// The server takes a tap at most a day old (ApiResumeController / ApiStartController)
export const MAX_TAPPED_MS_AGO = 86_400_000;

const MAX_ANCHORS = 40;
const ANCHOR_MAX_AGE_MS = 30 * 86_400_000;
// A page older than this phone's last tap: the tap is trusted for this long (a request's time out and a page load)
const TAP_IN_FLIGHT_MS = 30_000;

// --- Ids ---

/**
 * A UUIDv7 (RFC 9562): 48 bits of milliseconds, version 7, the variant, 74 random bits. `randomBytes(n)` gives n bytes.
 */
export function uuidv7(nowMs, randomBytes) {
    const bytes = randomBytes(16);
    let time = Math.max(0, Math.floor(nowMs));

    for (let index = 5; index >= 0; index--) {
        bytes[index] = time % 256;
        time = Math.floor(time / 256);
    }

    bytes[6] = 0x70 | (bytes[6] & 0x0f);
    bytes[8] = 0x80 | (bytes[8] & 0x3f);

    const hex = Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('');

    return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
}

export function browserRandomBytes(length) {
    const bytes = new Uint8Array(length);
    globalThis.crypto.getRandomValues(bytes);

    return bytes;
}

// --- Requests ---

function tappedMsAgo(item, nowMs) {
    return Math.max(0, Math.min(MAX_TAPPED_MS_AGO, Math.round(nowMs - item.at)));
}

/**
 * The request an outbox item makes - built when sent, so a Continue or Start sent later says how long ago it was tapped
 */
export function requestFor(item, nowMs) {
    const id = encodeURIComponent(item.stopwatchId);
    const body = item.body ?? {};

    switch (item.action) {
        case 'start':
            return {
                url: '/api/stopwatch/start',
                body: { stopwatchId: item.stopwatchId, puzzleId: body.puzzleId ?? null, tappedMsAgo: tappedMsAgo(item, nowMs) },
            };
        case 'pause':
            return { url: `/api/stopwatch/${id}/pause`, body: { shownTotalMs: body.shownTotalMs, lap: body.lap ?? null } };
        case 'resume':
            return { url: `/api/stopwatch/${id}/resume`, body: { tappedMsAgo: tappedMsAgo(item, nowMs), lap: body.lap ?? null } };
        case 'rename':
            return { url: `/api/stopwatch/${id}/rename`, body: { name: body.name ?? null } };
        case 'reset':
            return { url: `/api/stopwatch/${id}/reset`, body: {} };
        case 'back-to-zero':
            return { url: `/api/stopwatch/${id}/back-to-zero`, body: { newStopwatchId: body.newStopwatchId } };
        case 'tap':
            // By the server's clock where this phone knows it: then it may wait or be sent again without getting any other moment
            return {
                url: `/api/stopwatch/${id}/taps`,
                body: { id: body.id, on: body.on, action: body.action, shownTotalMs: body.shownTotalMs, ...(typeof body.atMs === 'number' ? { atMs: body.atMs } : { agoMs: tappedMsAgo(item, nowMs) }) },
            };
        case 'person-done':
            return { url: body.url, body: { doneAfterMs: body.doneAfterMs } };
        default:
            return null;
    }
}

/**
 * done = the server took it; drop = the server will never take it (a 4xx: the stopwatch is gone, not this player's);
 * retry = not through (no network, a timeout, 5xx, 408/429, or a redirect - the session ended and the sign-in page
 * answered: never counted as sent).
 */
export async function outcomeOf(response) {
    const status = response.status;

    if (response.type === 'opaqueredirect' || status === 0 || (status >= 300 && status < 400)) {
        return 'retry';
    }

    if (status === 408 || status === 425 || status === 429 || status >= 500) {
        return 'retry';
    }

    if (status >= 400) {
        return 'drop';
    }

    try {
        const data = await response.json();

        return data !== null && typeof data === 'object' && (data.ok === true || typeof data.stopwatchId === 'string') ? 'done' : 'retry';
    } catch {
        return 'retry';
    }
}

// --- State of one stopwatch ---

/**
 * A stopwatch's state on this phone's clock: status '' (none yet) | 'running' | 'paused' | 'gone', laps, the finished
 * laps' total and when the running lap started (ms on this phone's clock).
 */
export function elapsedAt(state, atMs) {
    if (state.status !== 'running' || state.lastStartAt === null) {
        return state.totalMs;
    }

    return state.totalMs + Math.max(0, atMs - state.lastStartAt);
}

/**
 * The taps still in the outbox, applied to a state the way the server will apply them (the same lap rule)
 */
export function applyPending(state, items) {
    let current = { ...state };

    for (const item of items) {
        const body = item.body ?? {};

        if (item.action === 'start' && (current.status === '' || current.status === 'not_started')) {
            current = { status: 'running', laps: 1, totalMs: 0, lastStartAt: item.at + (item.lead ?? 0) };
        } else if (item.action === 'pause' && current.status === 'running' && (body.lap === null || body.lap === undefined || body.lap === current.laps)) {
            current = { ...current, status: 'paused', totalMs: body.shownTotalMs ?? elapsedAt(current, item.at), lastStartAt: null };
        } else if (item.action === 'resume' && current.status === 'paused' && (body.lap === null || body.lap === undefined || body.lap === current.laps)) {
            current = { ...current, status: 'running', laps: current.laps + 1, lastStartAt: item.at };
        } else if (item.action === 'reset' || item.action === 'back-to-zero') {
            current = { status: 'gone', laps: 0, totalMs: 0, lastStartAt: null };
        }
    }

    return current;
}

/**
 * Where a page goes on from: what this phone showed when the server has the same laps and status (exact - no network
 * delay in it), else the server's (another device changed it); then the taps the server has not heard of yet.
 *
 * One exception: a page rendered just before this phone's last tap reached the server (a row's Continue opens the page
 * while its tap is on the way; the tap is acknowledged before the page connects, so it is no longer pending). The
 * server is then exactly that one tap behind this phone - a Continue (one lap fewer, paused) or a Stop (same laps,
 * running), or the first Start of a prepared one - and the tap is seconds old: the phone's is the newer state. Another device's change never looks like that.
 */
export function startingState(server, anchor, pending, nowMs = Date.now()) {
    let base = server;

    if (anchor && anchor.laps === server.laps && anchor.status === server.status) {
        base = { ...server, totalMs: anchor.totalMs, lastStartAt: server.status === 'running' ? anchor.lastStartAt : null };
    } else if (anchor && isOneTapAhead(anchor, server) && nowMs - (anchor.savedAt ?? 0) < TAP_IN_FLIGHT_MS) {
        base = { status: anchor.status, laps: anchor.laps, totalMs: anchor.totalMs, lastStartAt: anchor.status === 'running' ? anchor.lastStartAt : null };
    }

    return applyPending(base, pending);
}

function isOneTapAhead(anchor, server) {
    const continued = anchor.status === 'running' && server.status === 'paused' && anchor.laps === server.laps + 1;
    const stopped = anchor.status === 'paused' && server.status === 'running' && anchor.laps === server.laps;

    const started = anchor.status === 'running' && server.status === 'not_started' && anchor.laps === 1;

    return continued || stopped || started;
}

// --- Anchors: what the phone showed ---

function readJson(storage, key, fallback) {
    try {
        const value = JSON.parse(storage.getItem(key) ?? 'null');

        return value ?? fallback;
    } catch {
        return fallback;
    }
}

function writeJson(storage, key, value) {
    try {
        storage.setItem(key, JSON.stringify(value));
    } catch {
        // Storage full or blocked (private mode): the page still works, a reload goes by the server
    }
}

export function readAnchor(storage, stopwatchId) {
    const anchors = readJson(storage, ANCHORS_KEY, {});
    const anchor = anchors && typeof anchors === 'object' ? anchors[stopwatchId] : null;

    return anchor && typeof anchor === 'object' ? anchor : null;
}

export function saveAnchor(storage, stopwatchId, state, nowMs) {
    const anchors = readJson(storage, ANCHORS_KEY, {});
    const kept = {};

    if (state !== null) {
        kept[stopwatchId] = { status: state.status, laps: state.laps, totalMs: state.totalMs, lastStartAt: state.lastStartAt, savedAt: nowMs };
    }

    Object.entries(anchors && typeof anchors === 'object' ? anchors : {})
        .filter(([id, anchor]) => id !== stopwatchId && anchor && nowMs - (anchor.savedAt ?? 0) < ANCHOR_MAX_AGE_MS)
        .sort((a, b) => (b[1].savedAt ?? 0) - (a[1].savedAt ?? 0))
        .slice(0, MAX_ANCHORS - 1)
        .forEach(([id, anchor]) => { kept[id] = anchor; });

    writeJson(storage, ANCHORS_KEY, kept);
}

/** The page that waited for the start leads to the running stopwatch: that one tells the lock screen of it, once */
export function carryStart(storage, stopwatchId) {
    writeJson(storage, CARRIED_START_KEY, stopwatchId);
}

export function takeCarriedStart(storage, stopwatchId) {
    const carried = readJson(storage, CARRIED_START_KEY, null);

    if (carried === null) {
        return false;
    }

    writeJson(storage, CARRIED_START_KEY, null);

    return carried === stopwatchId;
}

// --- The outbox ---

/**
 * The queue of a page from before the outbox (`stopwatch-queue`: {action, stopwatchId, body, timestamp}) - moved in
 * front of the outbox once, in its order: a Stop kept its shown time, a Continue its tap
 */
export function migrateLegacyQueue(storage, makeKey) {
    const legacy = readJson(storage, LEGACY_QUEUE_KEY, null);

    if (!Array.isArray(legacy)) {
        return;
    }

    const moved = legacy
        .filter((item) => item && typeof item.stopwatchId === 'string' && ['pause', 'resume', 'reset'].includes(item.action))
        .map((item) => ({
            key: makeKey(),
            action: item.action,
            stopwatchId: item.stopwatchId,
            at: typeof item.timestamp === 'number' ? item.timestamp : 0,
            body: item.action === 'pause' && typeof item.body?.shownTotalMs === 'number' ? { shownTotalMs: item.body.shownTotalMs } : {},
        }));

    const outbox = readJson(storage, OUTBOX_KEY, []);
    writeJson(storage, OUTBOX_KEY, [...moved, ...(Array.isArray(outbox) ? outbox : [])]);

    try {
        storage.removeItem(LEGACY_QUEUE_KEY);
    } catch {
        // Nothing more to do
    }
}

/**
 * @param {string} [options.key]                       where it keeps its items
 * @param {function(): Promise<boolean>} [options.mayGo] asked before anything is sent: false = later, with the next retry
 */
export function createOutbox({ storage, fetchFn, now, setTimer, clearTimer, isOnline, makeKey, key = OUTBOX_KEY, mayGo = null }) {
    const listeners = new Set();
    let draining = null;
    let attempt = 0;
    let retryTimer = null;
    let nextTryAt = null;
    let dropped = 0;

    const read = () => {
        const items = readJson(storage, key, []);

        return Array.isArray(items) ? items.filter((item) => item && typeof item.key === 'string') : [];
    };

    const write = (items) => {
        if (items.length === 0) {
            try {
                storage.removeItem(key);
            } catch {
                // Nothing more to do
            }

            return;
        }

        writeJson(storage, key, items);
    };

    const state = () => ({
        pending: read().length,
        sending: draining !== null,
        nextTryAt,
        offline: !isOnline(),
        dropped,
    });

    const notify = () => {
        const current = state();
        listeners.forEach((listener) => listener(current));
    };

    const cancelRetry = () => {
        if (retryTimer !== null) {
            clearTimer(retryTimer);
            retryTimer = null;
        }
        nextTryAt = null;
    };

    const scheduleRetry = () => {
        const delay = RETRY_DELAYS_MS[Math.min(attempt, RETRY_DELAYS_MS.length - 1)];
        attempt++;
        nextTryAt = now() + delay;
        retryTimer = setTimer(() => {
            retryTimer = null;
            nextTryAt = null;
            drain();
        }, delay);
    };

    const send = async (item) => {
        const request = requestFor(item, now());

        if (request === null) {
            return 'drop';
        }

        const controller = typeof AbortController === 'function' ? new AbortController() : null;
        const timeout = controller ? setTimer(() => controller.abort(), REQUEST_TIMEOUT_MS) : null;

        try {
            const response = await fetchFn(request.url, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
                body: JSON.stringify(request.body),
                credentials: 'same-origin',
                // A sign-in page answering a redirect is no "sent"
                redirect: 'manual',
                signal: controller?.signal,
            });

            return await outcomeOf(response);
        } catch {
            return 'retry';
        } finally {
            if (timeout !== null) {
                clearTimer(timeout);
            }
        }
    };

    async function run() {
        cancelRetry();
        notify();

        for (;;) {
            const [item] = read();

            if (!item) {
                attempt = 0;

                return;
            }

            const outcome = mayGo !== null && !await mayGo() ? 'retry' : await send(item);

            if (outcome === 'retry') {
                scheduleRetry();

                return;
            }

            if (outcome === 'drop') {
                dropped++;
                // The server refused it: what this phone showed is no longer to be trusted - the next page goes by the server.
                // What was said about somebody else is nothing about the clock, and one on several phones has no anchor
                if (item.action !== 'person-done' && item.action !== 'tap') {
                    saveAnchor(storage, item.stopwatchId, null, now());
                }
            }

            // Only this item: anything added meanwhile (this tab or another) stays, in its order
            write(read().filter((other) => other.key !== item.key));
            attempt = 0;
            notify();
        }
    }

    /** Sends whatever waits, one at a time; one drain at a time (a second call joins the running one) */
    function drain() {
        if (draining === null) {
            draining = run().finally(() => {
                draining = null;
                notify();
            });
        }

        return draining;
    }

    return {
        /** Keeps the tap first, then tries to send it */
        add(item) {
            const items = read();
            items.push({ key: makeKey(), ...item });
            write(items);
            notify();
            drain();
        },
        drain,
        /** "Try now", back online: no waiting for the next retry */
        tryNow() {
            attempt = 0;
            cancelRetry();

            return drain();
        },
        pendingFor(stopwatchId) {
            return read().filter((item) => item.stopwatchId === stopwatchId);
        },
        items: read,
        state,
        /** Tells the listeners again (the phone went offline: the page says so) */
        announce: notify,
        subscribe(listener) {
            listeners.add(listener);

            return () => listeners.delete(listener);
        },
    };
}

// --- The page's outboxes ---

let browserOutbox = null;
let browserDoneOutbox = null;
let browserSharedOutbox = null;
const sharedAnswers = new Set();

function inBrowser(options = {}) {
    const outbox = createOutbox({
        storage: window.localStorage,
        fetchFn: (url, request) => window.fetch(url, request),
        now: () => Date.now(),
        setTimer: (callback, ms) => window.setTimeout(callback, ms),
        clearTimer: (timer) => window.clearTimeout(timer),
        isOnline: () => navigator.onLine !== false,
        makeKey: () => uuidv7(Date.now(), browserRandomBytes),
        ...options,
    });

    window.addEventListener('online', () => outbox.tryNow());
    window.addEventListener('offline', () => outbox.announce());
    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'visible' && outbox.state().pending > 0) {
            outbox.tryNow();
        }
    });

    return outbox;
}

/**
 * The outbox of this browser tab: one for every stopwatch page the tab shows (it outlives Turbo visits - its retry goes
 * on after the page changed); back online sends at once
 */
export function stopwatchOutbox() {
    if (browserOutbox === null) {
        migrateLegacyQueue(window.localStorage, () => uuidv7(Date.now(), browserRandomBytes));
        browserOutbox = inBrowser();
    }

    return browserOutbox;
}

/**
 * "Ida is done" has one of its own: a tap about somebody else never stands in front of the player's own, and never ends its anchor.
 * It waits for a Start that is still on its way, before that nobody can be done
 */
export function doneOutbox() {
    if (browserDoneOutbox === null) {
        browserDoneOutbox = inBrowser({ key: DONE_OUTBOX_KEY, mayGo: afterOwnTaps });
    }

    return browserDoneOutbox;
}

async function afterOwnTaps() {
    const own = stopwatchOutbox();

    if (own.state().pending > 0) {
        await own.drain();
    }

    return own.state().pending === 0;
}

/**
 * Taps on one clock that is on several phones: what the server makes of one depends on the others, so the page hears each answer
 * (onSharedAnswer()). One made before somebody joined is still in the own outbox and goes first
 */
export function sharedOutbox() {
    if (browserSharedOutbox === null) {
        browserSharedOutbox = inBrowser({
            key: SHARED_OUTBOX_KEY,
            mayGo: afterOwnTaps,
            fetchFn: (url, request) => fetchAndTell(url, request, (answer) => sharedAnswers.forEach((listener) => listener(answer))),
        });
    }

    return browserSharedOutbox;
}

/** Taps of a page that was closed without a signal go with the next page of any stopwatch */
export function sendWaitingSharedTaps() {
    if (readJson(window.localStorage, SHARED_OUTBOX_KEY, null) !== null) {
        sharedOutbox().drain();
    }
}

/**
 * @param {function({data: object, sentAt: number, heardAt: number}): void} listener
 * @returns {function(): void} ends it
 */
export function onSharedAnswer(listener) {
    sharedAnswers.add(listener);

    return () => sharedAnswers.delete(listener);
}

/** The outbox reads the answer too, so a copy of it is told, before the tap leaves the outbox */
export async function fetchAndTell(url, request, tell, fetchFn = (...args) => window.fetch(...args), now = () => Date.now()) {
    const sentAt = now();
    const response = await fetchFn(url, request);
    const heardAt = now();

    if (response.ok) {
        const data = await response.clone().json().catch(() => null);

        if (data !== null && typeof data === 'object') {
            tell({ data, sentAt, heardAt });
        }
    }

    return response;
}
