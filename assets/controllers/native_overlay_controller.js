/* stimulusFetch: 'lazy' */
// Lazy: the bridge library loads only in an app that advertises `overlay` (base.html.twig renders the element only for
// such a shell) - never for web visitors
import { BridgeComponent } from '@hotwired/hotwire-native-bridge';
import * as bootstrap from 'bootstrap';
import { SHOWN_VIEWER, releaseStaleViewerLock } from '../viewer_lock.js';

// What the page can have open over itself (pwa_lifecycle_controller.js keeps the same list for pull-to-refresh); the
// global search is a class on <body>. Dropdowns count only when Bootstrap opened them (shown.bs.dropdown) - a menu a
// template renders with `show` is part of the page, not something Back closes.
const OVERLAY_SELECTOR = '.modal.show, .offcanvas.show, .offcanvas.showing, dialog[open], .players-card-layer:not([hidden], .is-leaving)';
// The photo viewer (lightGallery, photo_viewer_controller.js) is open while <html> carries `lg-on` (set on open, taken
// off the moment it starts closing)
const VIEWER_OPEN_CLASS = 'lg-on';
// Bootstrap puts it on <body> the moment a modal starts to open, before its fade
const MODAL_STARTED_CLASS = 'modal-open';
const BOOTSTRAP_EVENTS = ['shown.bs.modal', 'hidden.bs.modal', 'shown.bs.offcanvas', 'hidden.bs.offcanvas'];

/*
 * System Back in the Android app closes what is open over the page before it leaves it (docs/features/mobile-apps/
 * rc-fixes.md, bridge component `overlay`): the page tells the shell whenever something opens or closes, the shell
 * holds Back only while something is open (predictive back keeps working) and replies on Back - this closes the
 * topmost overlay, which reports again. `window`: what opens is a window over the page and not a small list - in a sheet
 * of the app the page then scrolls by itself, so it is said at once, while the window is still fading in.
 */
export default class extends BridgeComponent {
    static component = 'overlay';

    connect() {
        super.connect();
        this.open = null;
        this.window = null;
        this.openDropdowns = new Set();
        this.report = () => this._report();
        this.dropdownShown = (event) => { this.openDropdowns.add(event.target); this._report(); };
        this.dropdownHidden = (event) => { this.openDropdowns.delete(event.target); this._report(); };
        document.addEventListener('shown.bs.dropdown', this.dropdownShown);
        document.addEventListener('hidden.bs.dropdown', this.dropdownHidden);
        this.observer = new MutationObserver(this.report);
        this.observer.observe(document.body, { attributes: true, attributeFilter: ['class'] });
        this.observer.observe(document.documentElement, { attributes: true, attributeFilter: ['class'] });
        BOOTSTRAP_EVENTS.forEach(name => document.addEventListener(name, this.report));
        // <dialog> opening and closing
        document.addEventListener('toggle', this.report, true);
        document.addEventListener('close', this.report, true);
        // The player card (players_card_controller.js)
        document.addEventListener('msp:overlay-changed', this.report);
        this._report();
    }

    disconnect() {
        this.observer.disconnect();
        document.removeEventListener('shown.bs.dropdown', this.dropdownShown);
        document.removeEventListener('hidden.bs.dropdown', this.dropdownHidden);
        BOOTSTRAP_EVENTS.forEach(name => document.removeEventListener(name, this.report));
        document.removeEventListener('toggle', this.report, true);
        document.removeEventListener('close', this.report, true);
        document.removeEventListener('msp:overlay-changed', this.report);
        super.disconnect();
    }

    _overlayOpen() {
        // A toggle a re-render removed never sends hidden.bs.dropdown
        [...this.openDropdowns].filter(toggle => !toggle.isConnected).forEach(toggle => this.openDropdowns.delete(toggle));

        return this.openDropdowns.size > 0
            || document.body.classList.contains('global-search-shown')
            || this._windowShown();
    }

    _windowShown() {
        // lightGallery shows its container before it locks the page: a lock without one is left over, not open
        return (document.documentElement.classList.contains(VIEWER_OPEN_CLASS) && document.querySelector(SHOWN_VIEWER) !== null)
            || document.querySelector(OVERLAY_SELECTOR) !== null;
    }

    _windowOpen() {
        return document.body.classList.contains(MODAL_STARTED_CLASS) || this._windowShown();
    }

    _report() {
        // A script that takes its <dialog> out of the page in the moment it closes it: `close` is fired at the dialog all the
        // same, never at the document any more - Back stayed held with nothing open, so the next one did nothing
        // (2026-12-25). The same listener put on again is still one
        document.querySelectorAll('dialog[open]').forEach(dialog => dialog.addEventListener('close', this.report));

        const open = this._overlayOpen();
        const windowOpen = this._windowOpen();

        if (open === this.open && windowOpen === this.window) {
            return;
        }

        this.open = open;
        this._send();
    }

    // The one on top first: a dropdown inside a modal, a modal over the search bar. Answers at once with the state
    // after the close started (a modal fades out for 300 ms first): the shell knows its Back was heard - without an
    // answer it gives Back back to the app (a page that was replaced or never loaded). Nothing it knows how to close:
    // Back is released (open false), so it never goes dead
    closeTopmost() {
        const closed = this._closeTopmost();
        this.open = closed && this._overlayOpen();
        this._send();
    }

    _send() {
        this.window = this._windowOpen();
        this.send('change', { open: this.open, window: this.window }, () => this.closeTopmost());
    }

    _closeTopmost() {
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
            dialog.close();
            return true;
        }

        const modal = [...document.querySelectorAll('.modal.show')].pop();
        if (modal) {
            bootstrap.Modal.getOrCreateInstance(modal).hide();
            return true;
        }

        // The player card, under a modal it opened itself
        const card = document.querySelector('.players-card-layer:not([hidden], .is-leaving)');
        if (card) {
            card.querySelector('[data-players-card-close]').click();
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

        return false;
    }
}
