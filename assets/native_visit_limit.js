// No endless loading in the apps: a page visit the server never answers ends, and the shell shows its error screen with
// "Try again" (iOS first asks for the page itself, and loads it when only this web view's connection was dead). Turbo's
// fetches have no time limit of their own, so a dead connection left the loading logo on screen for minutes.
// Works in every installed version of the apps. docs/features/mobile-apps/native-chrome.md "No endless loading".
//
// Only a visit's own page request (a GET): never a form's submission, a frame, nor the first page of a web view (the shell
// loads that one before any script runs). And never a refresh of the page on screen: it hangs unseen, while a failure
// would put the error screen over a good page and lose what the player typed into it. The same page at another address (a
// filter, a tab) is a refresh for Turbo only: the shells open it as a new screen, so the old page is gone with the tap.

/**
 * Without the first byte of an answer. Production, 7 days in December 2026: 99.9 % of ~14,800 visits were loaded within
 * 3.8 s, one took longer than 12 s.
 */
export const ANSWER_LIMIT_MS = 12000;
/** For the whole page once the server answers: a slow connection that still delivers is not cut off at the first limit */
export const PAGE_LIMIT_MS = 40000;
export const TICK_MS = 1000;
/** One tick never counts more: the time a phone kept the page suspended is not time spent waiting */
const MAX_STEP_MS = 2000;
/** Turbo's SystemStatusCode.timeoutFailure - iOS shows "This is taking too long", Android "No connection" */
const TIMEOUT_FAILURE = -1;

function report(win, visit) {
    try {
        win.navigator.sendBeacon('/native/visit-error', JSON.stringify({ url: visit.location.href, kind: 'no_answer' }));
    } catch {
        // Counting only
    }
}

export function installNativeVisitLimit(Turbo, win = window) {
    const doc = win.document;
    let watch = null;

    // Whether the running visit leaves its page on the screen: only one to exactly Turbo's own address does (both shells'
    // turbo.js; any other goes to the app, which opens a new screen). Read before the visit changes that address. A visit
    // that still runs may have taken the page away already: a second tap does not bring it back.
    let keepsPage = false;
    const startVisit = Turbo.navigator.startVisit;
    Turbo.navigator.startVisit = function (...args) {
        const pageLeft = this.currentVisit && this.currentVisit.state !== 'completed' && !keepsPage;
        keepsPage = !pageLeft && new URL(args[0], win.location.href).href === this.location?.href;
        return startVisit.apply(this, args);
    };

    const stop = () => {
        if (watch) {
            win.clearInterval(watch.timer);
            watch = null;
        }
    };

    const tick = () => {
        const { visit } = watch;
        if (Turbo.navigator.currentVisit !== visit || visit.state !== 'started' || visit.response || !visit.request) {
            stop();
            return;
        }

        const now = Date.now();
        // A tab loading in the background, the app left: the player is not waiting
        if (doc.visibilityState === 'visible') {
            watch.waited += Math.min(Math.max(0, now - watch.last), MAX_STEP_MS);
        }
        watch.last = now;

        if (watch.waited < (watch.answered ? PAGE_LIMIT_MS : ANSWER_LIMIT_MS)) {
            return;
        }

        stop();
        report(win, visit);
        visit.request.cancel();
        // Turbo says nothing about a cancelled request, the shell has to hear that the visit failed
        visit.recordResponse({ statusCode: TIMEOUT_FAILURE, redirected: false });
    };

    // The visit starts (and asks for its page) right after this event: the first tick finds it
    doc.addEventListener('turbo:visit', () => {
        stop();
        win.setTimeout(() => {
            const visit = Turbo.navigator.currentVisit;
            if (!visit || (visit.isPageRefresh && keepsPage)) {
                return;
            }
            // Two visits started in one go: the first one's watch ends here
            stop();
            watch = { visit, waited: 0, last: Date.now(), answered: false, timer: win.setInterval(tick, TICK_MS) };
        }, 0);
    });

    // The answer's headers are here, its body follows. A visit's request has no element of its own: the event comes from
    // <html> (a form's or a frame's from that element)
    doc.addEventListener('turbo:before-fetch-response', (event) => {
        if (watch && event.target === doc.documentElement) {
            watch.answered = true;
        }
    });
}
