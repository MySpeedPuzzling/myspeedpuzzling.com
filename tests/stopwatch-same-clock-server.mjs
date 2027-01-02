// One clock on several phones without PHP, for tests/stopwatch-same-clock-harness.mjs and tests/stopwatch-shared-page-harness.mjs.

import { afterTap } from '../assets/stopwatch_same_clock.js';

export const fresh = { status: 'not_started', laps: 0, totalMs: 0, lastStartAtMs: null, keepsGoing: false, tapId: null, tappedAtMs: null };

/** The rule of SharedStopwatchClock.php, as far as two phones get with it: a tap on the last one counts, two Stops within 10 s are one */
export const createServer = (time, id = 'table', mark = 'm1') => {
    let clock = { stopwatchId: id, ...fresh, tappedBy: null, tapLateMs: null, savedBy: null, mark };
    let before = null;
    let beforeTap = null;
    const now = () => time.now();
    const known = [];


    return {
        now,
        change: (more) => { clock = { ...clock, ...more }; },
        // Who is in it, and what stays of it when they are not
        gone: new Set(),
        goesOnAs: null,
        answer: (who) => (clock.stopwatchId === undefined || !who ? null : { ...clock, serverNowMs: now() }),
        hear(who, body) {
            const atMs = Math.min(body.atMs ?? now() - body.agoMs, now());
            known.push({ who, ...body, heardAt: now() });
            let outcome = 'not_counted';
            const next = afterTap(clock, { ...body, atMs });

            if (body.id === clock.tapId) {
                outcome = 'known';
            } else if (clock.status !== 'finished' && next !== null) {
                before = clock;
                beforeTap = clock.tapId;
                clock = { ...next, tappedBy: who, tapLateMs: Math.max(0, now() - next.tappedAtMs) };
                outcome = 'counted';
            } else if (body.action === 'stop' && clock.status === 'paused' && body.on === beforeTap && before !== null) {
                const earlier = afterTap(before, { ...body, atMs });

                if (earlier !== null && earlier.tappedAtMs < clock.tappedAtMs && clock.tappedAtMs - earlier.tappedAtMs <= 10_000) {
                    clock = { ...clock, totalMs: earlier.totalMs, tappedAtMs: earlier.tappedAtMs };
                    outcome = 'earlier';
                }
            }

            return { ok: true, outcome, clock: { ...clock, serverNowMs: now() } };
        },
        known,
    };
};
