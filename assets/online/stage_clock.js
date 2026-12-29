/**
 * The words of the clock on the hosts' Stage page (templates/online_stage/_clock.html.twig; venue-parts.md §3 "As built: the
 * start on the Stage") - pure, painted by online_control_controller.js.
 */

import { COUNTDOWN_MS } from './round_state.js';

// The place of "Reveal … at GO" stays this long after GO
export const KEEP_AFTER_GO_MS = 10_000;
// "Start in 10 s" is stored in whole seconds, so it begins up to a second before its ten
const SOON_MS = COUNTDOWN_MS + 1000;

/**
 * "Start in 10 s" counts down from the first moment and from 10, never "Start scheduled" at 11
 */
export function countingDown(view) {
    return (view.screen === 'scheduled' || view.screen === 'countdown') && view.countdownMs <= SOON_MS
        ? { ...view, screen: 'countdown', countdownMs: Math.min(view.countdownMs, COUNTDOWN_MS) }
        : view;
}

/**
 * What the start the page shows does with the secret puzzles, null = there is none, or nobody said yet: the first of
 * `starts` that is about this very start - a pushed clock is newer than the answer that said the rest.
 *
 * @param {{startedAtMs: null|number}} view
 * @param {Array<null|undefined|{count: number, startedAtMs: null|number, revealAtMs: null|number}>} starts
 *   OnlineLiveState::secretAtStart(), `revealAtMs` null = a test start
 */
export function startOf(view, starts) {
    return starts.find((start) => Number.isFinite(start?.startedAtMs) && start.startedAtMs === view.startedAtMs) ?? null;
}

/**
 * @returns {null|{key: string, minutes: number}}
 */
export function secretWords(start, nowMs) {
    if (start === null) {
        return null;
    }

    const minutes = start.revealAtMs === null ? 0 : Math.round((start.revealAtMs - start.startedAtMs) / 60_000);

    if (start.revealAtMs === null) {
        return { key: 'secret_stays', minutes };
    }

    if (nowMs >= start.revealAtMs) {
        return { key: 'secret_out', minutes };
    }

    return { key: minutes > 0 ? 'secret_after_go' : 'secret_at_go', minutes };
}
