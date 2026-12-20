/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { chooseTranslation } from '../translation_choice.js';

/**
 * Keeps a button's text in step with the ticked boxes of its form - "Create 3 editions" on the wizard's dates
 * (templates/event_wizard/series_dates.html.twig). The server renders the text for the boxes ticked then; this re-chooses it from the
 * same translation (browser_translation() + chooseTranslation(), so the plural reads as PHP's) whenever a box changes,
 * and disables the button while nothing is ticked (without JavaScript the server answers that with a 422).
 * A form with other checkboxes too says which ones count (`boxes`). An `all` button ticks every one of them, or unticks
 * them while all are ticked - its words: data-tick / data-untick.
 */
export default class extends Controller {
    static targets = ['label', 'all'];
    static values = { message: Object, boxes: { type: String, default: 'input[type="checkbox"]' } };

    connect() {
        this.update();
    }

    toggleAll() {
        const boxes = this.#boxes();
        const tick = boxes.some(box => !box.checked);

        for (const box of boxes) {
            box.checked = tick;
        }

        this.update();
    }

    #boxes() {
        return [...this.element.querySelectorAll(this.boxesValue)];
    }

    update() {
        const boxes = this.#boxes();
        const count = boxes.filter(box => box.checked).length;

        if (this.hasAllTarget) {
            this.allTarget.hidden = false;
            this.allTarget.textContent = count === boxes.length ? this.allTarget.dataset.untick : this.allTarget.dataset.tick;
        }

        if (!this.hasLabelTarget) {
            return;
        }

        this.labelTarget.disabled = count === 0;

        const text = chooseTranslation(this.messageValue.message, count, this.messageValue.locale);

        if (text !== null) {
            this.labelTarget.textContent = text;
        }
    }
}
