// Runs the player's stopwatch outbox and clock (assets/stopwatch_sync.js) through its scenarios and prints
// {scenario: "ok" | error} as JSON - tests/StopwatchSyncScriptTest.php asserts every one is "ok". No real waits: the
// clock, the timers and the network are fakes driven by each scenario.

import assert from 'node:assert/strict';
import {
    ANCHORS_KEY,
    LEGACY_QUEUE_KEY,
    OUTBOX_KEY,
    REQUEST_TIMEOUT_MS,
    RETRY_DELAYS_MS,
    applyPending,
    createOutbox,
    elapsedAt,
    migrateLegacyQueue,
    outcomeOf,
    readAnchor,
    requestFor,
    saveAnchor,
    startingState,
    uuidv7,
} from '../assets/stopwatch_sync.js';

const T0 = Date.parse('2026-12-18T10:00:00Z');

function memoryStorage(initial = {}) {
    const data = new Map(Object.entries(initial));

    return {
        getItem: (key) => (data.has(key) ? data.get(key) : null),
        setItem: (key, value) => data.set(key, String(value)),
        removeItem: (key) => data.delete(key),
        dump: () => Object.fromEntries(data),
    };
}

function jsonResponse(status, body) {
    return { status, type: 'basic', ok: status >= 200 && status < 300, json: async () => body };
}

/**
 * A world: a clock, timers that fire only when the scenario moves the clock, a network that answers by a script
 */
function world({ online = true } = {}) {
    let now = T0;
    let timerId = 0;
    const timers = new Map();
    const sent = [];
    let network = () => jsonResponse(200, { ok: true });
    let keys = 0;

    const env = {
        storage: memoryStorage(),
        now: () => now,
        online,
        sent,
        setNetwork(fn) { network = fn; },
        async settle() {
            // Let every pending promise run
            for (let i = 0; i < 50; i++) {
                await new Promise((resolve) => setImmediate(resolve));
            }
        },
        async advance(ms) {
            const until = now + ms;

            for (;;) {
                const due = [...timers.entries()].filter(([, t]) => t.at <= until).sort((a, b) => a[1].at - b[1].at)[0];

                if (!due) {
                    break;
                }

                now = Math.max(now, due[1].at);
                timers.delete(due[0]);
                due[1].callback();
                await env.settle();
            }

            now = until;
            await env.settle();
        },
        timersPending: () => timers.size,
    };

    env.outbox = createOutbox({
        storage: env.storage,
        fetchFn: async (url, options) => {
            const body = JSON.parse(options.body);
            sent.push({ url, body, at: now });
            assert.equal(options.redirect, 'manual', 'a sign-in redirect must never count as sent');

            return network(url, body, options);
        },
        now: () => now,
        setTimer: (callback, ms) => {
            timerId++;
            timers.set(timerId, { at: now + ms, callback });

            return timerId;
        },
        clearTimer: (id) => timers.delete(id),
        isOnline: () => env.online,
        makeKey: () => `k${++keys}`,
    });

    return env;
}

const ID = '019b2a00-0000-7000-8000-000000000001';
const OTHER = '019b2a00-0000-7000-8000-000000000002';

const scenarios = {
    async 'uuidv7: version 7, the variant, the tap\'s milliseconds first'() {
        const id = uuidv7(T0, (n) => new Uint8Array(n).fill(0xff));
        assert.match(id, /^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/);
        assert.equal(parseInt(id.replace(/-/g, '').slice(0, 12), 16), T0);
        assert.notEqual(uuidv7(T0, (n) => new Uint8Array(n)), uuidv7(T0, (n) => new Uint8Array(n).fill(1)));
    },

    async 'a Continue or Start sent later says how long ago it was tapped'() {
        const resume = { action: 'resume', stopwatchId: ID, at: T0, body: { lap: 2 } };
        assert.deepEqual(requestFor(resume, T0 + 3_600_000).body, { tappedMsAgo: 3_600_000, lap: 2 });
        assert.equal(requestFor(resume, T0 - 50).body.tappedMsAgo, 0, 'never in the future');
        assert.equal(requestFor(resume, T0 + 10 * 86_400_000).body.tappedMsAgo, 86_400_000, 'a day at most');

        const start = requestFor({ action: 'start', stopwatchId: ID, at: T0, body: { puzzleId: null } }, T0 + 250);
        assert.equal(start.url, '/api/stopwatch/start');
        assert.deepEqual(start.body, { stopwatchId: ID, puzzleId: null, tappedMsAgo: 250 });

        const pause = requestFor({ action: 'pause', stopwatchId: ID, at: T0, body: { shownTotalMs: 61_234, lap: 1 } }, T0 + 99_999);
        assert.deepEqual(pause.body, { shownTotalMs: 61_234, lap: 1 }, 'a Stop carries what it showed, whenever sent');
    },

    async 'outcomes: 2xx with our answer = done, 4xx = drop, the rest = retry'() {
        assert.equal(await outcomeOf(jsonResponse(200, { ok: true })), 'done');
        assert.equal(await outcomeOf(jsonResponse(200, { stopwatchId: ID })), 'done');
        assert.equal(await outcomeOf({ status: 200, type: 'basic', json: async () => { throw new Error('HTML'); } }), 'retry', 'a sign-in page is no answer');
        assert.equal(await outcomeOf({ status: 0, type: 'opaqueredirect', json: async () => null }), 'retry', 'session ended');
        assert.equal(await outcomeOf(jsonResponse(302, null)), 'retry');
        assert.equal(await outcomeOf(jsonResponse(500, null)), 'retry');
        assert.equal(await outcomeOf(jsonResponse(503, null)), 'retry');
        assert.equal(await outcomeOf(jsonResponse(429, null)), 'retry');
        assert.equal(await outcomeOf(jsonResponse(408, null)), 'retry');
        assert.equal(await outcomeOf(jsonResponse(404, null)), 'drop');
        assert.equal(await outcomeOf(jsonResponse(409, { ok: false })), 'drop');
    },

    async 'a tap is kept on the phone before it is sent'() {
        const env = world();
        let release;
        env.setNetwork(() => new Promise((resolve) => { release = () => resolve(jsonResponse(200, { ok: true })); }));

        env.outbox.add({ action: 'pause', stopwatchId: ID, at: T0, body: { shownTotalMs: 5_000, lap: 1 } });
        assert.equal(JSON.parse(env.storage.getItem(OUTBOX_KEY)).length, 1, 'stored before any answer');

        await env.settle();
        assert.equal(env.sent.length, 1);
        assert.equal(JSON.parse(env.storage.getItem(OUTBOX_KEY)).length, 1, 'still there while on its way');

        release();
        await env.settle();
        assert.equal(env.storage.getItem(OUTBOX_KEY), null, 'gone once the server took it');
    },

    async 'offline stop, continue, stop: sent in order with their own values after a flaky reconnect'() {
        const env = world({ online: false });
        env.setNetwork(() => { throw new TypeError('Failed to fetch'); });

        env.outbox.add({ action: 'pause', stopwatchId: ID, at: T0, body: { shownTotalMs: 60_000, lap: 1 } });
        await env.advance(10_000);
        env.outbox.add({ action: 'resume', stopwatchId: ID, at: T0 + 10_000, body: { lap: 1 } });
        await env.advance(20_000);
        env.outbox.add({ action: 'pause', stopwatchId: ID, at: T0 + 30_000, body: { shownTotalMs: 80_000, lap: 2 } });
        await env.settle();
        assert.equal(env.outbox.state().pending, 3);

        // Back: the first goes through, the second fails, the third must wait behind it - nothing lost, nothing reordered
        env.online = true;
        let calls = 0;
        env.setNetwork(() => {
            calls++;
            if (calls === 2) throw new TypeError('Failed to fetch');
            return jsonResponse(200, { ok: true });
        });
        env.sent.length = 0;
        await env.outbox.tryNow();
        assert.deepEqual(env.outbox.items().map((item) => item.action), ['resume', 'pause'], 'the failed one stays first, the rest behind it');
        assert.ok(env.outbox.state().nextTryAt !== null);

        await env.advance(RETRY_DELAYS_MS[0]);
        assert.equal(env.outbox.state().pending, 0);

        const bodies = env.sent.map((request) => [request.url.split('/').pop(), request.body]);
        assert.deepEqual(bodies[0], ['pause', { shownTotalMs: 60_000, lap: 1 }]);
        assert.equal(bodies[1][0], 'resume');
        assert.equal(bodies[2][0], 'resume');
        assert.equal(bodies[3][0], 'pause');
        assert.deepEqual(bodies[3][1], { shownTotalMs: 80_000, lap: 2 }, 'the last Stop keeps what it showed');
        // The Continue was tapped at T0+10 s: sent at the last attempt, it says exactly how long ago that was
        const lastResume = env.sent[2];
        assert.equal(lastResume.body.tappedMsAgo, lastResume.at - (T0 + 10_000));
    },

    async 'retries back off 1, 2, 5, 10, 30, 60 s and stay at 60 s; Try now sends at once'() {
        const env = world();
        env.setNetwork(() => jsonResponse(503, null));
        env.outbox.add({ action: 'reset', stopwatchId: ID, at: T0, body: {} });
        await env.settle();

        const waits = [];
        for (let i = 0; i < 8; i++) {
            const next = env.outbox.state().nextTryAt;
            waits.push(next - env.now());
            await env.advance(next - env.now());
        }
        assert.deepEqual(waits, [1000, 2000, 5000, 10000, 30000, 60000, 60000, 60000]);

        env.setNetwork(() => jsonResponse(200, { ok: true }));
        await env.outbox.tryNow();
        assert.equal(env.outbox.state().pending, 0);
        assert.equal(env.outbox.state().nextTryAt, null);
        assert.equal(env.timersPending(), 0, 'no retry left behind');
    },

    async 'a request with no answer is aborted after the timeout and tried again'() {
        const env = world();
        let calls = 0;
        // The real fetch rejects when its signal aborts; the first call never answers otherwise
        env.setNetwork((url, body, options) => new Promise((resolve, reject) => {
            calls++;
            if (calls > 1) {
                resolve(jsonResponse(200, { ok: true }));
                return;
            }
            options.signal.addEventListener('abort', () => reject(new Error('AbortError')));
        }));
        env.outbox.add({ action: 'pause', stopwatchId: ID, at: T0, body: { shownTotalMs: 1, lap: 1 } });
        await env.settle();
        assert.equal(env.outbox.state().pending, 1);
        await env.advance(REQUEST_TIMEOUT_MS);
        assert.ok(env.outbox.state().nextTryAt !== null, 'a retry is planned');
        await env.advance(RETRY_DELAYS_MS[0]);
        assert.equal(env.outbox.state().pending, 0);
        assert.equal(calls, 2);
    },

    async 'a 4xx is dropped and the taps behind it still go'() {
        const env = world();
        env.setNetwork((url) => (url.includes(OTHER) ? jsonResponse(404, null) : jsonResponse(200, { ok: true })));
        saveAnchor(env.storage, OTHER, { status: 'paused', laps: 1, totalMs: 5_000, lastStartAt: null }, T0);
        saveAnchor(env.storage, ID, { status: 'paused', laps: 1, totalMs: 1_000, lastStartAt: null }, T0);
        env.outbox.add({ action: 'reset', stopwatchId: OTHER, at: T0, body: {} });
        env.outbox.add({ action: 'pause', stopwatchId: ID, at: T0, body: { shownTotalMs: 1_000, lap: 1 } });
        await env.settle();
        assert.equal(env.outbox.state().pending, 0);
        assert.equal(env.outbox.state().dropped, 1);
        // The refused one's anchor goes (the next page goes by the server), the other one's stays
        assert.equal(readAnchor(env.storage, OTHER), null);
        assert.notEqual(readAnchor(env.storage, ID), null);
        assert.equal(env.sent.length, 2);
    },

    async 'two drains at once send each tap once'() {
        const env = world();
        let release;
        env.setNetwork(() => new Promise((resolve) => { release = () => resolve(jsonResponse(200, { ok: true })); }));
        env.outbox.add({ action: 'pause', stopwatchId: ID, at: T0, body: { shownTotalMs: 1_000, lap: 1 } });
        env.outbox.drain();
        env.outbox.drain();
        env.outbox.tryNow();
        await env.settle();
        assert.equal(env.sent.length, 1);
        release();
        await env.settle();
        assert.equal(env.sent.length, 1);
    },

    async 'a tap added while another is on its way waits behind it'() {
        const env = world();
        const releases = [];
        env.setNetwork(() => new Promise((resolve) => releases.push(() => resolve(jsonResponse(200, { ok: true })))));
        env.outbox.add({ action: 'pause', stopwatchId: ID, at: T0, body: { shownTotalMs: 1_000, lap: 1 } });
        await env.settle();
        env.outbox.add({ action: 'resume', stopwatchId: ID, at: T0 + 500, body: { lap: 1 } });
        await env.settle();
        assert.equal(env.sent.length, 1, 'one at a time');
        releases.shift()();
        await env.settle();
        assert.equal(env.sent.length, 2);
        assert.ok(env.sent[1].url.endsWith('/resume'));
        releases.shift()();
        await env.settle();
        assert.equal(env.outbox.state().pending, 0);
    },

    async 'pending taps apply like the server does: a duplicate or a stale lap changes nothing'() {
        const paused = { status: 'paused', laps: 1, totalMs: 60_000, lastStartAt: null };
        const resume = { action: 'resume', stopwatchId: ID, at: T0, body: { lap: 1 } };
        const running = applyPending(paused, [resume]);
        assert.deepEqual(running, { status: 'running', laps: 2, totalMs: 60_000, lastStartAt: T0 });

        // The same Continue twice (an answer lost): still one lap
        assert.deepEqual(applyPending(paused, [resume, resume]), running);

        // An old Stop of lap 1 arriving after lap 2 began: skipped
        const oldStop = { action: 'pause', stopwatchId: ID, at: T0 - 5_000, body: { shownTotalMs: 55_000, lap: 1 } };
        assert.deepEqual(applyPending(running, [oldStop]), running);

        const stop = { action: 'pause', stopwatchId: ID, at: T0 + 9_000, body: { shownTotalMs: 69_000, lap: 2 } };
        assert.deepEqual(applyPending(running, [stop, stop]), { status: 'paused', laps: 2, totalMs: 69_000, lastStartAt: null });

        const fresh = { status: '', laps: 0, totalMs: 0, lastStartAt: null };
        const start = { action: 'start', stopwatchId: ID, at: T0, body: { puzzleId: null } };
        assert.deepEqual(applyPending(fresh, [start, start]), { status: 'running', laps: 1, totalMs: 0, lastStartAt: T0 });
        assert.equal(applyPending(running, [{ action: 'reset', stopwatchId: ID, at: T0, body: {} }]).status, 'gone');
        // Everybody at their own pace: the page loaded again counts down to the same start
        assert.equal(applyPending(fresh, [{ ...start, lead: 4_000 }]).lastStartAt, T0 + 4_000);
        assert.deepEqual(requestFor({ ...start, lead: 4_000 }, T0), requestFor(start, T0));
    },

    async 'a page loaded again goes on from exactly what the phone showed (no jump), the server wins after another device'() {
        const storage = memoryStorage();
        // The phone: lap 2 started at T0 (its own clock), 60 s before it
        saveAnchor(storage, ID, { status: 'running', laps: 2, totalMs: 60_000, lastStartAt: T0 }, T0);

        // The server's state reaches the page shifted by the page's own delay (+180 ms here)
        const server = { status: 'running', laps: 2, totalMs: 60_000, lastStartAt: T0 + 180 };
        const state = startingState(server, readAnchor(storage, ID), []);
        assert.equal(elapsedAt(state, T0 + 5_000), 65_000, 'exactly what the phone counted');

        // Another device stopped and continued it: lap 3 - the server's
        const elsewhere = { status: 'running', laps: 3, totalMs: 90_000, lastStartAt: T0 + 40_000 };
        assert.deepEqual(startingState(elsewhere, readAnchor(storage, ID), []), elsewhere);

        // A Stop on this phone not through yet: applied on top
        const stop = { action: 'pause', stopwatchId: ID, at: T0 + 2_000, body: { shownTotalMs: 62_000, lap: 2 } };
        assert.deepEqual(startingState(server, readAnchor(storage, ID), [stop]), { status: 'paused', laps: 2, totalMs: 62_000, lastStartAt: null });
    },

    async 'a page rendered before the last tap reached the server goes by the tap, not back to the old state'() {
        const storage = memoryStorage();
        // A row's Continue at T0 (lap 3 starts), the page opened at once; its tap went through before the page connected
        saveAnchor(storage, ID, { status: 'running', laps: 3, totalMs: 46_640_192, lastStartAt: T0 }, T0);
        const renderedBefore = { status: 'paused', laps: 2, totalMs: 46_640_192, lastStartAt: null };
        const state = startingState(renderedBefore, readAnchor(storage, ID), [], T0 + 900);
        assert.deepEqual(state, { status: 'running', laps: 3, totalMs: 46_640_192, lastStartAt: T0 });
        assert.equal(elapsedAt(state, T0 + 2_000), 46_642_192, 'counting from the tap');

        // A row's Stop the same way: the shown total, not the server's running clock
        saveAnchor(storage, OTHER, { status: 'paused', laps: 2, totalMs: 32_739, lastStartAt: null }, T0);
        const stillRunning = { status: 'running', laps: 2, totalMs: 1_000, lastStartAt: T0 - 31_739 };
        assert.deepEqual(startingState(stillRunning, readAnchor(storage, OTHER), [], T0 + 500), { status: 'paused', laps: 2, totalMs: 32_739, lastStartAt: null });

        // Long after the tap (it never reached the server, or was refused): the server's
        assert.deepEqual(startingState(renderedBefore, readAnchor(storage, ID), [], T0 + 31_000), renderedBefore);
        // Two steps apart, or another device's change: the server's
        const twoAhead = { status: 'paused', laps: 1, totalMs: 10_000, lastStartAt: null };
        assert.deepEqual(startingState(twoAhead, readAnchor(storage, ID), [], T0 + 900), twoAhead);
        const stoppedElsewhere = { status: 'paused', laps: 3, totalMs: 46_650_000, lastStartAt: null };
        assert.deepEqual(startingState(stoppedElsewhere, readAnchor(storage, ID), [], T0 + 900), stoppedElsewhere);
    },

    async 'switching at the answer: one stops and the other starts at the same instant, with exact totals'() {
        // A ran from T0 with 10 s before; B was paused at 30 s. The dialog was answered at T0 + 7.4 s
        const a = { status: 'running', laps: 1, totalMs: 10_000, lastStartAt: T0 };
        const b = { status: 'paused', laps: 1, totalMs: 30_000, lastStartAt: null };
        const decidedAt = T0 + 7_400;

        const aStop = { action: 'pause', stopwatchId: ID, at: decidedAt, body: { shownTotalMs: Math.floor(elapsedAt(a, decidedAt)), lap: 1 } };
        const bGo = { action: 'resume', stopwatchId: OTHER, at: decidedAt, body: { lap: 1 } };
        assert.equal(aStop.body.shownTotalMs, 17_400);

        // Tapped at the answer, the network down for the first try: sent 1 s later - the values do not move
        const env = world();
        await env.advance(7_400);
        assert.equal(env.now(), decidedAt);
        let down = true;
        env.setNetwork(() => {
            if (down) throw new TypeError('Failed to fetch');
            return jsonResponse(200, { ok: true });
        });
        env.outbox.add(aStop);
        env.outbox.add(bGo);
        await env.settle();
        down = false;
        await env.advance(RETRY_DELAYS_MS[0]);
        assert.equal(env.outbox.state().pending, 0);
        const stopSent = env.sent.filter((request) => request.url.endsWith('/pause')).pop();
        const goSent = env.sent.filter((request) => request.url.endsWith('/resume')).pop();
        assert.deepEqual(stopSent.body, { shownTotalMs: 17_400, lap: 1 });
        assert.equal(goSent.at - goSent.body.tappedMsAgo, decidedAt, 'B starts at the answer, whenever sent');
        assert.equal(elapsedAt(applyPending(b, [bGo]), decidedAt + 1_000), 31_000);
    },

    async 'a prepared one started just now runs, also on a page from before the Start'() {
        const prepared = { status: 'not_started', laps: 0, totalMs: 0, lastStartAt: null };
        const anchor = { status: 'running', laps: 1, totalMs: 0, lastStartAt: T0, savedAt: T0 };
        assert.deepEqual(startingState(prepared, anchor, [], T0 + 2_000), { status: 'running', laps: 1, totalMs: 0, lastStartAt: T0 });
        assert.equal(startingState(prepared, anchor, [], T0 + 600_000).status, 'not_started', 'the server never got it');
    },

    async 'back to 0:00 goes as one request, and the old one is over on this phone at once'() {
        const item = { action: 'back-to-zero', stopwatchId: ID, at: T0, body: { newStopwatchId: OTHER } };
        assert.deepEqual(requestFor(item, T0 + 5_000), { url: `/api/stopwatch/${ID}/back-to-zero`, body: { newStopwatchId: OTHER } });
        assert.equal(applyPending({ status: 'paused', laps: 2, totalMs: 5_000, lastStartAt: null }, [item]).status, 'gone');
    },

    async 'anchors: kept per stopwatch, removed on reset, the oldest go'() {
        const storage = memoryStorage();
        for (let i = 0; i < 45; i++) {
            saveAnchor(storage, `id-${i}`, { status: 'paused', laps: 1, totalMs: i, lastStartAt: null }, T0 + i);
        }
        const kept = JSON.parse(storage.getItem(ANCHORS_KEY));
        assert.equal(Object.keys(kept).length, 40);
        assert.ok(kept['id-44'] && !kept['id-0']);

        saveAnchor(storage, 'id-44', null, T0 + 50);
        assert.equal(readAnchor(storage, 'id-44'), null);

        storage.setItem(ANCHORS_KEY, '{broken');
        assert.equal(readAnchor(storage, 'id-1'), null, 'broken storage is nothing, not an error');
    },

    async 'the queue of an older page moves into the outbox, in order, keeping its values'() {
        const storage = memoryStorage({
            [LEGACY_QUEUE_KEY]: JSON.stringify([
                { action: 'pause', stopwatchId: ID, body: { shownTotalMs: 42_000 }, timestamp: T0 },
                { action: 'resume', stopwatchId: ID, body: {}, timestamp: T0 + 1_000 },
                { action: 'nonsense', stopwatchId: ID, body: {}, timestamp: T0 },
            ]),
            [OUTBOX_KEY]: JSON.stringify([{ key: 'later', action: 'reset', stopwatchId: OTHER, at: T0 + 5_000, body: {} }]),
        });
        let keys = 0;
        migrateLegacyQueue(storage, () => `m${++keys}`);

        const outbox = JSON.parse(storage.getItem(OUTBOX_KEY));
        assert.deepEqual(outbox.map((item) => item.action), ['pause', 'resume', 'reset']);
        assert.deepEqual(outbox[0].body, { shownTotalMs: 42_000 });
        assert.equal(outbox[1].at, T0 + 1_000);
        assert.equal(storage.getItem(LEGACY_QUEUE_KEY), null);
    },

    async 'broken storage or a full one never stops a tap'() {
        const env = world();
        env.storage.setItem(OUTBOX_KEY, 'not json');
        assert.equal(env.outbox.state().pending, 0);
        env.outbox.add({ action: 'pause', stopwatchId: ID, at: T0, body: { shownTotalMs: 1, lap: 1 } });
        await env.settle();
        assert.equal(env.sent.length, 1);

        const full = { getItem: () => null, setItem: () => { throw new Error('QuotaExceededError'); }, removeItem: () => {} };
        assert.doesNotThrow(() => saveAnchor(full, ID, { status: 'paused', laps: 1, totalMs: 1, lastStartAt: null }, T0));
    },
};

const results = {};

for (const [name, scenario] of Object.entries(scenarios)) {
    try {
        await scenario();
        results[name] = 'ok';
    } catch (error) {
        results[name] = String(error?.stack ?? error);
    }
}

process.stdout.write(JSON.stringify(results, null, 2));
