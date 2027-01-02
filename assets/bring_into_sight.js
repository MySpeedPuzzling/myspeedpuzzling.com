// A choice has put a question on the page that is easily missed: it came where nobody looks any more (the page moved on
// with the list it was chosen from). It is brought into view once, with what it belongs to, the way the first mistake of a
// refused form is (first_wrong_field.js). What is in sight already is not moved.

import { scrollBelowHeader } from './first_wrong_field.js';
import { BY_A_PERSON, endOfBars, scrollerOf } from './keep_place.js';
import { KEYBOARD_UP } from './native_keyboard_keep.js';
import { TYPING } from './quiet_page.js';

/** After a choice the page still moves by itself: the keyboard leaves, the page goes back to where it was before it */
const STANDS_MS = 250;
const WAITS_MS = 3000;
const ROOM = 16;

/** Fingers on the screen now: one that rests there since before the choice is not told again */
let fingers = 0;
['touchstart', 'touchend', 'touchcancel'].forEach((name) => window.addEventListener(name, ({ touches }) => { fingers = touches?.length ?? 0; }, { capture: true, passive: true }));

/**
 * From the moment of a choice, also while its question is still on the way: has somebody taken the page into their own hands
 * since? The tap or the key that chose does not count. Where a browser tells of it only after the choice, its own time
 * (`timeStamp`) is still that of the finger.
 *
 * @returns {{taken: boolean, stop: () => void}}
 */
export function watchHands(view = window) {
    const chosenAt = view.performance.now();
    const take = ({ timeStamp }) => {
        if (timeStamp > chosenAt) {
            hands.taken = true;
            hands.stop();
        }
    };
    const hands = { taken: false, stop: () => BY_A_PERSON.forEach((name) => view.removeEventListener(name, take, true)) };
    BY_A_PERSON.forEach((name) => view.addEventListener(name, take, { capture: true, passive: true }));

    return hands;
}

/** What is seen of the page, or of the window the element stands in: between its bars */
function sightOf(element, view) {
    const scroller = scrollerOf(element);
    const isPage = scroller === view.document.scrollingElement;
    const box = isPage ? { top: 0, bottom: view.innerHeight } : scroller.getBoundingClientRect();
    const { scrollPaddingTop, scrollPaddingBottom } = view.getComputedStyle(scroller);

    return {
        top: Math.max(0, box.top) + Math.max(isPage ? endOfBars(view) : 0, parseFloat(scrollPaddingTop) || 0),
        bottom: Math.min(view.innerHeight, box.bottom) - (parseFloat(scrollPaddingBottom) || 0),
    };
}

/**
 * Nothing happens when somebody types, or has taken the page into their own hands since the choice. Never under a finger.
 *
 * @param {Element} owner what the question belongs to: it comes under the header, when the question has room below it
 * @param {Element} first the question's first line
 * @param {Element} last  what has to be seen of it, to its end
 * @param {ReturnType<typeof watchHands>} hands since the choice
 * @returns {() => void} not any more
 */
export function bringIntoSight(owner, first, last, hands) {
    const view = first.ownerDocument.defaultView;
    const keyboardIsUp = () => view.visualViewport && view.innerHeight - view.visualViewport.height * view.visualViewport.scale > KEYBOARD_UP;
    let frame = null;
    let began = null;
    let stands = null;
    let stood = null;

    const stop = () => {
        view.cancelAnimationFrame(frame);
        hands.stop();
    };

    const look = (now) => {
        const place = `${Math.round(first.getBoundingClientRect().top)} ${view.innerHeight} ${keyboardIsUp()}`;
        began ??= now;

        if (place !== stood || fingers > 0) {
            stood = place;
            stands = now;
        }

        if (hands.taken || !first.isConnected || now - began > WAITS_MS) {
            stop();
        } else if (now - stands < STANDS_MS || keyboardIsUp()) {
            frame = view.requestAnimationFrame(look);
        } else {
            stop();
            view.document.activeElement?.matches(TYPING) || show();
        }
    };

    const show = () => {
        const sight = sightOf(first, view);
        const end = last.getBoundingClientRect().bottom;

        if (first.getBoundingClientRect().top < sight.top || end > sight.bottom) {
            const fits = end - owner.getBoundingClientRect().top + 2 * ROOM <= sight.bottom - sight.top;
            scrollBelowHeader(fits ? owner : first, `${ROOM}px`);
        }
    };

    frame = view.requestAnimationFrame(look);

    return stop;
}
