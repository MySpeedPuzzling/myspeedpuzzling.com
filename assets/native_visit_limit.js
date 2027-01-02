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
/**
 * Still nothing: the page asks the server's smallest address (no database, no-store) whether it is there. Only such a visit
 * asks, once, and not everybody in the same moment: a struggling server gets one tiny request more, never a wave of them
 */
export const ASK_AFTER_MS = 8000;
export const ASK_SPREAD_MS = 1500;
export const ASK_LIMIT_MS = 3000;
export const ASK_URL = '/-/health-check/liveness';
/** A page opened this soon after a form was sent, in any web view of the app, may be the one the form led to */
export const AFTER_FORM_MS = 10000;
export const FORM_SENT_KEY = 'msp-form-sent-at';
/** One tick never counts more: the time a phone kept the page suspended is not time spent waiting */
const MAX_STEP_MS = 2000;
/** Turbo's SystemStatusCode.timeoutFailure - iOS shows "This is taking too long", Android "No connection" */
const TIMEOUT_FAILURE = -1;
/**
 * The server is there and the page takes too long. Any status of 0 or less makes both shells ask for the same page again
 * before they show anything (Android up to 30 s, iOS 8 s and then a whole load): half a minute of the loading logo more, and
 * two heavy requests more for a server that is slow already. A status of a server error shows the error screen with "Try
 * again" at once. 599 is nobody's real answer, so the counts can tell it from one.
 */
export const SLOW_SERVER_FAILURE = 599;

function report(win, visit, kind) {
    try {
        win.navigator.sendBeacon('/native/visit-error', JSON.stringify({ url: visit.location.href, kind }));
    } catch {
        // Counting only
    }
}

/** Something was just saved. Turbo's forms are heard below; a script that saves by itself and then opens a page calls this */
export function rememberSave(win = window) {
    try {
        win.localStorage.setItem(FORM_SENT_KEY, String(Date.now()));
    } catch {
        // Its page counts as any other
    }
}

export function installNativeVisitLimit(Turbo, win = window, random = Math.random) {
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

    const followsAForm = () => {
        try {
            const age = Date.now() - Number(win.localStorage.getItem(FORM_SENT_KEY) ?? 0);

            return age >= 0 && age < AFTER_FORM_MS;
        } catch {
            return false;
        }
    };

    // The quick error screen is for a blank screen only. These fail as they always did, later and after the shells' own try:
    // - something readable is there: a copy Turbo shows meanwhile, or on Back the app's picture of the page (iOS puts its
    //   error screen over either)
    // - the page after a form, where the app lost the answer's text (native_kept_answer.js) and asks for it with a GET: what
    //   was sent is saved, and "our server had a problem" makes people send it again
    const saysSlow = (visit) => visit.action !== 'restore' && !visit.hasCachedSnapshot() && !followsAForm();

    const dropQuestion = (of) => {
        win.clearTimeout(of.askTimer);
        of.question?.abort();
    };

    const stop = () => {
        if (watch) {
            win.clearInterval(watch.timer);
            dropQuestion(watch);
            watch = null;
        }
    };

    // No answer, an error or a page of somebody else's (the edge's check) leave `serverIsThere` false
    const ask = async (from) => {
        from.question = new AbortController();
        const limit = win.setTimeout(() => from.question.abort(), ASK_LIMIT_MS);
        try {
            const answer = await win.fetch(ASK_URL, { cache: 'no-store', credentials: 'omit', signal: from.question.signal });
            from.serverIsThere = answer.ok && (await answer.json()).status === 'ok';
        } catch {
            // As without the question
        } finally {
            win.clearTimeout(limit);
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
            if (watch.waited >= ASK_AFTER_MS && !watch.answered && watch.maySaySlow && watch.askTimer === null) {
                watch.askTimer = win.setTimeout(ask, random() * ASK_SPREAD_MS, watch);
            }
            return;
        }

        const serverIsSlow = watch.serverIsThere && !watch.answered;
        stop();
        report(win, visit, serverIsSlow ? 'slow_server' : 'no_answer');
        visit.request.cancel();
        // Turbo says nothing about a cancelled request, the shell has to hear that the visit failed
        visit.recordResponse({ statusCode: serverIsSlow ? SLOW_SERVER_FAILURE : TIMEOUT_FAILURE, redirected: false });
    };

    // Also a form in a window or a frame. The page may open in another web view (another tab, the page under a sheet)
    doc.addEventListener('turbo:submit-end', (event) => {
        if (!event.detail.formSubmission.isSafe) {
            rememberSave(win);
        }
    });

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
            watch = {
                visit,
                waited: 0,
                last: Date.now(),
                answered: false,
                maySaySlow: saysSlow(visit),
                askTimer: null,
                question: null,
                serverIsThere: false,
                timer: win.setInterval(tick, TICK_MS),
            };
        }, 0);
    });

    // The answer's headers are here, its body follows. A visit's request has no element of its own: the event comes from
    // <html> (a form's or a frame's from that element)
    doc.addEventListener('turbo:before-fetch-response', (event) => {
        if (watch && event.target === doc.documentElement) {
            watch.answered = true;
            dropQuestion(watch);
        }
    });
}
