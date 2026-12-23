import { Controller } from '@hotwired/stimulus';
import { openAddressed } from '../fold_address.js';

/**
 * Opens the fold the address names and scrolls to it (_fold.html.twig): on arrival and on a change of the address. A second
 * tap on the same link is a Turbo visit, so an arrival again.
 */
export default class extends Controller {
    connect() {
        this.show = () => {
            // The browser jumped before the fold opened: jump again
            openAddressed(this.element, window.location.hash)?.scrollIntoView({ block: 'start' });
        };

        window.addEventListener('hashchange', this.show);
        this.show();
    }

    disconnect() {
        window.removeEventListener('hashchange', this.show);
    }
}
