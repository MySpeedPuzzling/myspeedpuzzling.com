// One background refresh where several signals arrive together. A page shown again in the apps hears
// `visibilitychange`, the shell's `msp:shown-again` and - on a class B page, once the morph is in - `msp:page-refreshed`
// within a second or so (native_page_refresh.js), and each asked the server again: on production 2026-12-12 about half of
// the apps' `result_social_counts` and 40 % of their `result_comments_counts` requests repeated the same URL within
// 1.5 s (docs/features/mobile-apps/performance.md). The morph brings the fresh page anyway, so the later asks add nothing.

export const COALESCE_MS = 3000;

/** `refresh` at most once per `windowMs`; calls inside the window are dropped */
export function coalesced(refresh, windowMs = COALESCE_MS, now = () => Date.now()) {
    let last = -Infinity;

    return (...args) => {
        const at = now();
        if (at - last < windowMs) {
            return undefined;
        }
        last = at;

        return refresh(...args);
    };
}
