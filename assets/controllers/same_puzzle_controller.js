/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/**
 * "Is it the same puzzle?" after a scanned barcode that is on another puzzle already (puzzle-report/_same_puzzle_card.html.twig).
 * Every answer comes through here, so that one of them can do something else one day.
 */
export default class extends Controller {
    static targets = ['card', 'after'];

    connect() {
        // The scanner's window still covers the page, and holds the focus until it is closed
        const scanner = document.querySelector('.modal.show');

        if (scanner) {
            scanner.addEventListener('hidden.bs.modal', () => this.cardTarget.focus(), { once: true });
        } else {
            this.cardTarget.focus();
        }
    }

    answer({ params }) {
        // The link itself opens the report of a duplicate with that puzzle picked; sending it takes the card away
        if (params.answer === 'yes') {
            return;
        }

        // Nothing is stored: the card goes, the sentence that the barcode is taken stays
        this.cardTarget.remove();
        this.afterTarget.hidden = false;
        this.afterTarget.focus({ preventScroll: true });
    }
}
