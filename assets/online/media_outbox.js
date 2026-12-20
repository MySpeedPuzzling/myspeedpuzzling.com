/**
 * The participant phone's evidence uploads (docs/features/online-competitions/README.md §5.6, §5.11): photos and finish
 * bursts go from the phone straight to object storage through presigned URLs - never through PHP - and the phone is
 * the first buffer while the storage or the network is down. Timing never waits for any of it.
 *
 * - enqueue({kind, blob, takenMs, eventId, priority}) stores the blob on the device first (IndexedDB, its own
 *   database); then, per item: presign({kind, takenMs, bytes, contentType}) → {mediaId, url, method, headers,
 *   expiresAtMs} → put(url, headers, blob) → reportUploaded({mediaId, bytes, manifest}) (the page turns it into a
 *   `media.uploaded` event) → gone from the device. An uploaded blob is dropped at once; only the report may wait.
 * - Critical items (start, candidate, button, burst, end, empty mat) go first, oldest first; periodic photos after them,
 *   newest first (the control room's thumbnail is the latest one).
 * - A URL about to end (by the presign answer's own serverNowMs - the phone's clock may be off) is presigned again
 *   before the upload; a store refusing the URL (400 / 403 / other 4xx) gets a fresh one at once; a store failing
 *   (5xx, 408, 429) is tried again after a pause - with a fresh URL from the second try on, so the server may send it
 *   to its other store; the next presign carries the failure (`previousFailure`) for the server's circuit breaker.
 *   A store giving no answer at all while the browser is online counts too (status 0, unreachable()): in a browser a
 *   store that is down looks like that - its error pages carry no CORS headers (spikes.md S5, the failover drill).
 * - An upload that has not finished after uploadTimeoutMs() (a floor plus the body at a poor mobile speed) is aborted
 *   and reported the same way, with a fresh URL at once: a store that hangs (a black hole) held every phone for its
 *   connection timeout - the second store took 41 s to get the uploads (the drill); now ~20 s.
 * - Offline 1 s → 30 s, a busy server (429) as long as its Retry-After asks, a failing server 5 s → 2 min; a refusal
 *   of the item itself (media_too_large, media_kind_unknown, round_not_online) is reported - counted in status(),
 *   listed with its reason in refusedItems() - and the item leaves the device (it would never be taken); the link died
 *   (unknown_link): nothing is sent until retryNow().
 * - When a page opens the outbox (openMediaOutbox()), whatever has no reason to stay goes: items older than
 *   MAX_AGE_MS (the round is long over - what could not go in a week never will) and refused ones an older page kept.
 * - Quota pressure (estimate() = navigator.storage.estimate() over QUOTA_SHARE of the quota, or this outbox's own
 *   budget `maxBytes`): periodic photos are thinned - the one closest to the photo before it goes first, so what stays
 *   is spread evenly; the newest stays - and critical items are never dropped: kept in memory and uploaded anyway when
 *   the store refuses them.
 * - One tab uploads at a time (official_results_outbox.js createTabLock); it retries by itself (injected timers).
 * - Time-lapse chunks (`timelapse_chunk`, venue.md §5, timelapse.js) are the lowest priority and never in the way of the
 *   evidence: uploaded after everything else (oldest first), a critical item stored while a chunk uploads aborts that
 *   upload (the chunk goes again later on the same URL, nothing counted as a failure) - a periodic photo waits for it; a chunk's own trouble - the store
 *   failing it, a busy answer, a refusal - pauses that chunk only and never feeds the circuit breaker (a 2.4 MB upload on
 *   a poor connection looks like a store that hangs); a refused chunk is counted apart (status().timelapseRefused), never
 *   among the refusals the page shows. Space: chunks have their own budget (MAX_TIMELAPSE_BYTES) and are given up first
 *   - the oldest - whenever anything needs room, before a single periodic photo is thinned; a chunk never thins evidence
 *   (no room after dropping older chunks = the chunk itself is dropped). They wait for TIMELAPSE_MAX_AGE_MS at most.
 *
 * Storage, the requests, the clock, the timers, the quota and the lock are injected - pinned by
 * tests/online-outbox-harness.mjs.
 */

import { newClientId, retryAfterMs } from '../official_results_api.js';
import {
    backoff,
    BUSY_BACKOFF_MS,
    createNamedIndexedDbStorage,
    createTabLock,
    forgetScope,
    LOCK_RETRY_MS,
    MAX_RETRY_AFTER_MS,
    OFFLINE_BACKOFF_MS,
    SERVER_BACKOFF_MS,
} from './event_outbox.js';

export const MEDIA_DATABASE = 'msp-online-media';
export const MEDIA_LOCK = 'msp-online-media';
// OnlineMediaKind (contract §2)
export const MEDIA_KINDS = ['periodic', 'empty_mat', 'start', 'candidate', 'button', 'burst', 'end', 'timelapse_chunk'];
export const TIMELAPSE_KIND = 'timelapse_chunk';
export const CRITICAL = 'critical';
export const PERIODIC = 'periodic';
export const TIMELAPSE = 'timelapse';
// A URL with less than this left is presigned again before the upload
export const EXPIRY_MARGIN_MS = 15000;
// Fresh URLs refused by the store this many times in a row: the item pauses like a failing server
export const MAX_PRESIGNS_IN_A_ROW = 5;
// Share of the origin's quota the device's stores may fill before periodic photos are thinned
export const QUOTA_SHARE = 0.8;
// This outbox's own budget of waiting bytes (a 90-minute round is ~20 MB; an outage of hours fits easily)
export const MAX_BYTES = 200 * 1024 * 1024;
// The time-lapse chunks' own budget of waiting bytes (~2.4 MB a minute: ~25 minutes offline) - never the evidence's
export const MAX_TIMELAPSE_BYTES = 60 * 1024 * 1024;
// A chunk waiting longer than this is no use any more (the server takes them until 30 minutes after the round's end)
export const TIMELAPSE_MAX_AGE_MS = 12 * 60 * 60 * 1000;
// A chunk refused for one of these: the time-lapse is over for this person (the switch off, the round closed for chunks,
// the media consent withdrawn - RegisterOnlineMediaHandler) - the page asks for the state at once (onTimelapseRefused)
export const TIMELAPSE_STOPPED_REFUSALS = Object.freeze(['timelapse_off', 'timelapse_closed', 'media_consent_withdrawn']);
export const BURST_CONTENT_TYPE = 'application/octet-stream';
export const PHOTO_CONTENT_TYPE = 'image/jpeg';
// Items older than this are dropped when a page opens the outbox (prune())
export const MAX_AGE_MS = 7 * 24 * 60 * 60 * 1000;
// An upload not finished after UPLOAD_TIMEOUT_FLOOR_MS + its body at UPLOAD_MIN_BYTES_PER_SECOND is aborted
// (uploadTimeoutMs()): 32 KB/s = 256 kbit/s, a poor mobile connection - a 35 KB periodic photo gets ~16 s, a 150 KB
// photo ~20 s, a 1 MB burst ~47 s, a 1.8 MB burst ~73 s
export const UPLOAD_TIMEOUT_FLOOR_MS = 15000;
export const UPLOAD_MIN_BYTES_PER_SECOND = 32 * 1024;
// Refusals listed for the page (refusedItems()) - the newest; status() counts them all
export const REFUSED_LISTED = 50;

// A chunk that still grows (enqueue's `growing`) is left alone this long after its newest picture: longer, and the page
// that took it is gone - whoever opens this outbox next sends it
export const GROWING_MS = 15_000;

// Headers a browser sets itself - never copied from the presigned ones (Content-Length comes from the blob)
const FORBIDDEN_HEADERS = ['content-length', 'host', 'connection', 'keep-alive', 'transfer-encoding', 'expect', 'date', 'origin', 'referer'];

/**
 * The device's store for media (null where IndexedDB is missing - then createMediaMemoryStorage()). Blobs are stored as
 * they are (structured clone).
 */
export function createMediaStorage(factory = globalThis.indexedDB) {
    return createNamedIndexedDbStorage(MEDIA_DATABASE, factory);
}

/**
 * Items in memory - tests, and browsers without a working IndexedDB. Blobs are kept by reference (they never change),
 * everything else copied.
 */
export function createMediaMemoryStorage(initial = []) {
    const copy = (item) => {
        const { blob = null, ...rest } = item;

        return { ...JSON.parse(JSON.stringify(rest)), blob };
    };
    const items = new Map(initial.map((item) => [item.id, copy(item)]));

    return {
        persistent: false,
        async getAll() {
            return [...items.values()].map(copy);
        },
        async get(id) {
            return items.has(id) ? copy(items.get(id)) : null;
        },
        async put(item) {
            items.set(item.id, copy(item));
        },
        async delete(id) {
            items.delete(id);
        },
    };
}

/**
 * The upload itself - the default `put`: the presigned request with the blob as its body, no cookies, no referrer.
 * Headers the browser sets itself (Content-Length - signed, and equal to the blob's size) are left to it. `signal`
 * aborts it (the outbox's upload timeout).
 *
 * @returns {Promise<Response>} rejects when the request never reached the store, or was aborted
 */
export function putToStore(url, headers, blob, { method = 'PUT', signal = null, fetch: request = (...args) => globalThis.fetch(...args) } = {}) {
    const sent = {};

    for (const [name, value] of Object.entries(headers ?? {})) {
        if (!FORBIDDEN_HEADERS.includes(name.toLowerCase())) {
            sent[name] = String(value);
        }
    }

    const init = {
        method,
        headers: sent,
        body: blob,
        credentials: 'omit',
        cache: 'no-store',
        mode: 'cors',
        referrerPolicy: 'no-referrer',
    };

    if (signal !== null && signal !== undefined) {
        init.signal = signal;
    }

    return request(url, init);
}

/**
 * How long an upload of `bytes` may take before it is aborted: UPLOAD_TIMEOUT_FLOOR_MS (the connection, a slow first
 * byte) plus the body at UPLOAD_MIN_BYTES_PER_SECOND - generous for a working phone on poor mobile data, short enough
 * that a store that hangs is left within ~20 s for a photo.
 */
export function uploadTimeoutMs(bytes) {
    const size = Number.isFinite(bytes) && bytes > 0 ? bytes : 0;

    return UPLOAD_TIMEOUT_FLOOR_MS + Math.ceil((size / UPLOAD_MIN_BYTES_PER_SECOND) * 1000);
}

// What the upload timer resolves the race with
const PREEMPTED = Symbol('preempted');
const TIMED_OUT = Symbol('timed out');

/**
 * What a presign resolved to: an official_results_api.js answer ({kind: 'ok', data}, offline, server, client …) or
 * the presigned upload itself.
 */
function readPresignAnswer(answer) {
    if (answer === null || answer === undefined) {
        return { kind: 'offline' };
    }

    if (typeof answer.kind === 'string') {
        return answer;
    }

    if (typeof answer.url === 'string') {
        return { kind: 'ok', status: 200, data: answer };
    }

    return { kind: 'server', status: null, retryAfter: null, busy: false };
}

function usablePresign(data) {
    return data !== null
        && typeof data === 'object'
        && typeof data.url === 'string'
        && data.url !== ''
        && (typeof data.mediaId === 'string' || typeof data.mediaId === 'number');
}

function retryAfterOf(response) {
    try {
        const value = retryAfterMs(response?.headers?.get?.('Retry-After') ?? null);

        return value === null ? 0 : Math.min(value, MAX_RETRY_AFTER_MS);
    } catch (e) {
        return 0;
    }
}

function clone(value) {
    return value === undefined || value === null ? null : JSON.parse(JSON.stringify(value));
}

/**
 * @typedef {object} MediaItem
 * @property {string} id                 the device's own id (the server's is `mediaId`)
 * @property {string|null} scope
 * @property {number} seq
 * @property {number} createdAt
 * @property {string} kind               MEDIA_KINDS
 * @property {'critical'|'periodic'|'timelapse'} priority
 * @property {number|null} runStartedAtMs  a time-lapse chunk's run (the round clock's start)
 * @property {number} takenMs
 * @property {string|null} eventId       the event it belongs to (relatedEventId)
 * @property {string|null} roundId
 * @property {string} contentType
 * @property {number} bytes
 * @property {object[]|null} manifest    a burst's frames [{offset, length, captureMs}]
 * @property {Blob|null} blob            null once uploaded
 * @property {'queued'|'presigned'|'uploaded'} stage
 * @property {string|null} mediaId
 * @property {string|null} store
 * @property {string|null} url
 * @property {string} method
 * @property {object|null} headers
 * @property {number|null} validUntil    the URL's end on this outbox's clock (null: unknown)
 * @property {'pending'|'refused'} state   'refused' only in stores an older page left - dropped by prune()
 * @property {string|null} reason
 * @property {number|null} refusedAt
 * @property {number} attempts
 * @property {number} nextAttemptAt
 * @property {number} presignsInARow
 * @property {{status: number, store: string|null, mediaId: string|null}|null} lastFailure
 */

export class MediaOutbox {
    /**
     * @param {object} options
     * @param {object} options.storage            createMediaStorage() / createMediaMemoryStorage()
     * @param {function(object): Promise<object>} options.presign   POST /api/compete/{token}/media → the answer
     * @param {function(string, object, Blob, {method: string, signal: AbortSignal|null}): Promise<{status: number}>} options.put  putToStore (aborted by `signal` after uploadTimeoutMs())
     * @param {function(object): Promise<*>} options.reportUploaded  the page enqueues `media.uploaded`
     * @param {string|null} [options.scope]
     * @param {function(): number} [options.now]
     * @param {function(function(): Promise): Promise<boolean>} [options.lock]  createTabLock(MEDIA_LOCK)
     * @param {function(function(), number): *} [options.schedule]
     * @param {function(*): void} [options.cancel]
     * @param {function(): Promise<{usage: number, quota: number}>|null} [options.estimate]  navigator.storage.estimate
     * @param {number} [options.maxBytes]
     * @param {number} [options.maxTimelapseBytes]
     * @param {number} [options.quotaShare]
     * @param {function(): string} [options.newId]
     * @param {function(): void} [options.onChange]
     * @param {function(string): void} [options.onTimelapseRefused]  a chunk refused because the time-lapse is over for this
     *        person (TIMELAPSE_STOPPED_REFUSALS: switched off, the round closed for chunks, the media consent withdrawn) - the
     *        page asks for the state at once, so the capture stops now instead of at the next state fetch
     * @param {boolean} [options.autoFlush]
     * @param {function(): boolean} [options.isOnline]  navigator.onLine - only its "offline" is certain
     */
    constructor({
        storage,
        presign,
        put = putToStore,
        reportUploaded,
        scope = null,
        now = () => Date.now(),
        lock = null,
        schedule = (task, ms) => setTimeout(task, ms),
        cancel = (timer) => clearTimeout(timer),
        estimate = () => globalThis.navigator?.storage?.estimate?.() ?? null,
        maxBytes = MAX_BYTES,
        maxTimelapseBytes = MAX_TIMELAPSE_BYTES,
        quotaShare = QUOTA_SHARE,
        newId = newClientId,
        onChange = () => {},
        onTimelapseRefused = () => {},
        autoFlush = true,
        isOnline = () => globalThis.navigator?.onLine !== false,
    }) {
        this.storage = storage;
        this.presign = presign;
        this.put = put;
        this.reportUploaded = reportUploaded;
        this.scope = scope;
        this.now = now;
        this.isOnline = isOnline;
        this.lock = lock ?? (async (task) => {
            await task();

            return true;
        });
        this.schedule = schedule;
        this.cancel = cancel;
        this.estimate = estimate;
        this.maxBytes = maxBytes;
        this.maxTimelapseBytes = maxTimelapseBytes;
        this.quotaShare = quotaShare;
        this.newId = newId;
        this.onChange = onChange;
        this.onTimelapseRefused = onTimelapseRefused;
        this.autoFlush = autoFlush;

        /** @type {MediaItem[]} */
        this.items = [];
        this.writing = new Set();
        this.writingTimelapse = new Set();
        this.unpersisted = new Map();
        this.storageFailed = false;
        this.lastSeq = 0;
        this.queue = Promise.resolve();
        // The item being uploaded right now - never thinned
        this.active = null;
        // The time-lapse chunk's upload in flight - an evidence item stored meanwhile aborts it (preemptTimelapse())
        this.timelapseUpload = null;

        this.flushing = null;
        this.flushRequested = false;
        this.timer = null;
        this.closed = false;

        this.blocked = null;
        this.offline = false;
        this.offlineAttempts = 0;
        this.busy = false;
        this.busyAttempts = 0;
        this.serverFailures = 0;
        this.storeFailures = 0;
        this.retryAt = 0;

        this.thinnedCount = 0;
        this.uploadedCount = 0;
        this.timelapseUploadedCount = 0;
        // Refused by the server this page: listed (the newest REFUSED_LISTED) and counted - the items themselves are gone
        this.refused = [];
        this.refusedCount = 0;
        // Time-lapse chunks: refused by the server, given up for room - never among the refusals above
        this.timelapseRefusedCount = 0;
        this.timelapseDroppedCount = 0;
        // Chunks dropped because the time-lapse is off for this person now (dropTimelapse()): never written, loaded or
        // uploaded again, whatever was in flight
        this.goneTimelapse = new Set();
        // Chunks this page still adds pictures to: in the store (another page finds them there), not among the work
        this.growing = new Set();
        // forget(): what was still in flight is not stored again
        this.forgotten = false;
        // dropTimelapse() swept the stored chunks since the last chunk came - the next call has nothing to read
        this.timelapseCleared = false;
        // The time-lapse lane's own pause (a chunk's trouble never pauses the evidence)
        this.timelapseRetryAt = 0;
        this.timelapseFailures = 0;
    }

    serial(operation) {
        const run = this.queue.then(operation, operation);
        this.queue = run.catch(() => {});

        return run;
    }

    changed() {
        try {
            this.onChange();
        } catch (e) {
            // The page's listener must never stop an upload
        }
    }

    /**
     * Reads the store again (at start, and before every round of uploading).
     */
    load() {
        return this.serial(async () => {
            let stored = null;

            try {
                stored = await this.storage.getAll();
            } catch (e) {
                this.storageFailed = true;
            }

            if (stored !== null) {
                // Refused ones an older page kept are no work - prune() drops them
                const mine = stored.filter((item) => (this.scope === null || item.scope === this.scope) && item.state !== 'refused' && !this.goneTimelapse.has(item.id) && !this.growing.has(item.id));
                const ids = new Set(mine.map((item) => item.id));
                this.items = [...mine, ...[...this.unpersisted.values()].filter((item) => !ids.has(item.id))]
                    .sort((a, b) => a.seq - b.seq);
                this.lastSeq = Math.max(this.lastSeq, ...this.items.map((item) => item.seq), 0);
            }

            this.changed();
        });
    }

    /**
     * Stores a photo or a burst, then (autoFlush) uploads it. A periodic photo may be dropped when there is no room for
     * it even after thinning (`dropped: true`); a critical item is always kept - in memory when the store refuses it.
     *
     * @param {object} media
     * @param {string} media.kind               MEDIA_KINDS
     * @param {Blob} media.blob
     * @param {number} media.takenMs            server time
     * @param {string|null} [media.eventId]     the event it belongs to (a Finished tap's)
     * @param {'critical'|'periodic'|null} [media.priority]  default: periodic for `periodic`, critical for the rest
     * @param {object[]|null} [media.manifest]  a burst's frames (frame_buffer.js)
     * @param {string|null} [media.contentType] default: the blob's, else image/jpeg (a burst: application/octet-stream)
     * @param {string|null} [media.roundId]
     * @param {number} [media.delayMs]          not before this long (spreads the uploads at the end of a round)
     * @param {number|null} [media.runStartedAtMs]  a time-lapse chunk's run (the round clock's start)
     * @param {string|null} [media.id]          a chunk that grew: the same id every time
     * @param {boolean} [media.growing]         more of this chunk follows - only kept on the device for now
     * @returns {Promise<{id: string, persisted: boolean, dropped: boolean}>}
     */
    async enqueue({ kind, blob, takenMs, eventId = null, priority = null, manifest = null, contentType = null, roundId = null, delayMs = 0, runStartedAtMs = null, id = null, growing = false }) {
        if (!MEDIA_KINDS.includes(kind)) {
            throw new TypeError(`Unknown media kind ${kind}`);
        }

        if (blob === null || typeof blob !== 'object' || !Number.isFinite(blob.size) || !Number.isFinite(takenMs)) {
            throw new TypeError('A media item needs its blob and when it was taken');
        }

        if (this.forgotten) {
            return { id, persisted: false, dropped: true };
        }

        const timelapse = kind === TIMELAPSE_KIND;

        if (timelapse && !Number.isFinite(runStartedAtMs)) {
            throw new TypeError('A time-lapse chunk needs its run');
        }

        if (timelapse) {
            this.timelapseCleared = false;
        }

        const level = timelapse ? TIMELAPSE : (priority === CRITICAL || priority === PERIODIC ? priority : (kind === 'periodic' ? PERIODIC : CRITICAL));
        const now = this.now();
        const item = {
            id: id ?? this.newId(),
            scope: this.scope,
            seq: this.nextSeq(),
            createdAt: now,
            kind,
            priority: level,
            takenMs,
            eventId,
            roundId,
            contentType: contentType ?? (kind === 'burst' || timelapse ? BURST_CONTENT_TYPE : (blob.type || PHOTO_CONTENT_TYPE)),
            runStartedAtMs: timelapse ? runStartedAtMs : null,
            bytes: blob.size,
            manifest: clone(manifest),
            blob,
            stage: 'queued',
            mediaId: null,
            store: null,
            url: null,
            method: 'PUT',
            headers: null,
            validUntil: null,
            state: 'pending',
            reason: null,
            refusedAt: null,
            attempts: 0,
            nextAttemptAt: Number.isFinite(delayMs) && delayMs > 0 ? now + delayMs : 0,
            presignsInARow: 0,
            lastFailure: null,
        };

        if (growing) {
            this.growing.add(item.id);
            item.nextAttemptAt = now + GROWING_MS;

            return { id: item.id, persisted: await this.serial(() => (this.growing.has(item.id) ? this.tryPut(item) : false)), dropped: false };
        }

        this.growing.delete(item.id);
        this.writing.add(item.id);

        if (timelapse) {
            this.writingTimelapse.add(item.id);
        }

        this.changed();
        let persisted = false;
        let dropped = false;

        await this.serial(async () => {
            if (timelapse) {
                // Only ever older chunks make room for a chunk; no room or no store = this chunk is given up
                persisted = (await this.makeRoomForTimelapse(item)) && (await this.tryPut(item));

                if (!persisted) {
                    dropped = true;
                    this.timelapseDroppedCount += 1;

                    return;
                }

                this.items.push(item);
                this.items.sort((a, b) => a.seq - b.seq);

                return;
            }

            if (!(await this.makeRoom(item))) {
                dropped = true;
                this.thinnedCount += 1;

                return;
            }

            persisted = await this.tryPut(item);

            if (!persisted) {
                // The store refused it (full, broken): room among the periodic photos, then once more
                await this.thin(item.bytes, item);
                persisted = await this.tryPut(item);
            }

            if (!persisted) {
                this.storageFailed = true;

                if (item.priority === PERIODIC) {
                    dropped = true;
                    this.thinnedCount += 1;

                    return;
                }

                // Critical: never dropped - kept in memory, uploaded all the same
                this.unpersisted.set(item.id, item);
            }

            this.items.push(item);
            this.items.sort((a, b) => a.seq - b.seq);
        });

        this.writing.delete(item.id);
        this.writingTimelapse.delete(item.id);
        this.changed();

        if (!dropped && level === CRITICAL) {
            // The finish evidence never waits behind a time-lapse upload. A periodic photo does (it would abort a 2.4 MB
            // chunk every 30 s - on a 32 KB/s uplink a chunk needs 75 s and would never get through)
            this.preemptTimelapse();
        }

        if (!dropped && this.autoFlush) {
            this.flush();
        }

        return { id: item.id, persisted, dropped };
    }

    /**
     * Uploads whatever may go, one item after another, until nothing is ready or the network says stop. A call while
     * one runs makes it go round once more and resolves with it. Never rejects.
     */
    flush() {
        if (this.closed) {
            return Promise.resolve();
        }

        if (this.flushing !== null) {
            this.flushRequested = true;

            return this.flushing;
        }

        this.flushing = this.runFlush().then(() => {
            this.flushing = null;

            if (this.flushRequested && !this.closed) {
                this.flushRequested = false;

                return this.flush();
            }

            return undefined;
        });

        return this.flushing;
    }

    /**
     * Uploads again now: every pause and a dead link's stop are skipped.
     */
    async retryNow() {
        this.blocked = null;
        this.retryAt = 0;

        await this.serial(async () => {
            for (const item of this.items) {
                if (item.state === 'pending' && item.nextAttemptAt > 0) {
                    item.nextAttemptAt = 0;
                    await this.write(item);
                }
            }
        });

        this.changed();

        return this.flush();
    }

    /**
     * The browser is back online: an offline pause ends now.
     */
    online() {
        if (this.offline) {
            this.retryAt = 0;
        }

        return this.flush();
    }

    /**
     * Forgets refusals reported so far - all, or those `predicate` picks (the count in status() stays).
     *
     * @returns {Promise<number>} how many went
     */
    async discardRefused(predicate = () => true) {
        const gone = this.refused.filter((view) => predicate({ ...view }));
        this.refused = this.refused.filter((view) => !gone.includes(view));
        this.changed();

        return gone.length;
    }

    /**
     * Drops what has no reason to stay on the device - items older than MAX_AGE_MS and refused ones an older page kept,
     * of every participant who used this device. Run when a page opens the outbox (openMediaOutbox()).
     *
     * @returns {Promise<number>} how many went
     */
    async prune() {
        const now = this.now();
        let gone = 0;

        await this.serial(async () => {
            let stored = [];

            try {
                stored = await this.storage.getAll();
            } catch (e) {
                this.storageFailed = true;
            }

            for (const item of stored) {
                const maxAge = item.kind === TIMELAPSE_KIND ? TIMELAPSE_MAX_AGE_MS : MAX_AGE_MS;

                if (item.state === 'refused' || !Number.isFinite(item.createdAt) || now - item.createdAt > maxAge) {
                    await this.erase(item.id);
                    gone += 1;
                }
            }
        });

        this.changed();

        return gone;
    }

    close() {
        this.closed = true;
        this.cancelTimer();
    }

    /**
     * Everything of this scope leaves the device, the refused too, and nothing of it is stored again - this outbox is
     * closed with it. Without `evenUnsent` only when nothing waits (a chunk that still grows waits as well).
     *
     * @returns {Promise<boolean>} false: something still waits, nothing was touched
     */
    forget({ evenUnsent = false } = {}) {
        if (evenUnsent) {
            this.preemptTimelapse();
        }

        return forgetScope(this, evenUnsent);
    }

    /**
     * Evidence not reported yet (being stored, waiting, uploading) - refused ones and time-lapse chunks are not counted
     * (a chunk is no evidence: nobody is told to wait for it, nor warned on leaving the page).
     */
    pendingCount() {
        return this.items.filter((item) => item.state === 'pending' && item.priority !== TIMELAPSE).length
            + [...this.writing].filter((id) => !this.writingTimelapse.has(id)).length;
    }

    /**
     * Time-lapse chunks waiting on the device.
     */
    timelapsePendingCount() {
        return this.items.filter((item) => item.state === 'pending' && item.priority === TIMELAPSE).length;
    }

    hasUnsent() {
        return this.pendingCount() > 0;
    }

    /**
     * The refusals reported by this page, the newest REFUSED_LISTED (their items left the device)
     *
     * @returns {{id: string, kind: string, takenMs: number, eventId: string|null, reason: string|null, refusedAt: number|null}[]}
     */
    refusedItems() {
        return this.refused.map((view) => ({ ...view }));
    }

    /**
     * Bytes of blobs waiting on the device (`timelapseOnly`: of the time-lapse chunks).
     */
    queuedBytes(timelapseOnly = false) {
        return this.items.reduce((sum, item) => sum + (item.blob === null || (timelapseOnly && item.priority !== TIMELAPSE) ? 0 : item.bytes), 0);
    }

    /**
     * A critical item came: the time-lapse upload in flight (if any) is aborted; the chunk goes again later on the same
     * URL, nothing counted against it.
     */
    preemptTimelapse() {
        if (this.timelapseUpload !== null) {
            this.timelapseUpload();
            this.timelapseUpload = null;
        }
    }

    /**
     * The time-lapse is off for this person now (the state's participant.timelapse false: the switch off, the media
     * consent withdrawn, the time-lapse not offered): every chunk leaves the device - waiting, presigned or uploading (the
     * upload is aborted), also ones an earlier page stored - and none is presigned, uploaded or reported later. The
     * evidence is untouched. Called with every state that says so: nothing to do costs one look at the list.
     *
     * @returns {Promise<number>} chunks dropped
     */
    dropTimelapse() {
        const inMemory = this.items.filter((item) => item.priority === TIMELAPSE);

        if (this.timelapseCleared && inMemory.length === 0) {
            return Promise.resolve(0);
        }

        this.timelapseCleared = true;

        for (const chunk of inMemory) {
            this.goneTimelapse.add(chunk.id);
            this.unpersisted.delete(chunk.id);
        }

        this.items = this.items.filter((item) => !this.goneTimelapse.has(item.id));
        this.preemptTimelapse();
        this.changed();

        return this.serial(async () => {
            let stored = [];

            try {
                stored = await this.storage.getAll();
            } catch (e) {
                this.storageFailed = true;
            }

            const gone = new Set(inMemory.map((chunk) => chunk.id));

            for (const item of stored) {
                if (item.priority !== TIMELAPSE || (this.scope !== null && item.scope !== this.scope)) {
                    continue;
                }

                this.goneTimelapse.add(item.id);
                gone.add(item.id);

                try {
                    await this.storage.delete(item.id);
                } catch (e) {
                    this.storageFailed = true;
                }
            }

            this.items = this.items.filter((item) => !this.goneTimelapse.has(item.id));
            this.timelapseDroppedCount += gone.size;
            this.changed();

            return gone.size;
        });
    }

    status() {
        const now = this.now();
        const active = this.items.find((item) => item.id === this.active);

        return {
            pending: this.pendingCount(),
            refused: this.refusedCount,
            uploading: active === undefined || active.priority === TIMELAPSE ? null : active.kind,
            offline: this.offline,
            busy: this.busy,
            blocked: this.blocked,
            waitingUntil: this.retryAt > now ? this.retryAt : null,
            queuedBytes: this.queuedBytes(),
            thinned: this.thinnedCount,
            uploaded: this.uploadedCount,
            storageFailed: this.storageFailed,
            timelapse: {
                pending: this.timelapsePendingCount(),
                uploaded: this.timelapseUploadedCount,
                refused: this.timelapseRefusedCount,
                dropped: this.timelapseDroppedCount,
            },
        };
    }

    // ---- internals

    refusedView(item) {
        return { id: item.id, kind: item.kind, takenMs: item.takenMs, eventId: item.eventId, reason: item.reason, refusedAt: item.refusedAt };
    }

    nextSeq() {
        const now = this.now() * 1000;
        this.lastSeq = Math.max(now, this.lastSeq + 1);

        return this.lastSeq;
    }

    async tryPut(item) {
        try {
            await this.storage.put(item);
            this.unpersisted.delete(item.id);

            return true;
        } catch (e) {
            return false;
        }
    }

    async write(item) {
        if (this.forgotten) {
            return;
        }

        // A chunk dropped while its presign or upload was in flight is never stored again
        if (this.goneTimelapse.has(item.id)) {
            return;
        }

        if (!(await this.tryPut(item))) {
            this.storageFailed = true;
            this.unpersisted.set(item.id, item);
        }
    }

    async erase(id) {
        this.unpersisted.delete(id);
        this.items = this.items.filter((item) => item.id !== id);

        try {
            await this.storage.delete(id);
        } catch (e) {
            this.storageFailed = true;
        }
    }

    async readEstimate() {
        if (typeof this.estimate !== 'function') {
            return null;
        }

        try {
            const value = await this.estimate();

            if (value && Number.isFinite(value.usage) && Number.isFinite(value.quota) && value.quota > 0) {
                return value;
            }
        } catch (e) {
            // No estimate - the own budget alone
        }

        return null;
    }

    /**
     * Thins periodic photos until `item` fits the budget and the quota share.
     *
     * @returns {Promise<boolean>} it may be stored (a critical item always may)
     */
    async makeRoom(item) {
        let need = this.queuedBytes() + item.bytes - this.maxBytes;
        const estimate = await this.readEstimate();

        if (estimate !== null) {
            need = Math.max(need, estimate.usage + item.bytes - estimate.quota * this.quotaShare);
        }

        if (need <= 0) {
            return true;
        }

        const freed = await this.thin(need, item);

        return freed >= need || item.priority === CRITICAL;
    }

    /**
     * Room for a time-lapse chunk: within the chunks' own budget, and within the whole budget and the quota share - made
     * only by giving up older chunks, never a single photo of the evidence.
     *
     * @returns {Promise<boolean>} it may be stored
     */
    async makeRoomForTimelapse(item) {
        const own = this.queuedBytes(true) + item.bytes - this.maxTimelapseBytes;
        let need = Math.max(own, this.queuedBytes() + item.bytes - this.maxBytes);
        const estimate = await this.readEstimate();

        if (estimate !== null) {
            need = Math.max(need, estimate.usage + item.bytes - estimate.quota * this.quotaShare);
        }

        if (need <= 0) {
            return true;
        }

        return (await this.giveUpTimelapse(need, item)) >= need;
    }

    /**
     * Gives up time-lapse chunks, the oldest first, until `need` bytes are free - the one uploading right now stays.
     *
     * @returns {Promise<number>} bytes freed
     */
    async giveUpTimelapse(need, keep = null) {
        const chunks = this.items
            .filter((item) => item.priority === TIMELAPSE && item.blob !== null && item !== keep && item.id !== this.active)
            .sort((a, b) => a.takenMs - b.takenMs || a.seq - b.seq);
        let freed = 0;

        for (const chunk of chunks) {
            if (freed >= need) {
                break;
            }

            await this.erase(chunk.id);
            freed += chunk.bytes;
            this.timelapseDroppedCount += 1;
        }

        return freed;
    }

    /**
     * Gives up the time-lapse chunks (giveUpTimelapse()), then drops periodic photos until `need` bytes are free: each time the one closest to the photo before it (ties: the
     * older), so what stays is spread evenly; the newest periodic photo and the one being uploaded stay.
     *
     * @returns {Promise<number>} bytes freed
     */
    async thin(need, keep = null) {
        // The time-lapse goes before a single periodic photo does
        let freed = await this.giveUpTimelapse(need, keep);

        while (freed < need) {
            const periodic = this.items
                .filter((item) => item.priority === PERIODIC && item.blob !== null && item !== keep)
                .sort((a, b) => a.takenMs - b.takenMs || a.seq - b.seq);
            let pick = null;
            let pickGap = Infinity;

            periodic.slice(0, -1).forEach((item, index) => {
                if (item.id === this.active) {
                    return;
                }

                const gap = index === 0 ? Infinity : item.takenMs - periodic[index - 1].takenMs;

                if (pick === null || gap < pickGap) {
                    pick = item;
                    pickGap = gap;
                }
            });

            if (pick === null) {
                break;
            }

            await this.erase(pick.id);
            freed += pick.bytes;
            this.thinnedCount += 1;
        }

        return freed;
    }

    async runFlush() {
        let lockRetry = false;

        try {
            do {
                this.flushRequested = false;
                const acquired = await this.lock(() => this.uploadLoop());

                if (!acquired) {
                    lockRetry = true;
                    break;
                }
            } while (this.flushRequested && !this.closed);
        } catch (e) {
            lockRetry = true;
        }

        this.changed();
        this.scheduleNext(lockRetry);
    }

    async uploadLoop() {
        await this.load();

        while (this.blocked === null && !this.closed) {
            const now = this.now();

            if (this.retryAt > now) {
                break;
            }

            const item = this.nextItem(now);

            if (item === null) {
                break;
            }

            this.active = item.id;
            this.changed();
            let goOn;

            try {
                goOn = await this.process(item);
            } finally {
                this.active = null;
            }

            this.changed();

            if (!goOn) {
                break;
            }
        }
    }

    /**
     * The next item: one with only its report left, then critical ones (oldest first), then periodic photos (newest
     * first) - and items that failed before only after all of those, in the same order, so an item that keeps failing
     * is never ahead of the others.
     */
    nextItem(now) {
        const ready = this.items.filter((item) => item.state === 'pending' && this.readyAt(item) <= now);

        if (ready.length === 0) {
            return null;
        }

        // Time-lapse chunks after all of the evidence, the oldest first (a report left first)
        const rank = (item) => (item.priority === TIMELAPSE
            ? 6 + (item.stage === 'uploaded' ? 0 : 1)
            : (item.attempts > 0 ? 3 : 0) + (item.stage === 'uploaded' ? 0 : (item.priority === CRITICAL ? 1 : 2)));
        ready.sort((a, b) => rank(a) - rank(b)
            || (rank(a) % 3 === 2 && rank(a) < 6 ? b.takenMs - a.takenMs : a.takenMs - b.takenMs)
            || a.seq - b.seq);

        return ready[0];
    }

    /**
     * When an item may go: its own wait - and for a time-lapse chunk also the lane's.
     */
    readyAt(item) {
        return item.priority === TIMELAPSE ? Math.max(item.nextAttemptAt, this.timelapseRetryAt) : item.nextAttemptAt;
    }

    /**
     * A time-lapse chunk's own trouble (a busy server, a store error, no answer, a refused URL in a row): that chunk and
     * the lane wait, the evidence goes on - and nothing reaches the circuit breaker (the server ignores a chunk's
     * previousFailure for it and only marks the upload it names abandoned).
     *
     * @returns {Promise<'next'>}
     */
    async timelapseTrouble(item, { retryAfter = 0, freshUrl = false, status = 0 } = {}) {
        const now = this.now();
        this.timelapseFailures += 1;
        item.attempts += 1;
        // Names the upload a fresh URL replaces (its row is marked abandoned, so it never fills the chunks' limit); the
        // server never feeds a chunk's failure to its circuit breaker
        item.lastFailure = item.mediaId === null ? null : { status, store: item.store, mediaId: item.mediaId };
        item.nextAttemptAt = now + Math.max(backoff(SERVER_BACKOFF_MS, item.attempts), retryAfter);
        this.timelapseRetryAt = now + Math.max(backoff(SERVER_BACKOFF_MS, this.timelapseFailures), retryAfter);

        if (freshUrl || item.attempts >= 2) {
            this.dropPresign(item);
        }

        await this.write(item);

        return 'next';
    }

    /**
     * @returns {Promise<boolean>} go on with the next item (false: pause - offline, busy, failing, blocked)
     */
    async process(item) {
        if (item.stage === 'presigned' && item.validUntil !== null && item.validUntil - this.now() < EXPIRY_MARGIN_MS) {
            this.dropPresign(item);
        }

        if (item.stage === 'queued') {
            const outcome = await this.presignItem(item);

            if (outcome !== 'ok') {
                return outcome === 'next';
            }
        }

        // Dropped meanwhile (dropTimelapse()): no upload, no report
        if (this.forgotten || this.goneTimelapse.has(item.id)) {
            return true;
        }

        if (item.stage === 'presigned') {
            const outcome = await this.upload(item);

            if (outcome !== 'ok') {
                return outcome === 'next';
            }
        }

        if (this.forgotten || this.goneTimelapse.has(item.id)) {
            return true;
        }

        if (item.stage === 'uploaded') {
            return this.report(item);
        }

        return true;
    }

    async presignItem(item) {
        let answer;

        try {
            answer = readPresignAnswer(await this.presign({
                kind: item.kind,
                takenMs: item.takenMs,
                bytes: item.bytes,
                contentType: item.contentType,
                eventId: item.eventId,
                roundId: item.roundId,
                itemId: item.id,
                previousFailure: clone(item.lastFailure),
                // A time-lapse chunk's run - only theirs, the evidence's requests are unchanged
                ...(item.priority === TIMELAPSE ? { runStartedAtMs: item.runStartedAtMs } : {}),
            }));
        } catch (e) {
            answer = { kind: 'offline' };
        }

        const now = this.now();

        if (answer.kind === 'offline' || answer.kind === 'auth') {
            this.goOffline(now);

            return 'stop';
        }

        this.offline = false;
        this.offlineAttempts = 0;

        const timelapse = item.priority === TIMELAPSE;

        if (timelapse && answer.kind === 'server') {
            return this.timelapseTrouble(item, { retryAfter: typeof answer.retryAfter === 'number' && answer.retryAfter > 0 ? Math.min(answer.retryAfter, MAX_RETRY_AFTER_MS) : 0 });
        }

        if (answer.kind === 'server' && answer.busy === true) {
            this.busy = true;
            this.busyAttempts += 1;
            this.retryAt = now + (typeof answer.retryAfter === 'number' && answer.retryAfter > 0
                ? Math.min(answer.retryAfter, MAX_RETRY_AFTER_MS)
                : backoff(BUSY_BACKOFF_MS, this.busyAttempts));

            return 'stop';
        }

        this.busy = false;
        this.busyAttempts = 0;

        if (answer.kind === 'client' || answer.kind === 'forbidden') {
            const error = typeof answer.data?.error === 'string' ? answer.data.error : null;

            if (error === 'unknown_link') {
                this.blocked = 'unknown_link';

                return 'stop';
            }

            if (timelapse) {
                // A chunk the server does not take (the switch off, the round closed for them, a limit): gone, counted
                // apart - never among the evidence's refusals
                this.timelapseRefusedCount += 1;
                await this.erase(item.id);

                if (TIMELAPSE_STOPPED_REFUSALS.includes(error)) {
                    // The time-lapse is over for this person: the page asks for the state now, which stops the capture
                    // and drops the waiting chunks (dropTimelapse()) - never a caught error in the outbox
                    try {
                        this.onTimelapseRefused(error);
                    } catch (e) {
                        // The page's business
                    }
                }

                return 'next';
            }

            // The item itself can not be taken (too large, unknown kind, the round is not online): reported - counted and
            // listed - and dropped; it would never be taken, its blob must not fill the device
            this.refusedCount += 1;
            this.refused = [...this.refused, this.refusedView({
                ...item,
                reason: error ?? `http_${answer.status ?? 'error'}`,
                refusedAt: now,
            })].slice(-REFUSED_LISTED);
            await this.erase(item.id);

            return 'next';
        }

        const data = answer.kind === 'ok' ? answer.data : null;

        if (!usablePresign(data) && timelapse) {
            return this.timelapseTrouble(item);
        }

        if (!usablePresign(data)) {
            // A server error (or an answer without a URL): everything pauses; this item waits its own turn too
            this.serverFailures += 1;
            const retryAfter = typeof answer.retryAfter === 'number' && answer.retryAfter > 0 ? Math.min(answer.retryAfter, MAX_RETRY_AFTER_MS) : 0;
            this.retryAt = now + Math.max(backoff(SERVER_BACKOFF_MS, this.serverFailures), retryAfter);
            item.attempts += 1;
            item.nextAttemptAt = now + backoff(SERVER_BACKOFF_MS, item.attempts);
            await this.write(item);

            return 'stop';
        }

        this.serverFailures = 0;
        item.stage = 'presigned';
        item.mediaId = String(data.mediaId);
        item.store = typeof data.store === 'string' ? data.store : null;
        item.url = data.url;
        item.method = typeof data.method === 'string' && data.method !== '' ? data.method.toUpperCase() : 'PUT';
        item.headers = Object.fromEntries(Object.entries(data.headers ?? {}).map(([name, value]) => [name, String(value)]));
        item.validUntil = null;

        if (Number.isFinite(data.expiresAtMs)) {
            // On this outbox's clock: by the answer's own server time where it has one (the phone's clock may be off)
            item.validUntil = Number.isFinite(data.serverNowMs) ? now + (data.expiresAtMs - data.serverNowMs) : data.expiresAtMs;
        }

        item.presignsInARow += 1;
        await this.write(item);

        return 'ok';
    }

    async upload(item) {
        let response;
        // Not finished within its bound: aborted, and reported like a store that gives no answer (uploadTimeoutMs())
        const abort = typeof AbortController === 'function' ? new AbortController() : null;
        let timer = null;
        const timeout = new Promise((resolve) => {
            timer = this.schedule(() => {
                timer = null;
                resolve(TIMED_OUT);
            }, uploadTimeoutMs(item.bytes));
        });
        const timelapse = item.priority === TIMELAPSE;
        const preempted = new Promise((resolve) => {
            if (timelapse) {
                this.timelapseUpload = () => resolve(PREEMPTED);
            }
        });

        try {
            response = await Promise.race([
                this.put(item.url, { ...item.headers }, item.blob, { method: item.method, signal: abort?.signal ?? null }),
                timeout,
                preempted,
            ]);
        } catch (e) {
            return timelapse ? this.timelapseTrouble(item) : this.unreachable(item);
        } finally {
            if (timer !== null) {
                this.cancel(timer);
                timer = null;
            }

            if (timelapse) {
                this.timelapseUpload = null;
            }
        }

        if (response === PREEMPTED) {
            // Evidence came: it goes first; this chunk later, on the same URL while it is valid
            abort?.abort();

            return 'next';
        }

        if (response === TIMED_OUT) {
            abort?.abort();

            return timelapse ? this.timelapseTrouble(item, { freshUrl: true }) : this.unreachable(item, { timedOut: true });
        }

        const now = this.now();
        const status = Number.isFinite(response?.status) ? response.status : 0;

        if (status >= 200 && status < 300 && timelapse) {
            this.timelapseFailures = 0;
            this.timelapseRetryAt = 0;
        }

        if (status >= 200 && status < 300) {
            this.offline = false;
            this.offlineAttempts = 0;
            this.storeFailures = timelapse ? this.storeFailures : 0;
            item.stage = 'uploaded';
            // The bytes are in the store - the device needs only the report
            item.blob = null;
            item.url = null;
            item.headers = null;
            item.validUntil = null;
            item.attempts = 0;
            item.nextAttemptAt = 0;
            item.presignsInARow = 0;
            item.lastFailure = null;
            await this.write(item);

            return 'ok';
        }

        if (status === 0) {
            // Nothing readable came back (a dropped connection, a blocked request)
            return timelapse ? this.timelapseTrouble(item) : this.unreachable(item);
        }

        if (timelapse && (status === 408 || status === 429 || status >= 500)) {
            return this.timelapseTrouble(item, { retryAfter: retryAfterOf(response), status });
        }

        item.lastFailure = { status, store: item.store, mediaId: item.mediaId };

        if (status === 408 || status === 429 || status >= 500) {
            // The store hiccups or is down: everything pauses; from the second failure on with a fresh URL (the
            // server may send it to its other store)
            this.storeFailures += 1;
            item.attempts += 1;
            const retryAfter = retryAfterOf(response);
            item.nextAttemptAt = now + Math.max(backoff(SERVER_BACKOFF_MS, item.attempts), retryAfter);
            this.retryAt = now + Math.max(backoff(SERVER_BACKOFF_MS, this.storeFailures), retryAfter);

            if (item.attempts >= 2) {
                this.dropPresign(item);
            }

            await this.write(item);

            return 'stop';
        }

        // 400 / 403 / other 4xx: the URL is no good (ended, a signature the store refuses) - a fresh one at once,
        // unless fresh ones keep being refused
        this.dropPresign(item);

        if (item.presignsInARow >= MAX_PRESIGNS_IN_A_ROW) {
            item.attempts += 1;
            item.nextAttemptAt = now + backoff(SERVER_BACKOFF_MS, item.attempts);
        }

        await this.write(item);

        return 'next';
    }

    async report(item) {
        try {
            await this.reportUploaded({
                mediaId: item.mediaId,
                bytes: item.bytes,
                manifest: clone(item.manifest),
                kind: item.kind,
                takenMs: item.takenMs,
                eventId: item.eventId,
                roundId: item.roundId,
                ...(item.priority === TIMELAPSE ? { runStartedAtMs: item.runStartedAtMs } : {}),
                store: item.store,
                contentType: item.contentType,
                itemId: item.id,
            });
        } catch (e) {
            item.attempts += 1;
            item.nextAttemptAt = this.now() + backoff(SERVER_BACKOFF_MS, item.attempts);
            await this.write(item);

            return true;
        }

        await this.erase(item.id);

        if (item.priority === TIMELAPSE) {
            this.timelapseUploadedCount += 1;
        } else {
            this.uploadedCount += 1;
        }

        return true;
    }

    dropPresign(item) {
        item.stage = 'queued';
        item.mediaId = null;
        item.store = null;
        item.url = null;
        item.headers = null;
        item.validUntil = null;
    }

    goOffline(now) {
        this.offline = true;
        this.offlineAttempts += 1;
        this.retryAt = now + backoff(OFFLINE_BACKOFF_MS, this.offlineAttempts);
    }

    /**
     * The store gave no readable answer: a refused or dropped connection, a name that does not resolve - and in a
     * browser also any store error whose answer has no CORS headers (a failed preflight looks the same), so a store
     * that is down looks exactly like this, never like a 5xx. The pause is an offline one either way. While the browser
     * says it is online, the store is the suspect: the failure is kept for the next presign (`previousFailure` with
     * status 0, so the server's circuit breaker can send uploads to its other store) and from the second failure on the
     * item gets a fresh URL. A phone the browser knows to be offline blames no store and keeps its URL.
     *
     * An upload aborted after uploadTimeoutMs() (`timedOut`) is the same "no answer", but gets a fresh URL at once: it
     * already waited its whole bound, and waiting once more for the same store would double the time until the next
     * presign tells the circuit breaker - a store that hangs is left within ~20 s instead of ~40 s.
     */
    async unreachable(item, { timedOut = false } = {}) {
        this.goOffline(this.now());

        if (this.isOnline()) {
            item.lastFailure = { status: 0, store: item.store, mediaId: item.mediaId };
            item.attempts += 1;

            if (timedOut || item.attempts >= 2) {
                this.dropPresign(item);
            }

            await this.write(item);
        }

        return 'stop';
    }

    cancelTimer() {
        if (this.timer !== null) {
            this.cancel(this.timer);
            this.timer = null;
        }
    }

    scheduleNext(lockRetry) {
        this.cancelTimer();

        if (this.closed || !this.autoFlush || this.blocked !== null) {
            return;
        }

        const pending = this.items.filter((item) => item.state === 'pending');

        if (pending.length === 0) {
            return;
        }

        const now = this.now();
        const at = lockRetry
            ? now + LOCK_RETRY_MS
            : Math.max(this.retryAt, Math.min(...pending.map((item) => this.readyAt(item))));

        this.timer = this.schedule(() => {
            this.timer = null;
            this.flush();
        }, Math.max(0, at - now));
    }
}

/**
 * A media outbox over the device's store (IndexedDB, or memory where it is missing) and the tab lock - pruned (old and
 * refused items leave the device), loaded.
 *
 * @param {object} options     MediaOutbox's options (`storage` / `lock`: the device's by default)
 * @param {IDBFactory|null} [options.indexedDB]
 * @returns {Promise<MediaOutbox>}
 */
export async function openMediaOutbox({ indexedDB = globalThis.indexedDB, ...options }) {
    const storage = options.storage ?? (await createMediaStorage(indexedDB)) ?? createMediaMemoryStorage();
    const outbox = new MediaOutbox({ ...options, storage, lock: options.lock ?? createTabLock(MEDIA_LOCK) });
    await outbox.prune();
    await outbox.load();

    return outbox;
}
