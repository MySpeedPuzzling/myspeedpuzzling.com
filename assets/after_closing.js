import { isPageAsBefore } from './sheet_pull.js';

// However busy the phone is, what closes is gone by then
export const LATEST_MS = 1000;

/**
 * Runs `done` once a closing of `ms` has been seen. It starts with the next frame the browser draws, so it is counted from
 * there: counted from the tap, a phone that draws nothing for that long showed no closing at all, the thing was just gone
 * (3 of 420 on a busy Mac, 2026-12-28). The pages of online events still count from the tap. Returns what calls it off.
 */
export function afterClosing(done, ms) {
    if (isPageAsBefore()) {
        const fromTheTap = setTimeout(done, ms);

        return () => clearTimeout(fromTheTap);
    }

    let timer = setTimeout(done, LATEST_MS);
    const frame = requestAnimationFrame(() => {
        clearTimeout(timer);
        timer = setTimeout(done, ms);
    });

    return () => {
        cancelAnimationFrame(frame);
        clearTimeout(timer);
    };
}
