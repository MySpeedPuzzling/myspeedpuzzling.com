// The part of the rule a phone works with before the server has answered (assets/stopwatch_same_clock.js), by the same cases as the
// server's (tests/stopwatch-same-clock.json). Prints {scenario: "ok" | error} - tests/Value/SharedStopwatchClockTest.php reads it.

import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { afterTap, totalAt, withWaiting } from '../assets/stopwatch_same_clock.js';

const cases = JSON.parse(readFileSync(new URL('./stopwatch-same-clock.json', import.meta.url), 'utf8'));
const results = {};
const fresh = { status: 'not_started', laps: 0, totalMs: 0, lastStartAtMs: null, tapId: null, tappedAtMs: null };

const scenario = (name, run) => {
    try {
        run();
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
        tapId,
        tappedAtMs: last === undefined ? null : last[1] ?? last[0],
    };
};

for (const [name, steps] of Object.entries(cases)) {
    scenario(name, () => {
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

scenario('taps that wait are shown one on the other', () => {
    const taps = [
        { id: 'a', on: null, action: 'start', atMs: 1000 },
        { id: 'b', on: 'a', action: 'stop', atMs: 61_000, shownTotalMs: 59_900 },
        { id: 'c', on: 'b', action: 'continue', atMs: 60_900 },
    ];
    const shown = withWaiting(fresh, taps);

    assert.equal(totalAt(shown, 120_900), 119_900, 'kept going: no millisecond is lost');
    assert.deepEqual(withWaiting(withWaiting(fresh, taps.slice(0, 1)), taps), shown, 'the first one was counted meanwhile');
});

scenario('a clock that went another way leaves them out', () => {
    const clock = { ...fresh, status: 'paused', laps: 1, totalMs: 5000, tapId: 'x', tappedAtMs: 6000 };
    const taps = [{ id: 'b', on: 'a', action: 'stop', atMs: 9000 }, { id: 'c', on: 'b', action: 'continue', atMs: 9500 }];

    assert.equal(withWaiting(clock, taps), clock);
    assert.equal(totalAt(clock, 99_000), 5000);
});

console.log(JSON.stringify(results));
