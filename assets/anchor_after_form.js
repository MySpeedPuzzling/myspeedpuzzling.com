// A form that leads to a place on a page (`/en/my-profile#hidden-results`) opens the page at that place.
//
// Turbo follows the form's redirect with fetch(), and the address of its answer has lost the "#hidden-results": the page came
// up at its top, the hidden results 1.5 screens further down. The server names the place in a header of that one answer
// (AnchorAfterFormSubscriber), and the visit Turbo makes of the answer goes there.
//
// - The address stays without the "#", as Turbo writes it: Back and a reload know nothing of the place and never jump.
// - In turbo:load: it comes in the same turn as Turbo's own scroll to the top, right after it, so nothing is painted in
//   between. In turbo:render the page would still be sent back to its top.
// - The iPhone app begins two visits for a form that leads back, the second without the answer (native_handed_message.js):
//   its page is the one that stays, so a visit right after the first goes to the place too.
// - A page that says at its top what did not work or what is left to do starts there as before. A long "Saved" stands there
//   too, only because it is long: the place itself shows what was saved.
// - The iPhone tells a new page the old one's place now and then: the page is held at its new place for that moment
//   (native_new_page_at_top.js).
// - Nothing is written into the page: the apps' kept copies hold nothing of this.
// - The pages of online events stay as they are until after 28 February 2027 (docs/TODO.md).

import { idOf } from './fold_address.js';
import { messagesOf, RIGHT_AFTER_MS, sameList } from './native_handed_message.js';
import { goWatched } from './native_new_page_at_top.js';
import { cacheKeyOf } from './native_page_cache.js';

export const HEADER = 'X-Page-Anchor';

/** From the answer to the start of its visit, which the apps begin themselves */
export const WAITS_MS = 10 * 1000;

// Between the bars and a target whose own scroll-margin leaves less: in the apps the bar is not the page's, nothing is covered
// there and yet the target would touch it
const ROOM = 12;

// Not `success` and `info`: those float unless they are long (flash_floats())
const MUST_BE_READ = '[data-flash]:not([data-flash="success"]):not([data-flash="info"])';

const isAsBefore = (doc) => doc.body.classList.contains('links-as-before');

/** Where the page's own bars end, 0 where it has none */
function endOfBars(win) {
    const root = win.getComputedStyle(win.document.documentElement);
    const height = (name) => Number.parseFloat(root.getPropertyValue(name)) || 0;

    return height('--header-height') + height('--compact-bar-height');
}

function goTo(place, win) {
    const target = win.document.getElementById(place);

    // Not on the page, or not shown
    if (target === null || target.getClientRects().length === 0) {
        return;
    }

    // At once: the site glides
    target.scrollIntoView({ block: 'start', behavior: 'instant' });
    const missing = endOfBars(win) + ROOM - target.getBoundingClientRect().top;

    if (missing > 0) {
        win.scrollBy({ top: -missing, left: 0, behavior: 'instant' });
    }
}

export function installAnchorAfterForm(win = window) {
    const doc = win.document;
    // Where the last form led to, until its page is there
    let waiting = null;
    // The same, once the visit that shows it has begun
    let shown = null;

    const isItsPage = ({ url, action }) => cacheKeyOf(url) === waiting.address
        || (action === 'restore' && sameList(url, waiting.address));

    doc.addEventListener('turbo:before-fetch-response', ({ target, detail }) => {
        if (!(target instanceof win.HTMLFormElement)) {
            return;
        }

        const response = detail.fetchResponse;
        const place = response.redirected && !isAsBefore(doc) ? idOf(response.header(HEADER) ?? '') : null;
        waiting = place === null ? null : { address: cacheKeyOf(response.location), place, until: Date.now() + WAITS_MS };
        shown = null;

        // The iPhone's second page comes without the message and gets it later (native_handed_message.js)
        if (waiting !== null && win.nativePlatform === 'ios') {
            const asked = waiting;
            response.responseHTML.then((html) => {
                asked.place = messagesOf(html, win)?.notices.some((notice) => notice.matches(MUST_BE_READ)) ? null : asked.place;
            }, () => {});
        }
    });

    doc.addEventListener('turbo:visit', ({ detail }) => {
        // Back in a browser is never the form's own way
        const isAllowed = detail.action !== 'restore' || win.isNativeApp === true;
        waiting = waiting !== null && isAllowed && Date.now() < waiting.until && isItsPage(detail) ? waiting : null;
        shown = waiting;
    });

    doc.addEventListener('turbo:load', () => {
        if (shown === null) {
            return;
        }

        const { place } = shown;
        shown = null;

        if (win.nativePlatform === 'ios') {
            waiting.until = Math.min(waiting.until, Date.now() + RIGHT_AFTER_MS);
        } else {
            waiting = null;
        }

        if (place !== null && !isAsBefore(doc) && doc.querySelector(`main > ${MUST_BE_READ}`) === null) {
            goWatched(() => goTo(place, win));
        }
    });
}
