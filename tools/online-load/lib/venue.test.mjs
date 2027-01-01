// The venue's reads of a phone (venue.js), on a clock of its own: `node --test tools/online-load/lib/`
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { VenueReader } from './venue.js';

const GO = 1_000_000;

/** One phone's loop as evening.js runs it: tick, then asleep until the next moment, at most a second */
function run(t, { role = 'both', from = GO - 5000, to, endsAt = Infinity, ...options }) {
    t.mock.timers.enable({ apis: ['Date'], now: from });
    const shown = [];
    const reads = [];
    const phone = { role, api: '/api', state: { round: {}, entry: {} }, call: (name) => { reads.push([name, Date.now() - GO]); return { res: { timings: { duration: 1 } } }; } };
    const reader = new VenueReader({ ...options, metrics: { boardAtGo: { add() {} }, peopleShown: { add: () => shown.push(Date.now() - GO) } } });
    let ticks = 0;
    reader.joined(phone);

    while (Date.now() < to) {
        const now = Date.now();
        const screen = now < GO ? 'countdown' : (now < endsAt ? 'running' : 'ended');
        reader.tick(phone, { screen, startedAtMs: GO, elapsedMs: screen === 'countdown' ? 0 : Math.min(now, endsAt) - GO });
        ticks += 1;
        t.mock.timers.setTime(Math.max(now + 1, Math.min(now + 1000, Math.ceil(reader.nextDue()))));
    }

    t.mock.timers.reset();

    return { shown, reads, ticks, people: reads.filter(([name]) => name === 'people').map(([, at]) => at) };
}

test('off by default: no read of the call, `people` once a minute', (t) => {
    const { shown, people } = run(t, { to: GO + 300_000 });
    assert.deepEqual(shown, []);
    assert.ok(people.length >= 5 && people.length <= 6, String(people));
});

test('after GO: one read between 10 and 15 s, for every kind of device', (t) => {
    for (const role of ['both', 'camera', 'controls']) {
        const { shown } = run(t, { role, to: GO + 60_000, callAfterGo: true });
        assert.equal(shown.length, 1, role);
        assert.ok(shown[0] >= 10_000 && shown[0] <= 15_010, `${role}: ${shown}`);
    }
});

test('"Show to everybody": every time within the same two seconds, never late by a tick', (t) => {
    for (let phone = 0; phone < 50; phone += 1) {
        const { shown } = run(t, { from: GO - 5000 - phone * 37, to: GO + 200_000, showEveryMs: 60_000 });
        assert.deepEqual(shown.map((at) => Math.floor(at / 60_000)), [1, 2, 3]);
        shown.forEach((at) => assert.ok(at % 60_000 <= 2010, String(at)));
    }
});

test('a page opened in the middle of the round waits for the next one', (t) => {
    const { shown } = run(t, { from: GO + 70_000, to: GO + 130_000, callAfterGo: true, showEveryMs: 60_000 });
    assert.equal(shown.length, 1);
    assert.ok(shown[0] >= 120_000 && shown[0] <= 122_010, String(shown));
});

test('it takes the place of the next read of the minute', (t) => {
    const { shown, people } = run(t, { to: GO + 300_000, showEveryMs: 50_000 });
    assert.equal(shown.length, 5);
    assert.equal(people.filter((at) => at > 50_000).length, 5, String(people));
});

test('the end of the round: nothing left over, the loop still sleeps', (t) => {
    const { shown, ticks } = run(t, { to: GO + 180_000, endsAt: GO + 59_000, callAfterGo: true, showEveryMs: 60_000 });
    assert.equal(shown.length, 1);
    assert.ok(ticks < 400, `${ticks} ticks in 185 s`);
});
