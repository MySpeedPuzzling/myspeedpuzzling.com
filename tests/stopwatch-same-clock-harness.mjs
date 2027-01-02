// The part of the rule a phone works with before the server has answered (assets/stopwatch_same_clock.js), by the same cases as the
// server's (tests/stopwatch-same-clock.json). Prints {scenario: "ok" | error} - tests/Value/SharedStopwatchClockTest.php reads it.

import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createVirtualClock } from './harness-clock.mjs';
import { createPartyAsker, createServerClock } from '../assets/stopwatch_party.js';
import { afterTap, totalAt, withWaiting } from '../assets/stopwatch_same_clock.js';
import { createSharedClock, keptServerClock } from '../assets/stopwatch_shared_clock.js';
import { createOutbox, fetchAndTell } from '../assets/stopwatch_sync.js';
import { createServer, fresh } from './stopwatch-same-clock-server.mjs';

const cases = JSON.parse(readFileSync(new URL('./stopwatch-same-clock.json', import.meta.url), 'utf8'));
const results = {};

const scenario = async (name, run) => {
    try {
        await run();
        results[name] = 'ok';
    } catch (error) {
        results[name] = error.message;
    }
};

// As the server answers it
const answered = (step, tapId) => {
    const last = step.laps.at(-1);

    return {
        status: step.status,
        laps: step.laps.length,
        totalMs: step.laps.reduce((sum, [from, to]) => sum + (to === null ? 0 : to - from), 0),
        lastStartAtMs: last === undefined || last[1] !== null ? null : last[0],
        keepsGoing: last !== undefined && last[1] === null && step.laps.at(-2)?.[1] === last[0],
        tapId,
        tappedAtMs: last === undefined ? null : last[1] ?? last[0],
    };
};

for (const [name, steps] of Object.entries(cases)) {
    await scenario(name, () => {
        let clock = fresh;
        let tapId = null;

        for (const step of steps) {
            // A phone knows no later moment than the server's now
            const shown = afterTap(clock, { ...step.tap, atMs: Math.min(step.tap.atMs, step.nowMs) });

            if (step.outcome === 'counted') {
                tapId = step.tap.id;
                assert.deepEqual(shown, answered(step, tapId));
            } else {
                assert.equal(shown, null, `${step.outcome} is for the server to say`);
            }

            clock = answered(step, tapId);
        }
    });
}

await scenario('taps that wait are shown one on the other', () => {
    const taps = [
        { id: 'a', on: null, action: 'start', atMs: 1000 },
        { id: 'b', on: 'a', action: 'stop', atMs: 61_000, shownTotalMs: 59_900 },
        { id: 'c', on: 'b', action: 'continue', atMs: 60_900 },
    ];
    const shown = withWaiting(fresh, taps);

    assert.equal(totalAt(shown, 120_900), 119_900, 'kept going: no millisecond is lost');
    assert.deepEqual(withWaiting(withWaiting(fresh, taps.slice(0, 1)), taps), shown, 'the first one was counted meanwhile');
});

await scenario('a clock that went another way leaves them out', () => {
    const clock = { ...fresh, status: 'paused', laps: 1, totalMs: 5000, tapId: 'x', tappedAtMs: 6000 };
    const taps = [{ id: 'b', on: 'a', action: 'stop', atMs: 9000 }, { id: 'c', on: 'b', action: 'continue', atMs: 9500 }];

    assert.equal(withWaiting(clock, taps), clock);
    assert.equal(totalAt(clock, 99_000), 5000);
});

// --- Two phones and one server, in virtual time ---

const MINUTE = 60_000;

const createStorage = () => {
    const kept = new Map();

    return { getItem: (key) => kept.get(key) ?? null, setItem: (key, value) => kept.set(key, String(value)), removeItem: (key) => kept.delete(key) };
};

/** A phone with the page open. `ahead`: its clock is so much ahead of the server's; `way`: one way through its network */
const createPhone = (time, server, me, { ahead = 0, way = 100 } = {}) => {
    const phone = { ahead, way, hasSignal: true, loses: 0, isLooked: true, storage: createStorage(), tab: createStorage(), saw: [], ids: 0 };
    const now = () => time.now() + phone.ahead;
    const wait = (ms) => new Promise((resolve) => time.setTimeout(resolve, ms));
    const fetchFn = async (url, { body = null } = {}) => {
        const fails = () => { throw new TypeError('Failed to fetch'); };

        if (!phone.hasSignal) fails();
        await wait(phone.way);
        const isGone = server.gone.has(me);
        const data = body === null ? server.answer(me) : (isGone ? null : server.hear(me, JSON.parse(body)));
        await wait(phone.wayBack ?? phone.way);

        if (!phone.hasSignal || (body !== null && phone.loses-- > 0)) fails();

        if (isGone) return { status: 404, ok: false, json: async () => ({ ok: false }) };
        if (body === null && server.goesOnAs !== null) data.stopwatchId = server.goesOnAs;

        return { status: 200, ok: true, json: async () => data, clone: () => ({ json: async () => structuredClone(data) }) };
    };

    let answers = null;
    phone.outbox = createOutbox({
        storage: phone.storage,
        fetchFn: (url, request) => fetchAndTell(url, request, (answer) => answers?.(answer), fetchFn, now),
        now,
        setTimer: time.setTimeout,
        clearTimer: time.clearTimeout,
        isOnline: () => phone.hasSignal,
        makeKey: () => `${me}-item-${++phone.ids}`,
        key: 'shared',
    });

    phone.open = (page = { ...server.answer(me) }) => {
        const serverClock = createServerClock(keptServerClock(phone.tab));
        const saw = phone.saw;
        const clock = createSharedClock({
            clock: page,
            me,
            pageOffsetMs: page.serverNowMs - now(),
            serverClock,
            outbox: phone.outbox,
            storage: phone.storage,
            now,
            newId: () => `${me}-${++phone.ids}`,
            onChange: () => saw.push(clock.shown().status),
            onNotCounted: (stop) => saw.push(['not counted', stop.tappedBy, stop.totalMs, stop.shownMs]),
            onSaved: () => saw.push('saved'),
            onLedOn: (id) => saw.push(['led on', id]),
            onOtherPage: () => saw.push('other page'),
        });
        answers = ({ data, sentAt, heardAt }) => {
            serverClock.heard(data.clock.serverNowMs, sentAt, heardAt);
            clock.hearTap({ data, sentAt, heardAt });
        };
        phone.asker = createPartyAsker({
            url: () => 'clock',
            fetchFn,
            now,
            setTimer: time.setTimeout,
            clearTimer: time.clearTimeout,
            isLive: () => false,
            isHidden: () => !phone.isLooked,
            random: () => 0.5,
            serverClock,
            onState: (answer) => { if (!clock.hearAnswer(answer)) phone.asker.askNow(); },
            onGone: () => saw.push('gone'),
        });
        phone.clock = clock;
        phone.asker.start();
    };
    phone.look = (isLooked) => {
        phone.isLooked = isLooked;
        phone.asker[isLooked ? 'askNow' : 'rhythmChanged']();
    };
    phone.signal = (isThere) => {
        phone.hasSignal = isThere;
        if (isThere) {
            phone.outbox.tryNow();
            phone.asker.askNow();
        }
    };
    phone.shows = () => Math.round(phone.clock.totalAt(now()));
    phone.tap = (action) => phone.clock.tap(action, now(), action === 'stop' ? phone.shows() : null);
    phone.open();

    return phone;
};

const table = async (options = {}) => {
    const time = createVirtualClock(1_800_000_000_000);
    const server = createServer(time);
    const anna = createPhone(time, server, 'owner', options.anna);
    const eva = createPhone(time, server, 'eva', options.eva);
    await time.advance(5000);

    return { time, server, anna, eva, both: [anna, eva] };
};

const near = (one, other, ms, words) => assert.ok(Math.abs(one - other) <= ms, `${words ?? ''} ${one} is not ${other}`);

await scenario('two phones show the same clock, and a tap is there at once', async () => {
    const { time, anna, eva, both } = await table();

    assert.equal(anna.tap('start'), true);
    assert.equal(anna.clock.shown().status, 'running', 'before anything was sent');
    assert.equal(anna.tap('start'), false, 'a second tap finds it running');
    await time.advance(MINUTE);
    both.forEach((phone) => near(phone.shows(), MINUTE, 2));

    eva.tap('stop');
    const shown = eva.shows();
    await time.advance(4000);
    assert.deepEqual(both.map((phone) => phone.clock.shown()), [anna.clock.shown(), anna.clock.shown()]);
    assert.equal(anna.shows(), shown, 'what Eva saw at her tap');
    assert.deepEqual([anna.clock.shown().tappedBy, anna.saw.at(-1), anna.clock.isAsking()], ['eva', 'paused', false]);
    assert.deepEqual(eva.saw.filter((saw) => Array.isArray(saw)), []);
});

await scenario('the buttons rest a moment after somebody else', async () => {
    const { time, anna, eva } = await table();
    anna.tap('start');
    assert.equal(anna.clock.isResting(time.now()), false, 'never after a tap of this phone');
    await time.advance(300);
    eva.asker.askNow();
    await time.advance(210);
    assert.equal(eva.clock.isResting(time.now()), true);
    await time.advance(1000);
    assert.equal(eva.clock.isResting(time.now()), false);
});

await scenario('a clock three minutes wrong, and changed while a tap waits', async () => {
    const { time, server, anna, eva } = await table({ eva: { ahead: 3 * MINUTE } });
    eva.tap('start');
    await time.advance(10 * MINUTE);
    near(anna.shows(), 10 * MINUTE, 2, 'Anna');
    near(eva.shows(), 10 * MINUTE, 2, 'Eva');

    // Her Stop knows its moment by the server's clock already
    eva.hasSignal = false;
    eva.tap('stop');
    const stopped = eva.shows();
    await time.advance(MINUTE);
    eva.ahead = 0;
    await time.advance(MINUTE);
    eva.signal(true);
    await time.advance(5000);
    near(server.answer('eva').totalMs, stopped, 2);
    assert.equal(anna.shows(), server.answer('owner').totalMs);
});

await scenario('without a signal: one stops, the other goes on and is asked', async () => {
    const { time, server, anna, eva } = await table();
    anna.tap('start');
    await time.advance(60 * MINUTE);
    eva.hasSignal = false;
    eva.tap('stop');
    await time.advance(20 * MINUTE);
    near(anna.shows(), 80 * MINUTE, 2);
    eva.signal(true);
    await time.advance(4000);

    near(anna.shows(), 60 * MINUTE, 2, 'back to what Eva stopped at');
    assert.deepEqual([anna.clock.isAsking(), eva.clock.isAsking()], [true, false]);
    near(anna.clock.totalIfKeptGoing(time.now()), 80 * MINUTE + 4000, 2);

    // A page loaded again still asks
    anna.asker.stop();
    anna.open();
    assert.equal(anna.clock.isAsking(), true);

    anna.clock.keepGoing();
    near(anna.shows(), 80 * MINUTE + 4000, 2);
    await time.advance(4000);
    near(eva.shows(), 80 * MINUTE + 8000, 2, 'on both');
    assert.equal(server.answer('eva').lastStartAtMs, server.known.at(-1).atMs);
    assert.equal(server.known.at(-1).atMs - server.known[0].atMs, server.answer('eva').totalMs, 'not a millisecond is lost');
});

await scenario('the question is answered, or nobody is asked after ten minutes', async () => {
    for (const isAnswered of [true, false]) {
        const { time, anna, eva } = await table();
        anna.tap('start');
        await time.advance(30 * MINUTE);
        eva.hasSignal = false;
        eva.tap('stop');
        await time.advance(MINUTE);
        eva.signal(true);
        await time.advance(4000);
        assert.equal(anna.clock.isAsking(), true);

        if (isAnswered) {
            anna.clock.stopWasRight();
        } else {
            await time.advance(11 * MINUTE);
        }

        assert.equal(anna.clock.isAsking(), false);
        anna.asker.stop();
        anna.open();
        await time.advance(4000);
        assert.equal(anna.clock.isAsking(), false, 'nor by the next page');
        assert.equal(anna.clock.shown().status, 'paused');
    }
});

await scenario('a Stop that came after another one is said, and what was tapped on it goes along', async () => {
    const { time, server, anna, eva } = await table();
    anna.tap('start');
    await time.advance(60 * MINUTE);
    eva.hasSignal = false;
    anna.tap('stop');
    await time.advance(20 * MINUTE);
    near(eva.shows(), 80 * MINUTE, 2);
    eva.tap('stop');
    await time.advance(2000);
    eva.tap('continue');
    await time.advance(5000);
    eva.signal(true);
    await time.advance(4000);

    assert.equal(eva.outbox.state().pending, 0);
    assert.deepEqual(server.known.map(({ action }) => action), ['start', 'stop', 'stop', 'continue']);
    const [[, who, total, shown]] = eva.saw.filter((saw) => saw[0] === 'not counted');
    assert.equal(who, 'owner');
    near(total, 60 * MINUTE, 2);
    near(shown, 80 * MINUTE, 2);
    assert.equal(eva.clock.shown().status, 'paused');
    assert.equal(eva.clock.isAsking(), false, 'her phone had stopped it itself');
});

await scenario('two Stops in the same moment are one, the earlier', async () => {
    const { time, anna, eva, both } = await table({ eva: { way: 2000 } });
    anna.tap('start');
    await time.advance(MINUTE);
    eva.tap('stop');
    const first = eva.shows();
    await time.advance(700);
    anna.tap('stop');
    await time.advance(12_000);
    both.forEach((phone) => near(phone.shows(), first, 2));
});

await scenario('sent three times because its answers were lost', async () => {
    const { time, server, anna, eva } = await table();
    anna.loses = 2;
    anna.tap('start');
    await time.advance(10_000);
    assert.equal(server.known.length, 3);
    assert.equal(new Set(server.known.map(({ id, atMs }) => id + atMs)).size, 1, 'the same tap of the same moment');
    near(eva.shows(), 10_000, 2);
    near(anna.shows(), 10_000, 2);
    assert.ok(anna.saw.every((saw) => saw === 'running'), 'it never looked as if it had not counted');
});

await scenario('an answer from before the tap is not believed', async () => {
    const { time, anna } = await table();
    anna.tap('start');
    await time.advance(MINUTE);
    // Asked, and the answer takes a while: meanwhile Anna stops and the server has it
    anna.wayBack = 3000;
    anna.asker.askNow();
    await time.advance(150);
    anna.wayBack = 50;
    anna.saw.length = 0;
    anna.tap('stop');
    await time.advance(10_000);
    assert.deepEqual(anna.saw, []);
    assert.equal(anna.clock.shown().status, 'paused');
});

await scenario('asleep, and right again when it is looked at', async () => {
    const { time, anna, eva } = await table();
    anna.tap('start');
    await time.advance(5000);
    eva.look(false);
    await time.advance(5 * MINUTE);
    anna.tap('stop');
    await time.advance(5 * MINUTE);
    assert.equal(eva.clock.shown().status, 'running');
    eva.look(true);
    await time.advance(300);
    near(eva.shows(), anna.shows(), 2);
    assert.equal(eva.clock.isAsking(), false, 'the Stop itself was not late, only this phone');
});

await scenario('a page older than what the phone knows', async () => {
    const { time, server, anna } = await table();
    const drawn = server.answer('owner');
    anna.tap('start');
    await time.advance(2000);
    anna.asker.stop();
    anna.open(drawn);
    assert.equal(anna.clock.shown().status, 'running');
    near(anna.shows(), 2000, 2);
});

await scenario('before the server was ever heard a tap says how long ago it was', async () => {
    const time = createVirtualClock(1_800_000_000_000);
    const server = createServer(time);
    const anna = createPhone(time, server, 'owner', { ahead: -40_000 });
    anna.hasSignal = false;
    anna.tap('start');
    await time.advance(30_000);
    anna.signal(true);
    await time.advance(4000);
    assert.deepEqual([server.known[0].atMs, server.known[0].agoMs >= 30_000], [undefined, true]);
    near(anna.shows(), 34_000, 250);
    near(time.now() - server.answer('owner').lastStartAtMs, 34_000, 250);
});

await scenario('taken out, saved, led on, drawn again', async () => {
    const { time, server, anna, eva } = await table();
    anna.tap('start');
    await time.advance(5000);
    eva.saw.length = 0;
    server.change({ mark: 'm2' });
    await time.advance(3500);
    assert.deepEqual(eva.saw, ['other page']);
    eva.clock.isDrawn();
    await time.advance(3500);
    assert.deepEqual(eva.saw, ['other page']);

    anna.saw.length = 0;
    eva.hasSignal = false;
    eva.tap('stop');
    server.change({ status: 'finished', savedBy: 'owner' });
    eva.signal(true);
    await time.advance(4000);
    assert.deepEqual([eva.saw.at(-1), anna.saw.at(-1), eva.outbox.state().pending], ['saved', 'saved', 0]);
    assert.equal(eva.tap('continue'), false, 'it is over');

    const other = await table();
    other.server.goesOnAs = 'next';
    await other.time.advance(3500);
    assert.deepEqual(other.eva.saw.at(-1), ['led on', 'next']);

    const third = await table();
    third.server.gone.add('eva');
    third.eva.tap('start');
    await third.time.advance(3500);
    assert.deepEqual([third.eva.saw.at(-1), third.eva.outbox.state().pending, third.eva.outbox.state().dropped], ['gone', 0, 1]);
});

console.log(JSON.stringify(results));
