/**
 * No pull to refresh in the Android app as long as anything lies over the page: a card, a sheet, a window, a question, the
 * photo viewer (docs/features/mobile-apps/polish.md "A hasty flick on a sheet" and "A window's head loaded the page again").
 *
 * Hotwire Android asks the page at every touch whether it may refresh, and forgets the answer when the finger lifts. The
 * answer to a hasty flick came too late: the app had taken the finger for its refresh, and the sheet stayed open. So as long
 * as something lies over the page, the answer stands before the finger comes - given when it opens, again whenever a finger
 * lifts, and taken back when it is closed.
 *
 * It can never stay behind for good: the next touch on the page asks again (Hotwire's own listener). Without Hotwire's
 * channel nothing is said, and a message an app does not know it only writes into its log.
 */
import { isPageAsBefore } from './sheet_pull.js';
import { SHOWN_VIEWER } from './viewer_lock.js';

const ATTRIBUTE = 'data-native-prevent-pull-to-refresh';
// From the bottom, over the whole page: the player's and the puzzle's card, the filters, the list behind ⋯
const SHEETS = '.players-card-layer.is-sheet:not([hidden], .is-leaving), .filter-sheet.show:not(.hiding), .action-list-shade:not([data-closing])';
// A pull on a window's head loaded the page behind it again, and what was typed in the window was gone. On every width
const WINDOWS = `.modal.show, dialog[open], html.lg-on ${SHOWN_VIEWER}`;
// Beside an open sheet, not inside it
const DIM = '.offcanvas-backdrop';

const CHANGES = ['msp:overlay-changed', 'shown.bs.modal', 'hidden.bs.modal', 'shown.bs.offcanvas', 'hidden.bs.offcanvas',
    'shown.bs.dropdown', 'hidden.bs.dropdown', 'turbo:frame-load', 'turbo:render', 'turbo:load'];
// The page goes, or a copy of it is made
const LEAVES = ['turbo:before-cache', 'turbo:before-render'];

/** What is open over the page; nothing on the pages of online events until March 2027 (docs/TODO.md) */
export function openSheets(win = window) {
    const { document: doc } = win;

    return isPageAsBefore(doc) ? [] : [...doc.querySelectorAll(`${SHEETS}, ${WINDOWS}`)];
}

export function installNativeRefreshHold(win = window) {
    const { document: doc } = win;
    // What has the attribute from here: a finger beside the sheet, on the dark, asks for no refresh either
    let marked = [];
    let held = false;

    const say = (name, args = []) => {
        try {
            win.TurboSessionChannel?.postMessage(JSON.stringify({ name, args }));
        } catch {
            // The app asks at the next touch, as ever
        }
    };

    const release = () => {
        marked.forEach((element) => element.removeAttribute(ATTRIBUTE));
        marked = [];

        if (held) {
            held = false;
            say('elementTouchEnded');
        }
    };

    const update = () => {
        const sheets = openSheets(win);

        if (sheets.length === 0) {
            release();

            return;
        }

        const covers = [...sheets, ...doc.querySelectorAll(DIM)];
        marked.filter((element) => !covers.includes(element)).forEach((element) => element.removeAttribute(ATTRIBUTE));
        marked = covers.filter((element) => marked.includes(element) || !element.hasAttribute(ATTRIBUTE));
        marked.forEach((element) => element.setAttribute(ATTRIBUTE, ''));

        if (!held) {
            held = true;
            say('elementTouchStarted', [true]);
        }
    };

    CHANGES.forEach((type) => doc.addEventListener(type, update));
    // A question and the photo viewer tell nobody else. On <html>, which stays when Turbo changes the page
    new win.MutationObserver(update).observe(doc.documentElement, { attributes: true, attributeFilter: ['open'], subtree: true });
    new win.MutationObserver(update).observe(doc.documentElement, { attributes: true, attributeFilter: ['class'] });
    LEAVES.forEach((type) => doc.addEventListener(type, release));
    win.addEventListener('pagehide', release);
    // All three after Hotwire's own on `document`. It has just answered for this finger: that answer stands until the finger is
    // gone, also when a window ends its way out meanwhile
    win.addEventListener('touchstart', () => {
        held = false;
    }, { passive: true });
    // Hotwire has just taken its answer back. After a cancel it does not: said again, so that closing takes it back
    ['touchend', 'touchcancel'].forEach((type) => win.addEventListener(type, () => {
        held = false;
        update();
    }, { passive: true }));
}
