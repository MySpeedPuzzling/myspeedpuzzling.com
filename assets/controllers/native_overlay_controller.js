/* stimulusFetch: 'lazy' */
// Lazy: the bridge library loads only in an app that advertises `overlay` (base.html.twig renders the element only for
// such a shell) - never for web visitors
import { BridgeComponent } from '@hotwired/hotwire-native-bridge';
import * as bootstrap from 'bootstrap';

// What the page can have open over itself (pwa_lifecycle_controller.js keeps the same list for pull-to-refresh) plus
// an open dropdown; the global search is a class on <body>
const OVERLAY_SELECTOR = '.modal.show, .offcanvas.show, .offcanvas.showing, dialog[open], .dropdown-menu.show';
const BOOTSTRAP_EVENTS = ['shown.bs.modal', 'hidden.bs.modal', 'shown.bs.offcanvas', 'hidden.bs.offcanvas', 'shown.bs.dropdown', 'hidden.bs.dropdown'];

export function overlayOpen(root = document) {
    return root.body.classList.contains('global-search-shown') || root.querySelector(OVERLAY_SELECTOR) !== null;
}

/*
 * System Back in the Android app closes what is open over the page before it leaves it (docs/features/mobile-apps/
 * rc-fixes.md, bridge component `overlay`): the page tells the shell whenever something opens or closes, the shell
 * holds Back only while something is open (predictive back keeps working) and replies on Back - this closes the
 * topmost overlay, which reports again.
 */
export default class extends BridgeComponent {
    static component = 'overlay';

    connect() {
        super.connect();
        this.open = null;
        this.report = () => this._report();
        this.observer = new MutationObserver(this.report);
        this.observer.observe(document.body, { attributes: true, attributeFilter: ['class'] });
        BOOTSTRAP_EVENTS.forEach(name => document.addEventListener(name, this.report));
        // <dialog> opening and closing
        document.addEventListener('toggle', this.report, true);
        document.addEventListener('close', this.report, true);
        this._report();
    }

    disconnect() {
        this.observer.disconnect();
        BOOTSTRAP_EVENTS.forEach(name => document.removeEventListener(name, this.report));
        document.removeEventListener('toggle', this.report, true);
        document.removeEventListener('close', this.report, true);
        super.disconnect();
    }

    _report() {
        const open = overlayOpen();

        if (open === this.open) {
            return;
        }

        this.open = open;
        this.send('change', { open }, () => this.closeTopmost());
    }

    // The one on top first: a dropdown inside a modal, a modal over the search bar
    closeTopmost() {
        const dropdown = document.querySelector('.dropdown-menu.show');
        const toggle = dropdown?.parentElement?.querySelector('[data-bs-toggle="dropdown"]');
        if (toggle) {
            bootstrap.Dropdown.getOrCreateInstance(toggle).hide();
            return;
        }

        const dialog = [...document.querySelectorAll('dialog[open]')].pop();
        if (dialog) {
            dialog.close();
            return;
        }

        const modal = [...document.querySelectorAll('.modal.show')].pop();
        if (modal) {
            bootstrap.Modal.getOrCreateInstance(modal).hide();
            return;
        }

        const offcanvas = document.querySelector('.offcanvas.show, .offcanvas.showing');
        if (offcanvas) {
            bootstrap.Offcanvas.getOrCreateInstance(offcanvas).hide();
            return;
        }

        if (document.body.classList.contains('global-search-shown')) {
            document.querySelector('[data-action~="click->global-search#closeSearchBar"]')?.click();
            return;
        }

        // Nothing this knows how to close (it closed itself meanwhile, or it is not one of ours): release Back, so it
        // never goes dead - the next open or close reports again
        this.open = false;
        this.send('change', { open: false }, () => this.closeTopmost());
    }
}
