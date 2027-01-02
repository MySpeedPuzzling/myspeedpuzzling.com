/**
 * One clock on several phones: what a tap of this phone makes of the clock it knows, before the server has answered
 * (docs/features/stopwatch.md "The same clock"). The server decides which taps count (SharedStopwatchClock in PHP), this is the part of
 * its rule a phone can know: a tap of its own, made on the last one it has heard of. Both are tested with tests/stopwatch-same-clock.json.
 *
 * The clock is the one of the server's answer: {status, laps, totalMs (the finished laps), lastStartAtMs, keepsGoing, tapId, tappedAtMs}.
 * A pure module, it reads no time and no storage
 */

// As in SharedStopwatchClock: the moment of a Stop comes from two clocks, what the phone showed is exact
export const SHOWN_TOLERANCE_MS = 1500;

/**
 * @param {object} clock as answered
 * @param {{id: string, on: ?string, action: 'start'|'stop'|'continue', atMs: number, shownTotalMs: ?number}} tap as it is sent
 * @returns {?object} the clock after it, null: it was not made on this clock and the server will not count it as it is
 */
export function afterTap(clock, tap) {
    if ((tap.on ?? null) !== (clock.tapId ?? null)) {
        return null;
    }

    if (tap.action === 'start' && clock.status === 'not_started') {
        return running(clock, tap, tap.atMs, 1);
    }

    if (tap.action === 'continue' && clock.status === 'paused') {
        return running(clock, tap, Math.max(tap.atMs, clock.tappedAtMs), clock.laps + 1);
    }

    if (tap.action === 'stop' && clock.status === 'running') {
        let lengthMs = tap.atMs - clock.lastStartAtMs;

        if (Number.isFinite(tap.shownTotalMs) && Math.abs(tap.shownTotalMs - clock.totalMs - lengthMs) <= SHOWN_TOLERANCE_MS) {
            lengthMs = tap.shownTotalMs - clock.totalMs;
        }

        lengthMs = Math.max(0, lengthMs);

        return {
            ...clock,
            status: 'paused',
            totalMs: clock.totalMs + lengthMs,
            lastStartAtMs: null,
            keepsGoing: false,
            tapId: tap.id,
            tappedAtMs: clock.lastStartAtMs + lengthMs,
        };
    }

    return null;
}

/**
 * The clock with every tap that still waits on this phone. One that does not fit takes those behind it along: they were made on it
 */
export function withWaiting(clock, taps) {
    let shown = clock;

    for (const tap of taps) {
        // Counted already, only its answer was lost
        if (tap.id === shown.tapId) {
            continue;
        }

        const next = afterTap(shown, tap);

        if (next === null) {
            return shown;
        }

        shown = next;
    }

    return shown;
}

/** What the clock shows at this moment of the server's clock */
export function totalAt(clock, serverNowMs) {
    return clock.totalMs + (clock.lastStartAtMs === null ? 0 : Math.max(0, serverNowMs - clock.lastStartAtMs));
}

function running(clock, tap, atMs, laps) {
    // From the very moment of the Stop: as if it had not been
    return { ...clock, status: 'running', laps, lastStartAtMs: atMs, keepsGoing: laps > 1 && atMs === clock.tappedAtMs, tapId: tap.id, tappedAtMs: atMs };
}
