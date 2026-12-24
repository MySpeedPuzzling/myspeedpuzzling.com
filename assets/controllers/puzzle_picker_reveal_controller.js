import { Controller } from '@hotwired/stimulus';
import { announce } from '../live_region.js';

/**
 * "Show 5 more" of the puzzle picker: the extra cards are already in the HTML
 * (over-fetched in the same query), hidden with d-none - revealing them costs
 * zero requests. The counter target switches from "1 of N" to "6 of N". The button goes, so the focus moves to the first
 * new card and a screen reader hears the counter, as under every list (show_more_controller.js).
 */
export default class extends Controller {
    static targets = ['card', 'button', 'count'];

    reveal(event) {
        const first = this.cardTargets.find((card) => card.classList.contains('d-none'));
        this.cardTargets.forEach((card) => card.classList.remove('d-none'));

        if (this.hasCountTarget) {
            this.countTarget.textContent = this.cardTargets.length;
            announce(this.countTarget.parentElement.textContent.trim());
        }

        if (this.hasButtonTarget) {
            this.buttonTarget.remove();
        }

        if (first) {
            first.setAttribute('tabindex', '-1');
            first.setAttribute('data-show-more-first', event.detail === 0 ? 'keys' : 'tap');
            first.focus({ preventScroll: true });
        }
    }
}
