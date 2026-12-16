// No endless loading in the apps: a page visit the server never answers ends, and the shell shows its error screen with
// "Try again" (iOS first asks for the page itself, and loads it when only this web view's connection was dead). Turbo's
// fetches have no time limit of their own, so a dead connection left the loading logo on screen for minutes.
// Works in every installed version of the apps. docs/features/mobile-apps/native-chrome.md "No endless loading".
//
// Only a visit's own page request (a GET): never a form's submission, a frame, nor the first page of a web view (the shell
// loads that one before any script runs). And never a refresh of the page on screen: it hangs unseen, while a failure
// would put the error screen over a good page and lose what the player typed into it. The same page at another address (a
// filter, a tab: Turbo calls it a refresh too) is what the player asked for: limited, unless the page holds their work.

import { BUSY, hasTouchedField } from './native_page_cache.js';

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

const isAndroid = (win) => /Hotwire Native Android|Turbo Native Android|MySpeedPuzzling Android/.test(win.navigator.userAgent);

/** Two addresses of the same page in the same state */
function sameAddress(a, b) {
    return a.split('#')[0] === b.split('#')[0];
}

/** Something typed or a text field in use, a field for files (an upload may run), a component at work. A search's or filter's own form is no work */
export function holdsWork(doc) {
    if (doc.activeElement?.matches('textarea, input:not([type="checkbox"], [type="radio"], [type="button"], [type="submit"])')
        && doc.activeElement.closest('form[method="get" i]') === null) {
        return true;
    }
    // In <body>: Turbo marks <html> as busy during every visit
    return doc.body.querySelector(`input[type="file"], ${BUSY}`) !== null || hasTouchedField(doc.body, 'form[method="get" i]');
}

export function installNativeVisitLimit(Turbo, win = window) {
    const doc = win.document;
    let watch = null;

    // The address of the page on screen, read before the visit: both shells change it at once when a visit starts, before
    // `turbo:visit`. While one still runs the address is already its own, so a second tap on the same filter keeps the
    // first one's. Two sources: a Live Component writes its filters into the window's address only, and its late answer
    // can put an older one back there.
    let shown = [];
    const startVisit = Turbo.navigator.startVisit;
    Turbo.navigator.startVisit = function (...args) {
        if (!this.currentVisit) {
            shown = [win.location.href, this.location?.href].filter(Boolean);
        }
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
        // Android took the page off the screen with the tap: keeping it would be endless loading
        if (visit.isPageRefresh && !isAndroid(win) && holdsWork(doc)) {
            return;
        }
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
            if (!visit || (visit.isPageRefresh && shown.some((address) => sameAddress(visit.location.href, address)))) {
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
