/* stimulusFetch: 'lazy' */
// Lazy: the bridge library loads only in an app that advertises `overlay` (base.html.twig renders the element only for
// such a shell) - never for web visitors
import { BridgeComponent } from '@hotwired/hotwire-native-bridge';
import * as bootstrap from 'bootstrap';
import { nativeBarsIfAny } from '../native_bars.js';
import { APP_COVERS_BARS, COVER_CHANGED, coverOf } from '../native_cover.js';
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
// Before anything moves
const MOVES = ['show.bs.modal', 'hide.bs.modal', 'show.bs.offcanvas', 'hide.bs.offcanvas'];
// Windows with a script of their own: only an app that darkens its bars hears of them, and closes them with Back too
const OWN_WINDOWS = '.multiscan-sheet:not(.d-none), .ev-menu-layer:not([hidden])';
const OWN_WINDOWS_DIM = '.multiscan-sheet-backdrop:not(.d-none), .ev-menu-layer:not([hidden]) > .ev-menu-scrim';

/*
 * System Back in the Android app closes what is open over the page before it leaves it (docs/features/mobile-apps/
 * rc-fixes.md, bridge component `overlay`): the page tells the shell whenever something opens or closes, the shell
 * holds Back only while something is open (predictive back keeps working) and replies on Back - this closes the
 * topmost overlay, which reports again. `window`: what opens is a window over the page and not a small list - in a sheet
 * of the app the page then scrolls by itself, so it is said at once, while the window is still fading in.
 *
 * `cover` ("card" | "question" | null, native_cover.js), only for an app that darkens its own bars with it
 * (`bars` in its user agent and the switch on, the value below): said in the moment a window starts to move, coming and going.
 * `open` and `window` keep their own moments. Every page says it once when it is there, so the bars always come back.
 */
export default class extends BridgeComponent {
    static component = 'overlay';
    static values = { cover: Boolean };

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
        // Turbo keeps <html>: somebody may have signed in, or the switch was turned since the first page
        document.documentElement.classList.toggle(APP_COVERS_BARS, this.coverValue);
        if (this.coverValue) {
            this._watchCover();
        }
        this._report();
    }

    _watchCover() {
        // The bridge connects a restored page once more without a disconnect
        this._leaveCover();
        this.cover = undefined;
        this.coming = null;
        this.watching = new AbortController();
        const { signal } = this.watching;
        const report = () => this._reportCover();

        // The event comes first and may be refused, Bootstrap's classes follow in the same breath
        const moves = (event) => {
            // At once: the observer of <body> may speak before the microtask does
            if (event.type === 'show.bs.modal') {
                this.coming = event;
            }
            queueMicrotask(() => event.defaultPrevented || signal.aborted || report());
        };
        MOVES.forEach(name => document.addEventListener(name, moves, { signal }));
        // <dialog>: `toggle` comes later, in older WebViews never
        this.dialogs = new MutationObserver(this.report);
        this.dialogs.observe(document.documentElement, { attributes: true, subtree: true, attributeFilter: ['open'] });
        document.addEventListener(COVER_CHANGED, this.report, { signal });
        // The shared window's content may ask for another kind of window, a refreshed page takes one away
        ['turbo:frame-load', 'turbo:render'].forEach(name => document.addEventListener(name, this.report, { signal }));
        // On its side a phone shows the same window in the middle
        window.addEventListener('resize', report, { signal });
        // Brought back whole by the browser: the app may have forgotten it
        window.addEventListener('pageshow', (event) => event.persisted && this._send(), { signal });
    }

    disconnect() {
        this.observer.disconnect();
        document.removeEventListener('shown.bs.dropdown', this.dropdownShown);
        document.removeEventListener('hidden.bs.dropdown', this.dropdownHidden);
        BOOTSTRAP_EVENTS.forEach(name => document.removeEventListener(name, this.report));
        document.removeEventListener('toggle', this.report, true);
        document.removeEventListener('close', this.report, true);
        document.removeEventListener('msp:overlay-changed', this.report);
        this._leaveCover();
        super.disconnect();
    }

    _leaveCover() {
        this.watching?.abort();
        this.dialogs?.disconnect();
    }

    _overlayOpen() {
        // A toggle a re-render removed never sends hidden.bs.dropdown
        [...this.openDropdowns].filter(toggle => !toggle.isConnected).forEach(toggle => this.openDropdowns.delete(toggle));

        return this.openDropdowns.size > 0
            || document.body.classList.contains('global-search-shown')
            || this._windowShown()
            || (this.coverValue && document.querySelector(OWN_WINDOWS) !== null);
    }

    _cover() {
        const window = this.coming?.target;
        // There now, or it never came
        if (window && (this.coming.defaultPrevented || window.classList.contains('show') || !window.isConnected || !document.body.classList.contains(MODAL_STARTED_CLASS))) {
            this.coming = null;
        }

        const cover = coverOf(document, this.coming?.target);

        // `null` gives the bars back whatever `bars` said: never while it holds them, only after its `done`
        return cover === null && nativeBarsIfAny()?.holds ? this.cover ?? null : cover;
    }

    // Only this field: the others have moments of their own
    _reportCover() {
        if (this._cover() !== this.cover) {
            this._send();
        }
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

        if (open === this.open && windowOpen === this.window && (!this.coverValue || this._cover() === this.cover)) {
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
        const state = { open: this.open, window: this.window };
        if (this.coverValue) {
            this.cover = this._cover();
            state.cover = this.cover;
        }
        this.send('change', state, () => this.closeTopmost());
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

        // Their dim closes them, as a tap on it does
        const dim = this.coverValue ? [...document.querySelectorAll(OWN_WINDOWS_DIM)].pop() : undefined;
        if (dim) {
            dim.click();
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
