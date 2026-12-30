import { askNative } from './native_bridge.js';

/*
 * "Back is free" and "open the next page" said in one moment: the iPhone may open the page first, then gives its swipe back
 * in the middle of the change of screens, and the swipe stays dead on the new one (docs/features/mobile-apps/native-chrome.md
 * "Leaving a page that held Back"). So a visit proposed right after "Back is free" waits for the answer to a question asked in
 * between - the app takes both in turn. The website and Android never wait for that.
 */

// No answer: the visit goes anyway, a link is never dead. As long as the app itself waits for a page (LeaveGuardState.patience)
export const PATIENCE_MS = 1000;

let asking = null;

// Two frames this close together: the phone keeps up with the page (a phone that saves power draws 30 a second)
const KEEPS_UP_MS = 40;

// A phone that does not keep up: the visit goes on, a tap must not feel late. Shorter on the iPhone, where the list is rarely
// in the app's picture anyway
const DRAWN_PATIENCE_MS = { ios: 150, android: 300 };

/*
 * A page is not told when its frame is on the glass. Right after the app's start the frames come late, and two of them were not
 * enough: so two in a row that came in time.
 */
const framesComeInTime = (isOver) => new Promise((resolve) => {
    let last = null;
    let inTime = 0;

    const frame = (now) => {
        inTime = last !== null && now - last <= KEEPS_UP_MS ? inTime + 1 : 0;
        last = now;

        if (inTime === 2 || isOver()) {
            resolve();
        } else {
            requestAnimationFrame(frame);
        }
    };

    requestAnimationFrame(frame);
});

/*
 * Chromium does say it, about a tap: its report (Event Timing) comes once the frame after the tap was shown. On Android what was
 * under the list is painted first, and two frames in time were over before that.
 */
const tapWasShown = (isOver) => new Promise((resolve) => {
    if (window.nativePlatform !== 'android' || !window.PerformanceObserver?.supportedEntryTypes?.includes('event')) {
        resolve();

        return;
    }

    const reports = new window.PerformanceObserver((list) => {
        if (isOver() || list.getEntries().some(({ name }) => name === 'click')) {
            reports.disconnect();
            resolve();
        }
    });
    // The shortest there is
    reports.observe({ type: 'event', durationThreshold: 16 });
});

const drawn = () => new Promise((resolve) => {
    let isOver = false;
    const end = () => {
        isOver = true;
        clearTimeout(limit);
        resolve();
    };
    const limit = setTimeout(end, DRAWN_PATIENCE_MS[window.nativePlatform]);

    Promise.all([framesComeInTime(() => isOver), tapWasShown(() => isOver)]).then(end);
});

/** The apps show their own picture of a page on the way back to it */
export const isInApp = () => window.nativePlatform === 'ios' || window.nativePlatform === 'android';

/** A visit that has not begun yet: the page is on its way out */
export const isVisitWaiting = () => asking?.hasVisit() === true;

/** Called by the leave guard once it has said that Back is free */
export function visitsWaitUntilBackIsFree() {
    if (window.nativePlatform !== 'ios') {
        return;
    }

    // Copies nothing: without a picture the app only answers. No answer: the limit
    visitsWait(() => askNative('image-actions', 'copy', {}, PATIENCE_MS));
}

/** What was taken off the page is off the screen too: both apps make their picture of the page in the moment they are asked for the next one */
export function visitsWaitUntilDrawn() {
    if (isInApp()) {
        visitsWait(drawn);
    }
}

function visitsWait(until) {
    const adapter = window.Turbo?.session?.adapter;

    if (typeof adapter?.visitProposedToLocation !== 'function') {
        return;
    }

    // Both said in one step, no visit yet: it waits for both
    if (asking?.hasVisit() === false) {
        asking.waitFor(until());

        return;
    }

    asking?.goOn();
    // The app's own stands on the prototype. On Android native_kept_answer.js has put one before it
    const before = Object.getOwnPropertyDescriptor(adapter, 'visitProposedToLocation');
    let visit = null;
    let answers = 0;
    const mine = {
        hasVisit: () => visit !== null,
        waitFor(answer) {
            answers += 1;
            answer.then(() => {
                answers -= 1;

                if (answers === 0) {
                    mine.goOn();
                }
            }, () => {});
        },
        goOn() {
            if (asking !== mine) {
                return;
            }

            asking = null;
            clearTimeout(limit);
            delete adapter.visitProposedToLocation;

            if (before) {
                Object.defineProperty(adapter, 'visitProposedToLocation', before);
            }

            if (visit !== null) {
                adapter.visitProposedToLocation(...visit);
            }
        },
    };
    // With all it came with: a redirect after a form brings its page along. Two taps: the later one
    adapter.visitProposedToLocation = (...proposal) => {
        visit = proposal;
    };
    const limit = setTimeout(() => mine.goOn(), PATIENCE_MS);
    asking = mine;
    mine.waitFor(until());
}
