// Runs the participant page's outboxes - assets/online/event_outbox.js (events) and assets/online/media_outbox.js
// (photos and bursts straight to object storage) - through their scenarios on in-memory stores, a fake clock and
// timers, a fake API and a fake object store, and prints {scenario: "ok" | error} as JSON.
// tests/OnlineOutboxScriptTest.php asserts every one is "ok".

import assert from 'node:assert/strict';
import {
    BATCH_SIZE,
    createBeforeUnloadHandler,
    createEventsStorage,
    createMemoryStorage,
    createTabLock,
    EVENTS_DATABASE,
    EventOutbox,
    LOCK_RETRY_MS,
    OFFLINE_BACKOFF_MS,
    uuidv7,
} from '../assets/online/event_outbox.js';
import {
    BURST_CONTENT_TYPE,
    createMediaMemoryStorage,
    createMediaStorage,
    GROWING_MS,
    MAX_AGE_MS,
    MAX_PRESIGNS_IN_A_ROW,
    MEDIA_DATABASE,
    MediaOutbox,
    openMediaOutbox,
    putToStore,
    REFUSED_LISTED,
    TIMELAPSE_MAX_AGE_MS,
    UPLOAD_TIMEOUT_FLOOR_MS,
    uploadTimeoutMs,
} from '../assets/online/media_outbox.js';
import {
    buildChunk,
    FRAMES_PER_CHUNK,
    TIMELAPSE_EVERY_MS,
    TimelapseCapture,
    timelapseCapturing,
} from '../assets/online/timelapse.js';

const ROUND = '018d0020-0000-0000-0000-000000000101';
const START = 1_800_000_000_000;

async function settle() {
    for (let i = 0; i < 30; i++) {
        await new Promise((resolve) => setImmediate(resolve));
    }
}

/**
 * A fake clock with timers: advance() moves it, running every timer that comes due on the way, in order.
 */
function world() {
    const clock = { now: START };
    const timers = [];

    async function advance(ms) {
        const until = clock.now + ms;

        for (;;) {
            timers.sort((a, b) => a.at - b.at);
            const next = timers[0];

            if (next === undefined || next.at > until) {
                break;
            }

            timers.shift();
            clock.now = Math.max(clock.now, next.at);
            next.task();
            await settle();
        }

        clock.now = until;
        await settle();
    }

    return {
        clock,
        timers,
        now: () => clock.now,
        schedule: (task, ms) => {
            const timer = { task, at: clock.now + ms, ms };
            timers.push(timer);

            return timer;
        },
        cancel: (timer) => {
            const index = timers.indexOf(timer);

            if (index >= 0) {
                timers.splice(index, 1);
            }
        },
        advance,
    };
}

/**
 * Web Locks shared by the tabs of one fake browser.
 */
function fakeLocks() {
    const held = new Set();

    return {
        request: async (name, options, task) => {
            if (held.has(name)) {
                return task(null);
            }

            held.add(name);

            try {
                return await task({ name });
            } finally {
                held.delete(name);
            }
        },
    };
}

// ---- events

let eventCounter = 0;

function event(type = 'finish.button', extra = {}) {
    eventCounter += 1;

    return {
        id: `0199e0a0-0000-7000-8000-${String(eventCounter).padStart(12, '0')}`,
        type,
        roundId: ROUND,
        clientMs: 1_792_002_832_345 + eventCounter,
        perfMs: 2_832_345.5,
        offsetMs: -1234.5,
        rttMs: 38,
        data: {},
        ...extra,
    };
}

/**
 * The events endpoint: answers `answers` first (one per request; 'decide' = the normal answer), then acknowledges or
 * refuses each event by `decide(event)` ('ack' | {refused: reason} | 'silent'). A function answer is called with the
 * events.
 */
function eventsServer(w) {
    const server = {
        requests: [],
        times: [],
        answers: [],
        log: null,
        decide: () => 'ack',
        async send(events) {
            server.log?.push('send');
            server.requests.push(JSON.parse(JSON.stringify(events)));
            server.times.push(w.clock.now);

            if (server.answers.length > 0) {
                const answer = server.answers.shift();

                if (answer !== 'decide') {
                    return typeof answer === 'function' ? answer(events) : answer;
                }
            }

            const acks = [];
            const refused = [];

            for (const sent of events) {
                const verdict = server.decide(sent);

                if (verdict === 'ack') {
                    acks.push(sent.id);
                } else if (verdict !== 'silent') {
                    refused.push({ id: sent.id, reason: verdict.refused });
                }
            }

            return { kind: 'ok', status: 200, data: { serverNowMs: w.clock.now, acks, refused } };
        },
    };

    return server;
}

function eventsSetup({ storage = createMemoryStorage(), scope = 'participant-1', lock = null, autoFlush = false, batchSize = undefined, w = world() } = {}) {
    const server = eventsServer(w);
    const counter = { changes: 0 };
    const outbox = new EventOutbox({
        storage,
        send: (events) => server.send(events),
        scope,
        now: w.now,
        lock,
        schedule: w.schedule,
        cancel: w.cancel,
        onChange: () => {
            counter.changes += 1;
        },
        autoFlush,
        batchSize,
    });

    return { outbox, server, w, storage, counter };
}

// ---- media

function photo(name, size = 100, type = 'image/jpeg') {
    return new Blob([name.padEnd(size, '.')], { type });
}

/**
 * The media endpoint (presign), the object store (PUT) and the page's report, with what each was asked.
 */
function mediaWorld(w = world()) {
    const api = { presigns: [], presignAnswers: [], reports: [], reportFails: 0, nextMediaId: 1, lifetimeMs: 5 * 60_000, serverAheadMs: 0 };
    const store = { puts: [], answers: [], objects: new Map() };

    const presign = async (input) => {
        api.presigns.push(JSON.parse(JSON.stringify(input)));

        if (api.presignAnswers.length > 0) {
            const answer = api.presignAnswers.shift();

            if (answer !== 'default') {
                return answer;
            }
        }

        const mediaId = `m${api.nextMediaId++}`;
        const serverNowMs = w.clock.now + api.serverAheadMs;

        return {
            kind: 'ok',
            status: 200,
            data: {
                serverNowMs,
                mediaId,
                store: 'primary',
                method: 'PUT',
                url: `https://objects.test/online/${mediaId}`,
                headers: { 'Content-Type': input.contentType, 'Content-Length': String(input.bytes) },
                expiresAtMs: serverNowMs + api.lifetimeMs,
            },
        };
    };

    const put = async (url, headers, blob, { method } = {}) => {
        store.puts.push({ url, headers, blob, method, at: w.clock.now });

        if (store.answers.length > 0) {
            const answer = store.answers.shift();

            if (answer === 'offline') {
                throw new TypeError('Failed to fetch');
            }

            if (answer !== 'default') {
                return answer;
            }
        }

        store.objects.set(url, await blob.text());

        return { status: 200 };
    };

    const reportUploaded = async (report) => {
        if (api.reportFails > 0) {
            api.reportFails -= 1;
            throw new Error('the event could not be stored');
        }

        api.reports.push(JSON.parse(JSON.stringify(report)));
    };

    return { w, api, store, presign, put, reportUploaded };
}

function mediaSetup({ storage = createMediaMemoryStorage(), estimate = null, maxBytes = undefined, maxTimelapseBytes = undefined, autoFlush = false, lock = null, scope = 'participant-1', w = world(), quotaShare = undefined, isOnline = undefined, onTimelapseRefused = undefined } = {}) {
    const media = mediaWorld(w);
    let ids = 0;
    const outbox = new MediaOutbox({
        storage,
        presign: media.presign,
        put: media.put,
        reportUploaded: media.reportUploaded,
        scope,
        now: w.now,
        lock,
        schedule: w.schedule,
        cancel: w.cancel,
        estimate,
        maxBytes,
        maxTimelapseBytes,
        quotaShare,
        autoFlush,
        isOnline,
        onTimelapseRefused,
        newId: () => `item-${scope}-${++ids}`,
    });

    return { ...media, outbox, storage };
}

function presignedIds(api) {
    return api.presigns.map((input) => `${input.kind}@${input.takenMs}`);
}

const scenarios = {
    // ---- the event outbox

    async 'events: stored before the network sees them'() {
        const log = [];
        const memory = createMemoryStorage();
        const storage = {
            ...memory,
            put: async (item) => {
                log.push('put');
                await memory.put(item);
            },
        };
        const { outbox, server } = eventsSetup({ storage, autoFlush: true });
        server.log = log;

        const stored = await outbox.enqueue(event());
        await outbox.flush();

        assert.deepEqual(stored.persisted, true);
        assert.deepEqual(log.slice(0, 2), ['put', 'send']);
        assert.equal(outbox.hasUnsent(), false);
    },

    async 'events: batches of 50 in the order stored; acknowledged ones leave the device'() {
        const { outbox, server, storage } = eventsSetup();
        const ids = [];

        for (let index = 0; index < 120; index++) {
            const sent = event();
            ids.push(sent.id);
            await outbox.enqueue(sent);
        }

        assert.equal(outbox.pendingCount(), 120);
        assert.equal(server.requests.length, 0, 'nothing sent without autoFlush');
        await outbox.flush();

        assert.deepEqual(server.requests.map((request) => request.length), [BATCH_SIZE, BATCH_SIZE, 20]);
        assert.deepEqual(server.requests.flat().map((sent) => sent.id), ids);
        assert.deepEqual(server.requests[0][0], { ...server.requests[0][0], type: 'finish.button', roundId: ROUND, offsetMs: -1234.5 }, 'sent as enqueued');
        assert.equal(outbox.pendingCount(), 0);
        assert.equal((await storage.getAll()).length, 0);
    },

    async 'events: refused ones are kept aside with the reason; one the answer says nothing of goes again, alone'() {
        const { outbox, server, storage, w } = eventsSetup();
        const ok = event();
        const unknown = event('finish.dance');
        const silent = event();
        server.decide = (sent) => (sent.id === unknown.id ? { refused: 'unknown_type' } : (sent.id === silent.id ? 'silent' : 'ack'));

        for (const sent of [ok, unknown, silent]) {
            await outbox.enqueue(sent);
        }

        await outbox.flush();

        assert.deepEqual(outbox.refusedEvents().map((refused) => [refused.id, refused.reason, refused.event.type]), [[unknown.id, 'unknown_type', 'finish.dance']]);
        assert.equal(outbox.pendingCount(), 1);
        assert.equal(outbox.status().refused, 1);
        assert.deepEqual((await storage.getAll()).map((item) => [item.id, item.state]).sort(), [[silent.id, 'pending'], [unknown.id, 'refused']].sort());

        // Not before its pause; then alone
        server.decide = () => 'ack';
        await outbox.flush();
        assert.equal(server.requests.length, 1);
        w.clock.now += 5000;
        await outbox.flush();
        assert.deepEqual(server.requests[1].map((sent) => sent.id), [silent.id]);
        assert.equal(outbox.pendingCount(), 0);
        assert.equal(outbox.refusedEvents().length, 1, 'refused ones stay until a fix');

        // A fix arrived: refused events go again
        await outbox.requeueRefused();
        assert.deepEqual(server.requests[2].map((sent) => sent.id), [unknown.id]);
        assert.equal(outbox.refusedEvents().length, 0);
    },

    async 'events: offline - again after 1 s, 2 s, 4 s … at most 30 s, by itself; online() sends at once'() {
        const { outbox, server, w } = eventsSetup({ autoFlush: true });
        server.answers.push(...Array(8).fill({ kind: 'offline' }));

        await outbox.enqueue(event());
        await outbox.flush();
        assert.equal(server.requests.length, 1);
        assert.equal(outbox.status().offline, true);

        for (const pause of [...OFFLINE_BACKOFF_MS, 30_000]) {
            const before = server.requests.length;
            await w.advance(pause - 1);
            assert.equal(server.requests.length, before, `not before ${pause} ms`);
            await w.advance(1);
            assert.equal(server.requests.length, before + 1, `after ${pause} ms`);
        }

        // The browser says it is back: no waiting for the 30 s
        await w.advance(1000);
        const before = server.requests.length;
        await outbox.online();
        assert.equal(server.requests.length, before + 1);
        assert.equal(outbox.hasUnsent(), false);
        assert.equal(outbox.status().offline, false);
        assert.equal(w.timers.length, 0, 'nothing left to retry');
    },

    async 'events: a busy server (429) is waited for as long as its Retry-After asks - nothing refused; without one, a growing pause'() {
        const { outbox, server, w } = eventsSetup();
        server.answers.push({ kind: 'server', status: 429, busy: true, retryAfter: 30_000 });
        await outbox.enqueue(event());
        await outbox.enqueue(event());

        await outbox.flush();
        assert.equal(server.requests.length, 1);
        assert.equal(outbox.status().busy, true);
        assert.equal(outbox.status().waitingUntil, START + 30_000);
        assert.equal(outbox.refusedEvents().length, 0);

        w.clock.now += 29_999;
        await outbox.flush();
        assert.equal(server.requests.length, 1, 'Retry-After honoured');
        w.clock.now += 1;
        await outbox.flush();
        assert.equal(server.requests.length, 2);
        assert.equal(server.requests[1].length, 2, 'still one batch');
        assert.equal(outbox.hasUnsent(), false);

        // No Retry-After: 5 s, then 15 s
        server.answers.push({ kind: 'server', status: 429, busy: true, retryAfter: null }, { kind: 'server', status: 403, busy: true, retryAfter: null });
        await outbox.enqueue(event());
        await outbox.flush();
        w.clock.now += 5000;
        await outbox.flush();
        assert.equal(server.requests.length, 4);
        w.clock.now += 14_999;
        await outbox.flush();
        assert.equal(server.requests.length, 4);
        w.clock.now += 1;
        await outbox.flush();
        assert.equal(server.requests.length, 5);
        assert.equal(outbox.hasUnsent(), false);
    },

    async 'events: a server error pauses everything, then one at a time - an event the server keeps choking on never holds the others back'() {
        const { outbox, server, w } = eventsSetup();
        const first = event();
        const broken = event();
        const third = event();
        server.answers.push((events) => (events.some((sent) => sent.id === broken.id)
            ? { kind: 'server', status: 500, retryAfter: null, busy: false }
            : { kind: 'ok', status: 200, data: { acks: events.map((sent) => sent.id), refused: [] } }));

        for (const sent of [first, broken, third]) {
            await outbox.enqueue(sent);
        }

        // Every answer from the same rule
        const rule = server.answers[0];
        server.answers = [];
        server.send = async (events) => {
            server.requests.push(events.map((sent) => sent.id));
            server.times.push(w.clock.now);

            return rule(events);
        };

        await outbox.flush();
        assert.deepEqual(server.requests, [[first.id, broken.id, third.id]]);
        assert.equal(outbox.status().waitingUntil, START + 5000, 'everything pauses 5 s');

        for (let round = 0; round < 6; round++) {
            w.clock.now += 120_000;
            await outbox.flush();
        }

        assert.equal(outbox.pendingCount(), 1, 'the others went through');
        assert.ok(server.requests.some((request) => request.length === 1 && request[0] === first.id));
        assert.ok(server.requests.some((request) => request.length === 1 && request[0] === third.id));
        const firstAlone = server.requests.findIndex((request) => request.length === 1 && request[0] === broken.id);
        assert.ok(firstAlone > 0);
        assert.ok(
            server.requests.slice(firstAlone).every((request) => !request.includes(broken.id) || request.length === 1),
            'once it failed alone, it is only ever sent alone',
        );

        // A fresh event is not held up by it
        const fresh = event();
        await outbox.enqueue(fresh);
        w.clock.now += 120_000;
        await outbox.flush();
        assert.ok(server.requests.some((request) => request.length === 1 && request[0] === fresh.id) || server.requests.some((request) => request.includes(fresh.id) && !request.includes(broken.id)));
        assert.equal(outbox.pendingCount(), 1);
    },

    async 'events: a 400 for the whole request is narrowed down to the event it is about'() {
        const { outbox, server } = eventsSetup();
        const good = event();
        const bad = event('finish.button', { clientMs: 'yesterday' });
        const later = event();
        server.answers.push(...Array(10).fill((events) => (events.some((sent) => sent.id === bad.id)
            ? { kind: 'client', status: 400, data: { error: 'invalid_json' } }
            : { kind: 'ok', status: 200, data: { acks: events.map((sent) => sent.id), refused: [] } })));

        for (const sent of [good, bad, later]) {
            await outbox.enqueue(sent);
        }

        await outbox.flush();

        assert.deepEqual(server.requests.map((request) => request.length), [3, 1, 2, 1, 1]);
        assert.deepEqual(outbox.refusedEvents().map((refused) => [refused.id, refused.reason]), [[bad.id, 'invalid_json']]);
        assert.equal(outbox.pendingCount(), 0);
        assert.equal(outbox.status().waitingUntil, null, 'no pause on the way');
    },

    async 'events: the link died (unknown_link) - nothing is sent, nothing lost, until retryNow()'() {
        const { outbox, server } = eventsSetup();
        server.answers.push({ kind: 'client', status: 404, data: { error: 'unknown_link' } });
        await outbox.enqueue(event());
        await outbox.enqueue(event());

        await outbox.flush();
        assert.equal(outbox.status().blocked, 'unknown_link');
        await outbox.flush();
        assert.equal(server.requests.length, 1);
        assert.equal(outbox.pendingCount(), 2);
        assert.equal(outbox.refusedEvents().length, 0);

        await outbox.retryNow();
        assert.equal(server.requests.length, 2);
        assert.equal(outbox.hasUnsent(), false);
        assert.equal(outbox.status().blocked, null);
    },

    async 'events: one tab sends - the other tab\'s events go out with the lock holder or once it looks again'() {
        const storage = createMemoryStorage();
        const locks = fakeLocks();
        const w = world();
        const tabA = eventsSetup({ storage, w, lock: createTabLock('msp-online-events', { locks }) });
        const tabB = eventsSetup({ storage, w, lock: createTabLock('msp-online-events', { locks }), autoFlush: true });

        // Tab A is in the middle of sending when tab B stores an event
        let release;
        tabA.server.answers.push(() => new Promise((resolve) => {
            release = resolve;
        }));
        const first = event();
        await tabA.outbox.enqueue(first);
        const sending = tabA.outbox.flush();
        await settle();
        assert.equal(tabA.server.requests.length, 1);

        const second = event();
        await tabB.outbox.enqueue(second);
        await settle();
        assert.equal(tabB.server.requests.length, 0, 'no second sending tab');
        assert.ok(w.timers.some((timer) => timer.ms === LOCK_RETRY_MS), 'it looks again shortly');

        release({ kind: 'ok', status: 200, data: { acks: [first.id], refused: [] } });
        await sending;
        assert.deepEqual(tabA.server.requests.flat().map((sent) => sent.id), [first.id]);

        await w.advance(LOCK_RETRY_MS);
        assert.deepEqual(tabB.server.requests.flat().map((sent) => sent.id), [second.id]);
        assert.equal((await storage.getAll()).length, 0);

        // Every tab reads the shared store: an event stored by B is sent by A's next round
        const third = event();
        tabB.outbox.autoFlush = false;
        await tabB.outbox.enqueue(third);
        await tabA.outbox.flush();
        assert.deepEqual(tabA.server.requests.flat().map((sent) => sent.id), [first.id, third.id]);
        await tabB.outbox.load();
        assert.equal(tabB.outbox.hasUnsent(), false);
    },

    async 'events: a reload - a new outbox over the same store sends what the old one left; refused ones stay aside'() {
        const storage = createMemoryStorage();
        const before = eventsSetup({ storage });
        const refused = event('consent.given');
        const unanswered = event();
        before.server.decide = (sent) => (sent.id === refused.id ? { refused: 'invalid_fields' } : 'silent');
        await before.outbox.enqueue(refused);
        await before.outbox.enqueue(unanswered);
        await before.outbox.flush();
        const notSent = event('timeup.pieces');
        await before.outbox.enqueue(notSent);
        before.outbox.close();

        // The page reloads
        const after = eventsSetup({ storage, w: before.w });
        await after.outbox.load();
        assert.equal(after.outbox.pendingCount(), 2);
        assert.deepEqual(after.outbox.refusedEvents().map((item) => [item.id, item.reason]), [[refused.id, 'invalid_fields']]);

        await after.outbox.flush();
        assert.deepEqual(after.server.requests, [[{ ...notSent }]].map((request) => request.map((sent) => JSON.parse(JSON.stringify(sent)))));
        before.w.clock.now += 5000;
        await after.outbox.flush();
        assert.deepEqual(after.server.requests[1].map((sent) => sent.id), [unanswered.id]);
        assert.equal(after.outbox.pendingCount(), 0);
        assert.equal(after.outbox.refusedEvents().length, 1);
    },

    async 'events: a Done made offline keeps its id and moment over a closed page - sent minutes later exactly as it was stored'() {
        const storage = createMemoryStorage();
        const before = eventsSetup({ storage });
        before.server.answers = [{ kind: 'offline' }];
        const done = event('finish.button');
        await before.outbox.enqueue(done);
        await before.outbox.flush();
        assert.equal(before.outbox.isPending(done.id), true);
        before.outbox.close();

        // The page is closed, opened again three minutes later - still offline, then back
        before.w.clock.now += 180_000;
        const after = eventsSetup({ storage, w: before.w });
        await after.outbox.load();
        assert.equal(after.outbox.isPending(done.id), true);
        after.server.answers = [{ kind: 'offline' }];
        await after.outbox.flush();
        before.w.clock.now += 60_000;
        await after.outbox.flush();

        assert.deepEqual(after.server.requests.at(-1), [JSON.parse(JSON.stringify(done))], 'never stamped again');
        assert.equal(after.outbox.isPending(done.id), false);
    },

    async 'events: a store that refuses writes - sent from memory all the same'() {
        const memory = createMemoryStorage();
        const storage = {
            ...memory,
            put: async () => {
                throw new DOMException('full', 'QuotaExceededError');
            },
        };
        const { outbox, server } = eventsSetup({ storage });

        const stored = await outbox.enqueue(event());
        assert.equal(stored.persisted, false);
        assert.equal(outbox.pendingCount(), 1);

        await outbox.flush();
        assert.equal(server.requests.length, 1);
        assert.equal(outbox.hasUnsent(), false);
        assert.equal(outbox.status().storageFailed, true);
    },

    async 'events: the same id twice is stored once; the counts, onChange and the leave-page warning follow the queue'() {
        const { outbox, counter } = eventsSetup();
        const tap = event();

        const storing = outbox.enqueue(tap);
        assert.equal(outbox.pendingCount(), 1, 'counted while it is being stored');
        await storing;
        assert.equal((await outbox.enqueue({ ...tap })).duplicate, true);
        assert.equal(outbox.pendingCount(), 1);
        assert.ok(counter.changes > 0);
        await assert.rejects(outbox.enqueue({ type: 'finish.button' }), TypeError);

        const warn = createBeforeUnloadHandler(() => outbox.hasUnsent());
        const leaving = { prevented: false, returnValue: undefined, preventDefault() { this.prevented = true; } };
        assert.equal(warn(leaving), '');
        assert.equal(leaving.prevented, true);
        assert.equal(leaving.returnValue, '');

        await outbox.flush();
        const calm = { prevented: false, preventDefault() { this.prevented = true; } };
        assert.equal(warn(calm), undefined);
        assert.equal(calm.prevented, false);
    },

    async 'events: isPending() - on its way while stored, queued or sent; no more once acknowledged or refused'() {
        const { outbox, server } = eventsSetup();
        const ready = event('device.ready');
        const refusedOne = event('finish.button');

        assert.equal(outbox.isPending(ready.id), false, 'never here');
        const storing = outbox.enqueue(ready);
        assert.equal(outbox.isPending(ready.id), true, 'while it is being stored');
        await storing;
        await outbox.enqueue(refusedOne);
        assert.equal(outbox.isPending(ready.id), true, 'queued');

        server.decide = (sent) => (sent.id === refusedOne.id ? { refused: 'wrong_round' } : 'ack');
        await outbox.flush();

        assert.equal(outbox.isPending(ready.id), false, 'acknowledged - the server stored it');
        assert.equal(outbox.isPending(refusedOne.id), false, 'refused - nothing more to wait for');
    },

    async 'events: another participant\'s events on this device are never sent'() {
        const storage = createMemoryStorage();
        const other = eventsSetup({ storage, scope: 'participant-2' });
        await other.outbox.enqueue(event());

        const mine = eventsSetup({ storage, scope: 'participant-1' });
        await mine.outbox.load();
        await mine.outbox.flush();

        assert.equal(mine.server.requests.length, 0);
        assert.equal(mine.outbox.pendingCount(), 0);
        assert.equal(await mine.outbox.foreignCount(), 1);
    },

    async 'events: a UUIDv7 - version 7, the RFC variant, the moment in its first 48 bits'() {
        const ms = 1_792_002_832_345;
        const id = uuidv7(ms, (bytes) => bytes.fill(0xab));

        assert.match(id, /^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/);
        assert.equal(parseInt(id.replace(/-/g, '').slice(0, 12), 16), ms);
        assert.ok(uuidv7(ms) < uuidv7(ms + 1), 'ids sort by their moment');
        assert.notEqual(uuidv7(ms), uuidv7(ms), 'random apart from the moment');
    },

    async 'the IndexedDB stores open their own databases - never the referees\' outbox'() {
        const opened = [];
        const factory = {
            open(name, version) {
                opened.push([name, version]);
                const request = {};
                const database = {
                    objectStoreNames: { contains: () => false },
                    createObjectStore: () => ({}),
                };
                setImmediate(() => {
                    request.result = database;
                    request.onupgradeneeded?.();
                    request.onsuccess();
                });

                return request;
            },
        };

        const events = await createEventsStorage(factory);
        const media = await createMediaStorage(factory);

        assert.deepEqual(opened, [[EVENTS_DATABASE, 1], [MEDIA_DATABASE, 1]]);
        assert.equal(events.persistent, true);
        assert.equal(media.persistent, true);
        assert.equal(await createEventsStorage(null), null);
        assert.equal(await createMediaStorage(undefined), null);
    },

    // ---- the media outbox

    async 'media: stored first, presigned, uploaded, reported, gone - the blob leaves the device once the store has it'() {
        const log = [];
        const memory = createMediaMemoryStorage();
        const storage = {
            ...memory,
            put: async (item) => {
                log.push(`store:${item.stage}:${item.blob === null ? 'no-blob' : 'blob'}`);
                await memory.put(item);
            },
        };
        const { outbox, api, store } = mediaSetup({ storage });
        const tapId = event().id;
        const blob = photo('finish-photo', 1500);

        const stored = await outbox.enqueue({ kind: 'button', blob, takenMs: START - 500, eventId: tapId, roundId: ROUND });
        assert.deepEqual([stored.persisted, stored.dropped], [true, false]);
        assert.deepEqual(log, ['store:queued:blob'], 'on the device before any request');

        await outbox.flush();

        assert.deepEqual(api.presigns, [{
            kind: 'button',
            takenMs: START - 500,
            bytes: 1500,
            contentType: 'image/jpeg',
            eventId: tapId,
            roundId: ROUND,
            itemId: stored.id,
            previousFailure: null,
        }]);
        assert.equal(store.puts.length, 1);
        assert.equal(store.puts[0].url, 'https://objects.test/online/m1');
        assert.equal(store.puts[0].method, 'PUT');
        assert.equal(store.puts[0].blob, blob);
        assert.deepEqual(store.puts[0].headers, { 'Content-Type': 'image/jpeg', 'Content-Length': '1500' });
        assert.deepEqual(api.reports, [{ mediaId: 'm1', bytes: 1500, manifest: null, kind: 'button', takenMs: START - 500, eventId: tapId, roundId: ROUND, store: 'primary', contentType: 'image/jpeg', itemId: stored.id }]);
        assert.deepEqual(log, ['store:queued:blob', 'store:presigned:blob', 'store:uploaded:no-blob']);
        assert.equal((await memory.getAll()).length, 0);
        assert.equal(outbox.pendingCount(), 0);
        assert.equal(outbox.status().uploaded, 1);
        assert.equal(outbox.queuedBytes(), 0);
    },

    async 'media: critical items first, oldest first - then periodic photos, newest first'() {
        const { outbox, api } = mediaSetup();
        await outbox.enqueue({ kind: 'periodic', blob: photo('p1'), takenMs: 1000 });
        await outbox.enqueue({ kind: 'periodic', blob: photo('p2'), takenMs: 31_000 });
        await outbox.enqueue({ kind: 'button', blob: photo('b1'), takenMs: 40_000 });
        await outbox.enqueue({ kind: 'candidate', blob: photo('c1'), takenMs: 20_000 });
        await outbox.enqueue({ kind: 'periodic', blob: photo('p3'), takenMs: 61_000 });
        await outbox.enqueue({ kind: 'end', blob: photo('e1'), takenMs: 60_000 });

        await outbox.flush();

        assert.deepEqual(presignedIds(api), ['candidate@20000', 'button@40000', 'end@60000', 'periodic@61000', 'periodic@31000', 'periodic@1000']);
        assert.equal(api.reports.length, 6);
    },

    async 'media: a URL that ended while the phone was offline is presigned again - by the presign answer\'s own clock'() {
        // The phone's clock is three hours ahead of the server's: expiresAtMs alone would look long gone
        const { outbox, api, store, w } = mediaSetup({ autoFlush: true, isOnline: () => false });
        api.serverAheadMs = -3 * 3_600_000;
        store.answers.push(...Array(40).fill('offline'));

        await outbox.enqueue({ kind: 'start', blob: photo('start'), takenMs: START });
        await settle();
        assert.equal(api.presigns.length, 1);
        assert.equal(store.puts.length, 1);

        await w.advance(1000);
        assert.equal(store.puts.length, 2);
        assert.equal(api.presigns.length, 1, 'still valid: the same URL again');
        assert.equal(store.puts[1].url, store.puts[0].url);

        // Six minutes offline: the 5-minute URL ends - a new one before the next try
        await w.advance(6 * 60_000);
        assert.equal(api.presigns.length, 2);
        assert.equal(store.puts.at(-1).url, 'https://objects.test/online/m2');

        store.answers = [];
        await outbox.online();
        assert.equal(api.reports.length, 1);
        assert.equal(api.reports[0].mediaId, 'm2');
    },

    async 'media: the store refusing a URL (403) gets a fresh one at once; refused again and again - a pause'() {
        const { outbox, api, store, w } = mediaSetup();
        store.answers.push({ status: 403 });
        await outbox.enqueue({ kind: 'candidate', blob: photo('c'), takenMs: START });

        await outbox.flush();
        assert.equal(api.presigns.length, 2);
        assert.deepEqual(store.puts.map((upload) => upload.url), ['https://objects.test/online/m1', 'https://objects.test/online/m2']);
        assert.equal(api.reports[0].mediaId, 'm2');

        // A store that refuses every fresh URL
        store.answers.push(...Array(MAX_PRESIGNS_IN_A_ROW + 1).fill({ status: 403 }));
        await outbox.enqueue({ kind: 'button', blob: photo('b'), takenMs: START + 1 });
        await outbox.flush();
        assert.equal(api.presigns.length, 2 + MAX_PRESIGNS_IN_A_ROW);
        assert.equal(outbox.pendingCount(), 1);

        w.clock.now += 4999;
        await outbox.flush();
        assert.equal(api.presigns.length, 2 + MAX_PRESIGNS_IN_A_ROW, 'pausing');
        w.clock.now += 1;
        await outbox.flush();
        assert.equal(api.presigns.length, 3 + MAX_PRESIGNS_IN_A_ROW);
        store.answers = [];
        w.clock.now += 15_000;
        await outbox.flush();
        assert.equal(outbox.pendingCount(), 0, 'never dropped');
    },

    async 'media: offline during the upload - the same URL again while it is valid; online() goes at once'() {
        const { outbox, api, store } = mediaSetup({ isOnline: () => false });
        store.answers.push('offline');
        await outbox.enqueue({ kind: 'burst', blob: photo('burst', 4000), takenMs: START, manifest: [{ offset: 0, length: 4000, captureMs: START }] });

        await outbox.flush();
        assert.equal(outbox.status().offline, true);
        assert.equal(outbox.status().waitingUntil, START + 1000);

        await outbox.online();
        assert.equal(api.presigns.length, 1);
        assert.equal(store.puts.length, 2);
        assert.equal(store.puts[0].url, store.puts[1].url);
        assert.equal(api.reports.length, 1);
        assert.equal(outbox.status().offline, false);
        assert.equal(outbox.items.length, 0);
    },

    async 'media: a store that does not answer while the phone is online - from the second failure a fresh URL, the presign telling the breaker (status 0)'() {
        // The failover drill (spikes.md S5): a stopped store, or one answering errors without CORS headers, is a failed
        // fetch in a browser - never a 5xx the page could read
        const { outbox, api, store, w } = mediaSetup({ isOnline: () => true });
        store.answers.push('offline', { status: 0 });
        await outbox.enqueue({ kind: 'periodic', blob: photo('p'), takenMs: START });

        await outbox.flush();
        assert.equal(store.puts.length, 1);
        assert.equal(outbox.status().waitingUntil, START + 1000, 'the offline pause - the next try comes soon');
        assert.deepEqual(outbox.items[0].lastFailure, { status: 0, store: 'primary', mediaId: 'm1' });

        w.clock.now += 1000;
        await outbox.flush();
        assert.equal(store.puts.length, 2);
        assert.equal(store.puts[1].url, store.puts[0].url, 'the second try: the same URL');
        assert.equal(api.presigns.length, 1);

        w.clock.now += 2000;
        await outbox.flush();
        assert.equal(api.presigns.length, 2, 'then a fresh one');
        assert.deepEqual(api.presigns[1].previousFailure, { status: 0, store: 'primary', mediaId: 'm1' });
        assert.equal(store.puts[2].url, 'https://objects.test/online/m2');
        assert.equal(api.reports.length, 1);
        assert.equal(outbox.status().offline, false);
        assert.equal(outbox.items.length, 0);
    },

    async 'media: a phone the browser knows to be offline blames no store - the same URL, no previousFailure'() {
        const { outbox, api, store, w } = mediaSetup({ isOnline: () => false });
        store.answers.push('offline', 'offline', 'offline');
        await outbox.enqueue({ kind: 'button', blob: photo('b'), takenMs: START });

        await outbox.flush();
        w.clock.now += 1000;
        await outbox.flush();
        w.clock.now += 2000;
        await outbox.flush();
        assert.equal(store.puts.length, 3);
        assert.equal(new Set(store.puts.map((put) => put.url)).size, 1);
        assert.equal(api.presigns.length, 1);
        assert.equal(outbox.items[0].lastFailure, null);

        w.clock.now += 4000;
        await outbox.flush();
        assert.equal(api.presigns.length, 1);
        assert.equal(api.reports.length, 1);
    },

    async 'media: a busy API (429) is waited for as long as it asks; a server error pauses and the item waits its own turn'() {
        const { outbox, api, w } = mediaSetup();
        api.presignAnswers.push({ kind: 'server', status: 429, busy: true, retryAfter: 20_000 });
        await outbox.enqueue({ kind: 'start', blob: photo('s'), takenMs: START });

        await outbox.flush();
        assert.equal(outbox.status().busy, true);
        w.clock.now += 19_999;
        await outbox.flush();
        assert.equal(api.presigns.length, 1);
        w.clock.now += 1;
        await outbox.flush();
        assert.equal(api.reports.length, 1);

        api.presignAnswers.push({ kind: 'server', status: 500, busy: false, retryAfter: null });
        await outbox.enqueue({ kind: 'end', blob: photo('e'), takenMs: START + 1 });
        await outbox.flush();
        assert.equal(outbox.status().waitingUntil, w.clock.now + 5000);
        assert.equal(outbox.items[0].attempts, 1);
        w.clock.now += 5000;
        await outbox.flush();
        assert.equal(api.reports.length, 2);
    },

    async 'media: the store failing (5xx) - a pause; from the second failure a fresh URL, the presign telling which store failed'() {
        const { outbox, api, store, w } = mediaSetup();
        store.answers.push({ status: 503 }, { status: 503 });
        await outbox.enqueue({ kind: 'candidate', blob: photo('c'), takenMs: START });

        await outbox.flush();
        assert.equal(store.puts.length, 1);
        assert.equal(outbox.status().waitingUntil, START + 5000);

        w.clock.now += 5000;
        await outbox.flush();
        assert.equal(store.puts.length, 2);
        assert.equal(store.puts[1].url, store.puts[0].url, 'the second try: the same URL');
        assert.equal(api.presigns.length, 1);

        w.clock.now += 15_000;
        await outbox.flush();
        assert.equal(api.presigns.length, 2, 'then a fresh one');
        assert.deepEqual(api.presigns[1].previousFailure, { status: 503, store: 'primary', mediaId: 'm1' });
        assert.equal(store.puts[2].url, 'https://objects.test/online/m2');
        assert.equal(api.reports.length, 1);
    },

    async 'media: quota pressure thins periodic photos evenly, keeps the newest; critical items are never dropped'() {
        const box = {};
        const { outbox } = mediaSetup({ estimate: async () => ({ usage: box.base + box.outbox.queuedBytes(), quota: 1000 }), quotaShare: 0.8 });
        box.outbox = outbox;
        box.base = 0;

        for (let second = 0; second <= 180; second += 30) {
            await outbox.enqueue({ kind: 'periodic', blob: photo(`p${second}`), takenMs: second * 1000 });
        }

        const periodic = () => outbox.items.filter((item) => item.kind === 'periodic').map((item) => item.takenMs / 1000);

        for (const second of [210, 240, 270, 300, 330]) {
            const stored = await outbox.enqueue({ kind: 'periodic', blob: photo(`p${second}`), takenMs: second * 1000 });
            assert.equal(stored.dropped, false);
        }

        assert.deepEqual(periodic(), [0, 60, 120, 180, 240, 270, 300, 330], 'every other one of the oldest went');
        assert.equal(outbox.status().thinned, 4);

        // A finish photo bigger than what is left: periodic photos make room, the newest stays
        const finish = await outbox.enqueue({ kind: 'button', blob: photo('button', 450), takenMs: 340_000 });
        assert.deepEqual([finish.persisted, finish.dropped], [true, false]);
        assert.ok(periodic().includes(330));
        assert.ok(outbox.queuedBytes() <= 800);

        // Something else fills the quota: no periodic photo fits any more - a critical one is kept regardless
        box.base = 950;
        const late = await outbox.enqueue({ kind: 'periodic', blob: photo('late'), takenMs: 400_000 });
        assert.equal(late.dropped, true);
        const end = await outbox.enqueue({ kind: 'end', blob: photo('end'), takenMs: 401_000 });
        assert.equal(end.dropped, false);
        assert.ok(outbox.items.some((item) => item.kind === 'button'));
        assert.ok(outbox.items.some((item) => item.kind === 'end'));
    },

    async 'media: without an estimate the outbox\'s own budget thins the same way'() {
        const { outbox } = mediaSetup({ maxBytes: 300 });

        for (const second of [0, 30, 60, 90]) {
            await outbox.enqueue({ kind: 'periodic', blob: photo(`p${second}`), takenMs: second * 1000 });
        }

        assert.deepEqual(outbox.items.map((item) => item.takenMs / 1000), [0, 60, 90]);
        assert.equal(outbox.queuedBytes(), 300);
    },

    async 'media: the store refuses to keep it - a critical item stays in memory and is uploaded anyway, a periodic one is dropped'() {
        const memory = createMediaMemoryStorage();
        const storage = {
            ...memory,
            put: async () => {
                throw new DOMException('full', 'QuotaExceededError');
            },
        };
        const { outbox, api } = mediaSetup({ storage });

        const critical = await outbox.enqueue({ kind: 'candidate', blob: photo('c'), takenMs: START });
        assert.deepEqual([critical.persisted, critical.dropped], [false, false]);
        const periodic = await outbox.enqueue({ kind: 'periodic', blob: photo('p'), takenMs: START });
        assert.equal(periodic.dropped, true);

        await outbox.flush();
        assert.deepEqual(api.reports.map((report) => report.kind), ['candidate']);
        assert.equal(outbox.status().storageFailed, true);
        assert.equal(outbox.hasUnsent(), false);
    },

    async 'media: a reload - an item uploaded but not reported is only reported; a presigned one keeps its URL'() {
        const storage = createMediaMemoryStorage();
        const w = world();
        const before = mediaSetup({ storage, w });
        before.api.reportFails = 1;
        before.store.answers.push('default', 'offline');
        await before.outbox.enqueue({ kind: 'candidate', blob: photo('reported-later'), takenMs: START });
        await before.outbox.enqueue({ kind: 'button', blob: photo('uploaded-later'), takenMs: START + 1 });
        await before.outbox.flush();

        const kept = await storage.getAll();
        const reportOnly = kept.find((item) => item.kind === 'candidate');
        assert.equal(reportOnly.stage, 'uploaded');
        assert.equal(reportOnly.blob, null, 'the bytes are in the store - not on the device');
        assert.equal(kept.find((item) => item.kind === 'button').stage, 'presigned');
        before.outbox.close();

        // The page reloads, a minute later
        w.clock.now += 60_000;
        const after = mediaSetup({ storage, w });
        await after.outbox.load();
        assert.equal(after.outbox.pendingCount(), 2);
        await after.outbox.flush();

        assert.equal(after.api.presigns.length, 0, 'nothing presigned again');
        assert.deepEqual(after.store.puts.map((upload) => upload.url), ['https://objects.test/online/m2'], 'the button photo with its URL');
        assert.deepEqual(after.api.reports.map((report) => [report.kind, report.mediaId]).sort(), [['button', 'm2'], ['candidate', 'm1']]);
        assert.equal((await storage.getAll()).length, 0);
    },

    async 'media: a refused item (media_too_large) is reported and leaves the device - the others go on'() {
        const { outbox, api, storage } = mediaSetup();
        api.presignAnswers.push({ kind: 'client', status: 422, data: { error: 'media_too_large' } });
        await outbox.enqueue({ kind: 'burst', blob: photo('huge', 3000), takenMs: START });
        await outbox.enqueue({ kind: 'button', blob: photo('ok'), takenMs: START + 1 });

        await outbox.flush();

        assert.deepEqual(outbox.refusedItems().map((item) => [item.kind, item.reason]), [['burst', 'media_too_large']]);
        assert.equal(outbox.status().refused, 1);
        assert.equal(api.reports.length, 1);
        assert.equal(outbox.pendingCount(), 0);
        assert.equal(outbox.queuedBytes(), 0, 'its blob does not stay');
        assert.deepEqual(await storage.getAll(), [], 'nothing of it on the device');

        assert.equal(await outbox.discardRefused(), 1);
        assert.deepEqual(outbox.refusedItems(), []);
        assert.equal(outbox.status().refused, 1, 'the count stays');
    },

    async 'media: the refusals listed are the newest - the count is all of them'() {
        const { outbox, api } = mediaSetup();

        for (let index = 0; index < REFUSED_LISTED + 5; index++) {
            api.presignAnswers.push({ kind: 'client', status: 422, data: { error: 'media_kind_unknown' } });
            await outbox.enqueue({ kind: 'periodic', blob: photo(`p${index}`), takenMs: START + index });
        }

        await outbox.flush();

        assert.equal(outbox.status().refused, REFUSED_LISTED + 5);
        assert.equal(outbox.refusedItems().length, REFUSED_LISTED);
        assert.equal(outbox.queuedBytes(), 0);
    },

    async 'media: a page opening the outbox drops what is older than 7 days and refused items an older page kept'() {
        const w = world();
        const day = 24 * 60 * 60 * 1000;
        const blob = photo('p');
        const item = (id, overrides = {}) => ({
            id,
            scope: 'participant-1',
            seq: 1,
            createdAt: w.clock.now,
            kind: 'periodic',
            priority: 'periodic',
            takenMs: w.clock.now,
            eventId: null,
            roundId: ROUND,
            contentType: 'image/jpeg',
            bytes: blob.size,
            manifest: null,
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
            nextAttemptAt: 0,
            presignsInARow: 0,
            lastFailure: null,
            ...overrides,
        });
        const storage = createMediaMemoryStorage([
            item('six-days', { seq: 3, createdAt: w.clock.now - 6 * day }),
            item('eight-days', { seq: 1, createdAt: w.clock.now - 8 * day }),
            item('refused-before', { seq: 2, state: 'refused', reason: 'media_too_large', refusedAt: w.clock.now - day }),
            item('another-participant-a-month-ago', { seq: 4, scope: 'participant-2', createdAt: w.clock.now - 30 * day }),
        ]);
        const media = mediaWorld(w);

        const outbox = await openMediaOutbox({
            storage,
            presign: media.presign,
            put: media.put,
            reportUploaded: media.reportUploaded,
            scope: 'participant-1',
            now: w.now,
            lock: async (task) => {
                await task();

                return true;
            },
            schedule: w.schedule,
            cancel: w.cancel,
            autoFlush: false,
        });

        assert.deepEqual((await storage.getAll()).map((stored) => stored.id), ['six-days']);
        assert.equal(outbox.pendingCount(), 1);
        assert.equal(outbox.status().refused, 0, 'an older page reported its refusals');
        assert.equal(MAX_AGE_MS, 7 * day);
        assert.equal(await outbox.prune(), 0, 'nothing more to drop');
    },

    async 'media: the link died - nothing is uploaded until retryNow()'() {
        const { outbox, api } = mediaSetup();
        api.presignAnswers.push({ kind: 'client', status: 404, data: { error: 'unknown_link' } });
        await outbox.enqueue({ kind: 'start', blob: photo('s'), takenMs: START });

        await outbox.flush();
        assert.equal(outbox.status().blocked, 'unknown_link');
        await outbox.flush();
        assert.equal(api.presigns.length, 1);
        assert.equal(outbox.pendingCount(), 1);

        await outbox.retryNow();
        assert.equal(api.reports.length, 1);
    },

    async 'media: a report that fails is tried again later - never another upload'() {
        const { outbox, api, store, w } = mediaSetup();
        api.reportFails = 1;
        await outbox.enqueue({ kind: 'end', blob: photo('end'), takenMs: START });

        await outbox.flush();
        assert.equal(store.puts.length, 1);
        assert.equal(api.reports.length, 0);
        assert.equal(outbox.pendingCount(), 1);
        assert.equal(outbox.queuedBytes(), 0);

        w.clock.now += 5000;
        await outbox.flush();
        assert.equal(store.puts.length, 1);
        assert.equal(api.reports.length, 1);
        assert.equal(outbox.pendingCount(), 0);
    },

    async 'media: one tab uploads - a tab without the lock leaves everything and looks again shortly'() {
        const w = world();
        const { outbox, api } = mediaSetup({ w, autoFlush: true, lock: async () => false });
        await outbox.enqueue({ kind: 'start', blob: photo('s'), takenMs: START });
        await settle();

        assert.equal(api.presigns.length, 0);
        assert.equal(outbox.pendingCount(), 1);
        assert.ok(w.timers.some((timer) => timer.ms === LOCK_RETRY_MS));

        outbox.lock = async (task) => {
            await task();

            return true;
        };
        await w.advance(LOCK_RETRY_MS);
        assert.equal(api.reports.length, 1);
    },

    async 'media: a burst carries its manifest to the report; spread-out items wait their delay'() {
        const { outbox, api, w } = mediaSetup({ autoFlush: true });
        const manifest = [{ offset: 0, length: 40, captureMs: START - 5000 }, { offset: 40, length: 60, captureMs: START - 4900 }];
        await outbox.enqueue({ kind: 'burst', blob: photo('frames'), takenMs: START, manifest, eventId: 'e1', delayMs: 30_000 });
        await settle();
        assert.equal(api.presigns.length, 0, 'not before its delay');

        await w.advance(30_000);
        assert.equal(api.presigns[0].contentType, BURST_CONTENT_TYPE);
        assert.deepEqual(api.reports[0].manifest, manifest);
        assert.equal(api.reports[0].eventId, 'e1');

        await assert.rejects(outbox.enqueue({ kind: 'selfie', blob: photo('x'), takenMs: START }), TypeError);
        await assert.rejects(outbox.enqueue({ kind: 'end', blob: null, takenMs: START }), TypeError);
    },

    async 'media: putToStore() sends the blob with the presigned headers - not the ones the browser sets, no cookies'() {
        const calls = [];
        const blob = photo('p', 123);
        const response = await putToStore('https://objects.test/online/m1', { 'Content-Type': 'image/jpeg', 'Content-Length': '123', Host: 'objects.test', 'x-amz-meta-round': 7 }, blob, {
            method: 'PUT',
            fetch: async (url, init) => {
                calls.push([url, init]);

                return { status: 200 };
            },
        });

        assert.equal(response.status, 200);
        const [url, init] = calls[0];
        assert.equal(url, 'https://objects.test/online/m1');
        assert.equal(init.method, 'PUT');
        assert.equal(init.body, blob);
        assert.deepEqual(init.headers, { 'Content-Type': 'image/jpeg', 'x-amz-meta-round': '7' });
        assert.equal(init.credentials, 'omit');
        assert.equal(init.cache, 'no-store');
        assert.equal('signal' in init, false, 'no signal asked for, none sent');

        // The outbox's timeout aborts it through the signal
        const abort = new AbortController();
        await putToStore('https://objects.test/online/m2', {}, blob, {
            signal: abort.signal,
            fetch: async (url, init) => {
                calls.push([url, init]);

                return { status: 200 };
            },
        });
        assert.equal(calls[1][1].signal, abort.signal);
    },

    async 'media: the upload timeout - a floor plus the body at a poor mobile speed'() {
        assert.equal(UPLOAD_TIMEOUT_FLOOR_MS, 15_000);
        assert.equal(uploadTimeoutMs(0), 15_000);
        assert.equal(uploadTimeoutMs(Number.NaN), 15_000);
        assert.equal(uploadTimeoutMs(-5), 15_000);
        // A periodic photo (~35 KB), a pessimistic photo (150 KB), a 1 MB burst, a 1.8 MB burst
        assert.equal(uploadTimeoutMs(35 * 1024), 16_094);
        assert.equal(uploadTimeoutMs(150 * 1024), 19_688);
        assert.equal(uploadTimeoutMs(1024 * 1024), 47_000);
        assert.equal(uploadTimeoutMs(1_800_000), 69_932);
    },

    async 'media: a store that hangs - every upload aborted at its bound with a fresh URL at once; three phones are on the second store within 20 s'() {
        // The failover drill's black hole (spikes.md S5: 41 s to switch - every phone waited for its connection timeout).
        // Three phones, one server with a circuit breaker like OnlineStoreBreaker: the primary is left once three phones
        // reported it failing (status 0) within 60 s.
        const w = world();
        const failing = new Map();
        const presigns = [];
        const puts = [];
        const reports = [];
        let nextMediaId = 1;
        let nextItemId = 1;

        const presignFor = (phone) => async (input) => {
            presigns.push({ phone, at: w.clock.now, previousFailure: input.previousFailure });

            if (input.previousFailure?.status === 0 && input.previousFailure?.store === 'primary') {
                failing.set(phone, w.clock.now);
            }

            const open = [...failing.values()].filter((at) => w.clock.now - at <= 60_000).length >= 3;
            const store = open ? 'secondary' : 'primary';
            const mediaId = `m${nextMediaId++}`;

            return {
                kind: 'ok',
                status: 200,
                data: {
                    serverNowMs: w.clock.now,
                    mediaId,
                    store,
                    method: 'PUT',
                    url: `https://${store}.test/online/${mediaId}`,
                    headers: { 'Content-Type': input.contentType, 'Content-Length': String(input.bytes) },
                    expiresAtMs: w.clock.now + 300_000,
                },
            };
        };

        // The primary never answers - its request ends only when aborted; the second store answers at once
        const putFor = (phone) => (url, headers, blob, { signal = null } = {}) => {
            const upload = { phone, url, at: w.clock.now, abortedAt: null };
            puts.push(upload);

            if (url.startsWith('https://secondary.test/')) {
                return Promise.resolve({ status: 200 });
            }

            return new Promise((resolve, reject) => {
                signal?.addEventListener('abort', () => {
                    upload.abortedAt = w.clock.now;
                    reject(new Error('The operation was aborted.'));
                });
            });
        };

        const phones = ['phone-1', 'phone-2', 'phone-3'].map((phone) => new MediaOutbox({
            storage: createMediaMemoryStorage(),
            presign: presignFor(phone),
            put: putFor(phone),
            reportUploaded: async (report) => {
                reports.push({ phone, mediaId: report.mediaId, store: report.store, at: w.clock.now });
            },
            scope: phone,
            now: w.now,
            schedule: w.schedule,
            cancel: w.cancel,
            autoFlush: true,
            isOnline: () => true,
            newId: () => `item-${nextItemId++}`,
        }));

        for (const [index, outbox] of phones.entries()) {
            await outbox.enqueue({ kind: 'periodic', blob: photo(`p${index}`, 35 * 1024), takenMs: START + index });
        }

        await settle();
        assert.equal(puts.length, 3, 'every phone is uploading to the primary');

        for (let elapsed = 0; elapsed < 45_000 && reports.length < 3; elapsed += 500) {
            await w.advance(500);
        }

        const bound = uploadTimeoutMs(35 * 1024);
        const onPrimary = puts.filter((upload) => upload.url.startsWith('https://primary.test/'));
        const firstOnSecondary = puts.find((upload) => upload.url.startsWith('https://secondary.test/'));

        assert.ok(firstOnSecondary, 'the second store took an upload');
        assert.ok(firstOnSecondary.at - START <= 20_000, `the first upload reached the second store ${firstOnSecondary.at - START} ms after the primary began to hang`);
        assert.ok(onPrimary.every((upload) => upload.abortedAt !== null && upload.abortedAt - upload.at === bound), 'every hanging upload was aborted at its bound');
        assert.equal(new Set(onPrimary.map((upload) => upload.url)).size, onPrimary.length, 'never the same URL twice - a fresh one at once');
        assert.ok(presigns.filter((presign) => presign.previousFailure !== null).every((presign) => presign.previousFailure.status === 0 && presign.previousFailure.store === 'primary'));

        // Nothing lost: every photo reached the second store and was reported
        assert.equal(reports.length, 3);
        assert.ok(reports.every((report) => report.store === 'secondary'));
        assert.ok(phones.every((outbox) => outbox.pendingCount() === 0));
    },

    async 'media: a slow upload that keeps going is never cut off - only one past its bound is'() {
        const w = world();
        const media = mediaWorld(w);
        const uploads = [];
        let takesMs = 60_000;
        const put = (url, headers, blob, { signal = null } = {}) => {
            const upload = { url, at: w.clock.now, aborted: false };
            uploads.push(upload);
            signal?.addEventListener('abort', () => {
                upload.aborted = true;
            });

            return new Promise((resolve, reject) => {
                w.schedule(() => (upload.aborted ? reject(new Error('aborted')) : resolve({ status: 200 })), takesMs);
            });
        };
        const outbox = new MediaOutbox({
            storage: createMediaMemoryStorage(),
            presign: media.presign,
            put,
            reportUploaded: media.reportUploaded,
            scope: 'participant-1',
            now: w.now,
            schedule: w.schedule,
            cancel: w.cancel,
            isOnline: () => true,
        });

        // A 1.8 MB burst on a poor connection: 60 s, within its 69.9 s
        await outbox.enqueue({ kind: 'burst', blob: photo('burst', 1_800_000), takenMs: START, manifest: [{ offset: 0, length: 1_800_000, captureMs: START }] });
        await settle();
        await w.advance(61_000);

        assert.equal(uploads.length, 1);
        assert.equal(uploads[0].aborted, false);
        assert.equal(media.api.presigns.length, 1);
        assert.equal(media.api.reports.length, 1);
        assert.equal(outbox.status().offline, false);

        // The same burst taking 75 s: aborted at 69.9 s, then sent again with a fresh URL
        takesMs = 75_000;
        await outbox.enqueue({ kind: 'burst', blob: photo('burst-2', 1_800_000), takenMs: START + 1, manifest: [{ offset: 0, length: 1_800_000, captureMs: START + 1 }] });
        await settle();
        const started = w.clock.now;
        await w.advance(uploadTimeoutMs(1_800_000) - 1);
        assert.equal(uploads[1].aborted, false, 'still within its bound');
        await w.advance(1);
        assert.equal(uploads[1].aborted, true);
        assert.equal(w.clock.now - started, 69_932);
        assert.equal(outbox.items[0].stage, 'queued', 'a fresh URL next time');
        assert.deepEqual(outbox.items[0].lastFailure, { status: 0, store: 'primary', mediaId: 'm2' });
    },
    // ---- the time-lapse (timelapse.js + its lane in media_outbox.js, venue.md §5)

    async 'timelapse: a bundle that cannot be put together is a gap - a page going away never stumbles over it'() {
        const w = world();
        const handed = [];
        const capture = new TimelapseCapture({
            grab: async () => ({ blob: photo('f'), captureMs: w.clock.now }),
            enqueue: async (item) => handed.push(item),
            schedule: w.schedule,
            cancel: w.cancel,
        });
        capture.update({ capturing: true, consent: true, roundId: ROUND, runStartedAtMs: START });
        await settle();
        const RealBlob = globalThis.Blob;
        globalThis.Blob = class {
            constructor() {
                throw new Error('no memory for it');
            }
        };

        try {
            capture.flush();
            capture.close();
        } finally {
            globalThis.Blob = RealBlob;
        }

        assert.deepEqual(handed, []);
    },

    async 'timelapse: a picture every 3 s while the round runs; 20 make one chunk - frames one after another + manifest, with its run'() {
        const w = world();
        const chunks = [];
        let shots = 0;
        const capture = new TimelapseCapture({
            grab: async () => {
                shots += 1;

                return { blob: photo(`f${shots}`, 10 + shots), captureMs: w.clock.now };
            },
            enqueue: async (item) => chunks.push(item),
            schedule: w.schedule,
            cancel: w.cancel,
        });
        const RUN = START - 5000;
        const running = { capturing: true, consent: true, roundId: ROUND, runStartedAtMs: RUN };

        capture.update(running);
        await settle();
        assert.equal(shots, 1, 'the first at once');

        for (let beat = 1; beat < FRAMES_PER_CHUNK; beat++) {
            await w.advance(TIMELAPSE_EVERY_MS - 1);
            assert.equal(shots, beat, `not before ${TIMELAPSE_EVERY_MS} ms`);
            await w.advance(1);
            capture.update(running);
        }

        assert.equal(shots, FRAMES_PER_CHUNK);
        assert.equal(chunks.length, 1, 'one chunk a minute');
        const [chunk] = chunks;
        assert.equal(chunk.kind, 'timelapse_chunk');
        assert.equal(chunk.contentType, 'application/octet-stream');
        assert.equal(chunk.roundId, ROUND);
        assert.equal(chunk.runStartedAtMs, RUN);
        assert.equal(chunk.takenMs, START, 'its first frame\'s moment');
        assert.equal(chunk.manifest.length, FRAMES_PER_CHUNK);
        assert.deepEqual(chunk.manifest[0], { offset: 0, length: 11, captureMs: START });
        assert.deepEqual(chunk.manifest[1], { offset: 11, length: 12, captureMs: START + TIMELAPSE_EVERY_MS });
        const last = chunk.manifest[FRAMES_PER_CHUNK - 1];
        assert.equal(chunk.blob.size, last.offset + last.length);
        // The frames are the blob's bytes in order: each slice is one picture
        assert.equal((await chunk.blob.slice(last.offset, last.offset + last.length).text()).replace(/\.+$/, ''), `f${FRAMES_PER_CHUNK}`);

        // Done: the rest goes as a shorter chunk, and nothing more is taken
        await w.advance(TIMELAPSE_EVERY_MS);
        await w.advance(TIMELAPSE_EVERY_MS);
        capture.update({ ...running, capturing: false });
        await settle();
        assert.equal(chunks.length, 2);
        assert.equal(chunks[1].manifest.length, 2);
        await w.advance(60_000);
        assert.equal(shots, FRAMES_PER_CHUNK + 2);
        assert.equal(w.timers.length, 0);
    },

    async 'timelapse: an unfinished chunk is handed over after every picture under one id; a page that goes away sends it, the next one has another id'() {
        const w = world();
        const handed = [];
        let shots = 0;
        let ids = 0;
        const capture = new TimelapseCapture({
            grab: async () => ({ blob: photo(`f${++shots}`), captureMs: w.clock.now }),
            enqueue: async (item) => handed.push(item),
            schedule: w.schedule,
            cancel: w.cancel,
            framesPerChunk: 3,
            growing: () => `chunk-${++ids}`,
        });
        const seen = () => handed.map((item) => `${item.id}:${item.manifest.length}${item.growing ? '+' : ''}`);

        capture.update({ capturing: true, consent: true, roundId: ROUND, runStartedAtMs: START });
        await settle();

        for (let beat = 0; beat < 3; beat++) {
            await w.advance(TIMELAPSE_EVERY_MS);
            await settle();
        }

        assert.deepEqual(seen(), ['chunk-1:1+', 'chunk-1:2+', 'chunk-1:3', 'chunk-2:1+']);

        // In the very same task: a page that goes away runs no other one
        capture.flush();
        assert.equal(seen().at(-1), 'chunk-2:1');
        capture.flush();
        assert.equal(handed.length, 5, 'nothing twice');
        await w.advance(TIMELAPSE_EVERY_MS);
        await settle();
        assert.equal(seen().at(-1), 'chunk-3:1+', 'the page was only hidden: the pictures go on');
        capture.flush();
        capture.close();
        assert.equal(seen().at(-1), 'chunk-3:1');
    },

    async 'timelapse outbox: a chunk that still grows is kept, not sent; the page that opens the outbox after it sends what there is, once'() {
        const storage = createMediaMemoryStorage();
        const { w, api, outbox } = mediaSetup({ storage, autoFlush: true });
        const picture = (more) => outbox.enqueue({ kind: 'timelapse_chunk', takenMs: START, runStartedAtMs: START, roundId: ROUND, id: 'grows', ...more });

        assert.equal((await picture({ blob: photo('1', 50), growing: true })).persisted, true);
        await picture({ blob: photo('2', 90), growing: true });
        await outbox.flush();
        await w.advance(GROWING_MS * 2);
        assert.equal(api.presigns.length, 0, 'never by the page that still adds to it');
        assert.equal(outbox.timelapsePendingCount(), 0);
        assert.deepEqual((await storage.getAll()).map((item) => item.bytes), [90], 'the newest only');

        // The same page finishes it: sent at once, once
        await picture({ blob: photo('3', 120) });
        await outbox.flush();
        await settle();
        assert.equal(api.presigns.length, 1);
        assert.equal(api.reports.length, 1);
        assert.equal((await storage.getAll()).length, 0);

        // Another page, closed for ever while its chunk grew
        await outbox.enqueue({ kind: 'timelapse_chunk', blob: photo('4', 70), takenMs: START + 60_000, runStartedAtMs: START, roundId: ROUND, id: 'left', growing: true });
        outbox.close();
        const next = mediaSetup({ storage, w, autoFlush: true });
        await next.outbox.flush();
        assert.equal(next.api.presigns.length, 0, 'perhaps that page still lives');
        await w.advance(GROWING_MS + 1);
        await settle();
        assert.equal(next.api.reports.length, 1);
        assert.equal((await storage.getAll()).length, 0);
    },

    async 'timelapse: a slow phone skips a beat instead of piling pictures up; a failing grab is swallowed'() {
        const w = world();
        const chunks = [];
        let calls = 0;
        let release = null;
        const capture = new TimelapseCapture({
            grab: () => {
                calls += 1;

                if (calls === 1) {
                    return new Promise((resolve) => {
                        release = () => resolve({ blob: photo('slow'), captureMs: w.clock.now });
                    });
                }

                if (calls === 3) {
                    return Promise.reject(new Error('the camera went'));
                }

                return Promise.resolve({ blob: photo(`f${calls}`), captureMs: w.clock.now });
            },
            enqueue: async (item) => chunks.push(item),
            schedule: w.schedule,
            cancel: w.cancel,
            framesPerChunk: 3,
        });
        capture.update({ capturing: true, consent: true, roundId: ROUND, runStartedAtMs: START });
        await w.advance(TIMELAPSE_EVERY_MS * 2);
        assert.equal(calls, 1, 'two beats skipped while the first picture is not done');
        release();
        await settle();
        await w.advance(TIMELAPSE_EVERY_MS);
        await w.advance(TIMELAPSE_EVERY_MS);
        await w.advance(TIMELAPSE_EVERY_MS);
        assert.equal(calls, 4);
        assert.equal(chunks.length, 1);
        assert.equal(chunks[0].manifest.length, 3, 'slow + 2nd + 4th - the failed one is no frame');
        capture.close();
        assert.equal(w.timers.length, 0);
    },

    async 'timelapse: a Reset starts another time-lapse - the frames of the run before are dropped, never sent; off = nothing'() {
        const w = world();
        const chunks = [];
        const capture = new TimelapseCapture({
            grab: async () => ({ blob: photo('f'), captureMs: w.clock.now }),
            enqueue: async (item) => chunks.push(item),
            schedule: w.schedule,
            cancel: w.cancel,
        });
        const first = START - 1000;
        capture.update({ capturing: true, consent: true, roundId: ROUND, runStartedAtMs: first });
        await settle();
        await w.advance(TIMELAPSE_EVERY_MS * 4);
        assert.equal(capture.frames.length, 5);

        // Reset: the clock waits again (no start) - the 5 frames go nowhere
        capture.update({ capturing: false, consent: true, roundId: ROUND, runStartedAtMs: null });
        await settle();
        assert.equal(chunks.length, 0);
        assert.equal(capture.frames.length, 0);

        // The new run: its own frames, its own run on every chunk
        const second = START + 60_000;
        w.clock.now = second;
        capture.update({ capturing: true, consent: true, roundId: ROUND, runStartedAtMs: second });
        await w.advance(TIMELAPSE_EVERY_MS);
        capture.update({ capturing: false, consent: true, roundId: ROUND, runStartedAtMs: second });
        await settle();
        assert.equal(chunks.length, 1);
        assert.equal(chunks[0].runStartedAtMs, second);
        assert.ok(chunks[0].manifest.every((frame) => frame.captureMs >= second));

        // A start moved while running (a Reset straight into a new start): the run before is dropped too
        capture.update({ capturing: true, consent: true, roundId: ROUND, runStartedAtMs: second });
        await w.advance(TIMELAPSE_EVERY_MS);
        capture.update({ capturing: true, consent: true, roundId: ROUND, runStartedAtMs: second + 1 });
        assert.equal(capture.frames.length, 0);

        // Switched off: the frames waiting here are dropped, nothing more is taken
        await w.advance(TIMELAPSE_EVERY_MS);
        assert.ok(capture.frames.length > 0);
        capture.update({ capturing: false, consent: false, roundId: ROUND, runStartedAtMs: second + 1 });
        await settle();
        assert.equal(chunks.length, 1);
        assert.equal(capture.frames.length, 0);
        assert.equal(w.timers.length, 0);
    },

    async 'timelapse: only a running camera round on the device that films, the switch on, never practice or a preview'() {
        const yes = { wanted: true, withCamera: true, cameraLive: true, mayRecord: true, practice: false, screen: 'running' };
        assert.equal(timelapseCapturing(yes), true);

        for (const [what, change] of [
            ['switch off (or the media consent withdrawn)', { wanted: false }],
            ['a simple-timer round, or the Done button of a pairing', { withCamera: false }],
            ['the camera is not live', { cameraLive: false }],
            ['may not record (a preview, no consent, not entered)', { mayRecord: false }],
            ['practice', { practice: true }],
            ['waiting', { screen: 'waiting' }],
            ['countdown', { screen: 'countdown' }],
            ['finished', { screen: 'finished' }],
            ['timeup', { screen: 'timeup' }],
        ]) {
            assert.equal(timelapseCapturing({ ...yes, ...change }), false, what);
        }

        const { blob, manifest } = buildChunk([{ blob: photo('a', 3), captureMs: 1 }, { blob: photo('b', 4), captureMs: 2 }]);
        assert.deepEqual(manifest, [{ offset: 0, length: 3, captureMs: 1 }, { offset: 3, length: 4, captureMs: 2 }]);
        assert.equal(await blob.text(), 'a..b...');
    },

    async 'timelapse outbox: chunks go after all evidence, oldest first; never counted among the evidence, never on the uploads row'() {
        const { outbox, api } = mediaSetup();
        await outbox.enqueue({ kind: 'timelapse_chunk', blob: photo('t1', 50), takenMs: START + 1, runStartedAtMs: START, roundId: ROUND });
        await outbox.enqueue({ kind: 'timelapse_chunk', blob: photo('t2', 50), takenMs: START + 2, runStartedAtMs: START, roundId: ROUND });
        await outbox.enqueue({ kind: 'periodic', blob: photo('p'), takenMs: START + 3 });
        await outbox.enqueue({ kind: 'button', blob: photo('b'), takenMs: START + 4 });

        assert.equal(outbox.pendingCount(), 2, 'chunks are no evidence to wait for');
        assert.equal(outbox.hasUnsent(), true);
        assert.equal(outbox.timelapsePendingCount(), 2);
        await outbox.flush();

        assert.deepEqual(presignedIds(api), [`button@${START + 4}`, `periodic@${START + 3}`, `timelapse_chunk@${START + 1}`, `timelapse_chunk@${START + 2}`]);
        assert.equal(api.presigns[2].runStartedAtMs, START, 'the run goes with the presign');
        assert.equal(api.presigns[2].contentType, 'application/octet-stream');
        assert.equal(api.reports[2].runStartedAtMs, START);
        assert.equal(outbox.status().uploaded, 2);
        assert.deepEqual(outbox.status().timelapse, { pending: 0, uploaded: 2, refused: 0, dropped: 0 });
        assert.equal(outbox.hasUnsent(), false);
        await assert.rejects(outbox.enqueue({ kind: 'timelapse_chunk', blob: photo('x'), takenMs: START }), TypeError, 'a chunk without its run');
    },

    async 'timelapse outbox: finish evidence taken while a chunk uploads aborts that upload - the evidence first, then the chunk again on the same URL; a periodic photo waits'() {
        const w = world();
        const media = mediaWorld(w);
        const uploads = [];
        const put = (url, headers, blob, { signal = null } = {}) => {
            const upload = { url, at: w.clock.now, aborted: false, bytes: blob.size };
            uploads.push(upload);
            signal?.addEventListener('abort', () => {
                upload.aborted = true;
            });

            return new Promise((resolve, reject) => {
                w.schedule(() => (upload.aborted ? reject(new Error('aborted')) : resolve({ status: 200 })), blob.size > 1000 ? 40_000 : 100);
            });
        };
        let ids = 0;
        const outbox = new MediaOutbox({
            storage: createMediaMemoryStorage(),
            presign: media.presign,
            put,
            reportUploaded: media.reportUploaded,
            scope: 'participant-1',
            now: w.now,
            schedule: w.schedule,
            cancel: w.cancel,
            autoFlush: true,
            isOnline: () => true,
            newId: () => `item-${++ids}`,
        });

        await outbox.enqueue({ kind: 'timelapse_chunk', blob: photo('chunk', 2_400_000), takenMs: START, runStartedAtMs: START, roundId: ROUND });
        await settle();
        await w.advance(10_000);
        assert.equal(uploads.length, 1, 'the chunk is on its way');

        // A periodic photo waits for the chunk (aborting it every 30 s would starve the time-lapse on a slow uplink)
        await outbox.enqueue({ kind: 'periodic', blob: photo('periodic', 300), takenMs: START + 9_000 });
        await settle();
        assert.equal(uploads[0].aborted, false);
        assert.equal(uploads.length, 1);

        // Finished: the button photo must not wait 30 more seconds behind the chunk
        await outbox.enqueue({ kind: 'button', blob: photo('button', 200), takenMs: START + 10_000 });
        await settle();
        await w.advance(500);
        assert.equal(uploads[0].aborted, true);
        assert.equal(uploads[1].bytes, 200);
        assert.equal(uploads[2].bytes, 300, 'then the periodic photo');
        assert.deepEqual(media.api.reports.map((report) => report.kind), ['button', 'periodic']);
        assert.equal(outbox.status().offline, false, 'a preempted chunk is no failure');

        // Then the chunk again - on the URL it had, nothing counted against it
        await w.advance(41_000);
        assert.equal(uploads.length, 4);
        assert.equal(uploads[3].url, uploads[0].url);
        assert.equal(media.api.presigns.length, 3, 'no new presign for the chunk');
        assert.deepEqual(media.api.reports.map((report) => report.kind), ['button', 'periodic', 'timelapse_chunk']);
        assert.equal(outbox.status().refused, 0);
    },

    async 'timelapse outbox: the time-lapse off (dropTimelapse) - chunks waiting, presigning, uploading and stored by an earlier page all leave the device; evidence goes on'() {
        const w = world();
        const media = mediaWorld(w);
        const storage = createMediaMemoryStorage();

        // An earlier page left a chunk on the device
        const earlier = new MediaOutbox({ storage, presign: media.presign, put: media.put, reportUploaded: media.reportUploaded, scope: 'participant-1', now: w.now, schedule: w.schedule, cancel: w.cancel, autoFlush: false, newId: () => 'earlier-chunk' });
        await earlier.enqueue({ kind: 'timelapse_chunk', blob: photo('old', 500), takenMs: START - 60_000, runStartedAtMs: START - 120_000, roundId: ROUND });
        earlier.close?.();

        const uploads = [];
        const put = (url, headers, blob, { signal = null } = {}) => {
            const upload = { url, aborted: false, bytes: blob.size };
            uploads.push(upload);
            signal?.addEventListener('abort', () => {
                upload.aborted = true;
            });

            return new Promise((resolve, reject) => {
                w.schedule(() => (upload.aborted ? reject(new Error('aborted')) : resolve({ status: 200 })), blob.size > 1000 ? 40_000 : 100);
            });
        };
        // The second chunk's presign answers late - after the drop
        let releasePresign = null;
        const presign = (input) => (input.takenMs === START + 60_000
            ? new Promise((resolve) => {
                releasePresign = () => resolve(media.presign(input));
            })
            : media.presign(input));
        let ids = 0;
        const outbox = new MediaOutbox({ storage, presign, put, reportUploaded: media.reportUploaded, scope: 'participant-1', now: w.now, schedule: w.schedule, cancel: w.cancel, autoFlush: false, isOnline: () => true, newId: () => `item-${++ids}` });

        // The page opens with the time-lapse off: the earlier page's chunk goes before anything was loaded
        assert.equal(await outbox.dropTimelapse(), 1);
        assert.equal((await storage.getAll()).length, 0);

        // Switched on again, then off: a chunk uploading (40 s) and a second one waiting behind it
        await outbox.enqueue({ kind: 'timelapse_chunk', blob: photo('chunk', 2_400_000), takenMs: START, runStartedAtMs: START, roundId: ROUND });
        await outbox.enqueue({ kind: 'timelapse_chunk', blob: photo('chunk2', 2_000), takenMs: START + 30_000, runStartedAtMs: START, roundId: ROUND });
        const flushing = outbox.flush();
        await settle();
        await w.advance(10_000);
        assert.equal(uploads.length, 1, 'the first chunk is on its way');

        // The state says the time-lapse is off: the upload is aborted, every chunk leaves the device
        const dropped = await outbox.dropTimelapse();
        await settle();
        assert.equal(dropped, 2, 'the uploading one and the waiting one');
        assert.equal(uploads[0].aborted, true);
        assert.equal(outbox.items.filter((item) => item.kind === 'timelapse_chunk').length, 0);
        assert.equal((await storage.getAll()).filter((item) => item.kind === 'timelapse_chunk').length, 0);

        await w.advance(60_000);
        await flushing;
        assert.equal(uploads.length, 1, 'no chunk went after the drop');
        assert.deepEqual(media.api.reports, []);

        // Switched on and off once more while a chunk's presign is in flight: its late answer is never stored,
        // uploaded or reported
        await outbox.enqueue({ kind: 'timelapse_chunk', blob: photo('chunk3', 2_000), takenMs: START + 60_000, runStartedAtMs: START, roundId: ROUND });
        const presigning = outbox.flush();
        await settle();
        assert.equal(typeof releasePresign, 'function', 'its presign is in flight');
        assert.equal(await outbox.dropTimelapse(), 1);
        releasePresign();
        await settle();
        await w.advance(60_000);
        await presigning;
        assert.equal(uploads.length, 1, 'no chunk went after the drops');
        assert.deepEqual(media.api.reports, []);
        assert.equal((await storage.getAll()).filter((item) => item.kind === 'timelapse_chunk').length, 0);

        // The evidence is untouched and goes on
        await outbox.enqueue({ kind: 'button', blob: photo('button', 200), takenMs: START + 70_000 });
        const sending = outbox.flush();
        await settle();
        await w.advance(500);
        await sending;
        assert.deepEqual(media.api.reports.map((report) => report.kind), ['button']);
        assert.equal(outbox.status().timelapse.pending, 0);
        assert.equal(outbox.status().timelapse.dropped, 4);

        // Asked again with nothing left: nothing read, nothing counted
        assert.equal(await outbox.dropTimelapse(), 0);
    },

    async 'timelapse outbox: a chunk the store fails or the server refuses pauses only the chunks - evidence goes on, the breaker hears nothing'() {
        const { outbox, api, store, w } = mediaSetup();
        store.answers.push({ status: 503 });
        await outbox.enqueue({ kind: 'timelapse_chunk', blob: photo('t1', 50), takenMs: START, runStartedAtMs: START, roundId: ROUND });
        await outbox.flush();

        assert.equal(outbox.status().waitingUntil, null, 'no pause for the evidence');
        // Named for the server, which marks it abandoned on a fresh URL and never tells its circuit breaker of a chunk
        assert.deepEqual(outbox.items[0].lastFailure, { status: 503, store: 'primary', mediaId: 'm1' });
        assert.ok(outbox.timelapseRetryAt > w.clock.now);

        await outbox.enqueue({ kind: 'candidate', blob: photo('c'), takenMs: START + 1 });
        await outbox.flush();
        assert.deepEqual(api.reports.map((report) => report.kind), ['candidate'], 'the evidence went at once');
        assert.equal(api.presigns.length, 2);

        // The lane's pause over: the chunk again on its URL
        w.clock.now = outbox.timelapseRetryAt + 1;
        await outbox.flush();
        assert.deepEqual(api.reports.map((report) => report.kind), ['candidate', 'timelapse_chunk']);

        // Refused (the switch off, the round closed for chunks): gone, counted apart, not among the refusals the page lists
        api.presignAnswers.push({ kind: 'client', status: 409, data: { error: 'timelapse_closed' } });
        await outbox.enqueue({ kind: 'timelapse_chunk', blob: photo('t2', 50), takenMs: START + 2, runStartedAtMs: START, roundId: ROUND });
        await outbox.flush();
        assert.equal(outbox.status().refused, 0);
        assert.deepEqual(outbox.refusedItems(), []);
        assert.equal(outbox.status().timelapse.refused, 1);
        assert.equal(outbox.items.length, 0);

        // A busy server answering a chunk: the chunk waits, the evidence is not told to
        api.presignAnswers.push({ kind: 'server', status: 429, busy: true, retryAfter: 30_000 });
        await outbox.enqueue({ kind: 'timelapse_chunk', blob: photo('t3', 50), takenMs: START + 3, runStartedAtMs: START, roundId: ROUND });
        await outbox.flush();
        assert.equal(outbox.status().busy, false);
        assert.equal(outbox.timelapseRetryAt, w.clock.now + 30_000);
        assert.ok(api.presigns.every((input) => input.previousFailure === null));
    },

    async 'timelapse outbox: a chunk refused because the time-lapse is over (off, closed, consent withdrawn) - the page is asked for the state at once; other refusals and evidence never ask'() {
        const asked = [];
        const { outbox, api } = mediaSetup({ onTimelapseRefused: (error) => asked.push(error) });

        for (const [index, error] of ['timelapse_off', 'timelapse_closed', 'media_consent_withdrawn'].entries()) {
            api.presignAnswers.push({ kind: 'client', status: 409, data: { error } });
            await outbox.enqueue({ kind: 'timelapse_chunk', blob: photo(`t${index}`, 50), takenMs: START + index, runStartedAtMs: START, roundId: ROUND });
            await outbox.flush();
        }

        assert.deepEqual(asked, ['timelapse_off', 'timelapse_closed', 'media_consent_withdrawn']);
        assert.equal(outbox.status().timelapse.refused, 3);

        // A chunk refused for a limit: the time-lapse goes on - nobody is asked
        api.presignAnswers.push({ kind: 'client', status: 422, data: { error: 'media_quota_exceeded' } });
        await outbox.enqueue({ kind: 'timelapse_chunk', blob: photo('t4', 50), takenMs: START + 4, runStartedAtMs: START, roundId: ROUND });
        await outbox.flush();

        // Evidence refused with the consent withdrawn: the evidence's own refusal, the time-lapse callback stays quiet
        api.presignAnswers.push({ kind: 'client', status: 409, data: { error: 'media_consent_withdrawn' } });
        await outbox.enqueue({ kind: 'candidate', blob: photo('c'), takenMs: START + 5 });
        await outbox.flush();

        assert.equal(asked.length, 3);
        assert.equal(outbox.status().timelapse.refused, 4);

        // A page whose callback throws never breaks the outbox
        const broken = mediaSetup({ onTimelapseRefused: () => { throw new Error('page gone'); } });
        broken.api.presignAnswers.push({ kind: 'client', status: 409, data: { error: 'timelapse_off' } });
        await broken.outbox.enqueue({ kind: 'timelapse_chunk', blob: photo('t', 50), takenMs: START, runStartedAtMs: START, roundId: ROUND });
        await broken.outbox.flush();
        assert.equal(broken.outbox.status().timelapse.refused, 1);
        assert.equal(broken.outbox.items.length, 0);
    },

    async 'timelapse outbox: space runs out - chunks are given up first (oldest first), before any periodic photo; a chunk never thins evidence'() {
        const { outbox } = mediaSetup({ maxBytes: 1000, maxTimelapseBytes: 300 });

        // The chunks' own budget: the oldest goes for the newest
        for (const index of [1, 2, 3, 4]) {
            const stored = await outbox.enqueue({ kind: 'timelapse_chunk', blob: photo(`t${index}`, 100), takenMs: START + index, runStartedAtMs: START, roundId: ROUND });
            assert.equal(stored.dropped, false);
        }

        const chunks = () => outbox.items.filter((item) => item.kind === 'timelapse_chunk').map((item) => item.takenMs - START);
        assert.deepEqual(chunks(), [2, 3, 4]);
        assert.equal(outbox.status().timelapse.dropped, 1);

        // Evidence fills the device: every chunk goes before a single periodic photo
        for (const second of [0, 30, 60, 90, 120, 150, 180]) {
            await outbox.enqueue({ kind: 'periodic', blob: photo(`p${second}`, 100), takenMs: second * 1000 });
        }

        assert.equal(outbox.queuedBytes(), 1000);
        await outbox.enqueue({ kind: 'periodic', blob: photo('p210', 100), takenMs: 210_000 });
        assert.deepEqual(chunks(), [3, 4], 'the oldest chunk went');
        assert.equal(outbox.status().thinned, 0, 'no periodic photo yet');
        await outbox.enqueue({ kind: 'button', blob: photo('b', 250), takenMs: 220_000 });
        assert.deepEqual(chunks(), [], 'then every chunk');
        assert.equal(outbox.status().thinned, 1, 'and only then a periodic photo');
        assert.equal(outbox.status().timelapse.dropped, 4);

        // No room for a chunk unless older chunks make it: the chunk itself is given up, the evidence stays whole
        const before = outbox.items.map((item) => item.id);
        const chunk = await outbox.enqueue({ kind: 'timelapse_chunk', blob: photo('t5', 100), takenMs: START + 5, runStartedAtMs: START, roundId: ROUND });
        assert.equal(chunk.dropped, true);
        assert.deepEqual(outbox.items.map((item) => item.id), before);
        assert.equal(outbox.status().timelapse.dropped, 5);
    },

    async 'timelapse outbox: the store refuses to keep a chunk - given up, never held in memory; chunks older than their age leave the device'() {
        const memory = createMediaMemoryStorage();
        const storage = {
            ...memory,
            put: async (item) => {
                if (item.kind === 'timelapse_chunk') {
                    throw new DOMException('full', 'QuotaExceededError');
                }

                return memory.put(item);
            },
        };
        const { outbox } = mediaSetup({ storage });
        const chunk = await outbox.enqueue({ kind: 'timelapse_chunk', blob: photo('t'), takenMs: START, runStartedAtMs: START, roundId: ROUND });
        assert.deepEqual([chunk.persisted, chunk.dropped], [false, true]);
        assert.equal(outbox.items.length, 0);
        assert.equal(outbox.unpersisted.size, 0);

        const w = world();
        const kept = createMediaMemoryStorage();
        const first = mediaSetup({ storage: kept, w });
        await first.outbox.enqueue({ kind: 'timelapse_chunk', blob: photo('old'), takenMs: START, runStartedAtMs: START, roundId: ROUND });
        await first.outbox.enqueue({ kind: 'button', blob: photo('b'), takenMs: START });
        w.clock.now += TIMELAPSE_MAX_AGE_MS + 1;
        const later = mediaSetup({ storage: kept, w });
        assert.equal(await later.outbox.prune(), 1);
        assert.deepEqual((await kept.getAll()).map((item) => item.kind), ['button'], 'evidence keeps its own week');
    },
    async 'both: forget() - only its own scope leaves the device, not while something waits unless told so, and nothing in flight is stored again'() {
        const w = world();
        const media = mediaWorld(w);
        const files = createMediaMemoryStorage();
        const photos = (scope) => new MediaOutbox({ storage: files, presign: media.presign, put: media.put, reportUploaded: media.reportUploaded, scope, now: w.now, schedule: w.schedule, cancel: w.cancel, autoFlush: false, isOnline: () => true });
        const own = photos('advance:r1');
        const others = photos('advance:r2');
        await others.enqueue({ kind: 'button', blob: photo('theirs'), takenMs: START });
        await own.enqueue({ kind: 'button', blob: photo('b'), takenMs: START });
        assert.equal(await own.forget(), false, 'a picture waits');
        assert.equal(own.closed, false);
        assert.equal((await files.getAll()).length, 2);

        // A chunk that still grows waits too, though no counter says so
        const growing = photos('advance:r3');
        await growing.enqueue({ kind: 'timelapse_chunk', blob: photo('g'), takenMs: START, runStartedAtMs: START, roundId: ROUND, id: 'growing', growing: true });
        assert.equal(growing.timelapsePendingCount(), 0);
        assert.equal(await growing.forget(), false);

        // Its presign is in flight as the run is dropped: the late answer is never uploaded, reported or stored
        let release = null;
        own.presign = (input) => new Promise((resolve) => { release = () => resolve(media.presign(input)); });
        const flushing = own.flush();
        await settle();
        assert.equal(typeof release, 'function');
        assert.equal(await own.forget({ evenUnsent: true }), true);
        release();
        await settle();
        await flushing;
        assert.deepEqual((await files.getAll()).map((item) => item.scope).sort(), ['advance:r2', 'advance:r3']);
        assert.equal(media.store.puts.length, 0);
        assert.deepEqual(media.api.reports, []);
        assert.deepEqual(await own.enqueue({ kind: 'button', blob: photo('late'), takenMs: START }).then(({ persisted, dropped }) => [persisted, dropped]), [false, true]);

        // Everybody's on this device: never without a scope
        assert.equal(await photos(null).forget({ evenUnsent: true }), false);

        // The events: a refused one is no reason to stay, one on its way is
        const told = createMemoryStorage();
        const events = new EventOutbox({ storage: told, send: async (batch) => ({ kind: 'ok', data: { acks: [], refused: batch.map(({ id }) => ({ id, reason: 'closed' })) } }), scope: 'advance:r1', now: w.now, schedule: w.schedule, cancel: w.cancel, autoFlush: false });
        await events.enqueue({ id: 'one', type: 'network.online' });
        assert.equal(await events.forget(), false);
        await events.flush();
        assert.equal((await told.getAll())[0].state, 'refused');
        assert.equal(await events.forget(), true);
        assert.equal((await told.getAll()).length, 0);

        const late = new EventOutbox({ storage: told, send: () => new Promise((resolve) => { release = () => resolve({ kind: 'server', status: 500 }); }), scope: 'advance:r1', now: w.now, schedule: w.schedule, cancel: w.cancel, autoFlush: false });
        await late.enqueue({ id: 'two', type: 'finish.button' });
        const sending = late.flush();
        await settle();
        assert.equal(await late.forget({ evenUnsent: true }), true);
        release();
        await sending;
        await late.enqueue({ id: 'three', type: 'network.online' });
        assert.equal((await told.getAll()).length, 0, 'what failed is not put back');
    },
};

const results = {};

for (const [name, run] of Object.entries(scenarios)) {
    try {
        await run();
        results[name] = 'ok';
    } catch (error) {
        results[name] = String(error?.stack ?? error);
    }
}

process.stdout.write(JSON.stringify(results));
