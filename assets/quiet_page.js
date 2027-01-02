/** How long a page has to stay in front of somebody before it says something by itself. The apps load a page up to three times in 1.5 s at start. */
export const SETTLED_MS = 2000;
/** Somebody types or has something open: look again after this */
export const BUSY_MS = 1000;

const BUSY = '.modal.show, .offcanvas.show, .dropdown-menu.show, .desk-panel.is-open, dialog[open], body.modal-open';
export const TYPING = 'textarea, select, [contenteditable="true"], input:not([type="checkbox"]):not([type="radio"]):not([type="button"]):not([type="submit"])';

/** Another page is loading, something is open or somebody types: not the moment to say something by itself */
export function somebodyIsBusy() {
    return document.documentElement.matches('[data-turbo-preview], [aria-busy="true"]')
        || document.querySelector(BUSY) !== null
        || document.activeElement?.matches(TYPING) === true;
}

/** The same, or our last message ("Saved", with its Undo) is still there: what speaks by itself never talks over it */
export function hasToWaitItsTurn() {
    return somebodyIsBusy() || document.querySelector('[data-toast-target~="message"]') !== null;
}
