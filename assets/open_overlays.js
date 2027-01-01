import * as bootstrap from 'bootstrap';
import { SHOWN_VIEWER, releaseStaleViewerLock } from './viewer_lock.js';

// What the page can have open over itself (pwa_lifecycle_controller.js keeps the same list for pull-to-refresh); the
// global search is a class on <body>. Dropdowns count only when Bootstrap opened them (shown.bs.dropdown) - a menu a
// template renders with `show` is part of the page, not something Back closes.
const CARD = '.players-card-layer:not([hidden], .is-leaving)';
const ORGANISER_MENU = '.ev-menu-layer:not([hidden])';
// The dim behind the scan tray's sheets: the server draws them, a tap on it is their Cancel
const SCAN_SHEET = '.multiscan-sheet-backdrop:not(.d-none)';
const OVERLAY_SELECTOR = `.modal.show, .offcanvas.show, .offcanvas.showing, dialog[open], ${CARD}, ${ORGANISER_MENU}, ${SCAN_SHEET}`;
// The photo viewer (lightGallery, photo_viewer_controller.js) is open while <html> carries `lg-on` (set on open, taken
// off the moment it starts closing)
const VIEWER_OPEN_CLASS = 'lg-on';
// Bootstrap puts it on <body> the moment a modal starts to open, before its fade
const MODAL_STARTED_CLASS = 'modal-open';
// "‹ Back" of a view that took a list's place in a sheet of the Android app (insights/line_up/_step_back.html.twig, there only)
const SHEET_STEP = '[data-sheet-step-back]';
const SERVER_ANSWERS_MS = 1500;
// Two questions for one Back stand in line behind whatever kept the page busy and arrive together; two Backs of a hand do not
const SAME_BACK_MS = 250;
const BOOTSTRAP_EVENTS = ['shown.bs.modal', 'hidden.bs.modal', 'shown.bs.offcanvas', 'hidden.bs.offcanvas'];

// The Android app asks `overlay` first, and after 400 ms without an answer the leave guard, for the same Back. A page busy that
// long hears both when it is free again: the first closed the photo, the second found nothing open and left the page
let overlayClosedAt = -Infinity;

export const overlayHasClosed = () => {
    overlayClosedAt = performance.now();
};

export const isSameBack = () => performance.now() - overlayClosedAt < SAME_BACK_MS;

/**
 * What lies open over the page, for the apps' Back (native_overlay_controller.js, native_leave_guard_controller.js):
 * `changed` is called whenever something may have opened or closed, `closeTopmost()` closes what is on top.
 */
export class OpenOverlays {
    constructor(changed) {
        this.openDropdowns = new Set();
        this.scanSheetAsked = 0;
        this.changed = () => {
            this.hearDialogs();
            changed();
        };
        this.dropdownShown = (event) => { this.openDropdowns.add(event.target); this.changed(); };
        this.dropdownHidden = (event) => { this.openDropdowns.delete(event.target); this.changed(); };
        document.addEventListener('shown.bs.dropdown', this.dropdownShown);
        document.addEventListener('hidden.bs.dropdown', this.dropdownHidden);
        this.observer = new MutationObserver(this.changed);
        this.observer.observe(document.body, { attributes: true, attributeFilter: ['class'] });
        this.observer.observe(document.documentElement, { attributes: true, attributeFilter: ['class'] });
        BOOTSTRAP_EVENTS.forEach(name => document.addEventListener(name, this.changed));
        // <dialog> opening and closing
        document.addEventListener('toggle', this.changed, true);
        document.addEventListener('close', this.changed, true);
        // The player card, the organisers' menu, the scan tray's sheets
        document.addEventListener('msp:overlay-changed', this.changed);
        this.hearDialogs();
    }

    // A script that takes its <dialog> out of the page in the moment it closes it: `close` is fired at the dialog all the
    // same, never at the document any more - Back stayed held with nothing open, so the next one did nothing (2026-12-25).
    // The same listener put on again is still one
    hearDialogs() {
        document.querySelectorAll('dialog[open]').forEach(dialog => dialog.addEventListener('close', this.changed));
    }

    stop() {
        this.observer.disconnect();
        document.removeEventListener('shown.bs.dropdown', this.dropdownShown);
        document.removeEventListener('hidden.bs.dropdown', this.dropdownHidden);
        BOOTSTRAP_EVENTS.forEach(name => document.removeEventListener(name, this.changed));
        document.removeEventListener('toggle', this.changed, true);
        document.removeEventListener('close', this.changed, true);
        document.removeEventListener('msp:overlay-changed', this.changed);
    }

    isOpen() {
        // A toggle a re-render removed never sends hidden.bs.dropdown
        [...this.openDropdowns].filter(toggle => !toggle.isConnected).forEach(toggle => this.openDropdowns.delete(toggle));

        return this.openDropdowns.size > 0
            || document.body.classList.contains('global-search-shown')
            || document.querySelector(SHEET_STEP) !== null
            || this.isWindowShown();
    }

    // A window over the page and not a small list, said while a modal still fades in: in a sheet of the Android app the
    // page then scrolls by itself (rc-fixes.md "A window inside a sheet")
    isWindowOpen() {
        return document.body.classList.contains(MODAL_STARTED_CLASS) || this.isWindowShown();
    }

    isWindowShown() {
        // lightGallery shows its container before it locks the page: a lock without one is left over, not open
        return (document.documentElement.classList.contains(VIEWER_OPEN_CLASS) && document.querySelector(SHOWN_VIEWER) !== null)
            || document.querySelector(OVERLAY_SELECTOR) !== null;
    }

    // The one on top first: a dropdown inside a modal, a modal over the search bar. False: nothing it knows how to close
    closeTopmost() {
        // The photo viewer stands above everything, the result detail's modal too
        // A lock no shown viewer owns (its page went while it was open) is taken off, never held as open (viewer_lock.js)
        releaseStaleViewerLock(document);
        // The viewer's controller answers by preventDefault() (gallery_controller.js, photo_viewer_controller.js): one
        // nobody answers for is no reason to hold Back - the next overlay or the page's own Back (the puzzle's picture
        // had no answer until 2026-12-11: Back did nothing while it was open)
        const viewer = [...document.querySelectorAll('.lg-container.lg-show-in')].pop();
        if (viewer && document.documentElement.classList.contains(VIEWER_OPEN_CLASS)
            && !viewer.dispatchEvent(new CustomEvent('msp:close-viewer', { cancelable: true }))) {
            return true;
        }

        const toggle = [...this.openDropdowns].pop();
        if (toggle) {
            this.openDropdowns.delete(toggle);
            bootstrap.Dropdown.getOrCreateInstance(toggle).hide();
            return true;
        }

        const dialog = [...document.querySelectorAll('dialog[open]')].pop();
        if (dialog) {
            // One with something not saved in it asks first (leave_question_controller.js)
            if (dialog.dispatchEvent(new CustomEvent('msp:close-dialog', { cancelable: true }))) {
                dialog.close();
            }

            return true;
        }

        const modal = [...document.querySelectorAll('.modal.show')].pop();
        if (modal) {
            bootstrap.Modal.getOrCreateInstance(modal).hide();
            return true;
        }

        // The player card, under a modal it opened itself
        const card = document.querySelector(CARD);
        if (card) {
            card.querySelector('[data-players-card-close]').click();
            return true;
        }

        const menu = document.querySelector(ORGANISER_MENU);
        if (menu) {
            menu.querySelector('[data-ev-menu-close]').click();
            return true;
        }

        const scanSheet = [...document.querySelectorAll(SCAN_SHEET)].pop();
        if (scanSheet) {
            // The server closes it, and the same tap would open it again: a second Back right after waits for the answer
            if (Date.now() - this.scanSheetAsked > SERVER_ANSWERS_MS) {
                this.scanSheetAsked = Date.now();
                scanSheet.click();
            }

            return true;
        }

        const offcanvas = document.querySelector('.offcanvas.show, .offcanvas.showing');
        if (offcanvas) {
            bootstrap.Offcanvas.getOrCreateInstance(offcanvas).hide();
            return true;
        }

        if (document.body.classList.contains('global-search-shown')) {
            document.querySelector('[data-action~="click->global-search#closeSearchBar"]')?.click();
            return true;
        }

        // Nothing over the sheet: back to the list this view took the place of. Gone from the page's count at once - a second
        // Back before the list is there closes the sheet, never a Back that does nothing
        const step = document.querySelector(SHEET_STEP);
        if (step) {
            step.removeAttribute('data-sheet-step-back');
            step.click();
            return true;
        }

        return false;
    }
}
