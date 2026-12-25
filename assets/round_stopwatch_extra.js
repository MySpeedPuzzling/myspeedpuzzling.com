/**
 * An online round's extra time after the limit on the stopwatch pages (docs/features/online-competitions/extra-time.md;
 * round_stopwatch_controller.js) - plain functions, run under node by tests/round-stopwatch-harness.mjs.
 *
 * The stopwatch's phase stays `times_up` from the limit on (round_stopwatch_clock.js stopwatchView(): every
 * `data-stopwatch-when` keeps its meaning); beside it this is the control room's own reading of the same clock -
 * round_state.js deriveView() and control_rows.js extraPhase() -, never a second copy of the rule.
 */

import { deriveView } from './online/round_state.js';
import { EXTRA, extraLeftText, extraPhase } from './online/control_rows.js';

/**
 * At `nowMs` (server time), for a stopwatch state (RoundStopwatchState) with `extraEndsAtMs` - only an online round with
 * extra time has it: `inExtraTime` while it runs, the time left of it and the total time since the start (it stops at the
 * extra time's end, or at a host's stop inside it). Empty for any other round, before the limit, and after a stop before
 * the limit.
 *
 * @returns {{inExtraTime?: boolean, extraLeftMs?: number, totalMs?: number}}
 */
export function stopwatchExtra(stopwatch, nowMs) {
    if (!Number.isFinite(stopwatch?.extraEndsAtMs)) {
        return {};
    }

    const view = deriveView(stopwatch, nowMs);

    if (view.screen !== 'ended' || !Number.isFinite(view.extraEndsAtMs)) {
        return {};
    }

    return { inExtraTime: extraPhase(view) === EXTRA, extraLeftMs: view.extraLeftMs, totalMs: view.totalMs };
}

/**
 * "Extra time 1:48" - the text with `%time%` and the time left as m:ss, rounded up like the control room's
 */
export function extraTimeText(template, extraLeftMs) {
    return (typeof template === 'string' ? template : '%time%').replace('%time%', extraLeftText(extraLeftMs));
}
