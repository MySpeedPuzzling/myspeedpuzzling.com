// One background refresh where several signals arrive together. A page shown again in the apps hears
// `visibilitychange`, the shell's `msp:shown-again` and - on a class B page, once the morph is in - `msp:page-refreshed`
// within a second or so (native_page_refresh.js), and each asked the server again: on production 2026-12-12 about half of
// the apps' `result_social_counts` and 40 % of their `result_comments_counts` requests repeated the same URL within
// 1.5 s (docs/features/mobile-apps/performance.md). The first ask already brought the numbers for every block on the
// page - held blocks the morph never touches (Home's feed) included - so a second one for the same page adds nothing.
//
// The hooks live as long as the document (one per tab in the apps), so the window belongs to the page shown - its
// <body> element: the shell's "shown again" and the morph of <main> after it keep the body (one ask), any other page -
// Back to Home inside the window too, whose copy is a body of its own - asks. An ask that failed (offline, 5xx) does
// not hold the next signal back. The window starts with the ask, not its answer: the morph's signal comes while the
// first ask is on its way.

export const COALESCE_MS = 3000;

/**
 * `refresh` at most once per `windowMs` for the same page; calls inside the window on that page are dropped. `refresh`
 * may return (a promise of) `false` for an ask that failed - the window then closes at once.
 */
export function coalesced(refresh, windowMs = COALESCE_MS, now = () => Date.now(), page = () => globalThis.window?.document?.body) {
    let last = -Infinity;
    let lastPage = null;

    return (...args) => {
        const at = now();
        const current = page();

        if (current === lastPage && at - last < windowMs) {
            return undefined;
        }

        last = at;
        lastPage = current;

        const forget = () => {
            if (last === at && lastPage === current) {
                last = -Infinity;
                lastPage = null;
            }
        };
        const result = refresh(...args);
        Promise.resolve(result).then((ok) => {
            if (ok === false) {
                forget();
            }
        }, forget);

        return result;
    };
}
