import { keepsPlaceOnce } from './scroll_anchoring.js';

/**
 * After "Show more" the focus stands on the first new row (WCAG 2.4.3; the button is gone or further down) and nothing
 * scrolls: the row stands where the button was. A ring only for whoever came with the keyboard (_show-more.scss).
 */
export function welcomeRow(row, keys) {
    if (!row.hasAttribute('tabindex')) {
        row.setAttribute('tabindex', '-1');
    }

    row.setAttribute('data-show-more-first', keys ? 'keys' : 'tap');
    // The focus lays the page out
    keepsPlaceOnce();
    row.focus({ preventScroll: true });
}

/** A click from the keyboard has no detail */
export const fromKeyboard = (event) => event.detail === 0;
