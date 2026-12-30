/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/**
 * "Is it the same puzzle?" after a scanned barcode that is on another puzzle already (puzzle-report/_same_puzzle_card.html.twig).
 * Every answer comes through here. "Yes" is a link to the short window, or a button that joins the two at once; when somebody
 * has used the puzzle in between, the card comes back with `opens` and shows that window by itself.
 */
export default class extends Controller {
    static targets = ['card', 'after', 'opens'];
    static values = { opens: Boolean };

    connect() {
        document.addEventListener('hidden.bs.modal', this.comeIntoSight);
        this.comeIntoSight();
    }

    disconnect() {
        document.removeEventListener('hidden.bs.modal', this.comeIntoSight);
    }

    // Once the scanner's window has gone. While it fades out it has no `.show` any more, but still covers the page and holds
    // the focus: Bootstrap takes `modal-open` off the body at the very end, right before `hidden.bs.modal`
    comeIntoSight = () => {
        if (document.body.classList.contains('modal-open')) {
            return;
        }

        document.removeEventListener('hidden.bs.modal', this.comeIntoSight);

        if (!this.hasCardTarget) {
            return;
        }

        const card = this.cardTarget;
        const { scrollMarginTop, scrollMarginBottom } = window.getComputedStyle(card);
        const room = window.innerHeight - (parseFloat(scrollMarginTop) || 0) - (parseFloat(scrollMarginBottom) || 0);

        // Whole, and at once: a glide is cancelled by what the closing window still does to the page
        card.scrollIntoView({ block: card.getBoundingClientRect().height <= room ? 'nearest' : 'start', behavior: 'instant' });
        card.focus({ preventScroll: true });

        if (this.opensValue && this.hasOpensTarget) {
            this.opensValue = false;
            this.opensTarget.click();
        }
    };

    answer({ params }) {
        // The link opens the window, sending that takes the card away; the button sends its own form
        if (params.answer === 'yes') {
            return;
        }

        // Nothing is stored: the card goes, the sentence that the barcode is taken stays
        this.cardTarget.remove();
        this.afterTarget.hidden = false;
        this.afterTarget.focus({ preventScroll: true });
    }
}
