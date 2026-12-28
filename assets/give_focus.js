import { PAGES_AS_BEFORE } from './native_window_dim.js';

// The last thing used was a finger or the mouse. A letter typed into a field is no moving around by keys: a word, then the
// app's Back
let byHand = false;
const TYPED_IN = 'input:not([type="checkbox"], [type="radio"], [type="button"], [type="submit"]), textarea, [contenteditable="true"]';

if (typeof window !== 'undefined') {
    window.addEventListener('pointerdown', () => { byHand = true; }, true);
    window.addEventListener('keydown', ({ key, target }) => {
        if (['Tab', 'Escape', 'Enter'].includes(key) || !target?.matches?.(TYPED_IN)) {
            byHand = false;
        }
    }, true);
    window.addEventListener('hidden.bs.modal', withoutRing);
}

/**
 * The focus a script moves when a window or a list opens or closes: it goes there for everybody, its ring only for who uses
 * the keyboard (DESIGN.md "The Focus Rule"). A browser that does not know `focusVisible` decides by itself, as before.
 * The pages of online events stay as they are until March 2027 (docs/TODO.md).
 */
export function giveFocus(element) {
    element?.focus(isQuiet() ? { preventScroll: true, focusVisible: false } : { preventScroll: true });
}

function isQuiet() {
    return byHand && document.querySelector(PAGES_AS_BEFORE) === null;
}

/** Bootstrap gives the focus back by itself to a button that opens its window by `data-bs-toggle` */
function withoutRing() {
    const opener = document.activeElement;

    if (opener?.matches('[data-bs-toggle="modal"]') && isQuiet()) {
        // A second focus() on the same element changes nothing
        opener.blur();
        giveFocus(opener);
    }
}
