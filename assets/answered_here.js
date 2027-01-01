import { giveFocus } from './give_focus.js';
import { keepsPlaceOnce } from './scroll_anchoring.js';

/**
 * A button pressed in a box was answered without a new page (feature_request/_vote.stream.html.twig). The answer begins with
 * holdsPlace() and ends with answeredHere(); what it changes above the box in between does not move the box from under the finger.
 */
let held = null;

/** @param {HTMLElement|null} box */
export function holdsPlace(box) {
    if (box !== null) {
        // The browser would move the page as well, or not at all (Safari before 27)
        keepsPlaceOnce();
        held = { box, top: box.getBoundingClientRect().top };
    }
}

/**
 * The focus comes back to the button - Turbo switched it off while it waited, and that loses the focus - or to the box, once the
 * button is gone. Who went on to something else meanwhile stays there.
 *
 * @param {HTMLElement|null} box focusable itself (`tabindex="-1"`)
 */
export function answeredHere(box) {
    const moved = box !== null && held?.box === box ? box.getBoundingClientRect().top - held.top : 0;
    held = null;

    if (Math.abs(moved) >= 1) {
        // To a position, not by a distance: WebKit on iOS 26 moves twice with scrollBy
        window.scrollTo({ top: window.scrollY + moved, behavior: 'instant' });
    }

    if (document.activeElement === null || document.activeElement === document.body) {
        giveFocus(box?.querySelector('button') ?? box);
    }
}
